<?php

namespace App\Services;

use Razorpay\Api\Api;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class RazorpayPaymentRecovery
{
    private $preview;

    protected function api(): Api
    {
        $key = config('services.razorpay.key');
        $secret = config('services.razorpay.secret');
        if (!$key || !$secret) throw new RuntimeException('Razorpay credentials are missing.');
        return new Api($key, $secret);
    }

    public function preview(): ?array
    {
        return $this->preview;
    }

    public function capturedPaymentIds(int $days, array $range = []): \Generator
    {
        $api = $this->api();
        // Keep the end fixed while paging so new payments do not shift this scan.
        $range = PaymentRecoveryDateRange::resolve($range, $days);
        [$start, $end] = PaymentRecoveryDateRange::bounds($range);
        $to = min(now()->timestamp, $end->timestamp);
        $from = $start->timestamp;
        $seen = [];
        for ($skip = 0; ; $skip += 100) {
            $page = $api->payment->all(['from' => $from, 'to' => $to, 'count' => 100, 'skip' => $skip])->toArray();
            if (!isset($page['items']) || !is_array($page['items']) || count($page['items']) > 100) {
                throw new RuntimeException('Invalid Razorpay payment listing; discovery is incomplete.');
            }
            foreach ($page['items'] as $payment) {
                $id = $payment['id'] ?? null;
                if (!is_string($id) || strpos($id, 'pay_') !== 0 || isset($seen[$id])) {
                    throw new RuntimeException('Invalid or repeated Razorpay listing reference; discovery is incomplete.');
                }
                $seen[$id] = true;
                if (($payment['status'] ?? '') === 'captured') yield $id;
            }
            if (count($page['items']) < 100) return;
        }
    }

    public function recover(string $orderId, array $report = [], bool $dryRun = false): string
    {
        $this->preview = null;
        $existing = DB::table('payu_transactions')->where('transaction_id', $orderId)->first();
        if ($existing && (!in_array($existing->gateway, ['Razor Pay', 'Razorpay'], true) || $existing->deleted_at)) {
            throw new RuntimeException('Conflicting or deleted local payment; manual review required.');
        }
        if ($existing && $existing->status === 'successful' && !$existing->deleted_at) {
            return 'ignored';
        }
        $api = $this->api();
        $storedResponse = $existing ? (json_decode($existing->response ?? '', true) ?: []) : [];
        $gatewayId = $storedResponse['order_id'] ?? $storedResponse['razorpay_order_id'] ?? $orderId;
        if (strpos($gatewayId, 'pay_') === 0) {
            $gatewayId = $api->payment->fetch($gatewayId)->toArray()['order_id'] ?? '';
        }
        if (strpos($gatewayId, 'order_') !== 0) {
            throw new RuntimeException('Razorpay order/payment reference missing; manual review required.');
        }
        $gatewayOrder = $api->order->fetch($gatewayId)->toArray();
        if (($gatewayOrder['id'] ?? '') !== $gatewayId) {
            throw new RuntimeException('Razorpay order verification failed.');
        }
        $payments = $api->order->fetch($gatewayId)->payments()->toArray();
        if (!isset($payments['items']) || !is_array($payments['items'])) {
            throw new RuntimeException('Invalid Razorpay payment list.');
        }
        $captured = array_values(array_filter($payments['items'] ?? [], function ($payment) {
            return ($payment['status'] ?? '') === 'captured' && !empty($payment['captured']);
        }));
        if (count($captured) === 0) return 'not-successful';
        if (count($captured) !== 1) throw new RuntimeException('Multiple captured payments require manual review.');
        $payment = $api->payment->fetch($captured[0]['id'])->toArray();
        if (($payment['id'] ?? '') !== $captured[0]['id'] ||
            (strpos($orderId, 'pay_') === 0 && $orderId !== ($payment['id'] ?? '')) ||
            ($payment['order_id'] ?? '') !== $gatewayId || ($payment['status'] ?? '') !== 'captured' ||
            empty($payment['captured']) || !empty($payment['amount_refunded']) ||
            ($payment['currency'] ?? '') !== 'INR' || ($gatewayOrder['currency'] ?? '') !== 'INR' ||
            ($payment['amount'] ?? null) !== ($gatewayOrder['amount'] ?? null)) {
            throw new RuntimeException('Razorpay payment/order amount, currency or capture mismatch.');
        }
        $aliases = DB::table('payu_transactions')->whereIn('transaction_id', array_unique([
            $orderId, $gatewayId, $payment['id'],
        ]))->get();
        if ($aliases->count() > 1) {
            throw new RuntimeException('Multiple local records match this Razorpay payment; manual review required.');
        }
        if ($aliases->count() === 1) {
            $match = $aliases->first();
            if (!in_array($match->gateway, ['Razor Pay', 'Razorpay'], true) || $match->deleted_at) {
                throw new RuntimeException('Conflicting or deleted local payment; manual review required.');
            }
            if ($match->status === 'successful') return 'ignored';
            $orderId = $match->transaction_id;
        }
        $member = $this->memberMetadata([$gatewayOrder['notes'] ?? [], $payment['notes'] ?? []]);
        $order = [
            'status' => 'captured', 'orderId' => $orderId,
            'amount' => $payment['amount'] / 100, 'currency' => 'INR',
            'udf1' => $member['code'],
            'udf2' => $member['id'],
            'paymentGatewayResponse' => ['created' => isset($payment['created_at'])
                ? Carbon::createFromTimestamp($payment['created_at'], 'UTC')->toIso8601String() : null],
            'razorpay_payment' => $payment,
        ];
        $result = $this->saveVerified($order, $report, $dryRun);
        // Run the read-only lookup after local preview validation releases its DB locks.
        if ($dryRun && $this->preview) {
            $display = $this->preview['display'];
            $this->preview['display']['clubman'] = app(ClubmanPaymentLookup::class)->checkVoucher(
                $display['member_code'], $payment['id'], (float) $display['amount']
            );
        }
        return $result;
    }

    private function memberMetadata(array $sources): array
    {
        $ids = [];
        $codes = [];
        foreach ($sources as $notes) {
            if (!is_array($notes)) throw new RuntimeException('Invalid Razorpay member metadata.');
            foreach (['udf1', 'udf2', 'user_id'] as $field) {
                $value = $notes[$field] ?? '';
                if (!is_string($value) && !is_int($value)) {
                    throw new RuntimeException('Invalid Razorpay member metadata.');
                }
                $value = trim((string) $value);
                if ($value === '') continue;
                // Website notes use a numeric udf1; mobile notes may use the member code in all three fields.
                if ($field !== 'udf2' && ctype_digit($value)) {
                    $ids[] = $value;
                } else {
                    $codes[] = $value;
                }
            }
        }
        $ids = array_values(array_unique($ids));
        $codes = array_values(array_unique($codes));
        if (count($ids) > 1 || count($codes) > 1) {
            throw new RuntimeException('Razorpay member metadata mismatch.');
        }
        return ['id' => $ids[0] ?? '', 'code' => $codes[0] ?? ''];
    }

    // Accepts only the result of the authenticated server-to-server status request.
    public function saveVerified(array $order, array $report = [], bool $dryRun = false, ?string $clubmanReference = null): string
    {
        $this->preview = null;
        if (($order['status'] ?? '') !== 'captured') {
            return 'not-successful';
        }
        $orderId = $order['orderId'] ?? '';
        $amount = $order['amount'] ?? null;
        if (!is_string($orderId) || $orderId === '' || !is_numeric($amount) || (float) $amount <= 0 ||
            ($order['currency'] ?? 'INR') !== 'INR') {
            throw new RuntimeException('Invalid Razorpay order, amount or currency.');
        }
        return DB::transaction(function () use ($order, $orderId, $amount, $report, $dryRun, $clubmanReference) {
            $gatewayPayment = $order['razorpay_payment'] ?? [];
            $aliases = DB::table('payu_transactions')->whereIn('transaction_id', array_unique(array_filter([
                $orderId, $gatewayPayment['id'] ?? null, $gatewayPayment['order_id'] ?? null,
            ])))->lockForUpdate()->get();
            if ($aliases->count() > 1 || ($aliases->count() === 1 && $aliases->first()->transaction_id !== $orderId)) {
                throw new RuntimeException('Local Razorpay references changed; run another check.');
            }
            $payment = DB::table('payu_transactions')->where('transaction_id', $orderId)->lockForUpdate()->first();
            if ($payment && $payment->deleted_at) {
                throw new RuntimeException('Payment was deleted; manual review required.');
            }
            if ($payment && !in_array($payment->gateway, ['Razor Pay', 'Razorpay'], true)) {
                throw new RuntimeException('Order ID belongs to another gateway.');
            }
            if ($payment && $payment->status === 'successful') {
                return 'ignored';
            }
            $memberCode = trim((string) ($order['udf1'] ?? ''));
            $memberId = (string) ($order['udf2'] ?? '');
            $userQuery = DB::table('users')->whereNull('deleted_at');
            if ($payment) {
                $userQuery->where('id', $payment->paid_for_id);
            } elseif ($memberId !== '' && ctype_digit($memberId)) {
                $userQuery->where('id', $memberId);
            } elseif ($memberCode !== '') {
                $userQuery->where('user_code', $memberCode);
            } else {
                throw new RuntimeException('Verified Razorpay member metadata missing; cannot insert payment.');
            }
            $users = $userQuery->get();
            if ($users->count() !== 1) {
                throw new RuntimeException('Member missing or ambiguous.');
            }
            $user = $users->first();
            if (($memberCode !== '' && $memberCode !== $user->user_code) ||
                ($memberId !== '' && $memberId !== (string) $user->id) ||
                (!empty($report['member_code']) && $report['member_code'] !== $user->user_code)) {
                throw new RuntimeException('Razorpay/report member mismatch.');
            }
            $body = $payment ? (json_decode($payment->body ?? '', true) ?: []) : [];
            foreach ([$report['amount'] ?? null, $body['expected_amount'] ?? null,
                isset($body['amount']) && is_numeric($body['amount']) ? $body['amount'] / 100 : null] as $expected) {
                if ($expected !== null && (!is_numeric($expected) || round((float) $expected * 100) !== round((float) $amount * 100))) {
                    throw new RuntimeException('Razorpay/report amount mismatch.');
                }
            }
            // Razorpay supplies payment creation time, not capture time. Reports may supply completion time.
            $timestamp = $report['paid_at'] ?? data_get($order, 'paymentGatewayResponse.created');
            if (!is_string($timestamp) || trim($timestamp) === '') {
                throw new RuntimeException('Payment timestamp missing; supply paid_at from the Razorpay report.');
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/', $timestamp)) {
                throw new RuntimeException('Use an ISO 8601 payment timestamp with timezone.');
            }
            $parsed = date_parse($timestamp);
            if ($parsed['warning_count'] || $parsed['error_count']) {
                throw new RuntimeException('Invalid payment date.');
            }
            $paidAt = Carbon::parse($timestamp, config('razorpay_recovery.report_timezone', 'Asia/Kolkata'))->setTimezone('Asia/Kolkata');
            if ($paidAt->isFuture()) {
                throw new RuntimeException('Payment date is in the future.');
            }
            if ($dryRun) {
                $oldResponse = $payment ? json_decode($payment->response ?? '', true) : [];
                $this->preview = [
                    'order' => $order, 'report' => $report,
                    'display' => ['order_id' => $orderId, 'action' => $payment ? 'Update' : 'Add',
                        'payment_id' => $gatewayPayment['id'] ?? '',
                        'member_code' => $user->user_code, 'member_name' => $user->name ?? '',
                        'old_status' => $payment->status ?? 'Not recorded',
                        'old_amount' => isset($oldResponse['amount']) ? $oldResponse['amount'] / 100 : null,
                        'amount' => number_format((float) $amount, 2, '.', ''),
                        'paid_at' => $paidAt->format('Y-m-d H:i:s')],
                    'baseline' => $payment ? hash('sha256', json_encode((array) $payment)) : null,
                ];
                return $payment ? 'would-update' : 'would-insert';
            }
            $response = $order['razorpay_payment'];
            $response['txn_amount'] = $amount;
            $response['recovered_at'] = now()->toIso8601String();
            $response['paid_at'] = $paidAt->toIso8601String();
            $values = ['status' => 'successful', 'response' => json_encode($response, JSON_THROW_ON_ERROR),
                'paid_at' => $paidAt->format('Y-m-d H:i:s'), 'verified_at' => now(), 'updated_at' => now()];
            if ($clubmanReference !== null) {
                if (trim($clubmanReference) === '') throw new RuntimeException('Clubman reference is required before saving.');
                $values['clubman_status'] = 'success';
                $values['clubman_unique_ref_id'] = trim($clubmanReference);
                $values['clubman_checked_at'] = now();
            }
            if ($payment) {
                DB::table('payu_transactions')->where('id', $payment->id)->update($values);
                return 'updated';
            }
            DB::table('payu_transactions')->insert(array_merge($values, [
                'transaction_id' => $orderId, 'paid_for_id' => $user->id, 'paid_for_type' => 'App\\Models\\User',
                'gateway' => 'Razor Pay', 'body' => json_encode(['expected_amount' => (string) $amount]),
                'hash' => '', 'destination' => route('member.razorpaycallback'),
                'payment_source' => null, 'created_at' => $paidAt->format('Y-m-d H:i:s'),
            ]));
            return 'inserted';
        });
    }

    public function confirmClubman(array $preview): string
    {
        $display = $preview['display'];
        $voucher = $preview['order']['razorpay_payment']['id'] ?? '';
        if (!is_string($voucher) || strpos($voucher, 'pay_') !== 0) {
            throw new RuntimeException('Verified Razorpay payment reference missing. Clubman posting was not sent.');
        }
        $member = $display['member_code'];
        $amount = (float) $display['amount'];
        $lookup = app(ClubmanPaymentLookup::class)->checkVoucher($member, $voucher, $amount);
        if (($lookup['status'] ?? '') === 'found') {
            $reference = $lookup['unique_ref_id'] ?? null;
        } elseif (($lookup['status'] ?? '') === 'not_found') {
            // Use the same voucher for retries, and never post when existence is uncertain.
            $response = app(ClubmanPaymentPosting::class)->post($member, $voucher, $amount, $voucher,
                'Recovered Razorpay payment against outstanding', 'Razorpay');
            $reference = $response['UniqueRefId'] ?? null;
        } else {
            throw new RuntimeException('Clubman could not verify payment ' . $voucher . '. No posting was sent. ' . ($lookup['message'] ?? 'Please try again after checking Clubman.'));
        }
        if (!is_string($reference) || trim($reference) === '') {
            throw new RuntimeException('Clubman did not return a nonblank UniqueRefId. Check Clubman before retrying.');
        }
        return trim($reference);
    }
}
