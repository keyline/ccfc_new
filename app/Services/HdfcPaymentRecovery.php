<?php

namespace App\Services;

use App\Services\Juspay\JuspayService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Juspay\Model\Order;
use Juspay\Model\JuspayResponse;
use Juspay\RequestOptions;
use RuntimeException;

class HdfcPaymentRecovery
{
    private $preview;

    public function preview(): ?array
    {
        return $this->preview;
    }

    public function recover(string $orderId, array $report = [], bool $dryRun = false): string
    {
        $this->preview = null;
        $existing = DB::table('payu_transactions')->where('transaction_id', $orderId)->first();
        if ($existing && ($existing->gateway !== 'HDFC SMART Pay' || $existing->deleted_at)) {
            throw new RuntimeException('Conflicting or deleted local payment; manual review required.');
        }
        if ($existing && $existing->status === 'successful' && !$existing->deleted_at) {
            return 'ignored';
        }
        $juspay = app(JuspayService::class);
        $juspay->initialize();
        // The SDK uses static response storage. Clear it to prevent fields leaking between orders.
        JuspayResponse::$result = [];
        Order::status(['order_id' => $orderId], new RequestOptions($juspay->jwt()));
        $order = JuspayResponse::$result;
        if (($order['orderId'] ?? null) !== $orderId ||
            ($order['merchantId'] ?? null) !== $juspay->config()['merchant_id']) {
            throw new RuntimeException('HDFC order/merchant verification failed.');
        }
        $result = $this->saveVerified($order, $report, $dryRun);
        // Run the read-only lookup after local preview validation releases its DB locks.
        if ($dryRun && $this->preview) {
            $display = $this->preview['display'];
            $this->preview['display']['clubman'] = app(ClubmanPaymentLookup::class)->checkVoucher(
                $display['member_code'], $orderId, (float) $display['amount']
            );
        }
        return $result;
    }

    // Accepts only the result of the authenticated server-to-server status request.
    public function saveVerified(array $order, array $report = [], bool $dryRun = false, ?string $clubmanReference = null): string
    {
        $this->preview = null;
        if (($order['status'] ?? '') !== 'CHARGED') {
            return 'not-successful';
        }
        $orderId = $order['orderId'] ?? '';
        $amount = $order['amount'] ?? null;
        if (!is_string($orderId) || $orderId === '' || !is_numeric($amount) || (float) $amount <= 0 ||
            ($order['currency'] ?? 'INR') !== 'INR') {
            throw new RuntimeException('Invalid HDFC order, amount or currency.');
        }
        return DB::transaction(function () use ($order, $orderId, $amount, $report, $dryRun, $clubmanReference) {
            $payment = DB::table('payu_transactions')->where('transaction_id', $orderId)->lockForUpdate()->first();
            if ($payment && $payment->deleted_at) {
                throw new RuntimeException('Payment was deleted; manual review required.');
            }
            if ($payment && $payment->gateway !== 'HDFC SMART Pay') {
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
                throw new RuntimeException('Verified HDFC member metadata missing; cannot insert payment.');
            }
            $users = $userQuery->get();
            if ($users->count() !== 1) {
                throw new RuntimeException('Member missing or ambiguous.');
            }
            $user = $users->first();
            if (($memberCode !== '' && $memberCode !== $user->user_code) ||
                ($memberId !== '' && $memberId !== (string) $user->id) ||
                (!empty($report['member_code']) && $report['member_code'] !== $user->user_code)) {
                throw new RuntimeException('HDFC/report member mismatch.');
            }
            $body = $payment ? @unserialize($payment->body, ['allowed_classes' => false]) : [];
            $expected = $report['amount'] ?? $body['expected_amount'] ?? $body['payload']['amount'] ?? null;
            if ($expected !== null && (!is_numeric($expected) || round((float) $expected * 100) !== round((float) $amount * 100))) {
                throw new RuntimeException('HDFC/report amount mismatch.');
            }
            // Order creation and recovery time are not payment completion timestamps.
            $timestamp = $report['paid_at'] ?? data_get($order, 'paymentGatewayResponse.created');
            if (!is_string($timestamp) || trim($timestamp) === '') {
                throw new RuntimeException('Payment timestamp missing; supply paid_at from the HDFC report.');
            }
            if (!preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?$/', $timestamp)) {
                throw new RuntimeException('Use an ISO 8601 payment timestamp with timezone.');
            }
            $parsed = date_parse($timestamp);
            if ($parsed['warning_count'] || $parsed['error_count']) {
                throw new RuntimeException('Invalid payment date.');
            }
            $paidAt = Carbon::parse($timestamp, config('hdfc_recovery.report_timezone', 'Asia/Kolkata'))->setTimezone('Asia/Kolkata');
            if ($paidAt->isFuture()) {
                throw new RuntimeException('Payment date is in the future.');
            }
            if ($dryRun) {
                $oldResponse = $payment ? json_decode($payment->response ?? '', true) : [];
                $this->preview = [
                    'order' => $order, 'report' => $report,
                    'display' => ['order_id' => $orderId, 'action' => $payment ? 'Update' : 'Add',
                        'member_code' => $user->user_code, 'member_name' => $user->name ?? '',
                        'old_status' => $payment->status ?? 'Not recorded',
                        'old_amount' => $oldResponse['amount'] ?? null,
                        'amount' => number_format((float) $amount, 2, '.', ''),
                        'paid_at' => $paidAt->format('Y-m-d H:i:s')],
                    'baseline' => $payment ? hash('sha256', json_encode((array) $payment)) : null,
                ];
                return $payment ? 'would-update' : 'would-insert';
            }
            $response = $order;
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
                'gateway' => 'HDFC SMART Pay', 'body' => serialize(['expected_amount' => (string) $amount]),
                'hash' => '', 'destination' => route('member.hdfcsmartpaycallback'),
                'payment_source' => null, 'created_at' => $paidAt->format('Y-m-d H:i:s'),
            ]));
            return 'inserted';
        });
    }
    public function confirmClubman(array $preview): string
    {
        $display = $preview['display'];
        $voucher = $preview['order']['orderId'] ?? '';
        if (!is_string($voucher) || trim($voucher) === '') {
            throw new RuntimeException('Verified HDFC payment reference missing. Clubman posting was not sent.');
        }
        $member = $display['member_code'];
        $amount = (float) $display['amount'];
        $lookup = app(ClubmanPaymentLookup::class)->checkVoucher($member, $voucher, $amount);
        if (($lookup['status'] ?? '') === 'found') {
            $reference = $lookup['unique_ref_id'] ?? null;
        } elseif (($lookup['status'] ?? '') === 'not_found') {
            // Use the same voucher for retries, and never post when existence is uncertain.
            $response = app(ClubmanPaymentPosting::class)->post($member, $voucher, $amount, $voucher,
                'Recovered HDFC payment against outstanding', 'HDFC');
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
