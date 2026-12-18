# Payment Gateway Manager

An InvoiceShelf 3 module that connects Mercado Pago Checkout Pro by company and reconciles Yape payment notifications delivered by an authenticated n8n workflow. Requires PHP 8.4+ and InvoiceShelf 3.0.0-alpha.17 or a compatible later 3.x version with Module API 1.4+.

## Install or update

Download the module package `PaymentGatewayManager.zip` from the project's GitHub Releases. It contains the `PaymentGatewayManager/` directory and requires no frontend build or dependency installation on the server.

Run from the InvoiceShelf root, assuming the ZIP is in `/tmp` and the application runs as `www-data`:

```bash
sudo -u www-data -- mkdir -p Modules
sudo -u www-data -- unzip -o /tmp/PaymentGatewayManager.zip -d Modules
sudo -u www-data -- php artisan install:module PaymentGatewayManager 1.3.0
```

The install command applies the pending migrations. Back up the database before updating a production instance.

## Configure the receiver

1. In **Administration → Settings → Payment Gateway Manager**, generate a receiver token.
2. Put that token in the n8n HTTP Request node as an `Authorization: Bearer …` header.
3. Save the token and enable the receiver. Saldar stores only its SHA-256 hash.
4. Point n8n to the **Saldar payment-notice URL** shown on this page:
   `/api/v1/payment-gateway-manager/yape/notifications`.
5. Configure the n8n webhook to answer the Android forwarder with HTTP 200 and JSON `{"status":"accepted","event_id":"<original Android event_id>"}` only after Saldar has returned a successful response. If Saldar is unavailable, let the n8n execution fail so the Android outbox retries the same event.

The separate **n8n webhook URL** field is only for the settings page's connection test. It is not the payment-notice receiver.

The payment-notice receiver is bound to one company. Set **Yape receiving company ID** in the module settings to the company whose phone sends the notices. Requests to the payment-notice endpoint return HTTP 503 until this setting is configured. Only invoices for that company are eligible for automatic reconciliation.

## Reconciliation behavior

Saldar stores each Yape notice in its own database before acknowledging it. The Android `event_id` is the unique idempotency key; retrying the same event cannot create a second payment. The three-digit code is stored only as a keyed digest, never as plain text.

The payer's code and the phone notification can arrive in either order:

- If the code arrives first, the checkout stores its digest and waits. When n8n later forwards the notice, Saldar matches and records the payment.
- If the notice arrives first, Saldar stores it. When the payer enters the code, the checkout matches the stored notice and records the payment.
- The checkout polls Saldar's saved status and updates itself without a reload. A reload restores the waiting or paid state from Saldar.
- Matching requires the exact PEN amount, code, and checkout time window. Equal amounts alone never select an invoice. If multiple checkouts or notices match, Saldar holds them for review instead of choosing one.
- A payment is recorded only while the linked invoice remains unpaid for the exact checkout amount. A changed or partially paid invoice requires review.

The durable inbox is in Saldar's database so event storage and payment recording share the same transactional system. A second SQLite database in n8n would introduce another source of truth and a synchronization failure mode, so this module does not require SQLite.

## Receiver API

`POST /api/v1/payment-gateway-manager/yape/notifications`

Headers:

```text
Authorization: Bearer <receiver token>
Content-Type: application/json
```

Body after n8n parses a Yape notification:

```json
{
  "event_id": "8c9bebf7-1d80-49ada-9319-c6d7328d51be",
  "occurred_at": "2026-12-07T18:28:32.004Z",
  "amount_minor": 10,
  "currency": "PEN",
  "payment_code": "047"
}
```

`amount_minor` is the amount in céntimos (`S/ 0.10` is `10`). Keep the payment code as a string to preserve leading zeroes. On successful durable receipt, Saldar responds with HTTP 202 and the original `event_id`. An identical retry is acknowledged; an event ID reused with different data returns HTTP 409. Unmatched notices remain stored until a checkout supplies the matching code.

Configure the n8n workflow not to save execution data containing parsed payment codes. The module never stores notification text or the raw payment code.

## Invoice checkout and QR

With the host email integration installed, configure `YAPE_EMAIL_PILOT_COMPANY_ID` for the company. Invoice emails include a private Yape checkout link when the invoice is in PEN, has a positive balance, and is sent only to the saved customer address or the configured pilot recipient, with no CC/BCC. The company's uploaded Yape QR is displayed; checkout is unavailable if no company QR is configured.

Checkout links expire after 24 hours for a new code submission. A code already submitted before expiry can continue waiting for a delayed phone notification. Older `/yape/demo/…` links remain routable during rollout; newly generated links use `/yape/…`.

The receiver relies on the configured Android notification forwarder and n8n workflow; it is not a direct Yape/BCP bank API. Keep the receiver token private and restrict the Android app to the Yape notification source.

## Company payment gateways

Open **Company Settings → Payment gateways** as the owner. The menu and provider settings require ownership of the active company. The legacy global n8n page remains available from the installed module’s configuration action. Upgrade the package and apply the module migrations in a staging environment before production. This package does not activate a receiver or live Mercado Pago by default.

### Yape and Plin through Android and n8n

1. Generate the company receiver token in **Payment gateways**, copy it into an n8n credential, then activate the receiver. The token is displayed once. Use a separate receiving configuration per company; never route multiple merchants through the same webhook credential.
2. The Android forwarder posts to n8n. Keep its existing device authentication. Check the configured device and allowed **receiving** app, reject test/non-payment/ambiguous notices, and normalize the event before sending it to the company's Saldar webhook. The payload from Android is not itself a payment event accepted by the new Saldar endpoint.
3. Send the company-specific URL a JSON POST with `Authorization: Bearer <company receiver token>`:

```json
{
  "provider": "yape",
  "event_id": "8c9bebf7-1d80-49ada-9319-c6d7328d51be",
  "occurred_at": "2026-12-12T19:00:00Z",
  "amount_minor": 6000,
  "currency": "PEN",
  "payment_code": "047"
}
```

For a verified Plin receiving notification use `"provider":"plin"`, omit `payment_code` and optionally pass `operation_reference`. Configure and verify the parser using genuine examples from the merchant's receiving bank/device before relying on it. The payer's wallet or a shared QR does not identify the receiving app. Do not infer a payment from arbitrary text; do not forward notification text, personal identifiers, or images to this endpoint. Configure n8n to avoid storing sensitive execution payloads. Return `{"status":"accepted","event_id":"<original Android event_id>"}` with HTTP 200 to Android only after Saldar's durable 202 acknowledgment for that ID; a successful delivery is not payment confirmation.

With the receiving QR set in the company's profile, owners can generate a private Yape link from a sent PEN invoice, then copy/share it. Newly generated company links are bound to the configured QR; replacing or removing that QR does not silently redirect an already-issued link. Check the QR belongs to the merchant before sending it to customers. Existing pilot links are unchanged. Yape matches the code, amount and time for the same company. Plin notices are deduplicated and listed for a human to review; they are not automatically linked to an invoice or marked as paid. No live device/bank notification is required by the tests, and a simulated event must not be submitted to a live receiver.

### Mercado Pago via OAuth

<img src="resources/images/mercado-pago.png" width="140" alt="Mercado Pago">

Logo from [Mercado Pago's official brand resources](https://www.mercadopago.com.mx/mp/logo-oficial).

Use one **Checkout Pro / Orders API** integration belonging to Saldar. Keep the provider credentials out of the frontend and Git. Set the following **server-only** variables and regenerate the normal Laravel config cache if used:

```dotenv
MERCADO_PAGO_CLIENT_ID=
MERCADO_PAGO_CLIENT_SECRET=
MERCADO_PAGO_REDIRECT_URI=https://your-saldar.example/payment-gateways/mercado-pago/callback
MERCADO_PAGO_WEBHOOK_SECRET=
MERCADO_PAGO_LIVE=false
MERCADO_PAGO_PKCE=false
```

Register the exact HTTPS callback URL in Mercado Pago, and configure **Order (Mercado Pago)** webhooks on the same application to `https://your-saldar.example/api/v1/payment-gateway-manager/mercado-pago/notifications`. Use the webhook signing secret from that app; turn on PKCE here only when enabled in its provider settings. Confirm provider eligibility before live multi-merchant rollout. The owner then clicks **Connect Mercado Pago**, signs in on Mercado Pago's site and authorizes their own account. The server exchanges the authorization code and stores encrypted tokens for the company. The owner uses their existing Mercado Pago account and does not register a separate application or configure webhooks.

If the sandbox OAuth response omits `live_mode`, set `MERCADO_PAGO_SANDBOX_SELLER_ID` to the numeric **User ID** of the seller listed under **Test accounts** in Mercado Pago Developers. Only that seller can connect without `live_mode`, and only when the server requests a test token. An explicit production mode or a malformed mode is always rejected in sandbox. Production requires an explicit production mode.

If Orders rejects the OAuth test token with `invalid_credentials`, the [Orders API reference](https://www.mercadopago.com.pe/developers/es/reference/online-payments/checkout-pro/create-order/post) specifies standard credentials **belonging to a test user** for that sandbox flow. On isolated staging, keep `MERCADO_PAGO_LIVE=false`, set `MERCADO_PAGO_SANDBOX_ORDERS_OAUTH=true`, and set `MERCADO_PAGO_SANDBOX_SELLER_ID` to the official test seller's User ID. Disconnect and reauthorize that test seller. The module omits `test_token` at exchange and refresh, requires the matching seller ID before storing or using the token, accepts only sandbox order IDs and keeps settlement disabled. If the Orders API rejects the payer email for this sandbox flow, use the official test buyer email ending in `@testuser.com` on the invoice customer record.

To isolate checkout and webhook testing from delegated OAuth on staging, keep `MERCADO_PAGO_LIVE=false` and set `MERCADO_PAGO_SANDBOX_DIRECT_ORDERS=true`. Set `MERCADO_PAGO_SANDBOX_ACCESS_TOKEN` to the same app's **Test** access token, `MERCADO_PAGO_SANDBOX_CONTROL_ORDER_ID` to an accredited `ORDTST` order paid using that token, `MERCADO_PAGO_SANDBOX_ORDERS_APP_ID` to the control order’s `integration_data.application_id` for the sandbox app, and `MERCADO_PAGO_SANDBOX_SELLER_ID` to the official test seller linked to the demo company. Before creating a new order, the module checks that the same token can read that control order and verifies the seller, application and currency. Keep the token in server configuration. Use a fresh demo invoice for this test. Passing this path verifies Orders checkout and reconciliation, independently of delegated OAuth checkout.

For a separate delegated OAuth pilot with classic Checkout Pro, use a **Preferences** integration on staging. Keep `MERCADO_PAGO_LIVE=false`, set `MERCADO_PAGO_SANDBOX_PREFERENCES=true`, pin the official test seller via `MERCADO_PAGO_SANDBOX_SELLER_ID`, and reconnect that seller using this integration's OAuth credentials before testing. In the provider's **Test** webhook configuration subscribe to **Payments** at the same module notifications URL and use that webhook signing secret. Use an unlinked demo invoice and open the returned `init_point`. Only an approved, matching payment with explicit `live_mode=false` can verify the sandbox checkout. Preferences mode takes precedence over the Orders sandbox options. It cannot book an invoice payment, and it does not change production checkout behavior.

Generate the link from a sent, unpaid PEN invoice with a valid customer email. New checkouts use Orders, with an idempotency key tied to the checkout reference. Signed order notifications trigger a provider lookup using the original merchant's token. Previously generated Preferences links retain their existing payment notification handler.

Start with an isolated staging instance, apply the module migrations and set `MERCADO_PAGO_LIVE=false`. Give each demo company its own Mercado Pago test seller and authorize each separately. Open the Orders checkout in a private browser window signed out of Mercado Pago, use a valid customer email, and follow the [official card test instructions](https://www.mercadopago.com.pe/developers/es/docs/checkout-pro-orders/integration-test/test-purchase-with-card?scope=prod). No buyer account or specific email domain is required. Use the webhook URL under **Prueba**. An accredited sandbox order with matching merchant, invoice reference, currency and amount sets the checkout to `test_verified`; it does not write a payment or change the invoice balance. Replaying the webhook must preserve that result. Production records the payment once and flags reversals for review. Confirm provider eligibility and reconnect the merchants with production authorization before enabling real payments.

### Orders polling

After applying module migrations, set `MERCADO_PAGO_POLL_ORDERS=true` and run the host's Laravel scheduler. It schedules `php artisan pgm:mercado-pago-poll-orders` every minute. The same command can be run manually with the flag enabled. Each run checks up to five pending Orders in the configured mode, through one day after checkout expiry. Each attempt backs off from one minute up to one hour. Preferences and completed checkouts are excluded.

Polling reads the persisted order ID and uses the same verification and settlement as the signed webhook. By default, the sandbox result is `test_verified` with no invoice payment. Keep the webhook enabled for prompt updates and reversal notifications.

To record sandbox Orders as demo invoice payments, set `MERCADO_PAGO_SANDBOX_ORDERS_ACCOUNTING_COMPANY_ID` to the exact ID of a fictional company on the isolated test instance. Leave it unset to keep sandbox Orders verification-only. With live mode off, approved and verified Orders for that company can create a local payment using the **Mercado Pago (prueba)** method. A verified checkout may be processed by a signed webhook replay or by polling within its normal time window. The invoice must still have the matching outstanding balance. This setting applies only to sandbox Orders.
