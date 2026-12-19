@extends('layouts.admin')
@section('styles')
@parent
<style>
    .payment-recovery { margin: 4px 0 24px; padding: 24px; border: 1px solid #e0e6ef; border-radius: 14px; background: #fff; box-shadow: 0 3px 14px rgba(16, 36, 61, .035); }
    .payment-recovery-heading { display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px; margin-bottom: 20px; }
    .payment-recovery-heading h2 { margin: 0 0 5px; color: #172b4d; font-size: 17px; font-weight: 700; line-height: 1.4; }
    .payment-recovery-heading p { margin: 0; color: #64748b; font-size: 12px; line-height: 1.6; }
    .payment-recovery-tag { display: inline-flex; align-items: center; gap: 7px; padding: 6px 10px; border-radius: 20px; background: #f1f7f4; color: #32634d; font-size: 11px; font-weight: 600; white-space: nowrap; }
    .payment-recovery-selector { max-width: 360px; margin-bottom: 16px; }
    .payment-recovery-selector label { display: block; margin-bottom: 6px; color: #52647d; font-size: 12px; font-weight: 600; }
    .payment-recovery-selector .form-control { height: 42px; border: 1px solid #dce3ed; border-radius: 7px; color: #334155; font-size: 13px; }
    .payment-recovery-grid { display: grid; grid-template-columns: 1fr; gap: 16px; }
    .payment-recovery-card[hidden] { display: none; }
    .payment-recovery-card { display: flex; flex-direction: column; padding: 20px; border: 1px solid #e4e9f1; border-radius: 10px; background: #fbfcfe; }
    .payment-recovery-card-heading { display: flex; align-items: center; gap: 12px; margin-bottom: 12px; }
    .payment-recovery-icon { display: grid; place-items: center; width: 42px; height: 42px; flex-shrink: 0; border: 1px solid #e2e8f1; border-radius: 10px; background: #fff; color: #334d72; font-size: 17px; }
    .payment-recovery-card h3 { margin: 0 0 3px; color: #172b4d; font-size: 15px; font-weight: 700; line-height: 1.4; }
    .payment-recovery-card-heading p { margin: 0; color: #77859a; font-size: 11px; }
    .payment-recovery-description { margin: 0 0 18px; color: #64748b; font-size: 12px; line-height: 1.7; }
    .payment-recovery-actions { display: flex; align-items: center; flex-wrap: wrap; gap: 10px; margin: auto 0 0; }
    .recovery-date-filter { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; flex: 1 1 100%; margin-bottom: 5px; }
    .recovery-date-filter label { display: block; margin-bottom: 5px; color: #52647d; font-size: 11px; font-weight: 600; }
    .recovery-date-filter .form-control { width: 100%; min-width: 0; height: 38px; padding: 7px 9px; border: 1px solid #dce3ed; border-radius: 7px; background: #fff; color: #334155; font-size: 12px; }
    @media (max-width: 480px) { .recovery-date-filter { grid-template-columns: 1fr; } }
    .payment-recovery-actions .btn { display: inline-flex; align-items: center; justify-content: center; gap: 7px; min-height: 38px; padding: 9px 13px; border-radius: 7px; font-size: 12px; font-weight: 600; line-height: 1.4; }
    .payment-recovery-actions .payment-recovery-latest { border: 1px solid #dce3ed; background: #fff; color: #405571; text-decoration: none; }
    .payment-recovery-actions .payment-recovery-latest:hover { border-color: #aab9cc; background: #f0f4f9; color: #172b4d; }
    .payment-recovery-actions .btn:focus-visible { outline: 3px solid #94b8f5; outline-offset: 3px; }
    .payment-recovery-footnote { display: flex; align-items: flex-start; gap: 8px; margin: 16px 0 0; color: #77859a; font-size: 11px; line-height: 1.7; }
    .payment-recovery-footnote i { margin-top: 4px; }
    @media (max-width: 900px) { .payment-recovery-grid { grid-template-columns: 1fr; } }
    @media (max-width: 480px) { .payment-recovery { padding: 16px; } .payment-recovery-card { padding: 16px; } .payment-recovery-actions .btn { flex: 1 1 100%; } }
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
    /* AdminLTE resets every dialog to display:block, including closed dialogs. */
    #razorpay-review-dialog:not([open]) { display: none !important; }
    #razorpay-review-dialog[open] {
        display: flex; flex-direction: column; position: fixed; inset: 0;
        width: min(1120px, calc(100vw - 32px)); height: auto;
        max-width: none; max-height: calc(100dvh - 48px); margin: auto;
        padding: 0; overflow: hidden; border: 1px solid #dce3ee;
        border-radius: 16px; background: #fff; color: #172b4d;
        box-shadow: 0 24px 80px rgba(15, 23, 42, .28);
        font-family: inherit; text-align: left;
    }
    #razorpay-review-dialog::backdrop { background: rgba(15, 23, 42, .6); }
    #razorpay-review-dialog .razorpay-review-header { padding: 22px 24px 18px; border-bottom: 1px solid #e5eaf2; flex-shrink: 0; }
    #razorpay-review-dialog .razorpay-review-eyebrow { margin: 0 0 6px; color: #c71938; font-size: 10px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; }
    #razorpay-review-dialog #razorpay-review-title { margin: 0; color: #10243d; font-size: 21px; line-height: 1.4; font-weight: 700; }
    #razorpay-review-dialog .razorpay-review-body { padding: 20px 24px; overflow: auto; min-height: 0; }
    #razorpay-review-dialog #razorpay-review-message { padding: 12px 14px; margin: 0 0 16px; border-radius: 8px; background: #f1f5fb; color: #405571; font-size: 13px; line-height: 1.6; overflow-wrap: anywhere; }
    #razorpay-review-dialog .razorpay-review-table { overflow: auto; max-height: 45vh; border: 1px solid #e5eaf2; border-radius: 8px; }
    #razorpay-review-dialog table { width: 100%; min-width: 850px; margin: 0; font-size: 12px; border-collapse: collapse; }
    #razorpay-review-dialog th { position: sticky; top: 0; z-index: 1; background: #f7f9fc; color: #52647d; padding: 12px; font-size: 10px; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
    #razorpay-review-dialog td { padding: 12px; border-top: 1px solid #e5eaf2; vertical-align: middle; overflow-wrap: anywhere; }
    #razorpay-review-dialog td:first-child { color: #087c58; font-weight: 700; }
    #razorpay-review-dialog th:last-child, #razorpay-review-dialog td:last-child { min-width: 220px; max-width: 280px; }
    #razorpay-review-dialog .razorpay-review-footer { display: flex; align-items: center; justify-content: space-between; gap: 20px; padding: 18px 24px; border-top: 1px solid #e5eaf2; background: #fafbfd; flex-shrink: 0; }
    #razorpay-review-dialog .razorpay-review-note { margin: 0; max-width: 440px; color: #64748b; font-size: 12px; line-height: 1.6; }
    #razorpay-review-dialog .razorpay-review-actions { display: flex; gap: 10px; flex-shrink: 0; }
    #razorpay-review-dialog button:focus-visible { outline: 3px solid #94b8f5; outline-offset: 3px; }
    #hdfc-review-dialog[open], #razorpay-review-dialog[open] { height: fit-content !important; min-height: 0 !important; }
    #payu-review-dialog:not([open]) { display: none !important; }
    #payu-review-dialog[open] {
        display: flex; flex-direction: column; position: fixed; inset: 0;
        width: min(1120px, calc(100vw - 32px)); height: auto;
        max-width: none; max-height: calc(100dvh - 48px); margin: auto;
        padding: 0; overflow: hidden; border: 1px solid #dce3ee;
        border-radius: 16px; background: #fff; color: #172b4d;
        box-shadow: 0 24px 80px rgba(15, 23, 42, .28);
        font-family: inherit; text-align: left;
    }
    #payu-review-dialog::backdrop { background: rgba(15, 23, 42, .6); }
    #payu-review-dialog .payu-review-header { padding: 22px 24px 18px; border-bottom: 1px solid #e5eaf2; flex-shrink: 0; }
    #payu-review-dialog .payu-review-eyebrow { margin: 0 0 6px; color: #c71938; font-size: 10px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; }
    #payu-review-dialog #payu-review-title { margin: 0; color: #10243d; font-size: 21px; line-height: 1.4; font-weight: 700; }
    #payu-review-dialog .payu-review-body { padding: 20px 24px; overflow: auto; min-height: 0; }
    #payu-review-dialog #payu-review-message { padding: 12px 14px; margin: 0 0 16px; border-radius: 8px; background: #f1f5fb; color: #405571; font-size: 13px; line-height: 1.6; overflow-wrap: anywhere; }
    #payu-review-dialog .payu-review-table { overflow: auto; max-height: 45vh; border: 1px solid #e5eaf2; border-radius: 8px; }
    #payu-review-dialog table { width: 100%; min-width: 850px; margin: 0; font-size: 12px; border-collapse: collapse; }
    #payu-review-dialog th { position: sticky; top: 0; z-index: 1; background: #f7f9fc; color: #52647d; padding: 12px; font-size: 10px; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
    #payu-review-dialog td { padding: 12px; border-top: 1px solid #e5eaf2; vertical-align: middle; overflow-wrap: anywhere; }
    #payu-review-dialog td:first-child { color: #087c58; font-weight: 700; }
    #payu-review-dialog th:last-child, #payu-review-dialog td:last-child { min-width: 220px; max-width: 280px; }
    #payu-review-dialog .payu-review-footer { display: flex; align-items: center; justify-content: space-between; gap: 20px; padding: 18px 24px; border-top: 1px solid #e5eaf2; background: #fafbfd; flex-shrink: 0; }
    #payu-review-dialog .payu-review-note { margin: 0; max-width: 440px; color: #64748b; font-size: 12px; line-height: 1.6; }
    #payu-review-dialog .payu-review-actions { display: flex; gap: 10px; flex-shrink: 0; }
    #payu-review-dialog button:focus-visible { outline: 3px solid #94b8f5; outline-offset: 3px; }
    #hdfc-review-dialog[open], #payu-review-dialog[open] { height: fit-content !important; min-height: 0 !important; }
    .recovery-progress { margin-bottom: 16px; padding: 20px; border: 1px solid #e1e8f2; border-radius: 12px; background: linear-gradient(120deg, #f6f8fc, #fff); }
    .recovery-progress-top { display: flex; align-items: center; gap: 14px; }
    .recovery-progress-symbol { display: grid; place-items: center; width: 42px; height: 42px; flex-shrink: 0; border-radius: 50%; background: #fcecef; color: #c71938; }
    .recovery-progress-symbol::before { content: ''; width: 21px; height: 21px; border: 2px solid #efbdc6; border-top-color: #c71938; border-radius: 50%; animation: recovery-spin .9s linear infinite; }
    .recovery-progress h5 { margin: 0 0 4px; color: #172b4d; font-size: 15px; font-weight: 700; }
    .recovery-progress-caption { margin: 0; color: #64748b; font-size: 12px; line-height: 1.6; }
    .recovery-progress-track { position: relative; height: 4px; margin: 18px 0; overflow: hidden; border-radius: 10px; background: #e8edf5; }
    .recovery-progress-track::after { content: ''; position: absolute; inset: 0 auto 0 0; width: 35%; border-radius: inherit; background: #c71938; animation: recovery-slide 1.8s ease-in-out infinite; }
    .recovery-progress-stages { display: flex; flex-wrap: wrap; gap: 12px 24px; margin: 0; padding: 0; list-style: none; }
    .recovery-progress-stages li { display: flex; align-items: center; gap: 7px; color: #8a96a8; font-size: 11px; }
    .recovery-progress-stages span { display: grid; place-items: center; width: 21px; height: 21px; border: 1px solid #dce3ed; border-radius: 50%; font-size: 10px; }
    .recovery-progress-stages li.is-active { color: #b51b35; font-weight: 700; }
    .recovery-progress-stages li.is-active span { border-color: #c71938; background: #fcecef; }
    .recovery-progress-stages li.is-complete { color: #25825e; }
    .recovery-progress-stages li.is-complete span { border-color: #bfdfd1; background: #eaf6f0; }
    .recovery-progress[data-state="review"] .recovery-progress-symbol::before,
    .recovery-progress[data-state="done"] .recovery-progress-symbol::before { content: '\2713'; width: auto; height: auto; border: 0; color: #25825e; font-size: 23px; animation: none; }
    .recovery-progress[data-state="error"] .recovery-progress-symbol::before,
    .recovery-progress[data-state="stalled"] .recovery-progress-symbol::before { content: '!'; width: auto; height: auto; border: 0; font-size: 23px; font-weight: 700; animation: none; }
    .recovery-progress[data-state="review"] .recovery-progress-track::after,
    .recovery-progress[data-state="done"] .recovery-progress-track::after { width: 100%; background: #25825e; animation: none; }
    .recovery-progress[data-state="error"] .recovery-progress-track::after,
    .recovery-progress[data-state="stalled"] .recovery-progress-track::after { width: 100%; background: #b7791f; animation: none; }
    @keyframes recovery-spin { to { transform: rotate(360deg); } }
    @keyframes recovery-slide { 0% { left: -35%; } 100% { left: 100%; } }
    @media (prefers-reduced-motion: reduce) { .recovery-progress-symbol::before, .recovery-progress-track::after { animation: none; } }
    @media (max-width: 700px) {
        #razorpay-review-dialog[open] { max-height: calc(100dvh - 24px); }
        #razorpay-review-dialog .razorpay-review-header, #razorpay-review-dialog .razorpay-review-body { padding: 16px; }
        #razorpay-review-dialog .razorpay-review-footer { padding: 16px; align-items: stretch; flex-direction: column; gap: 12px; }
        #razorpay-review-dialog .razorpay-review-actions { flex-wrap: wrap; justify-content: flex-end; }
    }
    #axis-review-dialog:not([open]) { display: none !important; }
    #axis-review-dialog[open] {
        display: flex; flex-direction: column; position: fixed; inset: 0;
        width: min(1120px, calc(100vw - 32px)); height: auto;
        max-width: none; max-height: calc(100dvh - 48px); margin: auto;
        padding: 0; overflow: hidden; border: 1px solid #dce3ee;
        border-radius: 16px; background: #fff; color: #172b4d;
        box-shadow: 0 24px 80px rgba(15, 23, 42, .28);
        font-family: inherit; text-align: left;
    }
    #axis-review-dialog::backdrop { background: rgba(15, 23, 42, .6); }
    #axis-review-dialog .axis-review-header { padding: 22px 24px 18px; border-bottom: 1px solid #e5eaf2; flex-shrink: 0; }
    #axis-review-dialog .axis-review-eyebrow { margin: 0 0 6px; color: #c71938; font-size: 10px; font-weight: 800; letter-spacing: .12em; text-transform: uppercase; }
    #axis-review-dialog #axis-review-title { margin: 0; color: #10243d; font-size: 21px; line-height: 1.4; font-weight: 700; }
    #axis-review-dialog .axis-review-body { padding: 20px 24px; overflow: auto; min-height: 0; }
    #axis-review-dialog #axis-review-message { padding: 12px 14px; margin: 0 0 16px; border-radius: 8px; background: #f1f5fb; color: #405571; font-size: 13px; line-height: 1.6; overflow-wrap: anywhere; }
    #axis-review-dialog .axis-review-table { overflow: auto; max-height: 45vh; border: 1px solid #e5eaf2; border-radius: 8px; }
    #axis-review-dialog table { width: 100%; min-width: 850px; margin: 0; font-size: 12px; border-collapse: collapse; }
    #axis-review-dialog th { position: sticky; top: 0; z-index: 1; background: #f7f9fc; color: #52647d; padding: 12px; font-size: 10px; letter-spacing: .04em; text-transform: uppercase; white-space: nowrap; }
    #axis-review-dialog td { padding: 12px; border-top: 1px solid #e5eaf2; vertical-align: middle; overflow-wrap: anywhere; }
    #axis-review-dialog td:first-child { color: #087c58; font-weight: 700; }
    #axis-review-dialog th:last-child, #axis-review-dialog td:last-child { min-width: 220px; max-width: 280px; }
    #axis-review-dialog .axis-review-footer { display: flex; align-items: center; justify-content: space-between; gap: 20px; padding: 18px 24px; border-top: 1px solid #e5eaf2; background: #fafbfd; flex-shrink: 0; }
    #axis-review-dialog .axis-review-note { margin: 0; max-width: 440px; color: #64748b; font-size: 12px; line-height: 1.6; }
    #axis-review-dialog .axis-review-actions { display: flex; gap: 10px; flex-shrink: 0; }
    #axis-review-dialog button:focus-visible { outline: 3px solid #94b8f5; outline-offset: 3px; }
    #hdfc-review-dialog[open], #axis-review-dialog[open] { height: fit-content !important; min-height: 0 !important; }
    @media (max-width: 700px) {
        #axis-review-dialog[open] { max-height: calc(100dvh - 24px); }
        #axis-review-dialog .axis-review-header, #axis-review-dialog .axis-review-body { padding: 16px; }
        #axis-review-dialog .axis-review-footer { padding: 16px; align-items: stretch; flex-direction: column; gap: 12px; }
        #axis-review-dialog .axis-review-actions { flex-wrap: wrap; justify-content: flex-end; }
    }
</style>
@endsection
@section('content')
@if(session('hdfc_recovery_notice'))
    <div class="alert alert-info" role="status">{{ session('hdfc_recovery_notice') }}</div>
@endif
@can('payment_edit')
    <section class="payment-recovery" aria-labelledby="payment-recovery-title">
        <div class="payment-recovery-heading">
            <div>
                <h2 id="payment-recovery-title">Payment reconciliation</h2>
                <p>Verify gateway payments and review any missing or incomplete records.</p>
            </div>
            <span class="payment-recovery-tag"><i class="fas fa-check-circle" aria-hidden="true"></i> Review before saving</span>
        </div>
        <div class="payment-recovery-selector">
            <label for="payment-recovery-gateway">Payment gateway</label>
            <select id="payment-recovery-gateway" class="form-control" aria-controls="payment-recovery-panels">
                <option value="">Choose a gateway</option>
                <option value="hdfc">HDFC Smart Pay</option>
                <option value="razorpay">Razorpay</option>
                <option value="axis">Axis Razorpay</option>
                <option value="payu">PayU</option>
            </select>
        </div>
        <div class="payment-recovery-grid" id="payment-recovery-panels">
            <article class="payment-recovery-card" data-recovery-gateway="hdfc" aria-labelledby="hdfc-recovery-heading" hidden>
                <div class="payment-recovery-card-heading">
                    <span class="payment-recovery-icon"><i class="fas fa-university" aria-hidden="true"></i></span>
                    <div><h3 id="hdfc-recovery-heading">HDFC Smart Pay</h3><p>Gateway verification</p></div>
                </div>
                <p class="payment-recovery-description">Verify stored HDFC orders and imported report references for the selected dates, then review changes.</p>
                <form class="payment-recovery-actions" id="hdfc-check-form" method="POST" action="{{ route('admin.payments.recoverHdfc') }}">
                    @csrf
                    @include('admin.payments.recovery-date-filter', ['prefix' => 'hdfc'])
                    <button type="submit" class="btn btn-primary"><i class="fas fa-sync-alt" aria-hidden="true"></i> Check HDFC Payments Now</button>
                    <button type="button" id="hdfc-view-preview" class="btn payment-recovery-latest" aria-label="View latest HDFC check"><i class="far fa-file-alt" aria-hidden="true"></i> View latest check</button>
                </form>
            </article>
            <article class="payment-recovery-card" data-recovery-gateway="razorpay" aria-labelledby="razorpay-recovery-heading" hidden>
                <div class="payment-recovery-card-heading">
                    <span class="payment-recovery-icon"><i class="fas fa-credit-card" aria-hidden="true"></i></span>
                    <div><h3 id="razorpay-recovery-heading">Razorpay</h3><p>Gateway verification</p></div>
                </div>
                <p class="payment-recovery-description">Compare captured payments for your selected dates with application records, then review missing payments.</p>
                <form class="payment-recovery-actions" id="razorpay-check-form" method="POST" action="{{ route('admin.payments.recoverRazorpay') }}">
                    @csrf
                    @include('admin.payments.recovery-date-filter', ['prefix' => 'razorpay'])
                    <button type="submit" class="btn btn-primary"><i class="fas fa-sync-alt" aria-hidden="true"></i> Check Razorpay Payments Now</button>
                    <button type="button" id="razorpay-view-preview" class="btn payment-recovery-latest" aria-label="View latest Razorpay check"><i class="far fa-file-alt" aria-hidden="true"></i> View latest check</button>
                </form>
            </article>
            <article class="payment-recovery-card" data-recovery-gateway="axis" aria-labelledby="axis-recovery-heading" hidden>
                <div class="payment-recovery-card-heading">
                    <span class="payment-recovery-icon"><i class="fas fa-credit-card" aria-hidden="true"></i></span>
                    <div><h3 id="axis-recovery-heading">Axis Razorpay</h3><p>Gateway verification</p></div>
                </div>
                <p class="payment-recovery-description">Compare captured payments for your selected dates with application records, then review missing payments.</p>
                <form class="payment-recovery-actions" id="axis-check-form" method="POST" action="{{ route('admin.payments.recoverAxis') }}">
                    @csrf
                    @include('admin.payments.recovery-date-filter', ['prefix' => 'axis'])
                    <button type="submit" class="btn btn-primary"><i class="fas fa-sync-alt" aria-hidden="true"></i> Check Axis Payments Now</button>
                    <button type="button" id="axis-view-preview" class="btn payment-recovery-latest" aria-label="View latest Axis check"><i class="far fa-file-alt" aria-hidden="true"></i> View latest check</button>
                </form>
            </article>
            <article class="payment-recovery-card" data-recovery-gateway="payu" aria-labelledby="payu-recovery-heading" hidden>
                <div class="payment-recovery-card-heading">
                    <span class="payment-recovery-icon"><i class="fas fa-credit-card" aria-hidden="true"></i></span>
                    <div><h3 id="payu-recovery-heading">PayU</h3><p>Gateway verification</p></div>
                </div>
                <p class="payment-recovery-description">Compare captured payments for your selected dates with application records, then review missing payments.</p>
                <form class="payment-recovery-actions" id="payu-check-form" method="POST" action="{{ route('admin.payments.recoverPayu') }}">
                    @csrf
                    @include('admin.payments.recovery-date-filter', ['prefix' => 'payu'])
                    <button type="submit" class="btn btn-primary"><i class="fas fa-sync-alt" aria-hidden="true"></i> Check PayU Payments Now</button>
                    <button type="button" id="payu-view-preview" class="btn payment-recovery-latest" aria-label="View latest PayU check"><i class="far fa-file-alt" aria-hidden="true"></i> View latest check</button>
                </form>
            </article>
        </div>
        <p class="payment-recovery-footnote"><i class="fas fa-info-circle" aria-hidden="true"></i><span>Changes are saved only after you confirm the preview. HDFC missing payments require report references. Razorpay, Axis and PayU checks discover captured gateway payments automatically.</span></p>
    </section>
    <dialog id="hdfc-review-dialog" aria-labelledby="hdfc-review-title" aria-describedby="hdfc-review-message">
        <div class="hdfc-review-header">
            <p class="hdfc-review-eyebrow">HDFC</p>
            <h4 id="hdfc-review-title">Review payment changes</h4>
        </div>
        <div class="hdfc-review-body">
        <div class="recovery-progress" id="hdfc-progress" data-state="loading">
            <div class="recovery-progress-top">
                <span class="recovery-progress-symbol" aria-hidden="true"></span>
                <div><h5 id="hdfc-progress-title" role="status" aria-live="polite">Loading payment check</h5><p class="recovery-progress-caption" id="hdfc-progress-caption">Preparing your preview. Please keep this window open.</p></div>
            </div>
            <div class="recovery-progress-track" aria-hidden="true"></div>
            <ol class="recovery-progress-stages" aria-label="Payment check stages">
                <li><span aria-hidden="true">1</span>Waiting to start</li>
                <li><span aria-hidden="true">2</span>Compare payments</li>
                <li><span aria-hidden="true">3</span>Review changes</li>
                <li><span aria-hidden="true">4</span>Save confirmed changes</li>
            </ol>
        </div>
        <p id="hdfc-review-message" role="status" aria-live="polite"></p>
        <div class="hdfc-review-table">
            <table>
                <thead><tr><th><input type="checkbox" id="hdfc-select-all" aria-label="Select all payments" disabled></th><th>Action</th><th>Order ID</th><th>Member</th><th>Current status</th><th>Current amount</th><th>HDFC amount</th><th>Payment date (IST)</th><th>New status</th><th>Clubman check</th></tr></thead>
                <tbody id="hdfc-review-rows"></tbody>
            </table>
        </div>
        </div>
        <div class="hdfc-review-footer">
            <p class="hdfc-review-note">Selected payments are verified in Clubman first. Missing entries are posted to Clubman, then saved here with their Clubman reference. Member dues in this application are not updated.</p>
            <div class="hdfc-review-actions">
            <button type="button" id="hdfc-review-close" class="btn btn-secondary">Cancel / Close</button>
            <button type="button" id="hdfc-review-confirm" class="btn btn-success" disabled>Save selected payments (0)</button>
            </div>
        </div>
    </dialog>
    <dialog id="razorpay-review-dialog" aria-labelledby="razorpay-review-title" aria-describedby="razorpay-review-message">
        <div class="razorpay-review-header">
            <p class="razorpay-review-eyebrow">Razorpay</p>
            <h4 id="razorpay-review-title">Review payment changes</h4>
        </div>
        <div class="razorpay-review-body">
        <div class="recovery-progress" id="razorpay-progress" data-state="loading">
            <div class="recovery-progress-top">
                <span class="recovery-progress-symbol" aria-hidden="true"></span>
                <div><h5 id="razorpay-progress-title" role="status" aria-live="polite">Loading payment check</h5><p class="recovery-progress-caption" id="razorpay-progress-caption">Preparing your preview. Please keep this window open.</p></div>
            </div>
            <div class="recovery-progress-track" aria-hidden="true"></div>
            <ol class="recovery-progress-stages" aria-label="Payment check stages">
                <li><span aria-hidden="true">1</span>Waiting to start</li>
                <li><span aria-hidden="true">2</span>Compare payments</li>
                <li><span aria-hidden="true">3</span>Review changes</li>
                <li><span aria-hidden="true">4</span>Save confirmed changes</li>
            </ol>
        </div>
        <p id="razorpay-review-message" role="status" aria-live="polite"></p>
        <div class="razorpay-review-table">
            <table>
                <thead><tr><th><input type="checkbox" id="razorpay-select-all" aria-label="Select all payments" disabled></th><th>Action</th><th>Order ID</th><th>Member</th><th>Current status</th><th>Current amount</th><th>Razorpay amount</th><th>Payment date (IST)</th><th>New status</th><th>Clubman check</th></tr></thead>
                <tbody id="razorpay-review-rows"></tbody>
            </table>
        </div>
        </div>
        <div class="razorpay-review-footer">
            <p class="razorpay-review-note">Selected payments are verified in Clubman first. Missing entries are posted to Clubman, then saved here with their Clubman reference. Member dues in this application are not updated.</p>
            <div class="razorpay-review-actions">
            <button type="button" id="razorpay-review-close" class="btn btn-secondary">Cancel / Close</button>
            <button type="button" id="razorpay-review-confirm" class="btn btn-success" disabled>Save selected payments (0)</button>
            </div>
        </div>
    </dialog>
    <dialog id="axis-review-dialog" aria-labelledby="axis-review-title" aria-describedby="axis-review-message">
        <div class="axis-review-header">
            <p class="axis-review-eyebrow">Axis</p>
            <h4 id="axis-review-title">Review payment changes</h4>
        </div>
        <div class="axis-review-body">
        <div class="recovery-progress" id="axis-progress" data-state="loading">
            <div class="recovery-progress-top">
                <span class="recovery-progress-symbol" aria-hidden="true"></span>
                <div><h5 id="axis-progress-title" role="status" aria-live="polite">Loading payment check</h5><p class="recovery-progress-caption" id="axis-progress-caption">Preparing your preview. Please keep this window open.</p></div>
            </div>
            <div class="recovery-progress-track" aria-hidden="true"></div>
            <ol class="recovery-progress-stages" aria-label="Payment check stages">
                <li><span aria-hidden="true">1</span>Waiting to start</li>
                <li><span aria-hidden="true">2</span>Compare payments</li>
                <li><span aria-hidden="true">3</span>Review changes</li>
                <li><span aria-hidden="true">4</span>Save confirmed changes</li>
            </ol>
        </div>
        <p id="axis-review-message" role="status" aria-live="polite"></p>
        <div class="axis-review-table">
            <table>
                <thead><tr><th><input type="checkbox" id="axis-select-all" aria-label="Select all payments" disabled></th><th>Action</th><th>Order ID</th><th>Member</th><th>Current status</th><th>Current amount</th><th>Axis amount</th><th>Payment date (IST)</th><th>New status</th><th>Clubman check</th></tr></thead>
                <tbody id="axis-review-rows"></tbody>
            </table>
        </div>
        </div>
        <div class="axis-review-footer">
            <p class="axis-review-note">Selected payments are verified in Clubman first. Missing entries are posted to Clubman, then saved here with their Clubman reference. Member dues in this application are not updated.</p>
            <div class="axis-review-actions">
            <button type="button" id="axis-review-close" class="btn btn-secondary">Cancel / Close</button>
            <button type="button" id="axis-review-confirm" class="btn btn-success" disabled>Save selected payments (0)</button>
            </div>
        </div>
    </dialog>
    <dialog id="payu-review-dialog" aria-labelledby="payu-review-title" aria-describedby="payu-review-message">
        <div class="payu-review-header">
            <p class="payu-review-eyebrow">PayU</p>
            <h4 id="payu-review-title">Review payment changes</h4>
        </div>
        <div class="payu-review-body">
        <div class="recovery-progress" id="payu-progress" data-state="loading">
            <div class="recovery-progress-top">
                <span class="recovery-progress-symbol" aria-hidden="true"></span>
                <div><h5 id="payu-progress-title" role="status" aria-live="polite">Loading payment check</h5><p class="recovery-progress-caption" id="payu-progress-caption">Preparing your preview. Please keep this window open.</p></div>
            </div>
            <div class="recovery-progress-track" aria-hidden="true"></div>
            <ol class="recovery-progress-stages" aria-label="Payment check stages">
                <li><span aria-hidden="true">1</span>Waiting to start</li>
                <li><span aria-hidden="true">2</span>Compare payments</li>
                <li><span aria-hidden="true">3</span>Review changes</li>
                <li><span aria-hidden="true">4</span>Save confirmed changes</li>
            </ol>
        </div>
        <p id="payu-review-message" role="status" aria-live="polite"></p>
        <div class="payu-review-table">
            <table>
                <thead><tr><th><input type="checkbox" id="payu-select-all" aria-label="Select all payments" disabled></th><th>Action</th><th>Order ID</th><th>Member</th><th>Current status</th><th>Current amount</th><th>PayU amount</th><th>Payment date (IST)</th><th>New status</th><th>Clubman check</th></tr></thead>
                <tbody id="payu-review-rows"></tbody>
            </table>
        </div>
        </div>
        <div class="payu-review-footer">
            <p class="payu-review-note">Selected payments are verified in Clubman first. Missing entries are posted to Clubman, then saved here with their Clubman reference. Member dues in this application are not updated.</p>
            <div class="payu-review-actions">
            <button type="button" id="payu-review-close" class="btn btn-secondary">Cancel / Close</button>
            <button type="button" id="payu-review-confirm" class="btn btn-success" disabled>Save selected payments (0)</button>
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
                        @continue($value === 'hdfcstatus')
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
                        <th>Clubman Reference ID</th>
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
                                {{ $payment->clubman_unique_ref_id ?: '-' }}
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
        const gateway = document.getElementById('payment-recovery-gateway');
        if (!gateway) return;
        const panels = document.querySelectorAll('[data-recovery-gateway]');
        function showSelectedGateway() {
            panels.forEach(function (panel) {
                panel.hidden = panel.dataset.recoveryGateway !== gateway.value;
            });
        }
        gateway.addEventListener('change', showSelectedGateway);
        showSelectedGateway();
    });
    document.addEventListener('DOMContentLoaded', function () {
        const today = @json(\Carbon\Carbon::now('Asia/Kolkata')->toDateString());
        const monthStart = @json(\Carbon\Carbon::now('Asia/Kolkata')->subDays(29)->toDateString());
        document.querySelectorAll('.recovery-date-filter').forEach(function (filter) {
            const preset = filter.querySelector('select');
            const from = filter.querySelector('[name="date_from"]');
            const to = filter.querySelector('[name="date_to"]');
            function syncBounds() { to.min = from.value; from.max = to.value || today; }
            preset.addEventListener('change', function () {
                if (preset.value === 'today') from.value = to.value = today;
                if (preset.value === 'month') { from.value = monthStart; to.value = today; }
                syncBounds();
            });
            [from, to].forEach(function (input) {
                input.addEventListener('change', function () { preset.value = 'custom'; syncBounds(); });
            });
            syncBounds();
        });
    });
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('hdfc-check-form');
        if (!form) return;
        const dialog = document.getElementById('hdfc-review-dialog');
        const message = document.getElementById('hdfc-review-message');
        const rows = document.getElementById('hdfc-review-rows');
        const confirmButton = document.getElementById('hdfc-review-confirm');
        const closeButton = document.getElementById('hdfc-review-close');
        const selectAll = document.getElementById('hdfc-select-all');
        let ready = false;
        function selectedPayments() {
            return Array.from(rows.querySelectorAll('input.payment-selection:checked')).map(input => input.value);
        }
        function updateSelection() {
            const inputs = Array.from(rows.querySelectorAll('input.payment-selection'));
            const count = selectedPayments().length;
            selectAll.disabled = !ready || saving || inputs.length === 0;
            selectAll.checked = inputs.length > 0 && count === inputs.length;
            selectAll.indeterminate = count > 0 && count < inputs.length;
            confirmButton.disabled = !ready || saving || count === 0;
            confirmButton.textContent = 'Save selected payments (' + count + ')';
        }
        selectAll.addEventListener('change', function () {
            rows.querySelectorAll('input.payment-selection').forEach(input => { input.checked = selectAll.checked; });
            updateSelection();
        });
        rows.addEventListener('change', updateSelection);
        let previewId = null;
        let timer = null;
        let saving = false;
        let checking = false;
        const progress = document.getElementById('hdfc-progress');
        function setProgress(state, title, caption) {
            progress.dataset.state = state;
            document.getElementById('hdfc-progress-title').textContent = title;
            document.getElementById('hdfc-progress-caption').textContent = caption;
            const stage = {loading: 0, waiting: 0, checking: 1, stalled: 1, review: 2, saving: 3, done: 4, error: -1}[state];
            progress.querySelectorAll('li').forEach(function (item, index) {
                item.classList.toggle('is-active', index === stage);
                item.classList.toggle('is-complete', stage >= 0 && index < stage);
                if (index === stage) item.setAttribute('aria-current', 'step');
                else item.removeAttribute('aria-current');
            });
            rows.setAttribute('aria-busy', ['loading', 'waiting', 'checking', 'saving'].includes(state) ? 'true' : 'false');
        }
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
            ready = false;
            selectAll.disabled = true;
            selectAll.checked = false;
            selectAll.indeterminate = false;
            rows.replaceChildren();
            previewId = null;
            confirmButton.disabled = true;
            setProgress('loading', 'Loading payment check', 'Preparing your preview. No payment changes have been saved.');
            message.textContent = 'Loading HDFC payment preview...';
            if (!dialog.open) dialog.showModal();
        }
        async function refreshPreview() {
            if (!dialog.open || saving) return;
            try {
                const result = await request(@json(route('admin.payments.hdfcPreview')));
                ready = false;
                selectAll.disabled = true;
                rows.replaceChildren();
                confirmButton.disabled = true;
                previewId = null;
                if (result.requested) {
                    setProgress('waiting', 'Your check is queued', 'Waiting for the server to start, usually within one minute.');
                    message.textContent = result.requested
                        ? 'Waiting for the server scheduler (usually within one minute). No payment changes have been saved.'
                        : 'Checking HDFC payments. No payment changes have been saved.';
                    timer = setTimeout(refreshPreview, 3000);
                    return;
                }
                if (!result.preview_id) {
                    setProgress('error', 'No preview available', 'Close this window and start a new check.');
                    message.textContent = result.status.state === 'awaiting-confirmation'
                        ? 'The preview expired. Close this popup and run another check.'
                        : 'No pending preview. Close this popup and click Check HDFC Payments Now.';
                    return;
                }
                previewId = result.preview_id;
                result.items.forEach(function (item) {
                    const tr = document.createElement('tr');
                    const selectionCell = document.createElement('td');
                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.className = 'payment-selection';
                    checkbox.value = item.order_id;
                    checkbox.disabled = result.status.state === 'running';
                    checkbox.setAttribute('aria-label', 'Select payment ' + item.order_id);
                    selectionCell.appendChild(checkbox);
                    tr.appendChild(selectionCell);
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
                if (result.status.state === 'running') {
                    setProgress('checking', 'Comparing HDFC payments', (result.status.checked ?? 0) + ' checked  |  ' + result.items.length + ' changes found  |  ' + (result.status.errors ?? 0) + ' need attention');
                    message.textContent = 'Checking HDFC: ' + (result.status.checked ?? 0) + ' checked; '
                        + result.items.length + ' change(s) found; ' + (result.status.errors ?? 0) + ' need attention.';
                    if (result.status.current_reference) message.textContent += ' Current: ' + result.status.current_reference + '.';
                    const heartbeat = Date.parse(result.status.heartbeat_at || result.status.started_at || '');
                    if (Number.isFinite(heartbeat) && Date.now() - heartbeat > 300000) {
                        setProgress('stalled', 'The check may have stopped', 'No progress received for over five minutes. Check the server process and log.');
                        message.textContent += ' No progress for over 5 minutes. Check the server process and Laravel log; the scan may have stopped.';
                    }
                    message.textContent += ' Confirmation becomes available when the scan finishes.';
                    timer = setTimeout(refreshPreview, 3000);
                    return;
                }
                setProgress('review', result.items.length ? 'Your preview is ready' : 'Payment check complete', result.items.length ? 'Review the results below. Save only when you are ready.' : 'No verified changes are ready to save. Check any messages below.');
                const adds = result.items.filter(item => item.action === 'Add').length;
                message.textContent = result.items.length
                    ? adds + ' new payment(s), ' + (result.items.length - adds) + ' payment(s) to update. Review and confirm below. This preview expires after 30 minutes.'
                    : 'No new or updated successful payments were found. Nothing will be saved.';
                message.textContent += ' Orders checked: ' + (result.status.checked ?? 0) + '.';
                if (result.status.errors) {
                    if (!result.items.length) message.textContent = 'No payments are ready to save. Some checks could not be completed.';
                    message.textContent += ' ' + result.status.errors + ' check(s) need attention:';
                    const issues = document.createElement('ul');
                    issues.className = 'mt-2 mb-0';
                    (result.status.issues || []).forEach(function (issue) {
                        const li = document.createElement('li');
                        li.textContent = issue.reference + ': ' + issue.message;
                        issues.appendChild(li);
                    });
                    message.appendChild(issues);
                }
                ready = true;
                updateSelection();
            } catch (error) {
                setProgress('error', 'Unable to complete this step', 'See the message below for details.');
                message.textContent = error.message;
            }
        }
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (checking || saving) return;
            checking = true;
            openReview();
            try {
                await request(form.action, {date_from: form.elements.date_from.value, date_to: form.elements.date_to.value});
                await refreshPreview();
            } catch (error) { setProgress('error', 'Unable to start the check', 'See the message below for details.'); message.textContent = error.message; }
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
            if (!previewId || saving || !ready || selectedPayments().length === 0) return;
            const selected = selectedPayments();
            saving = true;
            rows.querySelectorAll('input.payment-selection').forEach(input => { input.disabled = true; });
            selectAll.disabled = true;
            setProgress('saving', 'Verifying and saving changes', 'Rechecking HDFC, verifying or posting to Clubman, then saving the Clubman reference here.');
            confirmButton.disabled = true;
            closeButton.disabled = true;
            message.textContent = 'Verifying and saving the confirmed changes. Please wait...';
            try {
                const result = await request(@json(route('admin.payments.hdfcConfirm')), {preview_id: previewId, selected: selected});
                previewId = null;
                ready = false;
                setProgress('done', 'Payment changes saved', 'Your confirmed changes have been saved. Refresh to see the updated payment list.');
                message.textContent = result.message + ' Added: ' + result.counts.inserted + '; updated: ' + result.counts.updated + '; already recorded: ' + result.counts.ignored + '.';
                closeButton.textContent = 'Close and refresh payments';
                closeButton.onclick = function () { window.location.reload(); };
            } catch (error) {
                setProgress('error', 'Unable to complete this step', 'See the message below for details.');
                message.textContent = error.message;
                confirmButton.disabled = false;
            } finally {
                saving = false;
                rows.querySelectorAll('input.payment-selection').forEach(input => { input.disabled = !ready; });
                updateSelection();
                closeButton.disabled = false;
            }
        });
    });
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('razorpay-check-form');
        if (!form) return;
        const dialog = document.getElementById('razorpay-review-dialog');
        const message = document.getElementById('razorpay-review-message');
        const rows = document.getElementById('razorpay-review-rows');
        const confirmButton = document.getElementById('razorpay-review-confirm');
        const closeButton = document.getElementById('razorpay-review-close');
        const selectAll = document.getElementById('razorpay-select-all');
        let ready = false;
        function selectedPayments() {
            return Array.from(rows.querySelectorAll('input.payment-selection:checked')).map(input => input.value);
        }
        function updateSelection() {
            const inputs = Array.from(rows.querySelectorAll('input.payment-selection'));
            const count = selectedPayments().length;
            selectAll.disabled = !ready || saving || inputs.length === 0;
            selectAll.checked = inputs.length > 0 && count === inputs.length;
            selectAll.indeterminate = count > 0 && count < inputs.length;
            confirmButton.disabled = !ready || saving || count === 0;
            confirmButton.textContent = 'Save selected payments (' + count + ')';
        }
        selectAll.addEventListener('change', function () {
            rows.querySelectorAll('input.payment-selection').forEach(input => { input.checked = selectAll.checked; });
            updateSelection();
        });
        rows.addEventListener('change', updateSelection);
        let previewId = null;
        let timer = null;
        let saving = false;
        let checking = false;
        const progress = document.getElementById('razorpay-progress');
        function setProgress(state, title, caption) {
            progress.dataset.state = state;
            document.getElementById('razorpay-progress-title').textContent = title;
            document.getElementById('razorpay-progress-caption').textContent = caption;
            const stage = {loading: 0, waiting: 0, checking: 1, stalled: 1, review: 2, saving: 3, done: 4, error: -1}[state];
            progress.querySelectorAll('li').forEach(function (item, index) {
                item.classList.toggle('is-active', index === stage);
                item.classList.toggle('is-complete', stage >= 0 && index < stage);
                if (index === stage) item.setAttribute('aria-current', 'step');
                else item.removeAttribute('aria-current');
            });
            rows.setAttribute('aria-busy', ['loading', 'waiting', 'checking', 'saving'].includes(state) ? 'true' : 'false');
        }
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
            if (!response.ok) throw new Error(result.message || 'The Razorpay check failed. Please try again.');
            return result;
        }
        function openReview() {
            clearTimeout(timer);
            ready = false;
            selectAll.disabled = true;
            selectAll.checked = false;
            selectAll.indeterminate = false;
            rows.replaceChildren();
            previewId = null;
            confirmButton.disabled = true;
            setProgress('loading', 'Loading payment check', 'Preparing your preview. No payment changes have been saved.');
            message.textContent = 'Loading Razorpay payment preview...';
            if (!dialog.open) dialog.showModal();
        }
        async function refreshPreview() {
            if (!dialog.open || saving) return;
            try {
                const result = await request(@json(route('admin.payments.razorpayPreview')));
                ready = false;
                selectAll.disabled = true;
                rows.replaceChildren();
                confirmButton.disabled = true;
                previewId = null;
                if (result.requested) {
                    setProgress('waiting', 'Your check is queued', 'Waiting for the server to start, usually within one minute.');
                    message.textContent = result.requested
                        ? 'Waiting for the server scheduler (usually within one minute). No payment changes have been saved.'
                        : 'Checking Razorpay payments. No payment changes have been saved.';
                    timer = setTimeout(refreshPreview, 3000);
                    return;
                }
                if (!result.preview_id) {
                    setProgress('error', 'No preview available', 'Close this window and start a new check.');
                    message.textContent = result.status.state === 'awaiting-confirmation'
                        ? 'The preview expired. Close this popup and run another check.'
                        : 'No pending preview. Close this popup and click Check Razorpay Payments Now.';
                    return;
                }
                previewId = result.preview_id;
                result.items.forEach(function (item) {
                    const tr = document.createElement('tr');
                    const selectionCell = document.createElement('td');
                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.className = 'payment-selection';
                    checkbox.value = item.order_id;
                    checkbox.disabled = result.status.state === 'running';
                    checkbox.setAttribute('aria-label', 'Select payment ' + item.order_id);
                    selectionCell.appendChild(checkbox);
                    tr.appendChild(selectionCell);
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
                if (result.status.state === 'running') {
                    setProgress('checking', 'Comparing Razorpay payments', (result.status.checked ?? 0) + ' checked  |  ' + result.items.length + ' changes found  |  ' + (result.status.errors ?? 0) + ' need attention');
                    message.textContent = 'Checking Razorpay: ' + (result.status.checked ?? 0) + ' checked; '
                        + result.items.length + ' change(s) found; ' + (result.status.errors ?? 0) + ' need attention.';
                    if (result.status.current_reference) message.textContent += ' Current: ' + result.status.current_reference + '.';
                    const heartbeat = Date.parse(result.status.heartbeat_at || result.status.started_at || '');
                    if (Number.isFinite(heartbeat) && Date.now() - heartbeat > 300000) {
                        setProgress('stalled', 'The check may have stopped', 'No progress received for over five minutes. Check the server process and log.');
                        message.textContent += ' No progress for over 5 minutes. Check the server process and Laravel log; the scan may have stopped.';
                    }
                    message.textContent += ' Confirmation becomes available when the scan finishes.';
                    timer = setTimeout(refreshPreview, 3000);
                    return;
                }
                setProgress('review', result.items.length ? 'Your preview is ready' : 'Payment check complete', result.items.length ? 'Review the results below. Save only when you are ready.' : 'No verified changes are ready to save. Check any messages below.');
                const adds = result.items.filter(item => item.action === 'Add').length;
                message.textContent = result.items.length
                    ? adds + ' new payment(s), ' + (result.items.length - adds) + ' payment(s) to update. Review and confirm below. This preview expires after 30 minutes.'
                    : 'No new or updated successful payments were found. Nothing will be saved.';
                message.textContent += ' Captured payments returned by Razorpay: ' + (result.status.discovered ?? 0) + '.';
                if (result.status.errors) {
                    if (!result.items.length) message.textContent = 'No payments are ready to save. Some checks could not be completed.';
                    message.textContent += ' ' + result.status.errors + ' check(s) need attention:';
                    const issues = document.createElement('ul');
                    issues.className = 'mt-2 mb-0';
                    (result.status.issues || []).forEach(function (issue) {
                        const li = document.createElement('li');
                        li.textContent = issue.reference + ': ' + issue.message;
                        issues.appendChild(li);
                    });
                    message.appendChild(issues);
                }
                ready = true;
                updateSelection();
            } catch (error) {
                setProgress('error', 'Unable to complete this step', 'See the message below for details.');
                message.textContent = error.message;
            }
        }
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (checking || saving) return;
            checking = true;
            openReview();
            try {
                await request(form.action, {date_from: form.elements.date_from.value, date_to: form.elements.date_to.value});
                await refreshPreview();
            } catch (error) { setProgress('error', 'Unable to start the check', 'See the message below for details.'); message.textContent = error.message; }
            finally { checking = false; }
        });
        document.getElementById('razorpay-view-preview').addEventListener('click', function () {
            openReview();
            refreshPreview();
        });
        closeButton.addEventListener('click', function () { if (!saving) dialog.close(); });
        dialog.addEventListener('close', function () { clearTimeout(timer); });
        dialog.addEventListener('cancel', function (event) { if (saving) event.preventDefault(); });
        confirmButton.addEventListener('click', async function () {
            if (!previewId || saving || !ready || selectedPayments().length === 0) return;
            const selected = selectedPayments();
            saving = true;
            rows.querySelectorAll('input.payment-selection').forEach(input => { input.disabled = true; });
            selectAll.disabled = true;
            setProgress('saving', 'Verifying and saving changes', 'Rechecking Razorpay, verifying or posting to Clubman, then saving the Clubman reference here.');
            confirmButton.disabled = true;
            closeButton.disabled = true;
            message.textContent = 'Verifying and saving the confirmed changes. Please wait...';
            try {
                const result = await request(@json(route('admin.payments.razorpayConfirm')), {preview_id: previewId, selected: selected});
                previewId = null;
                ready = false;
                setProgress('done', 'Payment changes saved', 'Your confirmed changes have been saved. Refresh to see the updated payment list.');
                message.textContent = result.message + ' Added: ' + result.counts.inserted + '; updated: ' + result.counts.updated + '; already recorded: ' + result.counts.ignored + '.';
                closeButton.textContent = 'Close and refresh payments';
                closeButton.onclick = function () { window.location.reload(); };
            } catch (error) {
                setProgress('error', 'Unable to complete this step', 'See the message below for details.');
                message.textContent = error.message;
                confirmButton.disabled = false;
            } finally {
                saving = false;
                rows.querySelectorAll('input.payment-selection').forEach(input => { input.disabled = !ready; });
                updateSelection();
                closeButton.disabled = false;
            }
        });
    });
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('axis-check-form');
        if (!form) return;
        const dialog = document.getElementById('axis-review-dialog');
        const message = document.getElementById('axis-review-message');
        const rows = document.getElementById('axis-review-rows');
        const confirmButton = document.getElementById('axis-review-confirm');
        const closeButton = document.getElementById('axis-review-close');
        const selectAll = document.getElementById('axis-select-all');
        let ready = false;
        function selectedPayments() {
            return Array.from(rows.querySelectorAll('input.payment-selection:checked')).map(input => input.value);
        }
        function updateSelection() {
            const inputs = Array.from(rows.querySelectorAll('input.payment-selection'));
            const count = selectedPayments().length;
            selectAll.disabled = !ready || saving || inputs.length === 0;
            selectAll.checked = inputs.length > 0 && count === inputs.length;
            selectAll.indeterminate = count > 0 && count < inputs.length;
            confirmButton.disabled = !ready || saving || count === 0;
            confirmButton.textContent = 'Save selected payments (' + count + ')';
        }
        selectAll.addEventListener('change', function () {
            rows.querySelectorAll('input.payment-selection').forEach(input => { input.checked = selectAll.checked; });
            updateSelection();
        });
        rows.addEventListener('change', updateSelection);
        let previewId = null;
        let timer = null;
        let saving = false;
        let checking = false;
        const progress = document.getElementById('axis-progress');
        function setProgress(state, title, caption) {
            progress.dataset.state = state;
            document.getElementById('axis-progress-title').textContent = title;
            document.getElementById('axis-progress-caption').textContent = caption;
            const stage = {loading: 0, waiting: 0, checking: 1, stalled: 1, review: 2, saving: 3, done: 4, error: -1}[state];
            progress.querySelectorAll('li').forEach(function (item, index) {
                item.classList.toggle('is-active', index === stage);
                item.classList.toggle('is-complete', stage >= 0 && index < stage);
                if (index === stage) item.setAttribute('aria-current', 'step');
                else item.removeAttribute('aria-current');
            });
            rows.setAttribute('aria-busy', ['loading', 'waiting', 'checking', 'saving'].includes(state) ? 'true' : 'false');
        }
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
            if (!response.ok) throw new Error(result.message || 'The Axis check failed. Please try again.');
            return result;
        }
        function openReview() {
            clearTimeout(timer);
            ready = false;
            selectAll.disabled = true;
            selectAll.checked = false;
            selectAll.indeterminate = false;
            rows.replaceChildren();
            previewId = null;
            confirmButton.disabled = true;
            setProgress('loading', 'Loading payment check', 'Preparing your preview. No payment changes have been saved.');
            message.textContent = 'Loading Axis payment preview...';
            if (!dialog.open) dialog.showModal();
        }
        async function refreshPreview() {
            if (!dialog.open || saving) return;
            try {
                const result = await request(@json(route('admin.payments.axisPreview')));
                ready = false;
                selectAll.disabled = true;
                rows.replaceChildren();
                confirmButton.disabled = true;
                previewId = null;
                if (result.requested) {
                    setProgress('waiting', 'Your check is queued', 'Waiting for the server to start, usually within one minute.');
                    message.textContent = result.requested
                        ? 'Waiting for the server scheduler (usually within one minute). No payment changes have been saved.'
                        : 'Checking Axis payments. No payment changes have been saved.';
                    timer = setTimeout(refreshPreview, 3000);
                    return;
                }
                if (!result.preview_id) {
                    setProgress('error', 'No preview available', 'Close this window and start a new check.');
                    message.textContent = result.status.state === 'awaiting-confirmation'
                        ? 'The preview expired. Close this popup and run another check.'
                        : 'No pending preview. Close this popup and click Check Axis Payments Now.';
                    return;
                }
                previewId = result.preview_id;
                result.items.forEach(function (item) {
                    const tr = document.createElement('tr');
                    const selectionCell = document.createElement('td');
                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.className = 'payment-selection';
                    checkbox.value = item.order_id;
                    checkbox.disabled = result.status.state === 'running';
                    checkbox.setAttribute('aria-label', 'Select payment ' + item.order_id);
                    selectionCell.appendChild(checkbox);
                    tr.appendChild(selectionCell);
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
                if (result.status.state === 'running') {
                    setProgress('checking', 'Comparing Axis payments', (result.status.checked ?? 0) + ' checked  |  ' + result.items.length + ' changes found  |  ' + (result.status.errors ?? 0) + ' need attention');
                    message.textContent = 'Checking Axis: ' + (result.status.checked ?? 0) + ' checked; '
                        + result.items.length + ' change(s) found; ' + (result.status.errors ?? 0) + ' need attention.';
                    if (result.status.current_reference) message.textContent += ' Current: ' + result.status.current_reference + '.';
                    const heartbeat = Date.parse(result.status.heartbeat_at || result.status.started_at || '');
                    if (Number.isFinite(heartbeat) && Date.now() - heartbeat > 300000) {
                        setProgress('stalled', 'The check may have stopped', 'No progress received for over five minutes. Check the server process and log.');
                        message.textContent += ' No progress for over 5 minutes. Check the server process and Laravel log; the scan may have stopped.';
                    }
                    message.textContent += ' Confirmation becomes available when the scan finishes.';
                    timer = setTimeout(refreshPreview, 3000);
                    return;
                }
                setProgress('review', result.items.length ? 'Your preview is ready' : 'Payment check complete', result.items.length ? 'Review the results below. Save only when you are ready.' : 'No verified changes are ready to save. Check any messages below.');
                const adds = result.items.filter(item => item.action === 'Add').length;
                message.textContent = result.items.length
                    ? adds + ' new payment(s), ' + (result.items.length - adds) + ' payment(s) to update. Review and confirm below. This preview expires after 30 minutes.'
                    : 'No new or updated successful payments were found. Nothing will be saved.';
                message.textContent += ' Captured payments returned by Axis: ' + (result.status.discovered ?? 0) + '.';
                if (result.status.errors) {
                    if (!result.items.length) message.textContent = 'No payments are ready to save. Some checks could not be completed.';
                    message.textContent += ' ' + result.status.errors + ' check(s) need attention:';
                    const issues = document.createElement('ul');
                    issues.className = 'mt-2 mb-0';
                    (result.status.issues || []).forEach(function (issue) {
                        const li = document.createElement('li');
                        li.textContent = issue.reference + ': ' + issue.message;
                        issues.appendChild(li);
                    });
                    message.appendChild(issues);
                }
                ready = true;
                updateSelection();
            } catch (error) {
                setProgress('error', 'Unable to complete this step', 'See the message below for details.');
                message.textContent = error.message;
            }
        }
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (checking || saving) return;
            checking = true;
            openReview();
            try {
                await request(form.action, {date_from: form.elements.date_from.value, date_to: form.elements.date_to.value});
                await refreshPreview();
            } catch (error) { setProgress('error', 'Unable to start the check', 'See the message below for details.'); message.textContent = error.message; }
            finally { checking = false; }
        });
        document.getElementById('axis-view-preview').addEventListener('click', function () {
            openReview();
            refreshPreview();
        });
        closeButton.addEventListener('click', function () { if (!saving) dialog.close(); });
        dialog.addEventListener('close', function () { clearTimeout(timer); });
        dialog.addEventListener('cancel', function (event) { if (saving) event.preventDefault(); });
        confirmButton.addEventListener('click', async function () {
            if (!previewId || saving || !ready || selectedPayments().length === 0) return;
            const selected = selectedPayments();
            saving = true;
            rows.querySelectorAll('input.payment-selection').forEach(input => { input.disabled = true; });
            selectAll.disabled = true;
            setProgress('saving', 'Verifying and saving changes', 'Rechecking Axis, verifying or posting to Clubman, then saving the Clubman reference here.');
            confirmButton.disabled = true;
            closeButton.disabled = true;
            message.textContent = 'Verifying and saving the confirmed changes. Please wait...';
            try {
                const result = await request(@json(route('admin.payments.axisConfirm')), {preview_id: previewId, selected: selected});
                previewId = null;
                ready = false;
                setProgress('done', 'Payment changes saved', 'Your confirmed changes have been saved. Refresh to see the updated payment list.');
                message.textContent = result.message + ' Added: ' + result.counts.inserted + '; updated: ' + result.counts.updated + '; already recorded: ' + result.counts.ignored + '.';
                closeButton.textContent = 'Close and refresh payments';
                closeButton.onclick = function () { window.location.reload(); };
            } catch (error) {
                setProgress('error', 'Unable to complete this step', 'See the message below for details.');
                message.textContent = error.message;
                confirmButton.disabled = false;
            } finally {
                saving = false;
                rows.querySelectorAll('input.payment-selection').forEach(input => { input.disabled = !ready; });
                updateSelection();
                closeButton.disabled = false;
            }
        });
    });
    document.addEventListener('DOMContentLoaded', function () {
        const form = document.getElementById('payu-check-form');
        if (!form) return;
        const dialog = document.getElementById('payu-review-dialog');
        const message = document.getElementById('payu-review-message');
        const rows = document.getElementById('payu-review-rows');
        const confirmButton = document.getElementById('payu-review-confirm');
        const closeButton = document.getElementById('payu-review-close');
        const selectAll = document.getElementById('payu-select-all');
        let ready = false;
        function selectedPayments() {
            return Array.from(rows.querySelectorAll('input.payment-selection:checked')).map(input => input.value);
        }
        function updateSelection() {
            const inputs = Array.from(rows.querySelectorAll('input.payment-selection'));
            const count = selectedPayments().length;
            selectAll.disabled = !ready || saving || inputs.length === 0;
            selectAll.checked = inputs.length > 0 && count === inputs.length;
            selectAll.indeterminate = count > 0 && count < inputs.length;
            confirmButton.disabled = !ready || saving || count === 0;
            confirmButton.textContent = 'Save selected payments (' + count + ')';
        }
        selectAll.addEventListener('change', function () {
            rows.querySelectorAll('input.payment-selection').forEach(input => { input.checked = selectAll.checked; });
            updateSelection();
        });
        rows.addEventListener('change', updateSelection);
        let previewId = null;
        let timer = null;
        let saving = false;
        let checking = false;
        const progress = document.getElementById('payu-progress');
        function setProgress(state, title, caption) {
            progress.dataset.state = state;
            document.getElementById('payu-progress-title').textContent = title;
            document.getElementById('payu-progress-caption').textContent = caption;
            const stage = {loading: 0, waiting: 0, checking: 1, stalled: 1, review: 2, saving: 3, done: 4, error: -1}[state];
            progress.querySelectorAll('li').forEach(function (item, index) {
                item.classList.toggle('is-active', index === stage);
                item.classList.toggle('is-complete', stage >= 0 && index < stage);
                if (index === stage) item.setAttribute('aria-current', 'step');
                else item.removeAttribute('aria-current');
            });
            rows.setAttribute('aria-busy', ['loading', 'waiting', 'checking', 'saving'].includes(state) ? 'true' : 'false');
        }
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
            if (!response.ok) throw new Error(result.message || 'The PayU check failed. Please try again.');
            return result;
        }
        function openReview() {
            clearTimeout(timer);
            ready = false;
            selectAll.disabled = true;
            selectAll.checked = false;
            selectAll.indeterminate = false;
            rows.replaceChildren();
            previewId = null;
            confirmButton.disabled = true;
            setProgress('loading', 'Loading payment check', 'Preparing your preview. No payment changes have been saved.');
            message.textContent = 'Loading PayU payment preview...';
            if (!dialog.open) dialog.showModal();
        }
        async function refreshPreview() {
            if (!dialog.open || saving) return;
            try {
                const result = await request(@json(route('admin.payments.payuPreview')));
                ready = false;
                selectAll.disabled = true;
                rows.replaceChildren();
                confirmButton.disabled = true;
                previewId = null;
                if (result.requested) {
                    setProgress('waiting', 'Your check is queued', 'Waiting for the server to start, usually within one minute.');
                    message.textContent = result.requested
                        ? 'Waiting for the server scheduler (usually within one minute). No payment changes have been saved.'
                        : 'Checking PayU payments. No payment changes have been saved.';
                    timer = setTimeout(refreshPreview, 3000);
                    return;
                }
                if (!result.preview_id) {
                    setProgress('error', 'No preview available', 'Close this window and start a new check.');
                    message.textContent = result.status.state === 'awaiting-confirmation'
                        ? 'The preview expired. Close this popup and run another check.'
                        : 'No pending preview. Close this popup and click Check PayU Payments Now.';
                    return;
                }
                previewId = result.preview_id;
                result.items.forEach(function (item) {
                    const tr = document.createElement('tr');
                    const selectionCell = document.createElement('td');
                    const checkbox = document.createElement('input');
                    checkbox.type = 'checkbox';
                    checkbox.className = 'payment-selection';
                    checkbox.value = item.order_id;
                    checkbox.disabled = result.status.state === 'running';
                    checkbox.setAttribute('aria-label', 'Select payment ' + item.order_id);
                    selectionCell.appendChild(checkbox);
                    tr.appendChild(selectionCell);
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
                if (result.status.state === 'running') {
                    setProgress('checking', 'Comparing PayU payments', (result.status.checked ?? 0) + ' checked  |  ' + result.items.length + ' changes found  |  ' + (result.status.errors ?? 0) + ' need attention');
                    message.textContent = 'Checking PayU: ' + (result.status.checked ?? 0) + ' checked; '
                        + result.items.length + ' change(s) found; ' + (result.status.errors ?? 0) + ' need attention.';
                    if (result.status.current_reference) message.textContent += ' Current: ' + result.status.current_reference + '.';
                    const heartbeat = Date.parse(result.status.heartbeat_at || result.status.started_at || '');
                    if (Number.isFinite(heartbeat) && Date.now() - heartbeat > 300000) {
                        setProgress('stalled', 'The check may have stopped', 'No progress received for over five minutes. Check the server process and log.');
                        message.textContent += ' No progress for over 5 minutes. Check the server process and Laravel log; the scan may have stopped.';
                    }
                    message.textContent += ' Confirmation becomes available when the scan finishes.';
                    timer = setTimeout(refreshPreview, 3000);
                    return;
                }
                setProgress('review', result.items.length ? 'Your preview is ready' : 'Payment check complete', result.items.length ? 'Review the results below. Save only when you are ready.' : 'No verified changes are ready to save. Check any messages below.');
                const adds = result.items.filter(item => item.action === 'Add').length;
                message.textContent = result.items.length
                    ? adds + ' new payment(s), ' + (result.items.length - adds) + ' payment(s) to update. Review and confirm below. This preview expires after 30 minutes.'
                    : 'No new or updated successful payments were found. Nothing will be saved.';
                message.textContent += ' Captured payments returned by PayU: ' + (result.status.discovered ?? 0) + '.';
                if (result.status.errors) {
                    if (!result.items.length) message.textContent = 'No payments are ready to save. Some checks could not be completed.';
                    message.textContent += ' ' + result.status.errors + ' check(s) need attention:';
                    const issues = document.createElement('ul');
                    issues.className = 'mt-2 mb-0';
                    (result.status.issues || []).forEach(function (issue) {
                        const li = document.createElement('li');
                        li.textContent = issue.reference + ': ' + issue.message;
                        issues.appendChild(li);
                    });
                    message.appendChild(issues);
                }
                ready = true;
                updateSelection();
            } catch (error) {
                setProgress('error', 'Unable to complete this step', 'See the message below for details.');
                message.textContent = error.message;
            }
        }
        form.addEventListener('submit', async function (event) {
            event.preventDefault();
            if (checking || saving) return;
            checking = true;
            openReview();
            try {
                await request(form.action, {date_from: form.elements.date_from.value, date_to: form.elements.date_to.value});
                await refreshPreview();
            } catch (error) { setProgress('error', 'Unable to start the check', 'See the message below for details.'); message.textContent = error.message; }
            finally { checking = false; }
        });
        document.getElementById('payu-view-preview').addEventListener('click', function () {
            openReview();
            refreshPreview();
        });
        closeButton.addEventListener('click', function () { if (!saving) dialog.close(); });
        dialog.addEventListener('close', function () { clearTimeout(timer); });
        dialog.addEventListener('cancel', function (event) { if (saving) event.preventDefault(); });
        confirmButton.addEventListener('click', async function () {
            if (!previewId || saving || !ready || selectedPayments().length === 0) return;
            const selected = selectedPayments();
            saving = true;
            rows.querySelectorAll('input.payment-selection').forEach(input => { input.disabled = true; });
            selectAll.disabled = true;
            setProgress('saving', 'Verifying and saving changes', 'Rechecking PayU, verifying or posting to Clubman, then saving the Clubman reference here.');
            confirmButton.disabled = true;
            closeButton.disabled = true;
            message.textContent = 'Verifying and saving the confirmed changes. Please wait...';
            try {
                const result = await request(@json(route('admin.payments.payuConfirm')), {preview_id: previewId, selected: selected});
                previewId = null;
                ready = false;
                setProgress('done', 'Payment changes saved', 'Your confirmed changes have been saved. Refresh to see the updated payment list.');
                message.textContent = result.message + ' Added: ' + result.counts.inserted + '; updated: ' + result.counts.updated + '; already recorded: ' + result.counts.ignored + '.';
                closeButton.textContent = 'Close and refresh payments';
                closeButton.onclick = function () { window.location.reload(); };
            } catch (error) {
                setProgress('error', 'Unable to complete this step', 'See the message below for details.');
                message.textContent = error.message;
                confirmButton.disabled = false;
            } finally {
                saving = false;
                rows.querySelectorAll('input.payment-selection').forEach(input => { input.disabled = !ready; });
                updateSelection();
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
