<?php

namespace App\Http\Middleware;

use App\Models\AdminUser;
use App\Models\InventoryItem;
use App\Models\SystemSetting;
use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();
        $tenant = $user && ! ($user instanceof AdminUser) ? $user->tenant : null;
        $categoryConfig = $tenant?->getCategoryConfig() ?? [];
        $tenantId = $tenant?->id;

        return [
            ...parent::share($request),
            'auth' => [
                'user' => $user && ! ($user instanceof AdminUser) ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => $user->role,
                    'permissions' => $user->isAdmin()
                        ? ['*'] // Admin has all permissions
                        : $user->roles()
                            ->with('permissions')
                            ->get()
                            ->pluck('permissions')
                            ->flatten()
                            ->pluck('slug')
                            ->unique()
                            ->values()
                            ->toArray(),
                ] : null,
                'admin' => $request->user('admin') ? [
                    'id' => $request->user('admin')->id,
                    'name' => $request->user('admin')->name,
                    'email' => $request->user('admin')->email,
                    'role' => $request->user('admin')->role,
                ] : null,
            ],
            'tenant' => $tenant ? [
                'id' => $tenant->id,
                'name' => $tenant->name,
                'slug' => $tenant->slug,
                'business_category' => $tenant->business_category,
                'stock_sales_only' => $tenant->usesStockSalesOnly(),
                'category_label' => $tenant->getCategoryLabel(),
                'subscription_plan' => $tenant->subscription_plan,
                'subscription_expires_at' => $tenant->subscription_expires_at?->toISOString(),
                'is_active' => $tenant->is_active,
                'is_expired' => ! $tenant->isActive(),
                'terminology' => [
                    'material' => $tenant->getTerminology('material'),
                    'pattern' => $tenant->getTerminology('pattern'),
                    'preparation' => $tenant->getTerminology('preparation'),
                    'preparation_order' => $tenant->getTerminology('preparation_order'),
                    'production' => $tenant->getTerminology('production'),
                    'production_order' => $tenant->getTerminology('production_order'),
                    'contractor' => $tenant->getTerminology('contractor'),
                ],
                'category_config' => [
                    'product_types' => $categoryConfig['product_types'] ?? [],
                    'sizes' => $categoryConfig['sizes'] ?? [],
                    'rules' => $categoryConfig['rules'] ?? [],
                    'mode' => $categoryConfig['mode'] ?? 'full',
                ],
                'logo' => $tenantId ? SystemSetting::get('company_logo', null, $tenantId) : null,
                'company_name' => $tenantId ? SystemSetting::get('company_name', null, $tenantId) : null,
            ] : null,
            // Sidebar restock badge; closure so the count only runs when the prop is sent.
            'low_stock_count' => fn (): ?int => $tenant && ($user->isAdmin() || $user->hasPermission('inventory.view'))
                ? InventoryItem::query()->lowStock()->count()
                : null,
            'flash' => [
                'success' => $request->session()->get('success'),
                'error' => $request->session()->get('error'),
                'warning' => $request->session()->get('warning'),
                'analytics_event' => $request->session()->get('analytics_event'),
            ],
        ];
    }
}
