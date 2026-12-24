# Conflux API Payment for Magento 2

## Payment results and refunds in 1.0.5

- Direct and Hosted returns check the store, current checkout session and order reference. Only a matched capture and paid invoice allow checkout success. During a challenge or a delayed response, complete the original verification and check the status again without placing a new order.
- Grant payment query, transaction list and `/api/v1/refund/query` access for both methods. Configure HTTPS payment and refund notifications at `/conflux/notify/index/` and retain this destination when refunding through Conflux. The module never initiates a gateway refund.
- Verified successful refunds create offline credit memos keyed by the gateway refund ID. Partial credits use amount-only adjustments. A final full refund credits remaining item quantities and offsets earlier adjustments. Review item, tax and inventory allocations separately. Manual credit memos, rebuilt orders, unrepresentable currency conversions and missing captures require review.
- Run the default Magento cron group. Every five minutes each enabled store and method scans a page of 50 refunds applied for within the last seven days, resuming pagination on later runs. Review historical credits in that window before enabling. Reconcile older missed events, disabled methods and exceptions separately. Monitor non-200 responses, `Review Conflux refund` and `refund scan deferred` warnings.

[简体中文](README.zh_CN.md)

Conflux API Payment for Magento 2 provides two payment methods for Magento checkout:

- **Conflux Credit Card** (`conflux_direct`)
- **Conflux Hosted Checkout** (`conflux_checkout`)

The module creates Conflux payment requests from Magento orders, redirects customers when required, and handles Conflux payment notifications to update Magento order status.

## Direct checkout upgrade and reconciliation

- Pause checkout for the upgrade. Run `setup:upgrade`, redeploy static assets, clear caches and refresh open checkouts. A one-way data patch removes legacy card numbers, CVVs and expiration fields from cart and order payment JSON in batches. It preserves masked numbers. Review backups, external systems and logs separately. Resolve invalid JSON containing legacy card fields before rerunning the upgrade.
- Direct requires same-origin HTTPS. The order request contains only brand, last four digits, an attempt identifier and device metadata for the payment. After placement, POST the card fields, identifier and Magento form key to `conflux/direct/start`. Update custom storefronts accordingly. The merchant server still handles card data. Disable request body recording in proxies, APM and application logs. Browser time zones retain minute offsets.
- Both methods commit an attempt marker before contacting Conflux. Repeated starts only check payment status. Review the merchant order and Flow before retrying an uncertain payment. Never reset the marker to force another charge.
- Grant both methods access to `/api/v1/query` and `/api/v1/transaction/list`. Before booking, callbacks, polling and expiry checks review refunds, inquiries, disputes and warnings. A definitively failed refund is ignored. Incomplete or unavailable history defers booking for review. History is paged by time window and adds at least three calls per full check. Verify rate limits and webhook timeouts before deployment.

## Requirements

- PHP `^8.1`
- Magento framework `^103.0`
- Magento 2 modules:
  - `Magento_Backend`
  - `Magento_Checkout`
  - `Magento_Config`
  - `Magento_Directory`
  - `Magento_Payment`
  - `Magento_Sales`
  - `Magento_Store`

## Installation

Install the module with Composer:

```bash
composer require confluxapi/magento2-payment
bin/magento module:enable Conflux_Payment
bin/magento setup:upgrade
bin/magento cache:flush
```

If your Magento instance is running in production mode, also run:

```bash
bin/magento setup:di:compile
bin/magento setup:static-content:deploy
```

## Upgrade

If the module was installed with Composer, upgrade it with:

```bash
composer update confluxapi/magento2-payment
bin/magento setup:upgrade
bin/magento cache:flush
```

To upgrade to a specific version, use:

```bash
composer require confluxapi/magento2-payment:1.0.1
bin/magento setup:upgrade
bin/magento cache:flush
```

If your Magento instance is running in production mode, also run:

```bash
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
```

If the module was installed manually under `app/code/Conflux/Payment`, replace the module files with the new release files, then run:

```bash
bin/magento setup:upgrade
bin/magento cache:flush
```

## Manual Installation

If the package is not available from Packagist yet, place the module under:

```text
app/code/Conflux/Payment
```

Then enable it:

```bash
bin/magento module:enable Conflux_Payment
bin/magento setup:upgrade
bin/magento cache:flush
```

## Uninstall

To disable the module without removing the package, run:

```bash
bin/magento module:disable Conflux_Payment
bin/magento setup:upgrade
bin/magento cache:flush
```

If the module was installed with Composer and you want to remove it completely, run:

```bash
bin/magento module:disable Conflux_Payment
composer remove confluxapi/magento2-payment
bin/magento setup:upgrade
bin/magento cache:flush
```

If your Magento instance is running in production mode, also run:

```bash
bin/magento setup:di:compile
bin/magento setup:static-content:deploy -f
```

If the module was installed manually, disable it first, then delete:

```text
app/code/Conflux/Payment
```

## Configuration

In Magento Admin, go to:

```text
Stores > Configuration > Sales > Payment Methods
```

Configure one or both payment methods.

### Conflux Credit Card

Configuration group:

```text
Conflux Credit Card
```

Method code:

```text
conflux_direct
```

Available fields:

- **Enabled**: Enable or disable the direct credit card payment method.
- **Title**: Payment method title shown at checkout.
- **Payment Icons**: Optional multi-select list of payment method icons shown next to the payment method title at checkout, including card brands, wallets, and local payment methods.
- **New Order Status**: Initial Magento order status after order placement.
- **API Base URL**: Full Conflux API endpoint provided by Conflux.
- **App ID**: Conflux API application ID.
- **App Secret**: Conflux API secret. This value is stored encrypted by Magento.
- **Merchant Number**: Conflux merchant number.
- **Gateway Number**: Conflux gateway number.
- **Payment from Applicable Countries**: Allow all countries or only selected countries.
- **Payment from Specific Countries**: Country allowlist when specific countries are enabled.
- **Minimum Order Total**: Minimum order total allowed for this payment method.
- **Maximum Order Total**: Maximum order total allowed for this payment method.
- **Sort Order**: Display order in checkout.

### Conflux Hosted Checkout

Configuration group:

```text
Conflux Hosted Checkout
```

Method code:

```text
conflux_checkout
```

Available fields:

- **Enabled**: Enable or disable the hosted checkout payment method.
- **Title**: Payment method title shown at checkout.
- **Payment Icons**: Optional multi-select list of payment method icons shown next to the payment method title at checkout, including card brands, wallets, and local payment methods.
- **New Order Status**: Initial Magento order status after order placement.
- **API Base URL**: Full Conflux API endpoint provided by Conflux.
- **App ID**: Conflux API application ID.
- **App Secret**: Conflux API secret. This value is stored encrypted by Magento.
- **Merchant Number**: Conflux merchant number.
- **Gateway Number**: Conflux gateway number.
- **Checkout Expires In Seconds**: Hosted checkout expiration time. The module enforces a range from `7200` to `86400` seconds.
- **Payment from Applicable Countries**: Allow all countries or only selected countries.
- **Payment from Specific Countries**: Country allowlist when specific countries are enabled.
- **Minimum Order Total**: Minimum order total allowed for this payment method.
- **Maximum Order Total**: Maximum order total allowed for this payment method.
- **Sort Order**: Display order in checkout.

## Conflux URLs

The module sends these URLs to Conflux when creating payments.

### Notification URL

```text
https://your-domain.com/conflux/notify/index
```

Send payment and refund notifications to this address by POST.

### Payment return URL

```text
https://your-domain.com/conflux/checkout/status/ref/{order_id}/
```

Direct and Hosted returns, including cancellations of new Hosted sessions, use this URL. Magento checks the original checkout session and server-side payment status before showing success, failure or a pending message. Preserve the order reference in the return path.

## Payment Notification Handling

The controller accepts `PAYMENT` and `REFUND`. It reads the Magento increment ID `mch_order_no` and transaction details from signed `data_raw`.

- A verified payment is recorded once per Flow with a paid invoice. Late success on a cancelled order adds a private review note and leaves the order cancelled.
- If a signed success notification arrives before the payment response saves a Flow, the plugin looks up the pending original order using its store, payment method and merchant order number. It requires a matching `SUCCESS`, Flow, order number, amount and currency. A later checkout response reloads the order under lock and preserves any completed capture.
- A failure notification triggers a payment lookup before cancellation. The payment must be confirmed failed, the payment history must be clear and Magento must allow cancellation.
- Invalid JSON, unknown orders, invalid payment methods, or invalid signatures return an error HTTP response.

## Scheduled payment reconciliation

Keep the Magento Cron `default` group running. Check `cron_schedule` for the job `conflux_reconcile_payments`. Every five minutes it checks pending Conflux orders that are at least five minutes old and less than 24 hours old. Each run checks up to 50 orders and stops starting new lookups after 30 seconds. The next run resumes the batch.

The job queries Conflux by `mch_order_no` (including leading zeros), even if the payment response was lost. It never charges the customer again. It requires `SUCCESS`, a valid Flow, and matching order number, amount and currency. An existing Flow must match. For a missing Flow the plugin records the recovered Flow, capture, paid invoice and order note in one transaction. Successful expiry lookups use the same checks.

Other polling results leave the order and its expiry timer unchanged. Check the logs for lookup errors or conflicts. Missing-Flow orders with duplicate order numbers across stores, existing transactions, fulfillment activity or linked replacements need manual review. The scheduled job does not scan orders aged 24 hours or more.

## Confirming Conflux payments on rebuilt orders

Use this action for a canceled original and a pending replacement linked by Magento in both directions. Both orders must have the same store, totals and currencies, including base values. Order number suffixes alone are insufficient.

1. Grant the operator order view access and **Confirm Conflux Payment on Rebuilt Orders** under Sales order actions. Sign in again after role changes.
2. Open **Sales → Orders → rebuilt order → Payment Information**. Check the original Conflux Flow and click **Verify Conflux Payment**. If the original has no saved Flow, enter it from the Conflux dashboard.
3. Check both order numbers, the Flow, amount and currency. For Square replacements, independently verify in Square that there is no payment, authorization or pending attempt before selecting the checkbox. The plugin cannot query Square. Stop if uncertain.
4. Click **Confirm Conflux Payment** within five minutes. Only the latest preview in an admin session is valid. Confirmation consumes it and repeats the gateway checks.

The plugin uses the original store and payment method to query the Flow and page through refunds, inquiries, chargebacks and warnings since order creation. Failed refunds are ignored. Any other refund, risk event, incomplete history or timeout requires review. Prior payment activity, invoices, shipments, conflicting links and additional replacements also block confirmation.

The original stays canceled. The replacement uses the original Conflux method and retains an audit of the previous method and operator. Verify one paid invoice, one capture with the original Flow, full payment and zero due. This action neither charges the customer again nor initiates shipment. Check Mabang separately for actual receipt.

## Testing

Use the sandbox API base URL first.

Recommended test flow:

1. Enable one payment method in Magento Admin.
2. Configure `API Base URL`, `App ID`, `App Secret`, `Merchant Number`, and `Gateway Number`.
3. Clear Magento cache.
4. Place a frontend order using the enabled Conflux payment method.
5. Confirm the customer is redirected or payment is started correctly.
6. Trigger a Conflux payment notification.
7. Confirm the Magento order moves to `processing` after a successful payment.

Useful Magento commands:

```bash
bin/magento module:status Conflux_Payment
bin/magento cache:flush
bin/magento setup:upgrade
```

## Troubleshooting

### Payment method is not shown at checkout

Check:

- The payment method is enabled in Magento Admin.
- Magento cache has been flushed.
- The order country is allowed by the payment method country settings.
- The order total is within the configured minimum and maximum order total range.

### API credentials error

Confirm these fields are configured for the selected payment method:

- App ID
- App Secret
- Merchant Number
- Gateway Number

Also confirm the configured API base URL matches the credentials:

- Sandbox API base URL
- Production API base URL

### Notification does not update the order

Check:

- Conflux can access `https://your-domain.com/conflux/notify/index`.
- The notification uses `POST`.
- `data.mch_order_no` matches the Magento order increment ID.
- The order payment method is `conflux_direct` or `conflux_checkout`.
- The notification signature is generated with the matching App Secret.

## Package Name

```text
confluxapi/magento2-payment
```

## Module Name

```text
Conflux_Payment
```

## License

MIT
