# Payment Gateway Manager

An InvoiceShelf 3 module that reconciles Yape payment notifications delivered by an authenticated n8n workflow. Requires PHP 8.4+ and InvoiceShelf 3.0.0-alpha.17 or a compatible later 3.x version with Module API 1.4+.

## Install or update

Download the module package `PaymentGatewayManager.zip` from the project's GitHub Releases. It contains the `PaymentGatewayManager/` directory and requires no frontend build or dependency installation on the server.

Run from the InvoiceShelf root, assuming the ZIP is in `/tmp` and the application runs as `www-data`:

```bash
sudo -u www-data -- mkdir -p Modules
sudo -u www-data -- unzip -o /tmp/PaymentGatewayManager.zip -d Modules
sudo -u www-data -- php artisan install:module PaymentGatewayManager 1.2.0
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
