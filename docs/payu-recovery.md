# PayU payment reconciliation

Normal web and mobile PayU success callbacks also confirm Clubman before saving local success. A pending web order still exists before checkout. Successful confirmation saves the payment with its Clubman reference in the same database write. An uncertain or failed Clubman confirmation leaves web payments pending and returns a retryable pending-confirmation response to mobile without inserting a successful record. A lost Clubman posting response triggers a voucher read-back, so an existing reference can be reused without reposting. The application binds its own PayU callback handler; no vendor files are changed.

Admin → Payments → Payment reconciliation now includes **PayU**. Select the IST date range, click **Check PayU Payments Now**, review the preview and Clubman results, select payments, then save. The existing Laravel scheduler must run every minute. No payment writes occur during a check.

The scan uses PayU's authenticated `get_Transaction_Details` API, one day at a time with pagination, and verifies every candidate using `verify_payment`. It also checks pending, failed and invalid local PayU orders in the selected range. Partial/malformed responses, repeated pagination references and failed checks appear as issues; they must not be treated as a complete reconciliation.

Only captured successful payments qualify. The merchant transaction ID, PayU reference, amount, timestamp and member mapping are checked. Website orders with legacy serialized gateway/body data and mobile orders with JSON data are supported. New records require PayU `udf1` matching a local membership code (`user_code`, as sent by mobile) or user ID (as sent by website checkout). Ambiguous matches are rejected. Existing records can supply their stored member association, but conflicting PayU metadata is rejected. Missing member metadata requires manual review; no matching by name, email or amount is attempted. Successful records are ignored.

Confirmation rechecks the gateway and rejects changed previews. Clubman is checked using the PayU `mihpayid` as voucher/instrument number. Existing entries reuse their reference; explicit absence permits posting; an uncertain result blocks saving. A nonblank Clubman `UniqueRefId` is required before the local successful payment is inserted/updated with `clubman_unique_ref_id`, `clubman_status` and `clubman_checked_at`. If the local write fails after Clubman succeeds, retry checks Clubman again. Local dues and emails are not changed.

`paid_at` uses PayU `addedon` in Asia/Kolkata, which is the gateway transaction timestamp, not settlement time. Existing `created_at` values are retained. Preview expiry is 30 minutes.

Configuration uses the existing merchant key/salt and mode from `payu.gateways`. `PAYU_RECOVERY_GATEWAY` defaults to `PAYU_DEFAULT_GATEWAY` (`money`); set it to `biz` if that is the account accepting payments. A scan covers one merchant account. Clubman voucher lookup, posting and token configuration must also be present. Existing payment date and Clubman reference migrations are required. Rebuild configuration cache when deploying configuration changes.

Manual preview: `php artisan payments:recover-payu --preview --from=2026-12-01 --to=2026-12-18`. `--order=MERCHANT_TXN_ID` checks a single transaction. `--dry-run` verifies without publishing an admin preview. Optional CSV files in `storage/app/payu-recovery` require `order_id,amount,member_code,paid_at`; report data cannot override authenticated member metadata or the gateway timestamp.

API references: [PayU transaction listing](https://docs.payu.in/reference/get_transaction_details_api), [PayU verification](https://docs.payu.in/reference/verify_payment_api).
