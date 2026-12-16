<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RazorpayRecoveryReview
{
    public function confirm(string $id, RazorpayPaymentRecovery $recovery): array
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
                    // Clubman lookup is informational; its timestamp/status is not a payment edit.
                    unset($oldDisplay['clubman'], $freshDisplay['clubman']);
                    if (!$fresh || $freshDisplay !== $oldDisplay) {
                        throw new RuntimeException('Razorpay payment details changed. Run another check before confirming.');
                    }
                    $result = $recovery->saveVerified($fresh['order'], $fresh['report']);
                    $counts[$result]++;
                }
                return $counts;
            });
            Cache::forget('razorpay-recovery-preview');
            Cache::put('razorpay-recovery-status', ['state' => 'completed', 'finished_at' => now()->toIso8601String(),
                'counts' => $counts, 'errors' => 0], now()->addDays(7));
            return $counts;
        } finally {
            $lock->release();
        }
    }
}
