@php
    $role = auth()->user()?->companyRoles()
        ->whereIn('role', ['admin_pusat', 'manajer_holding', 'owner', 'spv_produksi', 'spv_packing', 'spv_pengiriman', 'spv_regional'])
        ->where('is_active', true)
        ->value('role');

    $labels = [
        'admin_pusat' => 'Admin Pusat',
        'manajer_holding' => 'Manajer Holding',
        'owner' => 'Owner',
        'spv_produksi' => 'SPV Produksi',
        'spv_packing' => 'SPV Packing',
        'spv_pengiriman' => 'SPV Pengiriman',
        'spv_regional' => 'SPV Regional',
    ];
@endphp

@if ($role)
    <span class="ms-2 hidden items-center rounded-full bg-primary-50 px-2.5 py-1 text-xs font-semibold text-primary-700 dark:bg-primary-500/10 dark:text-primary-400 sm:inline-flex">
        {{ $labels[$role] ?? $role }}
    </span>
@endif
