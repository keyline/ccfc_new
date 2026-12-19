<?php

return [
    'report_directory' => env('AXIS_RECOVERY_REPORT_DIRECTORY', storage_path('app/axis-recovery')),
    'report_timezone' => env('AXIS_RECOVERY_REPORT_TIMEZONE', 'Asia/Kolkata'),
    'lookback_days' => (int) env('AXIS_RECOVERY_LOOKBACK_DAYS', 30),
];
