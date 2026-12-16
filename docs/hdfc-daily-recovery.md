# Daily HDFC payment recovery

## What the job does

Runs daily at **02:00 Asia/Kolkata**. Uses the existing HDFC Smart Pay/Juspay credentials to verify orders server to server. Daily and manual checks only prepare a preview; payment inserts/updates require explicit admin confirmation.

- Checks local HDFC SMART Pay pending/failed/invalid orders from the last 30 days.
- Also checks merchant order IDs supplied by CSV reports in `storage/app/hdfc-recovery`.
- Ignores successful records, without changing their dates, amounts or status.
- Updates an existing pending record instead of inserting a duplicate.
- Inserts a missing record only when HDFC confirms CHARGED and its member metadata identifies exactly one local member.
- Validates merchant, order, member, currency and any available expected amount.
- Stores actual payment time in `paid_at`. For new records, `created_at` is also set to the payment time. Existing creation timestamps remain intact.
- The admin payment list displays `paid_at` when available, instead of the time recovery ran.
- Reports missing/invalid member data, date or amount instead of guessing.

This is a payment-record recovery job. It does **not** resend money to Clubman, credit local dues, send emails or alter the browser callback. Recovered payments must be checked against those ledgers separately; automatically replaying their side effects could duplicate a credit already applied outside this application.

## Clubman check in the preview

After an HDFC payment passes preview validation, recovery makes a read-only request to the existing Clubman `MemberTransactionMonthly/POST` endpoint for that member and the payment month. The popup includes a **Clubman check** column:

- **Found in Clubman**: one exact merchant order ID match in `VoucherNo` or `InstrumentNo`, with the same amount and no conflicting returned member/status data.
- **Not found in returned transactions**: no exact match in usable payment-month records. This is not proof that the payment is absent from all of Clubman; a later posting may be in another month.
- **Unable to verify**: connection/authentication error, missing reference/amount fields, a partial response, conflicting amount, cancelled entry or duplicate reference.

Only HDFC-verified Add/Update candidates are checked. Successful application records are still ignored. No Clubman payment is posted, no existing `clubman_status` is changed, and no additional payment-database write happens before confirmation. The lookup result is informational, with its check timestamp stored in the temporary preview. Confirmation still validates the actual HDFC payment details; a changed informational Clubman result alone does not block saving an application record.

Configuration defaults reuse the endpoint from the existing member API:

```dotenv
CLUBMAN_PAYMENT_LOOKUP_URL=https://ccfcmemberdata.in/Api/MemberTransactionMonthly/POST
CLUBMAN_PAYMENT_LOOKUP_MONTH_FORMAT=F-Y
```

`F-Y` sends a month such as `December-2026`. Confirm the month format and response field names against your Clubman installation. Reference/amount mappings are in `config/services.php` under `payment_lookup_reference_fields` and `payment_lookup_amount_fields`; matching ignores field-name case and underscores. Existing Clubman token generation/refresh, timeout and TLS settings are reused. Unknown response formats produce **Unable to verify**, rather than guessing from the member, date and amount alone. Run `php artisan config:clear` or rebuild the production config cache after deployment/configuration changes. Live response field compatibility has not been verified in this local implementation.

## Deployment steps

Both reconciliation cards include Today, Last 30 days and Custom date controls, using inclusive IST calendar dates. HDFC scans incomplete local records created during the selected period and excludes verified preview payment dates outside that period. Completely missing HDFC records still need report references. The selected dates are passed to the scheduler; View latest check reopens the existing preview. CLI checks can specify both `--from=2026-12-01 --to=2026-12-16`.

The admin **Payment details** page includes **Check HDFC Payments Now** for users with `payment_edit` permission. Clicking it opens a popup and requests a preview on the next scheduler tick (usually within one minute). The popup polls for completion and shows each proposed Add/Update, member, merchant order ID, current status/amount, HDFC amount, original payment date and proposed Successful status. **View latest check** reopens an existing preview without requesting another check.

Click **Confirm and save changes** to apply the displayed records. Closing the popup writes no payments. Server-cached previews expire after 30 minutes and cannot be applied twice. Confirmation uses only server-held order data, checks for changes in the local record, fetches fresh HDFC status and rejects changed payment details. All displayed changes are applied in one database transaction; a validation failure rolls them all back. A payment already completed by a callback is skipped. Daily checks also prepare previews and never automatically insert/update payment records. A new check replaces the previous preview.

The same server cron setup below is required for both the button and the daily run. A button request waits for up to one day; if it remains waiting, check the scheduler. All web and scheduler processes must use the same persistent cache store (not `array`). If a process crashes, its running marker/lock expires after one day; investigate the failure before requesting another run. No queue worker is required.

1. Deploy the code.
2. Run `php artisan migrate --force` through the normal deployment process to add the nullable `paid_at` column.
3. Confirm existing HDFC/Juspay credentials point to the intended environment. No new gateway secret is required.
4. Run `php artisan config:clear` or rebuild your production configuration cache.
5. Preview without database writes:

   ```sh
   php artisan payments:recover-hdfc --dry-run
   ```

   This still contacts HDFC, but does not change records or send anything to Clubman.

6. Prepare a preview once manually, then open **View latest check** in admin and confirm:

   ```sh
   php artisan payments:recover-hdfc --preview
   ```

7. Ensure Laravel's scheduler runs every minute. Linux cron example:

   ```cron
   * * * * * cd /PATH/TO/APPLICATION && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
   ```

   Use your server's actual application path and PHP executable. On Windows, Task Scheduler can run `php artisan schedule:run` every minute with the application directory as its working directory. The scheduler invokes the recovery job at 02:00 IST. Log and cache directories must be writable. Use a shared lock-capable cache store if running on multiple application servers.

## Payments completely missing from the application

The installed SDK can check a known merchant order ID; its list-all-orders method is disabled. Consequently a cron job cannot discover an unknown order by itself. To recover completely missing records, supply the merchant order IDs from an HDFC transaction report or arrange a documented transaction-report/listing API with HDFC. No automatic report download has been configured.

CSV inbox format (example values only):

```csv
order_id,amount,member_code,paid_at
order_EXAMPLE,1186.76,D077,2026-12-10T08:34:09+05:30
```

The ID must be the **merchant order ID**, not an RRN, UTR or bank reference. Preserve it as text when exporting; spreadsheet rounding can damage long numeric IDs. The supplied date must be the payment completion date from HDFC, not settlement date or report generation date. Convert exported reports to these column names before ingestion.

Place CSV files in `storage/app/hdfc-recovery`, or run:

```sh
php artisan payments:recover-hdfc --report=/secure/path/report.csv --dry-run
php artisan payments:recover-hdfc --report=/secure/path/report.csv --preview
```

Reports remain in place so failed rows can be retried; successful orders are ignored on subsequent runs. Keep the directory outside the public web directory and archive processed reports periodically. API verification remains mandatory, even when importing a report.

Without a report, payment time is taken only from HDFC's `payment_gateway_response.created` field for a CHARGED order. This is the gateway response timestamp. If HDFC omits it, the job requires a report completion timestamp; it never substitutes order creation time or today's date. Explicit report completion dates take precedence. ISO 8601 timezone offsets are recommended; unzoned report times use the configured report timezone.

Optional environment settings:

```dotenv
HDFC_RECOVERY_LOOKBACK_DAYS=30
HDFC_RECOVERY_REPORT_TIMEZONE=Asia/Kolkata
# HDFC_RECOVERY_REPORT_DIRECTORY=/secure/path/hdfc-reports
```

Other commands:

```sh
php artisan payments:recover-hdfc --days=90 --dry-run
php artisan payments:recover-hdfc --order=order_EXAMPLE --dry-run
```

The explicit order option checks only that order. Normal/report runs also scan local incomplete records. Commands without `--dry-run` stage a preview for admin confirmation, even if `--preview` is omitted. `--dry-run` prints results only and does not replace the admin preview. Errors return a nonzero exit code and individual order failures are logged as `HDFC daily recovery failed`. Failed checks are excluded from the preview and shown as an error count. Successful records are deliberately ignored; this job does not repair historical successful records showing zero amount.

## References

The [Juspay order-status documentation](https://juspay.io/in/docs/api-reference/docs/express-checkout/order-status-api) describes CHARGED status and gateway response timestamps. `date_created` is an order creation timestamp and is not used as a payment completion date.
