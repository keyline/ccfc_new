<?php

return [
    'lookback_days' => (int) env('PAYU_RECOVERY_LOOKBACK_DAYS', 30),
    'gateway' => env('PAYU_RECOVERY_GATEWAY', env('PAYU_DEFAULT_GATEWAY', 'money')),
    'report_directory' => env('PAYU_RECOVERY_REPORT_DIRECTORY', storage_path('app/payu-recovery')),
    'max_pages' => 100,
];
