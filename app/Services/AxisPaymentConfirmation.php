<?php

namespace App\Services;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class AxisPaymentConfirmation
{
    // The caller must verify the gateway signature before passing authenticated payment data.
    public function confirm(array $payment): array
    {
        if (($payment['status'] ?? '') !== 'captured' || empty($payment['captured']) ||
            ($payment['currency'] ?? '') !== 'INR' || !is_numeric($payment['amount'] ?? null) ||
            $payment['amount'] <= 0 || empty($payment['id']) || empty($payment['order_id']) ||
            !empty($payment['amount_refunded'])) {
            throw new RuntimeException('Axis payment is not a captured, unrefunded INR payment.');
        }
        return DB::transaction(function () use ($payment) {
            $stored = DB::table('payu_transactions')->where('transaction_id', $payment['order_id'])->lockForUpdate()->first();
            if (!$stored || $stored->deleted_at || $stored->gateway !== 'AXIS' || $stored->paid_for_type !== User::class) {
                throw new RuntimeException('The local Axis order is missing or invalid.');
            }
            $user = User::findOrFail($stored->paid_for_id);
            if ((string) ($payment['notes']['udf1'] ?? '') !== (string) $user->id ||
                (string) ($payment['notes']['udf2'] ?? '') !== (string) $user->user_code) {
                throw new RuntimeException('Axis payment member mismatch.');
            }
            $old = json_decode($stored->response ?? '', true) ?: [];
            if (!empty($old['id']) && $old['id'] !== $payment['id']) throw new RuntimeException('Axis payment reference changed.');
            $amount = (float) $payment['amount'] / 100;
            $alreadySuccessful = $stored->status === 'successful';
            $reference = $stored->clubman_status === 'success' && !empty($stored->clubman_unique_ref_id)
                ? $stored->clubman_unique_ref_id
                : app(ClubmanPaymentPosting::class)->confirmAxis($user->user_code, $payment['id'], $amount);
            $now = Carbon::now('Asia/Kolkata');
            DB::table('payu_transactions')->where('id', $stored->id)->update([
                'response' => json_encode($payment, JSON_THROW_ON_ERROR), 'status' => 'successful',
                'clubman_status' => 'success', 'clubman_unique_ref_id' => $reference,
                'clubman_checked_at' => $now, 'updated_at' => $now,
            ]);
            if (!$alreadySuccessful) {
                $dues = DB::table('member_dues')->where('member_code', $user->user_code)->lockForUpdate()->first();
                if ($dues) DB::table('member_dues')->where('member_code', $user->user_code)->update([
                    'status' => 'paid', 'paid_amount' => $amount,
                    'dues_for_this_month' => $dues->outstanding_balance - $amount, 'updated_at' => $now,
                ]);
            }
            return ['user' => $user, 'amount' => number_format($amount, 2, '.', ''),
                'clubman_unique_ref_id' => $reference, 'already_successful' => $alreadySuccessful];
        });
    }
}
