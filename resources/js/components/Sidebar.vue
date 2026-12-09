<script setup lang="ts">
import { useBusinessContext } from '@/composables/useBusinessContext';
import { formatNumber } from '@/lib/utils';
import { Link, usePage } from '@inertiajs/vue3';
import {
    BarChart3,
    CheckCircle2,
    ChevronDown,
    ChevronLeft,
    ChevronRight,
    CreditCard,
    Factory,
    Globe2,
    Home,
    Package,
    Settings,
    ShoppingBag,
    ShoppingCart,
    Warehouse,
    X,
} from 'lucide-vue-next';
import { computed, onMounted, ref, watch, type Component } from 'vue';

const props = defineProps<{
    isOpen: boolean;
    isMobile: boolean;
    currentRoute: string;
}>();

const emit = defineEmits<{
    (e: 'toggle'): void;
    (e: 'close'): void;
}>();

const page = usePage();
const { terminology: terminologyComposable, isModuleEnabled, isRetailMode, rules } = useBusinessContext();

// Track expanded menu items
const expandedMenus = ref<string[]>([]);

const terminology = computed(() => terminologyComposable.value as Record<string, string>);

// Get user permissions from shared data
const userPermissions = computed(() => {
    const user = (page.props.auth as any)?.user;
    return user?.permissions ?? [];
});

const lowStockCount = computed(() => (page.props.low_stock_count as number | null) ?? 0);

const isAdmin = computed(() => {
    const user = (page.props.auth as any)?.user;
    return user?.role === 'admin';
});

// Check if user has a specific permission
const hasPermission = (permissionSlug: string): boolean => {
    if (isAdmin.value) return true;
    if (userPermissions.value.includes('*')) return true;
    return userPermissions.value.includes(permissionSlug);
};

interface NavChild {
    name: string;
    href: string;
    permission: string | null;
    adminOnly?: boolean;
    badge?: number;
}

interface NavItem extends NavChild {
    icon?: Component;
    children?: NavChild[];
}

const allMenuItems = computed((): NavItem[] => {
    const retail = isRetailMode.value;
    const hasMaterial = isModuleEnabled('material');
    const hasPreparation = isModuleEnabled('preparation');
    const hasPattern = isModuleEnabled('pattern');
    const hasContractor = isModuleEnabled('contractor');
    const hasPurchase = isModuleEnabled('purchase');
    const hasSimpleProduction = rules.value.enable_simple_production === true;
    const hasProductionFlow = rules.value.enable_production_flow !== false;

    const masterDataChildren = [
        ...(hasMaterial ? [{ name: 'Jenis Bahan', href: '/material-types', permission: 'material.view' }] : []),
        ...(isModuleEnabled('service') ? [{ name: terminology.value.service || 'Layanan', href: '/services', permission: 'service.view' }] : []),
        { name: 'Staff', href: '/staff', permission: null, adminOnly: true },
        { name: 'Role & Izin', href: '/roles', permission: null, adminOnly: true },
        { name: 'Lokasi Inventory', href: '/inventory/locations', permission: 'inventory.view' },
        { name: 'Customer', href: '/customers', permission: 'sales.view' },
        ...(hasPattern ? [{ name: terminology.value.pattern || 'Pattern', href: '/patterns', permission: 'pattern.view' }] : []),
        ...(hasContractor ? [{ name: terminology.value.contractor || 'Kontraktor', href: '/contractors', permission: 'production.view' }] : []),
    ];

    const reportChildren = [
        ...(hasMaterial ? [{ name: 'Material', href: '/reports/material', permission: 'report.view' }] : []),
        { name: 'Inventory', href: '/reports/inventory', permission: 'report.view' },
        { name: 'Penjualan', href: '/reports/sales', permission: 'report.view' },
        ...(hasProductionFlow ? [{ name: 'Produksi', href: '/reports/production', permission: 'report.view' }] : []),
        ...(hasPurchase ? [{ name: 'Pembelian', href: '/reports/purchase', permission: 'report.view' }] : []),
        ...(isModuleEnabled('service') ? [{ name: 'Layanan', href: '/reports/service', permission: 'report.view' }] : []),
    ];

    return [
        ...(retail || hasSimpleProduction
            ? [
                  {
                      name: 'Penjualan',
                      href: '/sales-orders/quick-checkout',
                      icon: ShoppingCart,
                      permission: 'sales.create',
                  },
              ]
            : []),
        {
            name: 'Dashboard',
            href: retail || hasSimpleProduction ? '/dashboard?view=stats' : '/dashboard',
            icon: Home,
            permission: null,
        },
        {
            name: 'Website Usaha',
            href: '/website',
            icon: Globe2,
            permission: null,
        },
        {
            name: 'Master Data',
            href: '/master-data',
            icon: Settings,
            permission: null,
            children: masterDataChildren,
        },
        ...(hasMaterial
            ? [
                  {
                      name: terminology.value.material || 'Bahan Baku',
                      href: '/materials',
                      icon: Package,
                      permission: 'material.view',
                  },
              ]
            : []),
        ...(hasPreparation && !hasSimpleProduction
            ? [
                  {
                      name: 'Preparation',
                      href: '/preparation-orders',
                      icon: CheckCircle2,
                      permission: 'preparation.view',
                  },
              ]
            : []),
        ...(hasSimpleProduction
            ? [
                  {
                      name: terminology.value.production || 'Catatan Produksi',
                      href: '/simple-production',
                      icon: Factory,
                      permission: 'simple_production.view',
                  },
              ]
            : []),
        ...(hasProductionFlow
            ? [
                  {
                      name: 'Production Order',
                      href: '/production-orders',
                      icon: Factory,
                      permission: 'production.view',
                  },
              ]
            : []),
        ...(hasPurchase
            ? [
                  {
                      name: 'Pembelian',
                      href: '/purchase-receipts',
                      icon: ShoppingBag,
                      permission: 'purchase.view',
                  },
              ]
            : []),
        {
            name: 'Inventory',
            href: '/inventory',
            icon: Warehouse,
            permission: 'inventory.view',
            badge: lowStockCount.value,
            children: [
                {
                    name: 'Items',
                    href: '/inventory/items',
                    permission: 'inventory.view',
                    badge: lowStockCount.value,
                },
                {
                    name: 'Visualisasi',
                    href: '/inventory/visualization',
                    permission: 'inventory.view',
                },
            ],
        },
        {
            name: retail || hasSimpleProduction ? 'Riwayat Penjualan' : 'Sales Order',
            href: '/sales-orders',
            icon: ShoppingCart,
            permission: 'sales.view',
            children: [
                ...(!retail && !hasSimpleProduction
                    ? [
                          {
                              name: 'Quick Checkout',
                              href: '/sales-orders/quick-checkout',
                              permission: 'sales.create',
                          },
                      ]
                    : []),
                {
                    name: retail || hasSimpleProduction ? 'Daftar' : 'List',
                    href: '/sales-orders',
                    permission: 'sales.view',
                },
                {
                    name: 'Settings',
                    href: '/settings',
                    permission: 'settings.view',
                },
            ],
        },
        {
            name: 'Reports',
            href: '/reports',
            icon: BarChart3,
            permission: 'report.view',
            children: reportChildren,
        },
    ];
});

// Filter menu items based on permissions
const menuItems = computed(() => {
    return allMenuItems.value
        .filter((item) => {
            // If item has children, filter children first
            if (item.children) {
                const visibleChildren = item.children.filter((child: any) => {
                    if (child.adminOnly) return isAdmin.value;
                    if (!child.permission) return true;
                    return hasPermission(child.permission);
                });
                return visibleChildren.length > 0;
            }

            // Top-level item without children
            if (!item.permission) return true;
            return hasPermission(item.permission);
        })
        .map((item) => {
            if (item.children) {
                return {
                    ...item,
                    children: item.children.filter((child: any) => {
                        if (child.adminOnly) return isAdmin.value;
                        if (!child.permission) return true;
                        return hasPermission(child.permission);
                    }),
                };
            }
            return item;
        });
});

const isActive = (href: string) => {
    // Exact match for /settings to avoid matching /settings/telegram
    if (href === '/settings') {
        return props.currentRoute === '/settings';
    }
    // Strip query string from href when checking (e.g. /dashboard?view=stats → /dashboard)
    const hrefPath = href.split('?')[0];
    return props.currentRoute.startsWith(hrefPath);
};

const isChildActive = (childHref: string, children: any[]) => {
    // If the current route is quick checkout, and this is NOT the quick checkout link, it should not be active
    if (props.currentRoute.startsWith('/sales-orders/quick-checkout') && childHref !== '/sales-orders/quick-checkout') {
        return false;
    }

    // If the current route exactly matches this child's href, it is active
    if (props.currentRoute === childHref) {
        return true;
    }

    // Otherwise, check if this child has the longest matching href prefix
    // among all children that match the current route
    const matchingChildren = children.filter((child) => props.currentRoute.startsWith(child.href));
    if (matchingChildren.length === 0) {
        return false;
    }

    // Find the child with the longest href
    const bestMatch = matchingChildren.reduce((longest, current) => {
        return current.href.length > longest.href.length ? current : longest;
    }, matchingChildren[0]);

    return bestMatch.href === childHref;
};

const isParentActive = (item: any) => {
    if (item.children) {
        // When on the quick checkout page, don't highlight "Riwayat Penjualan" (/sales-orders)
        if (props.currentRoute.startsWith('/sales-orders/quick-checkout') && item.href === '/sales-orders') {
            return false;
        }
        return item.children.some((child: any) => isChildActive(child.href, item.children));
    }
    return isActive(item.href);
};

// Auto-expand parent menu if child is active
const checkAndExpandActiveMenu = () => {
    menuItems.value.forEach((item) => {
        const children = item.children;
        if (children) {
            const hasActiveChild = children.some((child) => isChildActive(child.href, children));
            if (hasActiveChild && !expandedMenus.value.includes(item.href)) {
                expandedMenus.value.push(item.href);
            }
        }
    });
};

// Run on mount and when route changes
onMounted(() => {
    checkAndExpandActiveMenu();
});

watch(
    () => props.currentRoute,
    () => {
        checkAndExpandActiveMenu();
    },
);

const isMenuExpanded = (href: string) => {
    return expandedMenus.value.includes(href);
};

const toggleMenu = (href: string) => {
    const index = expandedMenus.value.indexOf(href);
    if (index > -1) {
        expandedMenus.value.splice(index, 1);
    } else {
        expandedMenus.value.push(href);
    }
};

const handleLinkClick = () => {
    if (props.isMobile) {
        emit('close');
    }
};
</script>

<template>
    <aside
        :class="[
            'fixed top-16 z-40 flex h-[calc(100vh-4rem)] flex-col border-r border-gray-200 bg-white transition-all duration-300 dark:border-gray-700 dark:bg-gray-800',
            // Mobile: slide from left, Desktop: always visible
            isMobile ? ['left-0 w-64 max-w-[90vw]', isOpen ? 'translate-x-0' : '-translate-x-full'] : ['left-0', isOpen ? 'w-64' : 'w-16'],
        ]"
    >
        <!-- Mobile Close Button -->
        <button
            v-if="isMobile"
            @click="emit('close')"
            class="absolute top-2 right-2 rounded-lg p-2 hover:bg-gray-100 md:hidden dark:hover:bg-gray-700"
            aria-label="Close menu"
        >
            <X :size="20" class="text-gray-600 dark:text-gray-300" />
        </button>

        <!-- Desktop Toggle Button -->
        <button
            v-if="!isMobile"
            @click="emit('toggle')"
            class="absolute top-4 -right-3 hidden rounded-full border border-gray-200 bg-white p-1 transition-colors hover:bg-gray-50 md:block dark:border-gray-700 dark:bg-gray-800 dark:hover:bg-gray-700"
        >
            <ChevronLeft v-if="isOpen" :size="16" class="text-gray-600 dark:text-gray-300" />
            <ChevronRight v-else :size="16" class="text-gray-600 dark:text-gray-300" />
        </button>

        <!-- Menu Items -->
        <nav class="flex-1 space-y-1 overflow-y-auto px-2 py-4">
            <template v-for="item in menuItems" :key="item.href">
                <!-- Parent Menu Item -->
                <Link
                    v-if="!item.children"
                    :href="item.href"
                    :class="[
                        'group flex items-center gap-3 rounded-lg px-3 py-2.5 transition-colors',
                        isActive(item.href)
                            ? 'bg-indigo-50 text-indigo-600 dark:bg-indigo-900/20 dark:text-indigo-400'
                            : 'text-gray-700 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-gray-700',
                    ]"
                    @click="handleLinkClick"
                >
                    <component
                        :is="item.icon"
                        :size="20"
                        :class="[
                            'flex-shrink-0',
                            isActive(item.href)
                                ? 'text-indigo-600 dark:text-indigo-400'
                                : 'text-gray-500 group-hover:text-gray-700 dark:text-gray-400 dark:group-hover:text-gray-300',
                        ]"
                    />
                    <span v-if="isMobile || isOpen" class="text-sm font-medium whitespace-nowrap">
                        {{ item.name }}
                    </span>
                </Link>

                <!-- Menu with Children -->
                <div v-else>
                    <button
                        type="button"
                        :class="[
                            'flex w-full cursor-pointer items-center justify-between gap-3 rounded-lg px-3 py-2.5 transition-colors hover:bg-gray-50 dark:hover:bg-gray-700',
                            isParentActive(item)
                                ? 'bg-indigo-50 text-indigo-600 dark:bg-indigo-900/20 dark:text-indigo-400'
                                : 'text-gray-700 dark:text-gray-300',
                        ]"
                        @click="toggleMenu(item.href)"
                    >
                        <div class="flex items-center gap-3">
                            <span class="relative flex-shrink-0">
                                <component
                                    :is="item.icon"
                                    :size="20"
                                    :class="isParentActive(item) ? 'text-indigo-600 dark:text-indigo-400' : 'text-gray-500 dark:text-gray-400'"
                                />
                                <span
                                    v-if="item.badge && !(isMobile || isOpen)"
                                    class="absolute -top-1 -right-1 h-2.5 w-2.5 rounded-full bg-orange-500 ring-2 ring-white dark:ring-gray-800"
                                    :title="`${item.badge} item perlu restock`"
                                />
                            </span>
                            <span v-if="isMobile || isOpen" class="text-sm font-medium whitespace-nowrap">
                                {{ item.name }}
                            </span>
                            <span
                                v-if="item.badge && (isMobile || isOpen) && !isMenuExpanded(item.href)"
                                class="rounded-full bg-orange-100 px-2 py-0.5 text-xs font-semibold text-orange-700 dark:bg-orange-900/30 dark:text-orange-300"
                                :title="`${item.badge} item perlu restock`"
                            >
                                {{ formatNumber(item.badge) }}
                            </span>
                        </div>
                        <ChevronDown
                            v-if="isMobile || isOpen"
                            :size="16"
                            :class="[
                                'flex-shrink-0 transition-transform duration-200',
                                isMenuExpanded(item.href) ? 'rotate-180' : '',
                                isParentActive(item) ? 'text-indigo-600 dark:text-indigo-400' : 'text-gray-400 dark:text-gray-500',
                            ]"
                        />
                    </button>

                    <!-- Submenu Items -->
                    <div v-if="(isMobile || isOpen) && isMenuExpanded(item.href)" class="mt-1 ml-8 space-y-1">
                        <Link
                            v-for="child in item.children"
                            :key="child.href"
                            :href="child.href"
                            :class="[
                                'block rounded-lg px-3 py-2 text-sm transition-colors',
                                isChildActive(child.href, item.children)
                                    ? 'bg-indigo-50 font-medium text-indigo-600 dark:bg-indigo-900/20 dark:text-indigo-400'
                                    : 'text-gray-600 hover:bg-gray-50 dark:text-gray-400 dark:hover:bg-gray-700',
                            ]"
                            @click="handleLinkClick"
                        >
                            <span class="flex items-center justify-between gap-2">
                                {{ child.name }}
                                <span
                                    v-if="child.badge"
                                    class="rounded-full bg-orange-100 px-2 py-0.5 text-xs font-semibold text-orange-700 dark:bg-orange-900/30 dark:text-orange-300"
                                    :title="`${child.badge} item perlu restock`"
                                >
                                    {{ formatNumber(child.badge) }}
                                </span>
                            </span>
                        </Link>
                    </div>
                </div>
            </template>
        </nav>

        <!-- Sidebar Footer (Membership) -->
        <div class="border-t border-gray-200 p-2 dark:border-gray-700">
            <Link
                href="/subscription"
                :class="[
                    'group flex items-center gap-3 rounded-lg px-3 py-2.5 transition-colors',
                    isActive('/subscription')
                        ? 'bg-indigo-50 text-indigo-600 dark:bg-indigo-900/20 dark:text-indigo-400'
                        : 'text-gray-700 hover:bg-gray-50 dark:text-gray-300 dark:hover:bg-gray-700',
                ]"
                @click="handleLinkClick"
            >
                <CreditCard
                    :size="20"
                    :class="[
                        'flex-shrink-0',
                        isActive('/subscription')
                            ? 'text-indigo-600 dark:text-indigo-400'
                            : 'text-gray-500 group-hover:text-gray-700 dark:text-gray-400 dark:group-hover:text-gray-300',
                    ]"
                />
                <span v-if="isMobile || isOpen" class="text-sm font-medium whitespace-nowrap"> Membership </span>
            </Link>
        </div>
    </aside>
</template>
