<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RazorpayRecoveryReview
{
    public function confirm(string $id, RazorpayPaymentRecovery $recovery, ?array $selected = null): array
    {
        $lock = Cache::lock('razorpay-daily-payment-recovery', 86400);
        if (!$lock->get()) {
            throw new RuntimeException('A Razorpay check is running. Please try again when it finishes.');
        }
        try {
            $preview = Cache::get('razorpay-recovery-preview');
            if (!$preview || !hash_equals($preview['id'], $id) || empty($preview['items'])) {
                throw new RuntimeException('This preview expired or was already applied. Run another check.');
            }
            $remaining = [];
            if ($selected !== null) {
                $known = array_column(array_column($preview['items'], 'display'), 'order_id');
                if (!$selected || count(array_unique($selected)) !== count($selected) || array_diff($selected, $known)) {
                    throw new RuntimeException('Select valid payments from this preview before saving.');
                }
                $remaining = array_values(array_filter($preview['items'], function ($item) use ($selected) {
                    return !in_array($item['display']['order_id'], $selected, true);
                }));
                $preview['items'] = array_values(array_filter($preview['items'], function ($item) use ($selected) {
                    return in_array($item['display']['order_id'], $selected, true);
                }));
            }
            $counts = DB::transaction(function () use ($preview, $recovery) {
                $counts = ['inserted' => 0, 'updated' => 0, 'ignored' => 0];
                foreach ($preview['items'] as $item) {
                    $orderId = $item['display']['order_id'];
                    $current = DB::table('payu_transactions')->where('transaction_id', $orderId)->lockForUpdate()->first();
                    // A callback may have completed payment while the admin reviewed it.
                    if ($current && !$current->deleted_at && in_array($current->gateway, ['Razor Pay', 'Razorpay'], true) && $current->status === 'successful') {
                        $counts['ignored']++;
                        continue;
                    }
                    $baseline = $current ? hash('sha256', json_encode((array) $current)) : null;
                    if ($baseline !== $item['baseline']) {
                        throw new RuntimeException('Payment ' . $orderId . ' changed after preview. Run another check before confirming.');
                    }
                    // Fetch fresh authenticated data; never accept order/amount fields from the browser.
                    $recovery->recover($orderId, $item['report'], true);
                    $fresh = $recovery->preview();
                    $oldDisplay = $item['display'];
                    $freshDisplay = $fresh['display'] ?? [];
                    // Compare gateway details, then separately require a confirmed Clubman reference.
                    unset($oldDisplay['clubman'], $freshDisplay['clubman']);
                    if (!$fresh || $freshDisplay !== $oldDisplay) {
                        throw new RuntimeException('Razorpay payment details changed. Run another check before confirming.');
                    }
                    $clubmanReference = $recovery->confirmClubman($fresh);
                    $result = $recovery->saveVerified($fresh['order'], $fresh['report'], false, $clubmanReference);
                    $counts[$result]++;
                }
                return $counts;
            });
            Cache::forget('razorpay-recovery-preview');
            if ($remaining) {
                Cache::put('razorpay-recovery-preview', ['id' => (string) \Illuminate\Support\Str::uuid(), 'items' => $remaining], now()->addMinutes(30));
            }
            Cache::put('razorpay-recovery-status', ['state' => $remaining ? 'awaiting-confirmation' : 'completed', 'finished_at' => now()->toIso8601String(),
                'counts' => $counts, 'errors' => 0], now()->addDays(7));
            return $counts;
        } finally {
            $lock->release();
        }
    }
}
