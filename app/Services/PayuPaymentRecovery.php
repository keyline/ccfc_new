<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class PayuPaymentRecovery
{
    private $preview;

    public function preview(): ?array { return $this->preview; }

    protected function request(string $command, string $var1, array $extra = []): array
    {
        $gateway = config('payu.gateways.' . config('payu_recovery.gateway'));
        if (!$gateway || !$gateway->key || !$gateway->salt()) {
            throw new RuntimeException('PayU recovery credentials are missing.');
        }
        $host = $gateway->mode === 'test' ? 'test' : 'info';
        $result = Http::asForm()->acceptJson()->timeout(30)->post(
            'https://' . $host . '.payu.in/merchant/postservice.php?form=2',
            array_merge($extra, ['key' => $gateway->key, 'command' => $command, 'var1' => $var1,
                'hash' => hash('sha512', $gateway->key . '|' . $command . '|' . $var1 . '|' . $gateway->salt())])
        )->throw()->json();
        if (!is_array($result) || (string) ($result['status'] ?? '') !== '1') {
            throw new RuntimeException('PayU could not verify the requested transactions.');
        }
        return $result;
    }

    public function capturedPaymentIds(int $days, array $range = []): \Generator
    {
        [$from, $to] = PaymentRecoveryDateRange::bounds(PaymentRecoveryDateRange::resolve($range, $days));
        $seen = [];
        // Scan one day at a time, paging until an explicit empty page.
        for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
            for ($page = 1; $page <= config('payu_recovery.max_pages', 100); $page++) {
                $result = $this->request('get_Transaction_Details', $day->toDateString(),
                    ['var2' => $day->toDateString(), 'var3' => $page]);
                $rows = $result['Transaction_details'] ?? $result['transaction_details'] ?? null;
                if (!is_array($rows)) throw new RuntimeException('PayU discovery returned an invalid list.');
                if (!$rows) break;
                foreach ($rows as $row) {
                    $id = $row['txnid'] ?? null;
                    if (!is_string($id) || trim($id) === '' || isset($seen[$id])) {
                        throw new RuntimeException('PayU returned missing or repeated references; discovery is incomplete.');
                    }
                    $seen[$id] = true;
                    if (in_array($row['status'] ?? '', ['success', 'captured'], true)) yield $id;
                }
                if ($page === (int) config('payu_recovery.max_pages', 100)) {
                    throw new RuntimeException('PayU discovery exceeded the page limit; narrow the date range.');
                }
            }
        }
    }

    public function recover(string $orderId, array $report = [], bool $dryRun = false): string
    {
        $this->preview = null;
        $existing = DB::table('payu_transactions')->where('transaction_id', $orderId)->first();
        $this->validateLocal($existing);
        if ($existing && $existing->status === 'successful') return 'ignored';
        $result = $this->request('verify_payment', $orderId);
        $payment = $result['transaction_details'][$orderId] ?? null;
        if (!is_array($payment) || ($payment['txnid'] ?? '') !== $orderId) {
            throw new RuntimeException('PayU transaction reference mismatch.');
        }
        if (($payment['status'] ?? '') !== 'success' || ($payment['unmappedstatus'] ?? '') !== 'captured') return 'not-successful';
        $reference = $payment['mihpayid'] ?? '';
        if ((!is_string($reference) && !is_int($reference)) || !ctype_digit((string) $reference)) {
            throw new RuntimeException('PayU payment reference is missing.');
        }
        if (isset($payment['currency']) && $payment['currency'] !== 'INR') throw new RuntimeException('PayU currency mismatch.');
        foreach (['amount_refunded', 'refund_amount'] as $field) {
            if (!empty($payment[$field])) throw new RuntimeException('Refunded PayU payments require manual review.');
        }
        $payment['amount'] = $payment['amt'] ?? $payment['transaction_amount'] ?? null;
        $outcome = $this->saveVerified($payment, $report, true);
        if ($this->preview) {
            $display = $this->preview['display'];
            $this->preview['display']['clubman'] = app(ClubmanPaymentLookup::class)->checkVoucher(
                $display['member_code'], (string) $reference, (float) $display['amount']);
        }
        if (!$dryRun) throw new RuntimeException('PayU recovery requires a confirmed admin preview.');
        return $outcome;
    }

    private function validateLocal($payment): void
    {
        if ($payment && (!$this->isPayuGateway($payment->gateway) || $payment->deleted_at || $payment->paid_for_type !== User::class)) {
            throw new RuntimeException('Conflicting or deleted local PayU payment; manual review required.');
        }
    }

    public function isPayuGateway(string $gateway): bool
    {
        return $gateway === 'PayU' || preg_match('/^O:\d+:"Tzsk\\\\Payu\\\\Gateway\\\\Payu(?:Biz|Money)":/', $gateway) === 1;
    }

    private function storedData(?string $value): array
    {
        $decoded = json_decode($value ?? '', true);
        if (is_array($decoded)) return $decoded;
        // Legacy website checkout stored serialized DTOs. Never instantiate stored classes.
        $decoded = @unserialize($value ?? '', ['allowed_classes' => false]);
        return is_array($decoded) || is_object($decoded) ? (array) $decoded : [];
    }

    public function saveVerified(array $order, array $report, bool $dryRun, ?string $clubmanReference = null): string
    {
        return DB::transaction(function () use ($order, $report, $dryRun, $clubmanReference) {
            $id = $order['txnid'];
            $payment = DB::table('payu_transactions')->where('transaction_id', $id)->lockForUpdate()->first();
            $this->validateLocal($payment);
            if ($payment && $payment->status === 'successful') return 'ignored';
            if (($order['status'] ?? '') !== 'success' || ($order['unmappedstatus'] ?? '') !== 'captured') throw new RuntimeException('PayU payment is not captured.');
            $amount = $order['amount'] ?? null;
            if (!is_numeric($amount) || $amount <= 0 || !preg_match('/^\d+(\.\d{1,2})?$/', (string) $amount)) throw new RuntimeException('Invalid PayU amount.');
            $memberId = trim((string) ($order['udf1'] ?? ''));
            // Mobile PayU sends a membership code; website checkout sends the user ID.
            $matches = $memberId === '' ? collect() : User::where(function ($query) use ($memberId) {
                $query->where('user_code', $memberId);
                if (ctype_digit($memberId)) $query->orWhere('id', $memberId);
            })->get();
            if ($matches->count() > 1) {
                throw new RuntimeException('PayU member metadata matches multiple members; manual review required.');
            }
            $matchedUser = $matches->first();
            $user = $payment ? User::find($payment->paid_for_id) : $matchedUser;
            if (!$user || ($memberId !== '' && (!$matchedUser || (int) $matchedUser->id !== (int) $user->id)) ||
                (!empty($report['member_code']) && $report['member_code'] !== $user->user_code)) {
                throw new RuntimeException('PayU member metadata missing or mismatched; manual review required.');
            }
            $body = $payment ? $this->storedData($payment->body) : [];
            foreach ([$body['amount'] ?? null, $report['amount'] ?? null] as $expected) {
                if ($expected !== null && (!is_numeric($expected) || round($expected * 100) !== round($amount * 100))) throw new RuntimeException('PayU amount mismatch.');
            }
            $timestamp = $order['addedon'] ?? '';
            $parsed = date_parse($timestamp);
            if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $timestamp) || $parsed['warning_count'] || $parsed['error_count']) throw new RuntimeException('Invalid PayU payment timestamp.');
            $paidAt = Carbon::parse($timestamp, 'Asia/Kolkata');
            if ($paidAt->isFuture()) throw new RuntimeException('PayU payment date is in the future.');
            if ($dryRun) {
                $old = $payment ? $this->storedData($payment->response) : [];
                $this->preview = ['order' => $order, 'report' => $report,
                    'baseline' => $payment ? hash('sha256', json_encode((array) $payment)) : null,
                    'display' => ['order_id' => $id, 'payment_id' => (string) $order['mihpayid'], 'action' => $payment ? 'Update' : 'Add',
                        'member_code' => $user->user_code, 'member_name' => $user->name,
                        'old_status' => $payment->status ?? 'Not recorded', 'old_amount' => $old['amount'] ?? null,
                        'amount' => number_format((float) $amount, 2, '.', ''), 'paid_at' => $paidAt->format('Y-m-d H:i:s')]];
                return $payment ? 'would-update' : 'would-insert';
            }
            if ($clubmanReference === null || trim($clubmanReference) === '') throw new RuntimeException('Clubman reference is required before saving.');
            $values = ['response' => json_encode($order, JSON_THROW_ON_ERROR), 'status' => 'successful',
                'paid_at' => $paidAt->format('Y-m-d H:i:s'), 'verified_at' => now(), 'updated_at' => now(),
                'clubman_status' => 'success', 'clubman_unique_ref_id' => trim($clubmanReference), 'clubman_checked_at' => now()];
            if ($payment) {
                DB::table('payu_transactions')->where('id', $payment->id)->update($values);
                return 'updated';
            }
            DB::table('payu_transactions')->insert(array_merge($values, ['transaction_id' => $id,
                'paid_for_id' => $user->id, 'paid_for_type' => User::class, 'gateway' => 'PayU',
                'body' => json_encode(['amount' => $amount]), 'hash' => '', 'destination' => route('member.payment.status'),
                'payment_source' => null, 'created_at' => $paidAt->format('Y-m-d H:i:s')]));
            return 'inserted';
        });
    }

    public function confirmClubman(array $preview): string
    {
        $display = $preview['display'];
        $voucher = (string) $preview['order']['mihpayid'];
        $lookup = app(ClubmanPaymentLookup::class)->checkVoucher($display['member_code'], $voucher, (float) $display['amount']);
        if (($lookup['status'] ?? '') === 'found') {
            $reference = $lookup['unique_ref_id'] ?? null;
        } elseif (($lookup['status'] ?? '') === 'not_found') {
            $result = app(ClubmanPaymentPosting::class)->post($display['member_code'], $voucher,
                (float) $display['amount'], $voucher, 'Recovered PayU payment against outstanding', 'PayU');
            $reference = $result['UniqueRefId'] ?? null;
        } else {
            throw new RuntimeException('Clubman could not verify this PayU payment. No posting was sent.');
        }
        if ((!is_string($reference) && !is_int($reference)) || trim((string) $reference) === '') throw new RuntimeException('Clubman reference is missing.');
        return trim((string) $reference);
    }
}
