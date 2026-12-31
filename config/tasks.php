<?php

/**
 * Lonceng tugas & peringatan (2026-10-02). Batas SLA dalam JAM sejak tugas
 * tertua menunggu — melewati batas = ditandai "Terlambat" (merah).
 */
return [
    'sla_hours' => [
        'po_approval' => 24,
        'return_approval' => 24,
        'po_produksi' => 24,
        'po_rework' => 12,
        'po_retur' => 12,
        'po_susulan' => 12,
        'return_inspect' => 48,
        'batch_finish' => 48,
        'return_rusak' => 48,
        'pack_pending' => 24,
        'qc_pending' => 24,
        'qc_failed' => 24,
        'ship_ready' => 24,
        'ship_deliver' => 48,
        'return_pickup' => 48,
        'invoice_approval' => 24,
        'cancellation_approval' => 24,
        'stock_correction_approval' => 24,
        'claim_open' => 168,
        'claim_pt_packing' => 168,
        'claim_pt_pengiriman' => 168,
        'handover_confirm' => 48,
        'payroll_finalize' => 24,
        'payroll_pay' => 72,
        'feedback_baru' => 48,
    ],

    // Peringatan lot di OUTLET yang akan kedaluwarsa (hari ke depan) — lebih pendek dari gudang.
    'outlet_expiry_warning_days' => (int) env('TASKS_OUTLET_EXPIRY_WARNING_DAYS', 7),

    // Peringatan lot gudang yang akan kedaluwarsa (hari ke depan).
    'expiry_warning_days' => (int) env('TASKS_EXPIRY_WARNING_DAYS', 30),

    // Selisih kas shift (±, rupiah) yang dianggap perlu perhatian manajemen.
    'cash_variance_alert' => (int) env('TASKS_CASH_VARIANCE_ALERT', 50000),

    // Rentang hari ke belakang untuk peringatan kerugian stok (closing stock).
    'closing_loss_days' => 7,

    // Rentang hari ke belakang untuk peringatan selisih kas.
    'cash_variance_days' => 7,
];
