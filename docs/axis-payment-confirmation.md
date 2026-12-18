# Axis payment confirmation

Normal Axis checkout still inserts a pending order before opening the gateway. Its callback verifies the Razorpay signature against the stored Axis order, checks the authenticated order amount/currency and captured payment/member metadata, then confirms Clubman using the Razorpay payment ID as voucher and instrument number.

Clubman lookup must find an existing matching voucher with a reference or explicitly report absence before posting. A lost posting response triggers a voucher read-back. Unknown results block success; there is no blind repost.

After Clubman returns its reference, the application saves `status=successful`, `clubman_status=success`, `clubman_unique_ref_id` and `clubman_checked_at`, then updates member dues within the same database transaction. Repeated callbacks reuse the reference and do not update dues or send the receipt twice. Clubman failures leave the pending record unchanged and show a pending confirmation message. Existing successful payments are not downgraded by invalid callbacks.

Deploy `PaymentController.php`, `ClubmanPaymentPosting.php` and the new `AxisPaymentConfirmation.php` service together. Existing nullable Clubman reference columns and Clubman voucher lookup/posting configuration are required. No new migration is needed. This change does not automatically repair earlier payments.
