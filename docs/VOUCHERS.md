# Vouchers

The vouchers module issues single-use codes that give one period of a package. Staff open it at `/vouchers`.

## Generating batches

`VoucherService::generate` creates a `VoucherBatch` and its vouchers in one transaction.

- The package must be unarchived and `live` or `hidden`. The batch stores the package's price and currency at the time of generation.
- The creator is the signed-in staff member of the active account.
- Codes are made with `random_int`. The random part leaves out `0`, `O`, `1`, `I` and `L`. `numericOnly` uses the digits `2` to `9`.
- `length` is the number of random characters. An optional prefix of up to 8 letters or digits goes in front, and the whole code is at most 32 characters.
- Codes are stored in uppercase and are unique within an account.
- An optional expiry applies to every voucher in the batch. The console reads it in the workspace timezone.

## Redeeming

`VoucherService::redeem($code, $subscriber, $router, $macAddress)` runs for the active account and returns the subscriber who received service.

1. The code is uppercased and stripped of spaces, and its row is locked.
2. Unknown, used, expired and void codes are refused. So are vouchers whose package is archived, switched off or unavailable on `$router`.
3. Without a subscriber, a new hotspot subscriber is created on `$router` with a username that uses the captive portal's prefix. With a subscriber, that subscriber must be active and of a type the package supports.
4. The voucher is marked redeemed and `SubscriberService::renew` extends service with reason `voucher` and the voucher as its source.
5. `VoucherRedeemed` is dispatched after the transaction commits.

A valid MAC address is kept on the voucher for reference. It does not bind the subscriber to that device.

Every refusal is a `ValidationException` with a message on the `code` key. Callers should rate limit redemption attempts.

## Staff pages

| Route | Permission |
| --- | --- |
| `vouchers.index`, `vouchers.codes`, `vouchers.batches.show`, `vouchers.show` | `vouchers.view` |
| `vouchers.create`, `vouchers.store`, `vouchers.lookup`, `vouchers.batches.print` | `vouchers.manage` |
| `vouchers.destroy`, `vouchers.batches.destroy` | `vouchers.manage` and `reconfirm` |
| `vouchers.sms.send`, `vouchers.sms.resend` | `vouchers.manage` and `messages.send` |

Only users with `vouchers.manage` see full codes. Others see a placeholder. Code lookup is a POST request, so codes stay out of URLs. Audit entries and logs never contain codes. Redeemed value totals need `revenue.view`.

Unused vouchers can be deleted. A batch can be deleted while none of its vouchers has been redeemed.

`vouchers.batches.print` is a print-ready page with a card for each unused voucher in the batch, using the workspace branding.

## SMS

Staff can send an unused code to any phone number and resend it later. The message goes through `Messenger::send` with the `voucher_issued` event and no subscriber. Its dedupe key is `voucher-sms:{voucher id}:{uuid}`, which links the history to the voucher. The text comes from `config/vouchers.php`, because the messaging template for `voucher_issued` describes a redemption.

## Expiry

`vouchers:expire` queues `ExpireVouchers` on the `default` queue for each account with lapsed vouchers. Redemption and the console treat a voucher past its expiry as expired even before that job runs.

## Settings

| Variable | Default | Purpose |
| --- | --- | --- |
| `VOUCHERS_MAX_BATCH_SIZE` | `500` | Largest batch |
| `VOUCHERS_MIN_CODE_LENGTH` | `6` | Fewest random characters |
| `VOUCHERS_EXPIRY_ENABLED` | `true` | Run the expiry schedule |
| `VOUCHERS_EXPIRY_CRON` | `*/5 * * * *` | When the expiry schedule runs |
| `VOUCHERS_SMS_PER_MINUTE` | `20` | SMS sends per staff member per minute |

## Audit actions

`voucher_batch.created`, `voucher_batch.deleted`, `voucher.redeemed`, `voucher.deleted`, `voucher.expired`, `voucher.sms_sent`, `voucher.sms_resent`.
