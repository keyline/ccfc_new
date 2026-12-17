<?php

namespace App\Services;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ClubmanPaymentLookup
{
    private $tokens;

    public function __construct(ClubmanAccessToken $tokens)
    {
        $this->tokens = $tokens;
    }

    public function check(string $memberCode, string $orderId, float $amount, string $paidAt): array
    {
        try {
            $endpoint = trim((string) config('services.clubman.payment_lookup_url'));
            if ($endpoint === '') {
                throw new RuntimeException('Clubman transaction lookup is not configured.');
            }
            // Reuse the monthly transaction endpoint already used by the member API.
            $month = Carbon::parse($paidAt, 'Asia/Kolkata')->format(config('services.clubman.payment_lookup_month_format', 'F-Y'));
            $params = ['mcode' => $memberCode, 'month' => $month];
            $url = $endpoint . (strpos($endpoint, '?') === false ? '?' : '&') . http_build_query($params);
            $response = $this->request($url, $params, $this->tokens->get());
            if (in_array($response->status(), [401, 403], true) && $this->tokens->canRefresh()) {
                $this->tokens->forget();
                $response = $this->request($url, $params, $this->tokens->get(true));
            }
            if (!$response->successful()) {
                throw new RuntimeException('Clubman lookup failed (HTTP ' . $response->status() . ').');
            }
            $payload = $response->json();
            if (!is_array($payload)) {
                throw new RuntimeException('Clubman returned an unreadable transaction response.');
            }
            $result = $this->field($payload, ['Result', 'Status']);
            if ($result !== null && !in_array(strtolower(trim((string) $result)), ['success', 'true', '1'], true)) {
                throw new RuntimeException('Clubman did not return a successful transaction lookup.');
            }
            $rows = $this->field($payload, ['data']);
            if (is_string($rows)) {
                $rows = json_decode($rows, true);
            }
            if (!is_array($rows)) {
                throw new RuntimeException('Clubman transaction data is missing.');
            }
            // Do not call an incomplete page a definitive absence.
            if ($this->field($payload, ['next', 'next_page', 'has_more'])) {
                throw new RuntimeException('Clubman returned a partial transaction list.');
            }
            if ($rows && array_keys($rows) !== range(0, count($rows) - 1)) {
                $rows = [$rows];
            }
            $total = $this->field($payload, ['total', 'total_count', 'total_records']);
            if (is_numeric($total) && (int) $total > count($rows)) {
                throw new RuntimeException('Clubman returned a partial transaction list.');
            }
            return $this->match($rows, $memberCode, $orderId, $amount);
        } catch (\Throwable $e) {
            return $this->result('unknown', 'Unable to verify', $e instanceof RuntimeException
                ? $e->getMessage() : 'Clubman could not be reached. Please verify the payment manually.');
        }
    }

    public function checkVoucher(string $memberCode, string $voucherNo, float $amount): array
    {
        try {
            $endpoint = trim((string) config('services.clubman.payment_voucher_lookup_url'));
            if ($endpoint === '' || trim($memberCode) === '' || trim($voucherNo) === '' || $amount <= 0) {
                throw new RuntimeException('Clubman voucher lookup configuration or payment details are missing.');
            }
            $url = $endpoint . (strpos($endpoint, '?') === false ? '?' : '&') . http_build_query(['voucherno' => $voucherNo]);
            $response = $this->request($url, [], $this->tokens->get(), true);
            if (in_array($response->status(), [401, 403], true) && $this->tokens->canRefresh()) {
                $this->tokens->forget();
                $response = $this->request($url, [], $this->tokens->get(true), true);
            }
            if (!$response->successful()) {
                throw new RuntimeException('Clubman voucher lookup failed (HTTP ' . $response->status() . ').');
            }
            $payload = $response->json();
            if (!is_array($payload)) throw new RuntimeException('Clubman returned an unreadable voucher response.');
            $status = strtolower(trim((string) ($this->field($payload, ['Status']) ?? '')));
            $message = trim((string) ($this->field($payload, ['StatusMessage']) ?? ''));
            $reference = $this->field($payload, ['UniqueRefId']);
            $voucher = $this->field($payload, ['VoucherNo']);
            // Only an explicit absence response means not found. Authentication/server errors do not.
            if ((!is_string($reference) || trim($reference) === '') &&
                ($voucher === null || $voucher === '' || $voucher === $voucherNo) &&
                (in_array($status, ['not_found', 'not found', 'notfound'], true) ||
                    (in_array($status, ['failure', 'failed', 'error'], true) &&
                        preg_match('/^(?:(?:payment|voucher|record)(?:\s+not\s+found|\s+does\s+not\s+exist)|no\s+(?:payment|voucher|record)\s+found)\.?$/i', $message)))) {
                return $this->result('not_found', 'Not found in Clubman', 'Clubman explicitly reported no payment for this voucher.', $voucherNo);
            }
            $member = $this->field($payload, ['MemberId']);
            $returnedAmount = $this->field($payload, ['Amount']);
            if ($status !== 'success' || !is_string($reference) || trim($reference) === '' ||
                !is_string($voucher) || trim($voucher) !== $voucherNo ||
                (!is_string($member) && !is_int($member)) || trim((string) $member) !== $memberCode ||
                !is_numeric($returnedAmount) || round((float) $returnedAmount * 100) !== round($amount * 100)) {
                throw new RuntimeException('Clubman did not confirm matching voucher, member, amount and reference. Review the payment manually.');
            }
            $result = $this->result('found', 'Found in Clubman', 'Voucher, member and amount match. Clubman reference: ' . trim($reference), $voucherNo);
            $result['unique_ref_id'] = trim($reference);
            return $result;
        } catch (\Throwable $e) {
            return $this->result('unknown', 'Unable to verify', $e instanceof RuntimeException
                ? $e->getMessage() : 'Clubman could not be reached. Please verify the payment manually.', $voucherNo);
        }
    }

    private function match(array $rows, string $memberCode, string $orderId, float $amount): array
    {
        $matches = 0;
        $unsupported = false;
        $conflict = false;
        $references = config('services.clubman.payment_lookup_reference_fields', ['VoucherNo', 'InstrumentNo']);
        $amountFields = config('services.clubman.payment_lookup_amount_fields', ['Amount', 'CreditAmount', 'Credit']);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                $unsupported = true;
                continue;
            }
            $member = $this->field($row, ['MemberId', 'MemberCode', 'MCODE']);
            if ($member !== null && trim((string) $member) !== $memberCode) {
                $unsupported = true;
                continue;
            }
            $refs = [];
            foreach ($references as $key) {
                $value = $this->field($row, [$key]);
                // References must remain exact strings; JSON floats can lose long IDs.
                if (is_string($value) || is_int($value)) {
                    $refs[] = trim((string) $value);
                }
            }
            $refs = array_filter($refs, function ($value) { return $value !== ''; });
            $rowAmount = $this->field($row, $amountFields);
            if (!$refs || !is_numeric($rowAmount)) {
                $unsupported = true;
                continue;
            }
            if (!in_array($orderId, $refs, true)) {
                continue;
            }
            $entryStatus = strtolower(trim((string) ($this->field($row, ['Status', 'PaymentStatus', 'VoucherStatus']) ?? '')));
            if (in_array($entryStatus, ['cancelled', 'canceled', 'reversed', 'refunded', 'failed', 'void'], true)) {
                $conflict = true;
                continue;
            }
            if (round((float) $rowAmount * 100) !== round($amount * 100)) {
                $conflict = true;
                continue;
            }
            $matches++;
        }
        if ($conflict || $matches > 1) {
            return $this->result('unknown', 'Unable to verify', 'The payment reference has a mismatched amount or multiple entries. Review Clubman manually.');
        }
        if ($matches === 1) {
            return $this->result('found', 'Found in Clubman', 'Exact order/voucher reference and amount match in the member transactions.', $orderId);
        }
        if ($unsupported) {
            return $this->result('unknown', 'Unable to verify', 'Clubman data does not expose usable payment references and amounts. Confirm the response field mapping.');
        }
        return $this->result('not_found', 'Not found in returned transactions', 'No exact reference and amount match in the payment-month response. A later Clubman posting may be outside this month.');
    }

    private function request(string $url, array $params, string $token, bool $get = false)
    {
        $request = Http::acceptJson()->asForm()->withToken($token)->withHeaders(['Cache-Control' => 'no-cache'])
            ->timeout((int) config('services.clubman.timeout', 15))
            ->withOptions(['connect_timeout' => (int) config('services.clubman.connect_timeout', 5)]);
        if (!filter_var(config('services.clubman.verify_ssl', false), FILTER_VALIDATE_BOOLEAN)) {
            $request->withoutVerifying();
        }
        return $get ? $request->get($url) : $request->post($url, $params);
    }

    private function field(array $data, array $keys)
    {
        foreach ($keys as $key) {
            foreach ($data as $actualKey => $value) {
                if (preg_replace('/[^a-z0-9]/', '', strtolower((string) $actualKey)) ===
                    preg_replace('/[^a-z0-9]/', '', strtolower($key))) {
                    return $value;
                }
            }
        }
        return null;
    }

    private function result(string $status, string $label, string $message, ?string $reference = null): array
    {
        return ['status' => $status, 'label' => $label, 'message' => $message,
            'reference' => $reference, 'checked_at' => now()->toIso8601String()];
    }
}
