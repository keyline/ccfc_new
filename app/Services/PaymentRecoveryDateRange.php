<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;

class PaymentRecoveryDateRange
{
    public static function resolve(array $input, int $days = 30): array
    {
        $today = Carbon::now('Asia/Kolkata')->toDateString();
        $dates = Validator::make($input, [
            'date_from' => ['nullable', 'required_with:date_to', 'date_format:Y-m-d', 'before_or_equal:' . $today],
            'date_to' => ['nullable', 'required_with:date_from', 'date_format:Y-m-d', 'after_or_equal:date_from', 'before_or_equal:' . $today],
        ])->validate();
        return [
            'date_from' => $dates['date_from'] ?? Carbon::now('Asia/Kolkata')->subDays(max(1, $days) - 1)->toDateString(),
            'date_to' => $dates['date_to'] ?? $today,
        ];
    }

    public static function bounds(array $dates): array
    {
        return [Carbon::parse($dates['date_from'], 'Asia/Kolkata')->startOfDay(),
            Carbon::parse($dates['date_to'], 'Asia/Kolkata')->endOfDay()];
    }
}
