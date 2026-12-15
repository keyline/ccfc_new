<?php

return [
    'report_directory' => env('HDFC_RECOVERY_REPORT_DIRECTORY', storage_path('app/hdfc-recovery')),
    'report_timezone' => env('HDFC_RECOVERY_REPORT_TIMEZONE', 'Asia/Kolkata'),
    'lookback_days' => (int) env('HDFC_RECOVERY_LOOKBACK_DAYS', 30),
];
