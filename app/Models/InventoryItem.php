<?php

namespace App\Models;

use App\Models\Scopes\TenantScope;
use App\Models\Traits\HasAuditLogs;
use Database\Factories\InventoryItemFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class InventoryItem extends Model
{
    /** @use HasFactory<InventoryItemFactory> */
    use HasAuditLogs, HasFactory, SoftDeletes;

    protected $fillable = [
        'tenant_id',
        'sku',
        'production_order_id',
        'category_id',
        'source_type',
        'location_id',
        'product_name',
        'product_code',
        'target_quantity',
        'current_quantity',
        'reserved_quantity',
        'minimum_stock',
        'quality_grade',
        'status',
        'unit_cost',
        'selling_price',
        'expired_date',
        'notes',
        'image_path',
        'is_open_order',
        'lead_time_days',
    ];

    /**
     * Statuses excluded from low/out-of-stock alerts: these rows are written off, not restocked.
     */
    public const NON_RESTOCKABLE_STATUSES = ['damaged', 'expired'];

    protected $appends = [
        'current_stock',
        'reserved_stock',
        'inventory_location_id',
        'name',
        'pattern',
        'batch_number',
        'expiry_date',
        'image_url',
        'source_label',
    ];

    protected function casts(): array
    {
        return [
            'unit_cost' => 'decimal:2',
            'selling_price' => 'decimal:2',
            'is_open_order' => 'boolean',
            'lead_time_days' => 'integer',
            'expired_date' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::addGlobalScope(new TenantScope);

        static::creating(function (InventoryItem $item) {
            if (auth()->check() && ! $item->tenant_id) {
                $item->tenant_id = auth()->user()->tenant_id;
            }

            // Auto-generate SKU if not provided
            if (! $item->sku) {
                $item->sku = static::generateSku($item);
            }
        });

        static::saving(function (InventoryItem $item) {
            // Auto-update status based on expiry for food items
            if ($item->expired_date) {
                if ($item->expired_date->isPast()) {
                    $item->status = 'expired';
                }
            }
        });
    }

    // Relationships
    public function tenant(): BelongsTo
    {
        return $this->belongsTo(Tenant::class);
    }

    public function productionOrder(): BelongsTo
    {
        return $this->belongsTo(ProductionOrder::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(InventoryItemCategory::class, 'category_id');
    }

    public function inventoryLocation(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'location_id');
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(InventoryLocation::class, 'location_id');
    }

    // Helper methods
    public function getAvailableStockAttribute(): int
    {
        return max(0, $this->current_quantity - $this->reserved_quantity);
    }

    public function getIsLowStockAttribute(): bool
    {
        return $this->isLowStock();
    }

    public function getTotalValueAttribute(): float
    {
        return $this->current_quantity * $this->unit_cost;
    }

    /**
     * Mirror of scopeLowStock() for a loaded row.
     */
    public function isLowStock(): bool
    {
        return $this->minimum_stock > 0
            && ! $this->is_open_order
            && ! in_array($this->status, self::NON_RESTOCKABLE_STATUSES, true)
            && ($this->current_quantity - $this->reserved_quantity) <= $this->minimum_stock;
    }

    public function isExpiringSoon(int $days = 7): bool
    {
        if (! $this->expired_date) {
            return false;
        }

        return $this->expired_date->diffInDays(now()) <= $days;
    }

    public function isExpired(): bool
    {
        if (! $this->expired_date) {
            return false;
        }

        return $this->expired_date->isPast();
    }

    public function getDaysUntilExpiryAttribute(): ?int
    {
        if (! $this->expired_date) {
            return null;
        }

        return max(0, $this->expired_date->diffInDays(now()));
    }

    public function getCategoryLabelAttribute(): string
    {
        return $this->tenant?->getCategoryLabel() ?? 'Lainnya';
    }

    public function getQualityGradeLabelAttribute(): string
    {
        return match ($this->quality_grade) {
            'A' => 'Grade A (Perfect)',
            'B' => 'Grade B (Minor defects)',
            'C' => 'Grade C (Major defects)',
            'reject' => 'Reject (Not saleable)',
            default => $this->quality_grade,
        };
    }

    public function getImageUrlAttribute(): ?string
    {
        if (! $this->image_path) {
            return null;
        }

        $ttl = config('filesystems.url_ttl_minutes', 25);

        return Cache::remember(
            'img_url_'.md5($this->image_path),
            ($ttl - 1) * 60,
            fn () => Storage::disk(config('filesystems.uploads_disk', 'fabriku_s3'))->temporaryUrl(
                $this->image_path,
                now()->addMinutes($ttl)
            )
        );
    }

    public function getStatusBadgeClassAttribute(): string
    {
        return match ($this->status) {
            'available' => 'bg-green-100 text-green-800 dark:bg-green-800/20 dark:text-green-400',
            'reserved' => 'bg-yellow-100 text-yellow-800 dark:bg-yellow-800/20 dark:text-yellow-400',
            'damaged' => 'bg-red-100 text-red-800 dark:bg-red-800/20 dark:text-red-400',
            'expired' => 'bg-gray-100 text-gray-800 dark:bg-gray-800/20 dark:text-gray-400',
            default => 'bg-blue-100 text-blue-800 dark:bg-blue-800/20 dark:text-blue-400',
        };
    }

    public function reserveStock(int $quantity): bool
    {
        return DB::transaction(function () use ($quantity) {
            $item = self::lockForUpdate()->find($this->id);
            if ($item->available_stock < $quantity) {
                return false;
            }

            $item->increment('reserved_quantity', $quantity);

            return true;
        });
    }

    public function releaseReservedStock(int $quantity): bool
    {
        return DB::transaction(function () use ($quantity) {
            $item = self::lockForUpdate()->find($this->id);
            if ($item->reserved_quantity < $quantity) {
                return false;
            }

            $item->decrement('reserved_quantity', $quantity);

            return true;
        });
    }

    public function deductStock(int $quantity, ?SalesOrder $salesOrder = null, ?string $reason = null): bool
    {
        return DB::transaction(function () use ($quantity, $salesOrder, $reason) {
            $item = self::lockForUpdate()->find($this->id);
            if ($item->current_quantity < $quantity) {
                return false;
            }

            $quantityBefore = (int) $item->current_quantity;
            $item->decrement('current_quantity', $quantity);

            if ($salesOrder || $reason) {
                StockAdjustment::create([
                    'tenant_id' => $item->tenant_id,
                    'inventory_item_id' => $item->id,
                    'sales_order_id' => $salesOrder?->id,
                    'adjustment_type' => StockAdjustment::TYPE_SALE,
                    'quantity_before' => $quantityBefore,
                    'quantity_after' => $quantityBefore - $quantity,
                    'adjustment_quantity' => -$quantity,
                    'reason' => $reason ?? "Penjualan #{$salesOrder->order_number}",
                    'adjusted_by' => auth()->id(),
                ]);
            }

            return true;
        });
    }

    // Source type helpers
    public function isManualEntry(): bool
    {
        return is_null($this->production_order_id);
    }

    public function isFromProduction(): bool
    {
        return ! is_null($this->production_order_id);
    }

    public function isOpeningBalance(): bool
    {
        return $this->source_type === 'opening_balance';
    }

    public function getSourceLabelAttribute(): string
    {
        if ($this->isFromProduction()) {
            return 'Produksi #'.$this->productionOrder?->order_number;
        }

        return match ($this->source_type) {
            'opening_balance' => 'Stock Awal',
            'purchase' => 'Pembelian',
            'return' => 'Retur',
            default => 'Manual Entry',
        };
    }

    // Relationship to stock adjustments
    public function stockAdjustments()
    {
        return $this->hasMany(StockAdjustment::class);
    }

    public function getCurrentStockAttribute(): int
    {
        return (int) ($this->attributes['current_quantity'] ?? 0);
    }

    public function setCurrentStockAttribute(int $value): void
    {
        $this->attributes['current_quantity'] = $value;
    }

    public function getReservedStockAttribute(): int
    {
        return (int) ($this->attributes['reserved_quantity'] ?? 0);
    }

    public function setReservedStockAttribute(int $value): void
    {
        $this->attributes['reserved_quantity'] = $value;
    }

    // Static methods
    public static function generateSku(InventoryItem $item): string
    {
        // Get tenant's business category
        $tenant = Tenant::find($item->tenant_id);
        $category = $tenant?->business_category ?? 'OTHER';

        // Generate prefix based on category
        $prefix = config("business.categories.{$category}.sku_prefix", 'INV-ITM');

        // Find next sequential number for this tenant and prefix
        $lastItem = static::withoutGlobalScope(TenantScope::class)
            ->withTrashed()
            ->where('tenant_id', $item->tenant_id)
            ->where('sku', 'LIKE', $prefix.'%')
            ->orderBy('id', 'desc')
            ->first();

        $nextNumber = 1;
        if ($lastItem && preg_match('/(\d+)$/', $lastItem->sku, $matches)) {
            $nextNumber = (int) $matches[1] + 1;
        }

        // Generate SKU with uniqueness check
        do {
            $sku = sprintf('%s-%04d', $prefix, $nextNumber);
            $exists = static::withoutGlobalScope(TenantScope::class)
                ->withTrashed()
                ->where('tenant_id', $item->tenant_id)
                ->where('sku', $sku)
                ->exists();

            if ($exists) {
                $nextNumber++;
            }
        } while ($exists);

        return $sku;
    }

    // Scopes
    public function scopeAvailable($query)
    {
        return $query->where('status', 'available');
    }

    public function scopeByCategory($query, string $category)
    {
        return $query->whereHas('tenant', function ($tenantQuery) use ($category) {
            $tenantQuery->where('business_category', $category);
        });
    }

    /**
     * Rows a customer can buy now: in stock, or open order (made after the order, no stock needed).
     */
    public function scopeSellable($query)
    {
        return $query->where('status', 'available')
            ->where(fn ($q) => $q->where('is_open_order', true)->orWhereColumn('current_quantity', '>', 'reserved_quantity'));
    }

    public function scopeExpiring($query, int $days = 7)
    {
        return $query->whereNotNull('expired_date')
            ->where('expired_date', '<=', now()->addDays($days))
            ->where('expired_date', '>', now());
    }

    public function scopeExpired($query)
    {
        return $query->whereNotNull('expired_date')
            ->where('expired_date', '<', now());
    }

    /**
     * Rows at or below their restock point: available stock (current - reserved) <= minimum_stock.
     * Only rows with a minimum set alert, so sold-out batches nobody asked to watch stay quiet.
     * Open-order rows need no stock and damaged/expired rows are not restocked.
     */
    public function scopeLowStock($query)
    {
        return $query->where('minimum_stock', '>', 0)
            ->where('is_open_order', false)
            ->whereNotIn('status', self::NON_RESTOCKABLE_STATUSES)
            ->whereRaw('(current_quantity - reserved_quantity) <= minimum_stock');
    }

    /**
     * Rows with no available stock left, regardless of minimum_stock.
     */
    public function scopeOutOfStock($query)
    {
        return $query->where('is_open_order', false)
            ->whereNotIn('status', self::NON_RESTOCKABLE_STATUSES)
            ->whereColumn('current_quantity', '<=', 'reserved_quantity');
    }

    public function getInventoryLocationIdAttribute(): ?int
    {
        return $this->location_id;
    }

    public function setInventoryLocationIdAttribute(?int $value): void
    {
        $this->attributes['location_id'] = $value;
    }

    public function getNameAttribute(): string
    {
        return (string) ($this->product_name ?? '');
    }

    public function setNameAttribute(string $value): void
    {
        $this->attributes['product_name'] = $value;
    }

    public function getPatternAttribute(): ?Pattern
    {
        return $this->productionOrder?->preparationOrder?->pattern;
    }

    public function getBatchNumberAttribute(): ?string
    {
        return null;
    }

    public function getExpiryDateAttribute(): mixed
    {
        return $this->expired_date;
    }

    public function scopeInLocation($query, int $locationId)
    {
        return $query->where('location_id', $locationId);
    }

    public function scopeByQualityGrade($query, string $grade)
    {
        return $query->where('quality_grade', $grade);
    }
}
