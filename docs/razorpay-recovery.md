# Razorpay payment recovery

Normal web and mobile Razorpay success confirmation now verifies the captured payment, checks Clubman by payment voucher, and posts only when Clubman explicitly reports it missing. The successful application payment is saved afterwards with `clubman_status=success`, `clubman_unique_ref_id` and `clubman_checked_at`. Web order creation still saves a pending record before checkout. If Clubman is unavailable or returns no reference, success is not saved locally; retry confirmation or use recovery after checking Clubman. If Clubman succeeds but the local write fails, the next confirmation reuses the voucher reference. The voucher lookup endpoint and token must be configured for normal payments too.

Admin Payment details includes **Check Razorpay Payments Now** and **View latest check**, available with `payment_edit` permission. The existing every-minute Laravel scheduler prepares a preview on the next tick. Review the proposed changes, then choose **Confirm and save changes**. Closing the popup saves no payment changes.

Razorpay previews include row checkboxes, initially unchecked. Select one or more payments, or use the header checkbox to select all, then click **Save selected payments**. Only selected server-held preview entries are reverified and saved. Unselected entries remain available through View latest check with a new preview ID; the previous ID cannot be replayed. Selection and confirmation are disabled while the scan is running.

Each gateway card has Today, Last 30 days and Custom dates. Dates include both endpoints in Asia/Kolkata; future or reversed ranges are rejected. Selected dates are stored with the scheduler request. Razorpay discovery uses payment creation timestamps within the selected period. Local incomplete candidates are selected by creation date, with verified preview payment dates also checked against an explicitly selected range. Optional reports remain available. For CLI use, add `--from=2026-12-01 --to=2026-12-16`; both dates are required together. Changing the controls does not change an existing preview; request a new check to use the new dates.

The check uses the existing `services.razorpay.key` and `secret` credentials. It fetches all Razorpay payments from the last 30 days using fixed from/to timestamps and pages of 100, processes captured payment IDs, and also scans incomplete application records. Both website order IDs and mobile payment IDs are supported. Missing local records can now be discovered without CSV files. AXIS uses separate credentials and is excluded. Synthetic mobile failure references require a real order/payment reference in the stored response or a report; recovery never guesses by amount or member alone.

Only one captured, unrefunded INR payment matching its authenticated order amount qualifies. Member metadata and any stored/reported expected amount are validated. Existing successful records are ignored; conflicting/deleted/duplicate references require manual review. Amounts remain stored in paise and display in rupees. For each Add/Update candidate, Clubman lookup uses `GET https://ccfcmemberdata.in/api/Payment?voucherno=PAYMENT_ID` with the existing token and one refresh attempt after HTTP 401/403. Configure a different endpoint with `CLUBMAN_PAYMENT_VOUCHER_LOOKUP_URL`. Found requires successful status, exact voucher/member/amount and a nonblank UniqueRefId, which is shown in the preview message. Only explicit absence responses produce Not found; errors, ambiguous responses and mismatches produce Unable to verify. The preview lookup is read-only. Confirmation now rechecks each selected payment in Clubman. Found payments reuse the verified UniqueRefId; explicit Not found payments are posted through ClubmanPaymentPosting using the Razorpay payment ID as both VoucherNo and InstrumentNo. Unknown results block confirmation. A nonblank UniqueRefId is required before the local payment is written with clubman_status=success, clubman_unique_ref_id and clubman_checked_at. Local dues and emails are not changed. Clear/rebuild the configuration cache after deployment.

Razorpay's `created_at` is the **payment creation timestamp**, not capture completion time. This is used for `paid_at` when no report is provided; the popup explains this. A report's payment completion timestamp overrides it. Existing creation timestamps remain unchanged; newly recovered records use this payment date.

Optional reports can supply references outside the default scan or completion timestamps. Place a CSV in `storage/app/razorpay-recovery`, using a known Razorpay order or payment ID:

```csv
order_id,amount,member_code,paid_at
order_EXAMPLE,1186.76,D077,2026-12-10T08:34:09+05:30
```

Amounts in CSV are rupees. Member identification must also be available in authenticated order/payment notes. Website notes use a numeric `udf1` user ID and `udf2` member code. Mobile notes may use the membership code in `udf1`, `udf2` and `user_id`. Recovery normalizes both formats and rejects conflicting IDs/codes across the order and payment. Report data alone cannot assign a missing payment to a member.

```sh
php artisan payments:recover-razorpay --dry-run
php artisan payments:recover-razorpay --preview
php artisan payments:recover-razorpay --order=order_EXAMPLE --dry-run
php artisan payments:recover-razorpay --report=/secure/path/report.csv --preview
```

No command saves payments directly. Preview cache expires after 30 minutes and confirmation cannot be replayed. Confirmation fetches fresh authenticated payment data and applies the batch atomically after checking local records have not changed. Web and scheduler must share a persistent lock-capable cache store. No queue worker is required. No automatic daily Razorpay run is enabled.

Optional settings: `RAZORPAY_RECOVERY_LOOKBACK_DAYS`, `RAZORPAY_RECOVERY_REPORT_DIRECTORY`, `RAZORPAY_RECOVERY_REPORT_TIMEZONE` (default `Asia/Kolkata`). Clear/rebuild the production config and route caches after deployment using the existing deployment process. The `paid_at` migration from HDFC recovery must already be applied.

API reference: https://github.com/razorpay/razorpay-php/blob/master/documents/payment.md

The popup reports the captured payment count and individual failed references with reasons (up to 100). Missing/ambiguous member notes, unsupported payments without orders, conflicts and API errors are visible for manual review rather than silently treated as no missing payments. Discovery uses the configured Razorpay account and mode; it cannot see another account's payments.

Clubman is an external system: a successful Clubman posting cannot be rolled back if a later local write or another selected row fails. Local changes roll back atomically, the preview remains available, and a retry first performs the voucher lookup again to reuse an existing receipt. A timeout or missing reference stops the save; verify Clubman before retrying. This does not provide an atomic transaction spanning both systems. Only selected admin-confirmed Razorpay recovery is changed; preview/dry-run commands still never post to Clubman.
