@extends('layouts.admin')
@section('styles')
@parent
<style>
    .datatable-Payment .clubman-retry-form { display: inline-block; margin-left: 10px; vertical-align: middle; }
    .datatable-Payment .clubman-retry {
        display: inline-flex; align-items: center; gap: 6px;
        padding: 5px 10px; border: 1px solid #cbd5e1; border-radius: 6px;
        background: #fff; color: #334155; font-size: 12px; font-weight: 600;
        line-height: 1.5; white-space: nowrap; cursor: pointer;
    }
    .datatable-Payment .clubman-retry:hover { background: #f1f5f9; border-color: #94a3b8; }
    .datatable-Payment .clubman-retry:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
    .datatable-Payment .clubman-retry:disabled { opacity: .65; cursor: wait; }
    .payment-filter-bar { display: flex; flex-wrap: wrap; align-items: flex-end; gap: 14px; padding: 16px; margin-bottom: 20px; border: 1px solid #e5eaf2; border-radius: 10px; background: #f8fafc; }
    .payment-filter-bar .payment-filter-field { flex: 1 1 160px; min-width: 140px; }
    .payment-filter-bar label { display: block; margin-bottom: 6px; color: #52647d; font-size: 12px; font-weight: 600; }
    .payment-filter-bar .payment-filter-actions { display: flex; gap: 8px; align-items: center; }
    /* AdminLTE resets every dialog to display:block, including closed dialogs. */
    #hdfc-review-dialog:not([open]) { display: none !important; }
    #hdfc-review-dialog[open] {
        display: flex; flex-direction: column; position: fixed; inset: 0;
        width: min(1120px, calc(100vw - 32px)); height: auto;
        max-width: none; max-height: calc(100dvh - 48px); margin: auto;
        padding: 0; overflow: hidden; border: 1px solid #dce3ee;
        border-radius: 16px; background: #fff; color: #172b4d;
        box-shadow: 0 24px 80px rgba(15, 23, 42, .28);
        font-family: inherit; text-align: left;
    }
    #hdfc-review-dialog::backdrop { background: rgba(15, 23, 42, .6); }
    #hdfc-review-dialog .hdfc-review-header { padding: 22px 24px 18px; border-bottom: 1px solid #e5eaf2; flex-shrink: 0; }
    #hdfc-review-dialog .hdfc-review-eyebrow { margin: 0 0 6px; color: #c71938; font-size: 10px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; }
    #hdfc-review-dialog #hdfc-review-title { margin: 0; color: #10243d; font-size: 21px; line-height: 1.4; font-weight: 700; }
    #hdfc-review-dialog .hdfc-review-body { padding: 20px 24px; overflow: auto; min-height: 0; }
    #hdfc-review-dialog #hdfc-review-message { padding: 12px 14px; margin: 0 0 16px; border-radius: 8px; background: #f1f5fb; color: #405571; font-size: 13px; line-height: 1.6; overflow-wrap: anywhere; }
    #hdfc-review-dialog .hdfc-review-table { overflow: auto; max-height: 45vh; border: 1px solid #e5eaf2; border-radius: 8px; }
    #hdfc-review-dialog table { width: 100%; min-width: 850px; margin: 0; font-size: 12px; border-collapse: collapse; }
    #hdfc-review-dialog th { position: sticky; top: 0; z-index: 1; background: #f7f9fc; color: #52647d; padding: 12px; font-size: 10px; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
    #hdfc-review-dialog td { padding: 12px; border-top: 1px solid #e5eaf2; vertical-align: middle; overflow-wrap: anywhere; }
    #hdfc-review-dialog td:first-child { color: #087c58; font-weight: 700; }
    #hdfc-review-dialog th:last-child, #hdfc-review-dialog td:last-child { min-width: 220px; max-width: 280px; }
    #hdfc-review-dialog .hdfc-review-footer { display: flex; align-items: center; justify-content: space-between; gap: 20px; padding: 18px 24px; border-top: 1px solid #e5eaf2; background: #fafbfd; flex-shrink: 0; }
    #hdfc-review-dialog .hdfc-review-note { margin: 0; max-width: 440px; color: #64748b; font-size: 12px; line-height: 1.6; }
    #hdfc-review-dialog .hdfc-review-actions { display: flex; gap: 10px; flex-shrink: 0; }
    #hdfc-review-dialog button:focus-visible { outline: 3px solid #94b8f5; outline-offset: 3px; }
    @media (max-width: 700px) {
        #hdfc-review-dialog[open] { max-height: calc(100dvh - 24px); }
        #hdfc-review-dialog .hdfc-review-header, #hdfc-review-dialog .hdfc-review-body { padding: 16px; }
        #hdfc-review-dialog .hdfc-review-footer { padding: 16px; align-items: stretch; flex-direction: column; gap: 12px; }
        #hdfc-review-dialog .hdfc-review-actions { flex-wrap: wrap; justify-content: flex-end; }
    }
</style>
@endsection
@section('content')
@if(session('hdfc_recovery_notice'))
    <div class="alert alert-info" role="status">{{ session('hdfc_recovery_notice') }}</div>
@endif
@can('payment_edit')
    <div class="mb-3">
        <form id="hdfc-check-form" method="POST" action="{{ route('admin.payments.recoverHdfc') }}">
            @csrf
            <button type="submit" class="btn btn-primary">Check HDFC Payments Now</button>
            <button type="button" id="hdfc-view-preview" class="btn btn-link">View latest check</button>
        </form>
        <small class="d-block mt-2 text-muted">Review proposed payments in the popup, then confirm to save. Missing payments require a report with merchant order IDs.</small>
    </div>
    <dialog id="hdfc-review-dialog" aria-labelledby="hdfc-review-title" aria-describedby="hdfc-review-message">
        <div class="hdfc-review-header">
            <p class="hdfc-review-eyebrow">HDFC Smart Pay</p>
            <h4 id="hdfc-review-title">Review payment changes</h4>
        </div>
        <div class="hdfc-review-body">
        <p id="hdfc-review-message" role="status" aria-live="polite"></p>
        <div class="hdfc-review-table">
            <table>
                <thead><tr><th>Action</th><th>Order ID</th><th>Member</th><th>Current status</th><th>Current amount</th><th>HDFC amount</th><th>Payment date (IST)</th><th>New status</th><th>Clubman check</th></tr></thead>
                <tbody id="hdfc-review-rows"></tbody>
            </table>
        </div>
        </div>
        <div class="hdfc-review-footer">
            <p class="hdfc-review-note">Payment changes are saved only after confirmation. Clubman is checked by reference and amount; Clubman and dues are not updated.</p>
            <div class="hdfc-review-actions">
            <button type="button" id="hdfc-review-close" class="btn btn-secondary">Cancel / Close</button>
            <button type="button" id="hdfc-review-confirm" class="btn btn-success" disabled>Confirm and save changes</button>
            </div>
        </div>
    </dialog>
@endcan
@if(session('clubman_retry_error'))
    <div class="alert alert-danger">{{ session('clubman_retry_error') }}</div>
@endif
<div class="card">
    <div class="card-header">
        {{ trans('cruds.payment.title_singular') }} {{ trans('global.list') }}
    </div>

    <div class="card-body">
        <form method="GET" action="{{ route('admin.payments.index') }}" class="payment-filter-bar" aria-label="Filter payments">
            <div class="payment-filter-field">
                <label for="payment-gateway-filter">Gateway name</label>
                <select id="payment-gateway-filter" name="gateway" class="form-control">
                    <option value="">All gateways</option>
                    @foreach($gateways as $value => $label)
                        <option value="{{ $value }}" {{ ($filters['gateway'] ?? '') === $value ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="payment-filter-field">
                <label for="payment-status-filter">Status</label>
                <select id="payment-status-filter" name="status" class="form-control">
                    <option value="">All statuses</option>
                    @foreach($statuses as $value => $label)
                        <option value="{{ $value }}" {{ ($filters['status'] ?? '') === $value ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="payment-filter-field">
                <label for="payment-date-from">Payment date from</label>
                <input id="payment-date-from" type="date" name="date_from" value="{{ $filters['date_from'] ?? '' }}" class="form-control">
            </div>
            <div class="payment-filter-field">
                <label for="payment-date-to">Payment date to</label>
                <input id="payment-date-to" type="date" name="date_to" value="{{ $filters['date_to'] ?? '' }}" class="form-control">
            </div>
            <div class="payment-filter-actions">
                <button type="submit" class="btn btn-primary">Apply filters</button>
                <a href="{{ route('admin.payments.index') }}" class="btn btn-outline-secondary">Reset</a>
            </div>
        </form>
        @if($errors->any())
            <div class="alert alert-danger" role="alert">{{ $errors->first() }}</div>
        @endif
        <div class="table-responsive">
            <table id="example" class="table table-bordered table-striped table-hover datatable datatable-Payment">
                <thead>
                    <tr>
                        <th width="10">
                            {{ trans('cruds.payment.fields.id') }}
                        </th>
                        
                        <th>
                            {{ trans('cruds.payment.fields.member') }}
                        </th>
                        <th>
                            Amount
                        </th>
                        <th>
                            {{ trans('cruds.payment.fields.gateway_name') }}
                        </th>
                        <th class="notexport">
                            {{ trans('cruds.payment.fields.comment') }}
                        </th>
                        <th>
                            {{ trans('cruds.payment.fields.status') }}
                        </th>
                        <th>Payment Datetime</th>
                        <th>Source</th>
                        <th>Clubman Status</th>
                        <th class="notexport">Status Update</th>
                        <th class="notexport">
                            &nbsp;
                        </th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($payments as $payment)
                    @php $gateway= basename(parse_url($payment->destination, PHP_URL_PATH)); @endphp                                                            
                    
                        <tr data-entry-id="{{ $payment->paid_for_id }}">
                            
                            <td>
                                {{ $payment->id ?? '' }}
                            </td>
                            
                            <td>
                                {{ $payment->member_name ?? '' }} {{ $payment->member_code ?? '' }}
                            </td>
                            <td>
                                @php
                                    $amountColor = ['successful' => '#1e7e34', 'failed' => '#bd2130', 'pending' => '#856404', 'invalid' => '#6c757d'][$payment->status] ?? '#6c757d';
                                    $razorpayAmount = $payment->response('amount') ?? data_get(json_decode($payment->getRawOriginal('body') ?? '', true), 'amount');
                                    $amountFormatMap = [
                                        'status'            => number_format($payment->response('amount'), 2, '.', ''),
                                        'axisstatus'        => number_format($payment->response('amount') / 100, 2, '.', ''),
                                        'razorpaycallback'  => number_format($razorpayAmount / 100, 2, '.', ''),
                                        'hdfcsmartpaycallback' => number_format($payment->response('amount'), 2, '.', ''),
                                    ];
                                @endphp

                                <span style="color: {{ $amountColor }}; font-weight: 700;">
                                    {{ $amountFormatMap[$gateway] ?? number_format($payment->response('txn_amount'), 2, '.', '') }}
                                </span>
                            </td>
                            <td>
                                {{ 
                                    $gateway == 'status' ? 'PayUMoney' : 
                                    ($gateway == 'axisstatus' ? 'AXIS' : 
                                    ($gateway == 'razorpaycallback' ? 'Razorpay' : 
                                    ($gateway == 'hdfcstatus' ? 'HDFC VAS' :
                                    ($gateway == 'hdfcsmartpaycallback' ? 'HDFC SMART Pay' : '')))) 
                                }}
                                
                            </td>
                            <td>
                                {{ $payment->response('comment') ?? '' }}
                            </td>
                            <td>
                                <span class="badge" style="background-color: {{ $amountColor }}; color: #fff;">
                                    {{ ucfirst($payment->status ?? 'unknown') }}
                                </span>
                            </td>
                            @php($paymentDate = $payment->paid_at ? \Carbon\Carbon::parse($payment->paid_at, 'Asia/Kolkata') : $payment->updated_at)
                            <td data-order="{{ $paymentDate ? $paymentDate->timestamp : '' }}">{{ $paymentDate ? $paymentDate->format('Y-m-d h:i:s A') : '' }}</td>
                            <td>{{ \App\Services\PaymentSource::label($payment->payment_source) }}</td>
                            <td>
                                {{ ['success' => 'Success', 'failure' => 'Failure'][$payment->clubman_status] ?? '-' }}
                                @can('payment_edit')
                                    @if($payment->clubman_status === 'failure')
                                        <form method="POST" action="{{ route('admin.payments.retryClubman', $payment->id) }}" class="clubman-retry-form" onsubmit="event.stopPropagation(); this.querySelector('button').disabled = true; this.querySelector('button').textContent = 'Retrying...';">
                                            @csrf
                                            <button type="submit" class="clubman-retry" aria-label="Retry Clubman posting for payment {{ $payment->id }}" onclick="event.stopPropagation()"><i class="fas fa-redo-alt" aria-hidden="true"></i> Retry</button>
                                        </form>
                                    @endif
                                @endcan
                            </td>
                            <td>
                                <span style="display:none">{{ $payment->response('status') ?? '' }}</span>
                                <input type="checkbox" disabled="disabled" {{ $payment->status ? 'checked' : '' }}>
                            </td>
                            <td></td>

                        </tr>
                    @endforeach
                    
                </tbody>
            </table>
        </div>
        <div class="d-flex justify-content-between align-items-center flex-wrap mt-3">
            <span>Showing {{ $payments->firstItem() ?? 0 }}–{{ $payments->lastItem() ?? 0 }} of {{ $payments->total() }} payments</span>
            {{ $payments->onEachSide(1)->links() }}
        </div>
        <small class="text-muted">Search applies to this page only.</small>
    </div>
</div>



@endsection
@section('scripts')
@parent
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('hdfc-check-form');
        if (!form) return;
        const dialog = document.getElementById('hdfc-review-dialog');
        const message = document.getElementById('hdfc-review-message');
        const rows = document.getElementById('hdfc-review-rows');
        const confirmButton = document.getElementById('hdfc-review-confirm');
        const closeButton = document.getElementById('hdfc-review-close');
        let previewId = null;
        let timer = null;
        let saving = false;
        let checking = false;
        const csrf = @json(csrf_token());
        async function request(url, data) {
            const response = await fetch(url, {
                method: data ? 'POST' : 'GET', credentials: 'same-origin', cache: 'no-store',
                headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': csrf, ...(data ? {'Content-Type': 'application/json'} : {})},
                ...(data ? {body: JSON.stringify(data)} : {})
            });
            let result;
            try { result = await response.json(); }
            catch (error) { throw new Error('Unable to read the response. Check your login and try again.'); }
            if (!response.ok) throw new Error(result.message || 'The HDFC check failed. Please try again.');
            return result;
        }
        function openReview() {
            clearTimeout(timer);
            rows.replaceChildren();
            previewId = null;
            confirmButton.disabled = true;
            message.textContent = 'Loading HDFC payment preview...';
            if (!dialog.open) dialog.showModal();
        }
        async function refreshPreview() {
            if (!dialog.open || saving) return;
            try {
                const result = await request(@json(route('admin.payments.hdfcPreview')));
                rows.replaceChildren();
                confirmButton.disabled = true;
                previewId = null;
                if (result.requested || result.status.state === 'running') {
                    message.textContent = result.requested
                        ? 'Waiting for the server scheduler (usually within one minute). No payment changes have been saved.'
                        : 'Checking HDFC payments. No payment changes have been saved.';
                    timer = setTimeout(refreshPreview, 3000);
                    return;
                }
                if (!result.preview_id) {
                    message.textContent = result.status.state === 'awaiting-confirmation'
                        ? 'The preview expired. Close this popup and run another check.'
                        : 'No pending preview. Close this popup and click Check HDFC Payments Now.';
                    return;
                }
                previewId = result.preview_id;
                result.items.forEach(function (item) {
                    const tr = document.createElement('tr');
                    [item.action, item.order_id, item.member_name + ' ' + item.member_code,
                        item.old_status, item.old_amount ?? '—', item.amount, item.paid_at, 'Successful'].forEach(function (value) {
                        const td = document.createElement('td');
                        td.textContent = value;
                        tr.appendChild(td);
                    });
                    rows.appendChild(tr);
                    const clubmanCell = document.createElement('td');
                    const clubman = item.clubman || {label: 'Unable to verify', message: 'Run a new check to include Clubman verification.'};
                    const badge = document.createElement('span');
                    badge.className = 'badge ' + (clubman.status === 'found' ? 'badge-success' : (clubman.status === 'not_found' ? 'badge-warning' : 'badge-secondary'));
                    badge.textContent = clubman.label;
                    clubmanCell.appendChild(badge);
                    const detail = document.createElement('small');
                    detail.className = 'd-block mt-1 text-muted';
                    detail.textContent = clubman.message;
                    clubmanCell.appendChild(detail);
                    if (clubman.checked_at) {
                        const checked = document.createElement('small');
                        checked.className = 'd-block mt-1 text-muted';
                        checked.textContent = 'Checked: ' + new Date(clubman.checked_at).toLocaleString('en-IN', {timeZone: 'Asia/Kolkata'}) + ' IST';
                        clubmanCell.appendChild(checked);
                    }
                    tr.appendChild(clubmanCell);
                });
                const adds = result.items.filter(item => item.action === 'Add').length;
                message.textContent = result.items.length
                    ? adds + ' new payment(s), ' + (result.items.length - adds) + ' payment(s) to update. Review and confirm below. This preview expires after 30 minutes.'
                    : 'No new or updated successful payments were found. Nothing will be saved.';
                if (result.status.errors) message.textContent += ' ' + result.status.errors + ' check(s) failed; those payments are excluded. Check the server log.';
                confirmButton.disabled = result.items.length === 0;
            } catch (error) {
                message.textContent = error.message;
            }
        }
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (checking || saving) return;
            checking = true;
            openReview();
            try {
                await request(form.action, {});
                await refreshPreview();
            } catch (error) { message.textContent = error.message; }
            finally { checking = false; }
        });
        document.getElementById('hdfc-view-preview').addEventListener('click', function () {
            openReview();
            refreshPreview();
        });
        closeButton.addEventListener('click', function () { if (!saving) dialog.close(); });
        dialog.addEventListener('close', function () { clearTimeout(timer); });
        dialog.addEventListener('cancel', function (event) { if (saving) event.preventDefault(); });
        confirmButton.addEventListener('click', async function () {
            if (!previewId || saving) return;
            saving = true;
            confirmButton.disabled = true;
            closeButton.disabled = true;
            message.textContent = 'Verifying and saving the confirmed changes. Please wait...';
            try {
                const result = await request(@json(route('admin.payments.hdfcConfirm')), {preview_id: previewId});
                previewId = null;
                message.textContent = result.message + ' Added: ' + result.counts.inserted + '; updated: ' + result.counts.updated + '; already recorded: ' + result.counts.ignored + '.';
                closeButton.textContent = 'Close and refresh payments';
                closeButton.onclick = function () { window.location.reload(); };
            } catch (error) {
                message.textContent = error.message;
                confirmButton.disabled = false;
            } finally {
                saving = false;
                closeButton.disabled = false;
            }
        });
    });
    $(function () {
        $('.datatable-Payment:not(.ajaxTable)').DataTable({
            orderCellsTop: true,
            order: [],
            paging: false,
            info: false,
            select: false,
            columnDefs: [
                { orderable: false, targets: 0 },
                { orderable: false, searchable: false, targets: -1 }
            ],
            dom: 'frt',
            buttons: []
        });
        $('a[data-toggle="tab"]').on('shown.bs.tab click', function () {
            $($.fn.dataTable.tables(true)).DataTable().columns.adjust();
        });
    });
</script>
@endsection
