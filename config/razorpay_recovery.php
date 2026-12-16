<?php

return [
    'report_directory' => env('RAZORPAY_RECOVERY_REPORT_DIRECTORY', storage_path('app/razorpay-recovery')),
    'report_timezone' => env('RAZORPAY_RECOVERY_REPORT_TIMEZONE', 'Asia/Kolkata'),
    'lookback_days' => (int) env('RAZORPAY_RECOVERY_LOOKBACK_DAYS', 30),
];
