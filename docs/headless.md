# JKoPay Headless Integration

## Checkout payment method

Set the YS CART checkout payment method to:

```text
ys_ec_jkopay
```

The gateway is registered by this plugin through YS CART provider hooks. Do not add JKoPay classes back into YS CART core.

## Callback

JKoPay notifications should be sent to:

```text
/wp-json/ys-ecommerce-headless/v1/payment/jkopay/callback
```

The callback route validates provider payloads and updates the YS CART order through the payment lifecycle. It is not a storefront route.
Do not call it from browser UI.

## Payment confirmation

The JKoPay Entry request sends this route as `confirm_url`:

```text
/wp-json/ys-ecommerce-headless/v1/payment/jkopay/confirm
```

JKoPay calls it after the shopper enters the passcode and before it charges. The route only reads the order and returns `{"valid": true}` or `{"valid": false}`; it never changes the order. It is not a storefront route. Do not call it from browser UI.

## Admin test route

Authenticated YS CART admins can test credentials through:

```text
/wp-json/ys-ecommerce-headless/v1/admin/jkopay/test-connection
```

The route requires an authenticated admin request and a valid nonce.
It is not a storefront route and should not be bundled into public customer UI.

When the settings are complete, the response also includes `confirm_check` (`ok`, `reason`, `http_status`, `url`, `message`). The site posts a nonexistent number to its own `confirm_url` (the same URL and filter as the Entry request) and expects HTTP 200 with `{"valid": false}`. `ok: false` is a warning for the admin; the route changes no setting and does not turn off `confirm_url`. `reason` is one of `ok`, `disabled`, `invalid_url`, `not_https`, `local_address`, `unreachable`, `ip_allowlist`, `redirect`, `http_status`, `unexpected_reply`, `answered_payable` or `exception`.

## Security notes

- Keep all credentials in the YS CART admin settings page.
- Do not expose platform credentials to the browser.
- Treat provider callback requests as untrusted until signature validation succeeds.
- Keep status/reconciler lookups provider-scoped to JKoPay identifiers.
