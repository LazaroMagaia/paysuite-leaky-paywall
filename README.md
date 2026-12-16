# Leaky Paywall – PaySuite

Adds [PaySuite](https://paysuite.tech) (M-Pesa, e-Mola and card payments) as a payment gateway for [Leaky Paywall](https://leakypaywall.com/). Built for Mozambican publishers who charge in MZN.

- **Version:** 0.3.0
- **Requires PHP:** 7.4+
- **Requires:** WordPress with the Leaky Paywall plugin installed and active
- **Payment model:** one-time payments (no automatic recurring billing)
- **Currency:** MZN only

## How it works

1. The visitor picks a subscription level and selects **PaySuite** on the Leaky Paywall subscribe form.
2. On submit, the plugin creates (or reuses) a PaySuite contact for the subscriber's email and creates a payment through the PaySuite API.
3. The visitor is redirected to the secure PaySuite checkout, where they choose M-Pesa, e-Mola or card.
4. When the payment is confirmed, PaySuite calls the plugin's webhook. Only then is the subscriber activated, so unpaid or abandoned checkouts never grant access.
5. The plugin creates or updates the subscriber in Leaky Paywall, sets the expiry date and records an `lp_transaction` so the payment shows up in the Leaky Paywall dashboard, Insights and Transactions screens.

Renewals work the same way: the subscriber pays again. If their access is still valid, the new period is added to the end of the current one instead of starting from today.

## Installation

1. Copy the plugin folder to `wp-content/plugins/leaky-paywall-paysuite/`.
2. Activate **Leaky Paywall – PaySuite** in **Plugins**.
3. Go to **Leaky Paywall > Settings > Payments**, tick **PaySuite** under *Payment Gateways* and save.
4. Fill in the PaySuite settings that appear (see below) and save again.
5. Make sure your subscription levels are priced in **MZN**.

On activation (and on upgrade) the plugin creates a small table, `{prefix}lpps_contacts`, that caches PaySuite contact IDs by email.

## Configuration

| Setting | Where | Description |
|---|---|---|
| API token | Settings > Payments, or `PAYSUITE_TOKEN` in `wp-config.php` | Your PaySuite API bearer token. |
| Webhook secret | Settings > Payments, or `PAYSUITE_WEBHOOK_SECRET` in `wp-config.php` | Secret used to verify webhook signatures. |
| Webhook URL | Shown in settings (read-only) | `https://your-site.example/?listener=paysuite` |

Constants defined in `wp-config.php` take priority over the values saved in the settings screen. Keeping secrets in `wp-config.php` is recommended:

```php
define( 'PAYSUITE_TOKEN', 'your-api-token' );
define( 'PAYSUITE_WEBHOOK_SECRET', 'your-webhook-secret' );
```

The webhook URL is sent with every payment. If your PaySuite dashboard asks for a global webhook URL, set it to the same address.

## Limits and rules

- Only **MZN** is accepted. Other currencies are rejected before a payment is created.
- Amount must be between **10 and 1,000,000 MZN** (PaySuite limits).
- Payment references look like `LP{level_id}x{random}` and are limited to 50 characters. Webhooks for references that do not start with `LP` are ignored.
- Levels without a valid duration (length and unit) get access with no expiry, and a warning is written to the log.

## Webhook security and reliability

- **Signature check:** every request must carry an `X-Signature` header equal to the HMAC-SHA256 of the raw request body using your webhook secret. Missing or invalid signatures return `401`.
- **Idempotency:** a payment that was already processed returns `{"received": true, "duplicate": true}` and changes nothing.
- **Atomic lock per reference:** simultaneous webhooks for the same payment cannot activate a subscriber twice. A competing request gets `409`, so PaySuite retries. Locks older than 60 seconds are treated as abandoned.
- **Amount and currency check:** the order must be in MZN and the paid amount must be present and equal to the order amount. Otherwise the webhook returns `422` and the subscriber is not activated. PaySuite webhooks carry no currency field; if one is sent, it must be MZN.
- **Failed, cancelled or expired payments** are recorded on the order and never touch the subscriber. A payment that was already marked as paid is never downgraded.

## Transactions and reports

For each confirmed payment the plugin creates an `lp_transaction` post. Leaky Paywall's dashboard and Insights read these posts directly, and require at least:

- `_price` greater than 0
- `_status` set to anything except `incomplete` (the plugin sets `paid`)
- `_is_recurring` empty or `0` to be counted under **Paid Subscribers** (the plugin sets `0`)

Only one transaction is created per payment reference.

To adjust or add transaction meta fields without editing the plugin, use the filter:

```php
add_filter( 'lpps_transaction_meta', function ( $meta, $order, $user_id ) {
	$meta['_some_key'] = 'some value';
	return $meta;
}, 10, 3 );
```

## Hooks

| Hook | Type | Arguments | Description |
|---|---|---|---|
| `leaky_paywall_paysuite_signup` | action | `$user_id` | Fired after a subscriber is activated from a confirmed payment. |
| `leaky_paywall_paysuite_transaction_created` | action | `$txn_id, $user_id, $order` | Fired after the `lp_transaction` post is created. |
| `lpps_transaction_meta` | filter | `$meta, $order, $user_id` | Modify the meta saved on the transaction. |

## Debugging

When `WP_DEBUG` is enabled, the plugin writes messages prefixed with `[PaySuite]` to the PHP error log: received webhooks, failed payments, contact lookup errors and activation problems.

Common issues:

| Symptom | Likely cause |
|---|---|
| "PaySuite is not configured" | API token missing in settings and in `wp-config.php`. |
| Webhook returns `401` | Webhook secret is empty or does not match the one in PaySuite. |
| Subscriber is not activated after paying | Webhook URL not reachable from PaySuite, or a signature mismatch. Check the log. |
| Dashboard shows MT0.00 and 0 paid subscribers | The transaction is missing `_status`, or `_is_recurring` is not empty or `0`. |
| PaySuite does not appear on the form | It is not ticked under *Payment Gateways* in Leaky Paywall settings. |

## Uninstalling

Deactivating the plugin does not remove data. The contacts table (`{prefix}lpps_contacts`) and the `lpps_order_*` options are left in the database so existing orders and transactions remain intact.

## License

Add your license here.# paysuite-leaky-paywall