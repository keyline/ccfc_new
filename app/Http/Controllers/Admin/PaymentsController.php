<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\MassDestroyPaymentRequest;
use App\Http\Requests\StorePaymentRequest;
use App\Http\Requests\UpdatePaymentRequest;
use App\Models\Payment;
use Gate;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\DB;
use App\Models\User;
use App\Services\ClubmanPaymentPosting;
use Illuminate\Support\Facades\Cache;
use Tzsk\Payu\Models\PayuTransaction;

class PaymentsController extends Controller
{
    public function recoverHdfc()
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $range = \App\Services\PaymentRecoveryDateRange::resolve(request()->only('date_from', 'date_to'));
        $status = Cache::get('hdfc-recovery-status', []);
        if (($status['state'] ?? '') === 'running' ||
            !Cache::add('hdfc-recovery-requested', $range, now()->addDay())) {
            if (request()->expectsJson()) {
                return response()->json(['message' => 'An HDFC check is already requested or running.']);
            }
            return redirect()->route('admin.payments.index')->with('hdfc_recovery_notice', 'An HDFC check is already requested or running. Refresh this page to see its result.');
        }

        $message = 'HDFC preview requested. It will start on the next scheduler run, usually within one minute. No payments will be saved until you confirm.';
        if (request()->expectsJson()) {
            return response()->json(['message' => $message]);
        }
        return redirect()->route('admin.payments.index')->with('hdfc_recovery_notice', $message);
    }

    public function hdfcRecoveryPreview()
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $preview = Cache::get('hdfc-recovery-preview');
        return response()->json([
            'requested' => Cache::has('hdfc-recovery-requested'),
            'status' => Cache::get('hdfc-recovery-status', []),
            'preview_id' => $preview['id'] ?? null,
            'items' => array_map(function ($item) { return $item['display']; }, $preview['items'] ?? []),
        ]);
    }

    public function confirmHdfcRecovery(Request $request, \App\Services\HdfcRecoveryReview $review, \App\Services\HdfcPaymentRecovery $recovery)
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $request->validate(['preview_id' => 'required|uuid', 'selected' => 'required|array|min:1', 'selected.*' => 'required|string|distinct']);
        try {
            $counts = $review->confirm($request->input('preview_id'), $recovery, $request->input('selected'));
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);
            return response()->json(['message' => 'Saving failed because of a database error. No payment changes were saved. Ask the administrator to check the database migrations and server log.'], 500);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'The confirmation failed. No payment changes were saved. Please try again.'], 500);
        }
        return response()->json(['message' => 'Confirmed changes saved successfully.', 'counts' => $counts]);
    }

    public function recoverRazorpay()
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $range = \App\Services\PaymentRecoveryDateRange::resolve(request()->only('date_from', 'date_to'));
        $status = Cache::get('razorpay-recovery-status', []);
        if (($status['state'] ?? '') === 'running' ||
            !Cache::add('razorpay-recovery-requested', $range, now()->addDay())) {
            if (request()->expectsJson()) {
                return response()->json(['message' => 'An Razorpay check is already requested or running.']);
            }
            return redirect()->route('admin.payments.index')->with('razorpay_recovery_notice', 'An Razorpay check is already requested or running. Refresh this page to see its result.');
        }

        $message = 'Razorpay preview requested. It will start on the next scheduler run, usually within one minute. No payments will be saved until you confirm.';
        if (request()->expectsJson()) {
            return response()->json(['message' => $message]);
        }
        return redirect()->route('admin.payments.index')->with('razorpay_recovery_notice', $message);
    }

    public function razorpayRecoveryPreview()
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $preview = Cache::get('razorpay-recovery-preview');
        return response()->json([
            'requested' => Cache::has('razorpay-recovery-requested'),
            'status' => Cache::get('razorpay-recovery-status', []),
            'preview_id' => $preview['id'] ?? null,
            'items' => array_map(function ($item) { return $item['display']; }, $preview['items'] ?? []),
        ]);
    }

    public function confirmRazorpayRecovery(Request $request, \App\Services\RazorpayRecoveryReview $review, \App\Services\RazorpayPaymentRecovery $recovery)
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $request->validate(['preview_id' => 'required|uuid', 'selected' => 'required|array|min:1', 'selected.*' => 'required|string|distinct']);
        try {
            $counts = $review->confirm($request->input('preview_id'), $recovery, $request->input('selected'));
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);
            return response()->json(['message' => 'Saving failed because of a database error. No payment changes were saved. Ask the administrator to check the database migrations and server log.'], 500);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'The confirmation failed. No payment changes were saved. Please try again.'], 500);
        }
        return response()->json(['message' => 'Confirmed changes saved successfully.', 'counts' => $counts]);
    }

    public function recoverAxis()
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $range = \App\Services\PaymentRecoveryDateRange::resolve(request()->only('date_from', 'date_to'));
        $status = Cache::get('axis-recovery-status', []);
        if (($status['state'] ?? '') === 'running' ||
            !Cache::add('axis-recovery-requested', $range, now()->addDay())) {
            if (request()->expectsJson()) {
                return response()->json(['message' => 'An Axis check is already requested or running.']);
            }
            return redirect()->route('admin.payments.index')->with('axis_recovery_notice', 'An Axis check is already requested or running. Refresh this page to see its result.');
        }

        $message = 'Axis preview requested. It will start on the next scheduler run, usually within one minute. No payments will be saved until you confirm.';
        if (request()->expectsJson()) {
            return response()->json(['message' => $message]);
        }
        return redirect()->route('admin.payments.index')->with('axis_recovery_notice', $message);
    }

    public function axisRecoveryPreview()
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $preview = Cache::get('axis-recovery-preview');
        return response()->json([
            'requested' => Cache::has('axis-recovery-requested'),
            'status' => Cache::get('axis-recovery-status', []),
            'preview_id' => $preview['id'] ?? null,
            'items' => array_map(function ($item) { return $item['display']; }, $preview['items'] ?? []),
        ]);
    }

    public function confirmAxisRecovery(Request $request, \App\Services\AxisRecoveryReview $review, \App\Services\AxisPaymentRecovery $recovery)
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $request->validate(['preview_id' => 'required|uuid', 'selected' => 'required|array|min:1', 'selected.*' => 'required|string|distinct']);
        try {
            $counts = $review->confirm($request->input('preview_id'), $recovery, $request->input('selected'));
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);
            return response()->json(['message' => 'Saving failed because of a database error. No payment changes were saved. Ask the administrator to check the database migrations and server log.'], 500);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'The confirmation failed. No payment changes were saved. Please try again.'], 500);
        }
        return response()->json(['message' => 'Confirmed changes saved successfully.', 'counts' => $counts]);
    }

    public function recoverPayu()
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $range = \App\Services\PaymentRecoveryDateRange::resolve(request()->only('date_from', 'date_to'));
        $status = Cache::get('payu-recovery-status', []);
        if (($status['state'] ?? '') === 'running' ||
            !Cache::add('payu-recovery-requested', $range, now()->addDay())) {
            if (request()->expectsJson()) {
                return response()->json(['message' => 'A PayU check is already requested or running.']);
            }
            return redirect()->route('admin.payments.index')->with('payu_recovery_notice', 'A PayU check is already requested or running. Refresh this page to see its result.');
        }

        $message = 'PayU preview requested. It will start on the next scheduler run, usually within one minute. No payments will be saved until you confirm.';
        if (request()->expectsJson()) {
            return response()->json(['message' => $message]);
        }
        return redirect()->route('admin.payments.index')->with('payu_recovery_notice', $message);
    }

    public function payuRecoveryPreview()
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $preview = Cache::get('payu-recovery-preview');
        return response()->json([
            'requested' => Cache::has('payu-recovery-requested'),
            'status' => Cache::get('payu-recovery-status', []),
            'preview_id' => $preview['id'] ?? null,
            'items' => array_map(function ($item) { return $item['display']; }, $preview['items'] ?? []),
        ]);
    }

    public function confirmPayuRecovery(Request $request, \App\Services\PayuRecoveryReview $review, \App\Services\PayuPaymentRecovery $recovery)
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');
        $request->validate(['preview_id' => 'required|uuid', 'selected' => 'required|array|min:1', 'selected.*' => 'required|string|distinct']);
        try {
            $counts = $review->confirm($request->input('preview_id'), $recovery, $request->input('selected'));
        } catch (\Illuminate\Database\QueryException $e) {
            report($e);
            return response()->json(['message' => 'Saving failed because of a database error. No payment changes were saved. Ask the administrator to check the database migrations and server log.'], 500);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 409);
        } catch (\Throwable $e) {
            report($e);
            return response()->json(['message' => 'The confirmation failed. No payment changes were saved. Please try again.'], 500);
        }
        return response()->json(['message' => 'Confirmed changes saved successfully.', 'counts' => $counts]);
    }

    public function retryClubman($transaction, ClubmanPaymentPosting $posting)
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        try {
            // Serialize retries for this row and recheck its latest status.
            DB::transaction(function () use ($transaction, $posting) {
                $payment = PayuTransaction::whereKey($transaction)->lockForUpdate()->firstOrFail();
                if ($payment->clubman_status !== 'failure') {
                    throw new \RuntimeException('Only failed Clubman postings can be retried.');
                }

                $user = User::findOrFail($payment->paid_for_id);
                $posting->retry($payment, (string) $user->user_code);
            });
        } catch (\RuntimeException $exception) {
            return redirect()->route('admin.payments.index')->with('clubman_retry_error', $exception->getMessage());
        }

        return redirect()->route('admin.payments.index')->with('message', 'Payment posted to Clubman successfully.');
    }

    public function index()
    {
        abort_if(Gate::denies('payment_access'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $gateways = ['status' => 'PayUMoney', 'axisstatus' => 'AXIS', 'razorpaycallback' => 'Razorpay',
            'hdfcstatus' => 'HDFC VAS', 'hdfcsmartpaycallback' => 'HDFC SMART Pay'];
        $statuses = ['successful' => 'Successful', 'pending' => 'Pending', 'failed' => 'Failed', 'invalid' => 'Invalid'];
        $filters = request()->validate([
            'gateway' => ['nullable', \Illuminate\Validation\Rule::in(array_keys($gateways))],
            'status' => ['nullable', \Illuminate\Validation\Rule::in(array_keys($statuses))],
            'date_from' => ['nullable', 'date_format:Y-m-d'],
            'date_to' => array_filter(['nullable', 'date_format:Y-m-d', request()->filled('date_from') ? 'after_or_equal:date_from' : null]),
        ]);
        if (!request()->query->has('status')) {
            $filters['status'] = 'successful';
        }

        $query = PayuTransaction::join('users', 'users.id', '=', 'payu_transactions.paid_for_id')
            ->where('payu_transactions.paid_for_type', (new User())->getMorphClass())
            ->whereNull('users.deleted_at')
            ->select('payu_transactions.*', 'users.name as member_name', 'users.user_code as member_code');
        if (!empty($filters['gateway'])) {
            // Match the same callback suffix used to label gateways in the payment table.
            $query->where('payu_transactions.destination', 'like', '%/' . $filters['gateway']);
        }
        if (!empty($filters['status'])) {
            $query->where('payu_transactions.status', $filters['status']);
        }
        // Match the displayed Payment Datetime, including recovered payment dates.
        if (!empty($filters['date_from'])) {
            $query->whereRaw('COALESCE(payu_transactions.paid_at, payu_transactions.updated_at) >= ?', [$filters['date_from'] . ' 00:00:00']);
        }
        if (!empty($filters['date_to'])) {
            $query->whereRaw('COALESCE(payu_transactions.paid_at, payu_transactions.updated_at) < ?',
                [\Carbon\Carbon::createFromFormat('Y-m-d', $filters['date_to'])->addDay()->format('Y-m-d') . ' 00:00:00']);
        }
        $payments = $query
            ->orderByDesc('payu_transactions.id')
            ->paginate(25)->appends(array_merge(
                array_filter($filters, function ($value) { return $value !== null && $value !== ''; }),
                ['status' => $filters['status'] ?? '']
            ));
        if ($payments->currentPage() > $payments->lastPage()) {
            return redirect()->route('admin.payments.index', array_merge(
                array_filter($filters, function ($value) { return $value !== null && $value !== ''; }),
                ['status' => $filters['status'] ?? '']
            ));
        }

        $hdfcRecoveryStatus = Cache::get('hdfc-recovery-status', []);
        $hdfcRecoveryRequested = Cache::has('hdfc-recovery-requested');

        return view('admin.payments.index', compact('payments', 'hdfcRecoveryStatus', 'hdfcRecoveryRequested', 'gateways', 'statuses', 'filters'));
    }

    public function create()
    {
        abort_if(Gate::denies('payment_create'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        return view('admin.payments.create');
    }

    public function store(StorePaymentRequest $request)
    {
        $payment = Payment::create($request->all());

        return redirect()->route('admin.payments.index');
    }

    public function edit(Payment $payment)
    {
        abort_if(Gate::denies('payment_edit'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $payment->load('member');

        return view('admin.payments.edit', compact('payment'));
    }

    public function update(UpdatePaymentRequest $request, Payment $payment)
    {
        $payment->update($request->all());

        return redirect()->route('admin.payments.index');
    }

    public function show(Payment $payment)
    {
        abort_if(Gate::denies('payment_show'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $payment->load('member');

        return view('admin.payments.show', compact('payment'));
    }

    public function destroy(Payment $payment)
    {
        abort_if(Gate::denies('payment_delete'), Response::HTTP_FORBIDDEN, '403 Forbidden');

        $payment->delete();

        return back();
    }

    public function massDestroy(MassDestroyPaymentRequest $request)
    {
        Payment::whereIn('id', request('ids'))->delete();

        return response(null, Response::HTTP_NO_CONTENT);
    }
}
