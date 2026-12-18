<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Tzsk\Payu\Actions\Actionable;
use Tzsk\Payu\Checksum;
use Tzsk\Payu\Models\PayuTransaction;

class PayuSuccessResponse implements Actionable
{
    private $request;

    public function __construct(Request $request) { $this->request = $request; }

    public function handle(PayuTransaction $transaction)
    {
        $response = $this->request->all();
        $valid = Checksum::with($transaction->gateway->salt())->match($response, $this->request->input('hash'));
        if (!$valid) {
            if (!$transaction->successful()) $transaction->update(['response' => $response, 'status' => 'invalid']);
            return;
        }
        if ($transaction->successful() && $transaction->clubman_status === 'success' && $transaction->clubman_unique_ref_id) return;
        try {
            $user = User::findOrFail($transaction->paid_for_id);
            $member = trim((string) ($response['udf1'] ?? ''));
            $body = $transaction->body;
            if (($response['status'] ?? '') !== 'success' || ($response['txnid'] ?? '') !== $transaction->transaction_id ||
                ($member !== (string) $user->id && $member !== (string) $user->user_code) ||
                !is_numeric($response['amount'] ?? null) ||
                round((float) $response['amount'] * 100) !== round((float) $body->amount * 100)) {
                throw new \RuntimeException('PayU payment details do not match the local order.');
            }
            $reference = app(ClubmanPaymentPosting::class)->confirmPayu($user->user_code,
                (string) ($response['mihpayid'] ?? ''), (float) $response['amount']);
        } catch (\Throwable $exception) {
            Log::error('PayU Clubman confirmation pending', ['transaction_id' => $transaction->transaction_id, 'exception_class' => get_class($exception)]);
            $response['status'] = 'pending';
            $response['clubman_posting_failed'] = true;
            $response['message'] = 'Payment confirmation is pending. Please do not pay again.';
            $transaction->update(['response' => $response, 'status' => 'pending']);
            return;
        }
        $transaction->forceFill(['response' => $response, 'status' => 'successful',
            'clubman_status' => 'success', 'clubman_unique_ref_id' => $reference,
            'clubman_checked_at' => now()])->save();
        event(new \Tzsk\Payu\Events\TransactionSuccessful($transaction->fresh()));
    }
}
