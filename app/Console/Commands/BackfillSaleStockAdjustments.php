<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\InventoryItem;
use App\Models\StockAdjustment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillSaleStockAdjustments extends Command
{
    protected $signature = 'inventory:backfill-sale-adjustments {--tenant= : Filter by tenant ID} {--dry-run : Preview without inserting rows}';

    protected $description = 'Backfill sale stock movement records into stock_adjustments from historical audit_logs';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $inserted = 0;
        $existing = 0;
        $skipped = 0;

        if ($dryRun) {
            $this->warn('DRY RUN: tidak ada data yang ditulis.');
        }

        $query = AuditLog::withoutGlobalScopes()
            ->where('auditable_type', InventoryItem::class)
            ->where('event', 'updated')
            ->where('url', 'like', '%/sales-orders/%');

        if ($tenant = $this->option('tenant')) {
            $query->where('tenant_id', (int) $tenant);
        }

        $query->chunkById(500, function ($audits) use ($dryRun, &$inserted, &$existing, &$skipped) {
            foreach ($audits as $audit) {
                $old = $audit->old_values ?? [];
                $new = $audit->new_values ?? [];

                if (! array_key_exists('current_quantity', $old) || ! array_key_exists('current_quantity', $new)) {
                    continue;
                }

                $before = (int) $old['current_quantity'];
                $after = (int) $new['current_quantity'];

                if ($after >= $before) {
                    continue;
                }

                if (! DB::table('inventory_items')->where('id', $audit->auditable_id)->exists()) {
                    $skipped++;

                    continue;
                }

                $url = (string) $audit->url;
                $salesOrder = null;
                $reason = null;

                if (preg_match('~/sales-orders/(\d+)/update-status~', $url, $matches)) {
                    $salesOrder = DB::table('sales_orders')->select('id', 'order_number')->where('id', (int) $matches[1])->first();
                    $reason = 'Penjualan #'.($salesOrder->order_number ?? $matches[1]);
                } elseif (str_contains($url, '/sales-orders/quick-checkout')) {
                    $from = $audit->created_at->copy()->subSeconds(10);
                    $to = $audit->created_at->copy()->addSeconds(10);

                    $salesOrder = DB::table('sales_orders')
                        ->select('sales_orders.id', 'sales_orders.order_number')
                        ->join('sales_order_items', 'sales_order_items.sales_order_id', '=', 'sales_orders.id')
                        ->where('sales_orders.tenant_id', $audit->tenant_id)
                        ->where('sales_order_items.inventory_item_id', $audit->auditable_id)
                        ->whereBetween('sales_orders.created_at', [$from, $to])
                        ->first()
                        ?? DB::table('sales_orders')
                            ->select('id', 'order_number')
                            ->where('tenant_id', $audit->tenant_id)
                            ->where('channel', 'offline')
                            ->whereBetween('created_at', [$from, $to])
                            ->first();

                    $reason = $salesOrder ? "Penjualan #{$salesOrder->order_number}" : 'Penjualan (Quick Checkout)';
                } else {
                    continue;
                }

                $window = [$audit->created_at->copy()->subSeconds(10), $audit->created_at->copy()->addSeconds(10)];

                $duplicate = DB::table('stock_adjustments')
                    ->where('inventory_item_id', $audit->auditable_id)
                    ->where('adjustment_type', StockAdjustment::TYPE_SALE)
                    ->where('quantity_before', $before)
                    ->where('quantity_after', $after)
                    ->whereBetween('created_at', $window)
                    ->exists();

                if ($duplicate) {
                    $existing++;

                    continue;
                }

                $inserted++;

                if ($dryRun) {
                    continue;
                }

                $userId = $audit->user_id && DB::table('users')->where('id', $audit->user_id)->exists()
                    ? $audit->user_id
                    : null;

                DB::table('stock_adjustments')->insert([
                    'tenant_id' => $audit->tenant_id,
                    'inventory_item_id' => $audit->auditable_id,
                    'sales_order_id' => $salesOrder->id ?? null,
                    'adjustment_type' => StockAdjustment::TYPE_SALE,
                    'quantity_before' => $before,
                    'quantity_after' => $after,
                    'adjustment_quantity' => $after - $before,
                    'reason' => $reason,
                    'adjusted_by' => $userId,
                    'created_at' => $audit->created_at,
                    'updated_at' => $audit->created_at,
                ]);
            }
        });

        $this->table(
            ['Hasil', 'Jumlah'],
            [
                [$dryRun ? 'Akan ditambahkan' : 'Ditambahkan', $inserted],
                ['Sudah ada', $existing],
                ['Dilewati (item terhapus permanen)', $skipped],
            ]
        );

        return self::SUCCESS;
    }
}
