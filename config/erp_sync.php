<?php

return [
    'enabled' => (bool) env('ERP_SYNC_ENABLED', false),
    'url' => rtrim((string) env('ERP_SYNC_URL', 'http://localhost:8000'), '/'),
    'secret' => (string) env('ERP_SYNC_SECRET', ''),
    'timeout' => (int) env('ERP_SYNC_TIMEOUT', 10),
    'verify_ssl' => (bool) env('ERP_SYNC_VERIFY_SSL', true),
    'deactivate_unlinked' => (bool) env('ERP_SYNC_DEACTIVATE_UNLINKED', false),
];
