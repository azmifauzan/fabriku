<?php

use App\Models\AuditLog;
use App\Models\InventoryItem;
use App\Models\InventoryLocation;
use App\Models\SalesOrder;
use App\Models\StockAdjustment;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->user = User::factory()->admin()->create(['tenant_id' => $this->tenant->id]);
    $this->actingAs($this->user);

    $this->location = InventoryLocation::factory()->create(['tenant_id' => $this->tenant->id]);
    $this->item = InventoryItem::factory()->create([
        'tenant_id' => $this->tenant->id,
        'location_id' => $this->location->id,
        'current_quantity' => 100,
        'reserved_quantity' => 0,
        'status' => 'available',
        'is_open_order' => false,
    ]);
});

function orderWithLines(object $test, array $quantities, string $status = 'draft'): SalesOrder
{
    $order = SalesOrder::factory()->create(['tenant_id' => $test->tenant->id, 'status' => $status]);
    foreach ($quantities as $quantity) {
        $order->items()->create([
            'inventory_item_id' => $test->item->id,
            'quantity' => $quantity,
            'unit_price' => 1000,
            'subtotal' => 1000 * $quantity,
        ]);
    }

    return $order;
}

it('records a sale stock adjustment when an order is completed', function () {
    $order = orderWithLines($this, [10]);

    $this->patch(route('sales-orders.update-status', $order), ['status' => 'confirmed'])->assertRedirect();
    $this->patch(route('sales-orders.update-status', $order), ['status' => 'completed'])->assertRedirect();

    expect($this->item->refresh()->current_quantity)->toBe(90);

    $this->assertDatabaseHas('stock_adjustments', [
        'inventory_item_id' => $this->item->id,
        'sales_order_id' => $order->id,
        'adjustment_type' => 'sale',
        'quantity_before' => 100,
        'quantity_after' => 90,
        'adjustment_quantity' => -10,
        'reason' => "Penjualan #{$order->order_number}",
        'adjusted_by' => $this->user->id,
    ]);
});

it('records sequential rows when one order has two lines for the same item', function () {
    $order = orderWithLines($this, [20, 10]);

    $this->patch(route('sales-orders.update-status', $order), ['status' => 'confirmed'])->assertRedirect();
    $this->patch(route('sales-orders.update-status', $order), ['status' => 'completed'])->assertRedirect();

    $rows = StockAdjustment::where('sales_order_id', $order->id)->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and([$rows[0]->quantity_before, $rows[0]->quantity_after])->toBe([100, 80])
        ->and([$rows[1]->quantity_before, $rows[1]->quantity_after])->toBe([80, 70]);
});

it('does not record a sale adjustment for open order items', function () {
    $this->item->update(['is_open_order' => true]);
    $order = orderWithLines($this, [10]);

    $this->patch(route('sales-orders.update-status', $order), ['status' => 'confirmed'])->assertRedirect();
    $this->patch(route('sales-orders.update-status', $order), ['status' => 'completed'])->assertRedirect();

    expect(StockAdjustment::where('adjustment_type', 'sale')->count())->toBe(0);
});

it('records a sale adjustment on quick checkout', function () {
    $this->item->update(['selling_price' => 5000]);

    $this->post('/sales-orders/quick-checkout', [
        'payment_method' => 'cash',
        'items' => [['inventory_item_id' => $this->item->id, 'quantity' => 4, 'unit_price' => 5000]],
    ])->assertRedirect();

    $order = SalesOrder::latest('id')->first();

    $this->assertDatabaseHas('stock_adjustments', [
        'inventory_item_id' => $this->item->id,
        'sales_order_id' => $order->id,
        'adjustment_type' => 'sale',
        'quantity_before' => 100,
        'quantity_after' => 96,
        'adjustment_quantity' => -4,
    ]);
});

it('exposes sale movements on the stock card page', function () {
    $order = orderWithLines($this, [10]);
    $this->patch(route('sales-orders.update-status', $order), ['status' => 'confirmed']);
    $this->patch(route('sales-orders.update-status', $order), ['status' => 'completed']);

    $this->get(route('inventory.items.adjustments', $this->item))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('Inventory/Items/AdjustmentHistory')
            ->where('adjustmentTypes.sale', 'Penjualan')
            ->where('adjustments.0.sales_order.order_number', $order->order_number)
            ->where('adjustments.0.adjusted_by.name', $this->user->name));
});

it('limits manual adjustment types to user selectable categories', function () {
    $this->get(route('inventory.items.show', $this->item))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->has('adjustmentTypes.correction')
            ->missing('adjustmentTypes.sale')
            ->missing('adjustmentTypes.transfer')
            ->missing('adjustmentTypes.merge')
            ->missing('adjustmentTypes.purchase')
            ->missing('adjustmentTypes.production_entry'));

    $this->post(route('inventory.items.adjust', $this->item), [
        'type' => 'add',
        'quantity' => 1,
        'adjustment_type' => 'sale',
        'reason' => 'coba',
    ])->assertSessionHasErrors('adjustment_type');
});

function makeSaleAudit(object $test, string $url, int $before, int $after, string $at = '2026-12-08 10:00:00'): AuditLog
{
    $audit = new AuditLog([
        'tenant_id' => $test->tenant->id,
        'user_id' => $test->user->id,
        'event' => 'updated',
        'auditable_type' => InventoryItem::class,
        'auditable_id' => $test->item->id,
        'old_values' => ['current_quantity' => $before],
        'new_values' => ['current_quantity' => $after],
        'url' => $url,
    ]);
    $audit->created_at = $at;
    $audit->updated_at = $at;
    $audit->save();

    return $audit;
}

it('backfills historical sale movements from audit logs and is idempotent', function () {
    $order = SalesOrder::factory()->create(['tenant_id' => $this->tenant->id, 'status' => 'completed']);
    makeSaleAudit($this, "https://fabriku.id/sales-orders/{$order->id}/update-status", 50, 40);
    makeSaleAudit($this, 'https://fabriku.id/inventory/items/1/adjust', 40, 30);

    Artisan::call('inventory:backfill-sale-adjustments', ['--dry-run' => true]);
    expect(StockAdjustment::count())->toBe(0);

    Artisan::call('inventory:backfill-sale-adjustments');
    Artisan::call('inventory:backfill-sale-adjustments');

    $rows = StockAdjustment::where('adjustment_type', 'sale')->get();

    expect($rows)->toHaveCount(1)
        ->and($rows[0]->sales_order_id)->toBe($order->id)
        ->and($rows[0]->adjustment_quantity)->toBe(-10)
        ->and($rows[0]->reason)->toBe("Penjualan #{$order->order_number}")
        ->and($rows[0]->created_at->format('Y-m-d H:i:s'))->toBe('2026-12-08 10:00:00');
});

it('does not duplicate a movement already recorded live', function () {
    $order = orderWithLines($this, [10]);
    $this->patch(route('sales-orders.update-status', $order), ['status' => 'confirmed']);
    $this->patch(route('sales-orders.update-status', $order), ['status' => 'completed']);

    Artisan::call('inventory:backfill-sale-adjustments');

    expect(StockAdjustment::where('adjustment_type', 'sale')->count())->toBe(1);
});

it('restricts backfill to the requested tenant', function () {
    $order = SalesOrder::factory()->create(['tenant_id' => $this->tenant->id, 'status' => 'completed']);
    makeSaleAudit($this, "https://fabriku.id/sales-orders/{$order->id}/update-status", 50, 40);

    $other = Tenant::factory()->create();
    Artisan::call('inventory:backfill-sale-adjustments', ['--tenant' => $other->id]);

    expect(StockAdjustment::count())->toBe(0);
});
