<?php

namespace App\Services;

use App\Models\GeneralSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class ClubmanPaymentPosting
{
    public function confirmRazorpay(string $memberCode, string $paymentId, float $amount): string
    {
        return \Illuminate\Support\Facades\Cache::lock('razorpay-clubman:' . $paymentId, 120)
            ->block(25, function () use ($memberCode, $paymentId, $amount) {
                return $this->confirmRazorpayVoucher($memberCode, $paymentId, $amount);
            });
    }

    private function confirmRazorpayVoucher(string $memberCode, string $paymentId, float $amount): string
    {
        return $this->confirmVoucher($memberCode, $paymentId, $amount, 'Razorpay');
    }

    public function confirmPayu(string $memberCode, string $paymentId, float $amount): string
    {
        return \Illuminate\Support\Facades\Cache::lock('payu-clubman:' . $paymentId, 120)
            ->block(25, function () use ($memberCode, $paymentId, $amount) {
                return $this->confirmVoucher($memberCode, $paymentId, $amount, 'PayU');
            });
    }

    public function confirmAxis(string $memberCode, string $paymentId, float $amount): string
    {
        return \Illuminate\Support\Facades\Cache::lock('axis-clubman:' . $paymentId, 120)
            ->block(25, function () use ($memberCode, $paymentId, $amount) {
                return $this->confirmVoucher($memberCode, $paymentId, $amount, 'AXIS Razor Pay');
            });
    }

    private function confirmVoucher(string $memberCode, string $paymentId, float $amount, string $gateway): string
    {
        if (trim($memberCode) === '' || trim($paymentId) === '' || $amount <= 0) {
            throw new RuntimeException('Member, payment reference and amount are required for Clubman confirmation.');
        }
        $lookup = app(ClubmanPaymentLookup::class)->checkVoucher($memberCode, $paymentId, $amount);
        if (($lookup['status'] ?? '') === 'found') {
            $reference = $lookup['unique_ref_id'] ?? null;
        } elseif (($lookup['status'] ?? '') === 'not_found') {
            try {
                $result = $this->post($memberCode, $paymentId, $amount, $paymentId,
                    $gateway . ' payment against outstanding', $gateway);
                $reference = $this->uniqueReference($result);
            } catch (Throwable $exception) {
                // A lost response does not mean Clubman failed to save the voucher.
                // Read it back before allowing the callback to save locally; never repost here.
                $confirmed = app(ClubmanPaymentLookup::class)->checkVoucher($memberCode, $paymentId, $amount);
                if (($confirmed['status'] ?? '') !== 'found') {
                    throw $exception;
                }
                $reference = $confirmed['unique_ref_id'] ?? null;
            }
        } else {
            throw new RuntimeException('Clubman could not verify the payment. Please retry confirmation.');
        }
        if ((!is_string($reference) && !is_numeric($reference)) || trim((string) $reference) === '') {
            throw new RuntimeException('Clubman did not return a nonblank UniqueRefId.');
        }
        return trim((string) $reference);
    }

    public function retry(\Tzsk\Payu\Models\PayuTransaction $payment, string $memberCode): array
    {
        if ($payment->clubman_status !== 'failure' || ! $payment->successful()) {
            throw new RuntimeException('Only successful payments with a failed Clubman posting can be retried.');
        }

        $gateway = basename(parse_url($payment->destination, PHP_URL_PATH));
        $amount = $payment->response('amount');
        switch ($gateway) {
            case 'status':
                $reference = $payment->response('mihpayid') ?: $payment->response('id');
                $gatewayName = 'PayU';
                break;
            case 'axisstatus':
            case 'razorpaycallback':
                $reference = $payment->response('id');
                $amount = is_numeric($amount) ? $amount / 100 : null;
                $gatewayName = $gateway === 'axisstatus' ? 'AXIS Razor Pay' : 'Razor Pay';
                break;
            case 'hdfcstatus':
                $amount = $payment->response('txn_amount') ?? $amount;
                $reference = $payment->response('txn_id') ?: $payment->response('transactionid') ?: $payment->response('mihpayid');
                $gatewayName = 'HDFC VAS';
                break;
            case 'hdfcsmartpaycallback':
                $reference = $payment->response('orderId');
                $gatewayName = 'HDFC';
                break;
            default:
                throw new RuntimeException('This payment gateway does not support Clubman retry.');
        }

        if (! is_numeric($amount) || $amount <= 0 || ! is_scalar($reference) || trim((string) $reference) === '') {
            throw new RuntimeException('The stored payment amount or reference is missing. Clubman retry was not sent.');
        }

        return $this->postAndRecord(
            $payment->transaction_id, $memberCode, (string) $reference,
            (float) $amount, (string) $reference,
            'Retry payment against outstanding', $gatewayName
        );
    }

    public function postAndRecord(
        string $transactionId,
        string $memberCode,
        string $voucherNo,
        float $amount,
        string $instrumentNo,
        string $description = 'Online payment against outstanding',
        string $paymentGateway = ''
    ): array {
        try {
            $result = $this->post($memberCode, $voucherNo, $amount, $instrumentNo, $description, $paymentGateway);
            $reference = $this->uniqueReference($result);
        } catch (Throwable $exception) {
            $this->recordResult($transactionId, 'failure');
            throw $exception;
        }

        $this->recordResult($transactionId, 'success', $reference);

        return $result;
    }

    private function recordResult(string $transactionId, string $status, ?string $reference = null): void
    {
        DB::table('payu_transactions')->where('transaction_id', $transactionId)->update([
            'clubman_status' => $status,
            'clubman_unique_ref_id' => $reference,
            'clubman_checked_at' => Carbon::now('Asia/Kolkata'),
        ]);
    }

    public function post(
        string $memberCode,
        string $voucherNo,
        float $amount,
        string $instrumentNo,
        string $description = 'Online payment against outstanding',
        string $paymentGateway = ''
    ): array {
        $memberCode = trim($memberCode);
        $paymentGateway = trim($paymentGateway) ?: 'Online Payment';

        if ($memberCode === '') {
            throw new RuntimeException('This member does not have a Clubman membership ID.');
        }

        if ($amount <= 0 || trim($voucherNo) === '' || trim($instrumentNo) === '') {
            throw new RuntimeException('The payment amount or reference is missing. Clubman posting was not sent.');
        }

        $endpoint = trim((string) config('services.clubman.payment_posting_url'));

        if ($endpoint === '') {
            throw new RuntimeException('The Clubman Payment Posting URL is not configured.');
        }

        $payload = [
            'VoucherNo' => $voucherNo,
            'MemberId' => $memberCode,
            'VoucherDate' => Carbon::now('Asia/Kolkata')->format('d M Y'),
            'Amount' => round($amount, 2),
            'InstrumentNo' => $instrumentNo,
            'paymentgateway' => $paymentGateway,
            'Description' => $description,
        ];

        try {
            $response = Http::withoutVerifying()
                ->acceptJson()
                ->withToken($this->apiToken())
                ->withHeaders(['Cache-Control' => 'no-cache'])
                ->timeout((int) config('services.clubman.timeout', 15))
                ->withOptions([
                    'connect_timeout' => (int) config('services.clubman.connect_timeout', 5),
                ])
                ->post($endpoint . '?' . http_build_query(['json' => json_encode($payload)]));
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Clubman could not be reached while posting the payment.',
                0,
                $exception
            );
        }

        if (! $response->successful()) {
            throw new RuntimeException(
                'Clubman rejected the payment posting (HTTP ' . $response->status() . ').'
            );
        }

        $result = $response->json();

        if (! is_array($result)) {
            throw new RuntimeException('Clubman returned an invalid payment posting response.');
        }

        $this->uniqueReference($result);

        return $result;
    }

    private function uniqueReference(array $result): string
    {
        $reference = $result['UniqueRefId'] ?? null;
        if ((! is_string($reference) && ! is_numeric($reference)) || trim((string) $reference) === '') {
            throw new RuntimeException('Clubman did not return a nonblank UniqueRefId.');
        }

        return trim((string) $reference);
    }

    private function apiToken(): string
    {
        $settingToken = '';

        try {
            $setting = GeneralSetting::find(1);
            $settingToken = $setting ? trim((string) $setting->clubman_api_token) : '';
        } catch (Throwable $exception) {
            // The environment token remains available during setup or DB maintenance.
        }

        $token = $settingToken ?: trim((string) config('services.clubman.token'));

        if ($token === '') {
            throw new RuntimeException(
                'The Clubman API token is missing from Admin Settings and the environment.'
            );
        }

        return $token;
    }
}
