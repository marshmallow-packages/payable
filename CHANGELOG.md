# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

-   **MultiSafepay:** reading an order was only asked again after a network
    error. When the API itself answered a valid request with a 5xx (a plain
    text `Gateway Timeout`) or with `401 Unauthorized - Client info:
    ERR_OTHER`, the webhook or return failed with a 500. Those answers are
    now asked once more too; other API errors still fail right away.

## [4.3.2] - 2026-11-03

### Fixed

-   **MultiSafepay:** a webhook fetched the order twice: once for the status
    and once more for the timestamps, consumer details and payment type. The
    second call occasionally came back `Unauthorized - Client info: ERR_OTHER`
    and turned a webhook whose status was already stored into a 500. The
    order from the status call is now reused, so a webhook makes one call.
-   **MultiSafepay:** the SDK was left to discover its own HTTP client, which
    waited out PHP's `default_socket_timeout` (60s) whenever the API stalled
    and then failed the webhook with `Idle timeout reached`. The provider now
    passes a Guzzle client (5s connect, 20s total) and asks once more when
    reading an order hits a network error.

## [4.3.1] - 2026-09-17

### Fixed

-   **Buckaroo:** the webhook handler started with a leftover `dd()`, so
    every push dumped and died before the payment status was read. It also
    compared a request field Buckaroo never sends (`id`) with the payment;
    the push carries the transaction key (`Transaction.Key` for a JSON push,
    `brq_transactions` for a form push), which is now what is verified when
    present. Status 891 (cancelled by merchant) was listed under 890 and fell
    through to "unknown status"; it now maps to canceled.

## [4.3.0] - 2026-09-16

### Added

-   **Payable snapshot:** a payable can override `getPayableSnapshot(): ?array`
    to describe what a payment for it covers (lines, amounts, parties). The
    provider freezes it onto the new payment as `payable_snapshot` in
    `preparePayment()` / `prepareCustomPayment()`, before the provider is
    contacted, so a webhook can build the order from what was actually paid
    for rather than from a payable that may have changed since. The `Payable`
    trait ships a default returning `null`, which stores nothing; the column
    (`payments.payable_snapshot`, json, nullable) is added by a new package
    migration — run `php artisan migrate`.

## [4.2.3] - 2026-09-14

### Fixed

-   **Worldline:** a return visit more than three hours after the hosted
    checkout was created no longer throws. Worldline keeps a hosted checkout
    for three hours (`hostedCheckoutSpecificInput.sessionTimeout`); after
    that the status endpoint answers 404, which the SDK raises as a
    `ReferenceException`, so a consumer or link-preview crawler revisiting
    the return URL got a 500. The provider now keeps the stored status, paid
    amount, timestamps and consumer details (the webhook has delivered the
    final status by then) and redirects to the matching confirmation page.
    The hosted checkout is also read once per status update instead of
    twice.

## [4.2.2] - 2026-09-14

### Fixed

-   **Mollie:** a 0% VAT line is now sent with `vatRate: "0.00"` instead of
    `"0"`. The SDK's payload factory reads fields with a truthiness check
    (`Factory::get()`), so the falsy `"0"` was silently dropped while the
    line's `vatAmount` of `"0.00"` survived, and Mollie rejected every such
    payment with a 422: "The 'vatRate' field is missing, but the 'vatAmount'
    field is present". Any checkout with a 0% line (intra-EU reverse charge,
    exempt goods) failed. Rates now always use Mollie's documented two-decimal
    shape (`formatVatRate()`).
-   **Mollie:** the timestamp getters (`getExpiresAt()`, `getCanceledAt()`,
    `getFailedAt()`, `getPaidAt()`) now read the field null-safely and return
    null when Mollie did not send it. Mollie drops `expiresAt` once a payment
    has expired (`expiredAt` replaces it, and is now preferred), and for a
    legacy `ord_` order the status is a raw stdClass, so every webhook for an
    expired legacy order threw `Undefined property: stdClass::$expiresAt`
    and was retried by Mollie indefinitely.
-   Restored the null guard on `payable.actions.before_redirect_to_confirmation_page`
    in `Provider::handleReturnNotification()`. The config key has no default in
    `config/payable.php`, so apps that never set it were calling
    `class_exists(null)` on every payment return - deprecated on PHP 8.1+ and a
    TypeError on PHP 9.
-   Restored the User-Agent fallback in the MultiSafePay provider.
    `request()->header('User-Agent')` is null when there is no request header,
    for example a payment started from a queued job or a console command.

Both guards were dropped by bc92e51 ("restore hotfix branch from production
vendor folder", July 2025), the same commit that reverted the paid-in-full
guard on `Payment::isPaid()` and the `parsePaymentItemPayload()` hook call.

## [4.1.2] - 2026-08-31

### Fixed

-   **Mollie:** restored the `parsePaymentItemPayload()` hook call in
    `Mollie::createOrder()`. The same July 2025 "restore hotfix branch from
    production vendor folder" commit that reverted the paid-in-full guard also
    dropped this call, introduced in August 2024. Line items are built with
    `vatAmount = discount_vat_amount * quantity`, which rounds per unit and
    then multiplies; Mollie derives VAT from the line total and rejects the
    difference with a 422 `The 'vatAmount' field is off`. Item models that
    define `parsePaymentItemPayload()` can now correct their own line payload
    again, as originally intended.

## [3.0.0] - TBD

### BREAKING CHANGES
-   **BREAKING:** Restored the "paid in full" guard on `Payment::isPaid()`.
    A commit in July 2025 ("restore hotfix branch from production vendor
    folder") reverted a deliberate 2024 fix, dropping `Payment::paidInFull()`
    and reducing `isPaid()` to a bare status check. A provider reporting `paid`
    only says the transaction succeeded, not that it covered the full amount, so
    a short payment silently counted as paid on this line. The v2 line kept the
    guard; v3 and v4 lost it. `isPaid()` checks the settled amount again, and
    `paidInFull()` is back — now comparing against the payment's own
    `total_amount` rather than re-reading the payable, so it costs no query and
    keeps working when the payable is gone.

    This is breaking for anything that came to rely on the reverted behaviour:
    a payment marked `paid` whose `paid_amount` does not cover its payable no
    longer fires `PaymentStatusPaid` and no longer routes to the paid page.
-   **BREAKING:** Removed the Adyen remnants. `Payable::ADYEN`,
    `Payable::getProvider()`'s Adyen branch and
    `PaymentCallbackController::adyen()` all referred to
    `Marshmallow\Payable\Providers\Adyen`, which has never existed in this
    repository — so the package advertised a provider that fataled with
    "Class not found" on use. The controller method was unroutable and had a
    leftover `dd()` in it besides. Adyen was never supported; the constant now
    reflects that. A payment type with an unknown provider type gets the regular
    "This provider is not implemented yet" exception. If Adyen support is wanted,
    it needs a real provider class. ([#99](https://github.com/marshmallow-packages/payable/issues/99))
-   **BREAKING:** Removed the bundled Nova resources (`src/Nova/Payment.php`,
    `src/Nova/PaymentProvider.php`, `src/Nova/PaymentType.php`), the
    `nova.resources.*` config block, and the `marshmallow/nova-tinymce`
    dependency that pulled in `laravel/nova`. The resources extended
    `App\Nova\Resource` from the consuming application, so the package depended
    on its own consumers and forced a Nova licence on every project — including
    Filament projects. Build payment admin resources in the consuming project
    instead. See [UPGRADE.md](UPGRADE.md#nova-resources-removed).

    Dropping `laravel/nova` also makes `composer install` work without a Nova
    licence, so the package's test suite can run again.
-   **BREAKING:** Bumped `mollie/laravel-mollie` from `^3.0` to `^4.0` (pulls in
    `mollie/mollie-api-php` v3) and raised the minimum PHP version from `^8.1` to
    `^8.2`. This unblocks Laravel 13 support.
-   Migrated the Mollie provider from the removed Orders API to the Payments API
    ([migration guide](https://docs.mollie.com/docs/migrating-from-orders-to-payments)):
    -   `createOrder()` now calls `payments->create()` with a `lines` array
        instead of `orders->create()`. `orderNumber` moved to
        `metadata.order_number` and each line `name` became `description`.
    -   **BREAKING:** `createShipment()` / `createShipmentWithTracking()` now
        create amount-based payment captures instead of order shipments. Their
        signatures changed from `array $lines` to `?int $amount`; tracking is
        stored in capture metadata. Update any callers.
    -   `refund()` and `getPaymentStatus()` now use the `payments` endpoint
        exclusively.
-   Added a **Worldline Direct** provider (`Marshmallow\Payable\Providers\Worldline`)
    built on `wl-online-payments-direct/sdk-php`. Hosted-checkout redirect flow,
    status mapping, refunds, and iDEAL consumer details (IBAN, BIC, account
    holder). Registered as `Payable::WORLDLINE` /
    `PaymentProvider::PROVIDER_WORLDLINE`, configured under `payable.worldline.*`.
    Because Worldline posts every webhook to one back-office-configured endpoint,
    it has a dedicated `payable.worldline.webhook` route that verifies the
    HMAC-SHA256 signature and resolves the payment from the event's merchant
    reference, rather than the per-payment webhook route.
-   Added `payable.mollie.capture_mode` config (env `PAYABLE_MOLLIE_CAPTURE_MODE`)
    for the pay-later authorize → capture flow (klarna, billie, in3, riverty).
-   Bumped dev dependencies to match the new Laravel 11/12 floor:
    `orchestra/testbench` `^6.2` → `^9.0 || ^10.0`, `phpunit/phpunit`
    `^9.5` → `^10.5 || ^11.0`. Migrated `phpunit.xml` to the PHPUnit 11 schema.
- **PayPal Provider Removed**: The PayPal payment provider has been completely removed from the package
  - The `PayPal` provider class has been deleted
  - PayPal constants and references removed from the main `Payable` class
  - PayPal configuration options removed from `config/payable.php`
  - PayPal webhook routes and controller methods removed
  - PayPal SDK dependency (`paypal/paypal-checkout-sdk`) removed from composer.json
  - PayPal test methods removed from `PayableTest` class
  - PayPal option removed from Nova payment provider resource
- **Ippies Provider Removed**: The Ippies payment provider has been completely removed from the package
  - The `Ippies` provider class and entire `Services/Ippies/` directory deleted
  - Ippies constants and references removed from the main `Payable` class
  - Ippies configuration options removed from `config/payable.php`
  - Ippies test methods removed from `PayableTest` class
  - Ippies option removed from Nova payment provider resource

### Migration Guide
If you were using PayPal in your application:
1. Remove any PayPal payment providers from your database
2. Remove PayPal-related environment variables (PAYPAL_CLIENT_ID, PAYPAL_SECRET, etc.)
3. Update any code that referenced `Payable::PAYPAL` constant
4. Consider migrating to an alternative payment provider (Stripe, Mollie, etc.)

If you were using Ippies in your application:
1. Remove any Ippies payment providers from your database
2. Remove Ippies-related environment variables (IPPIES_SHOP_ID, IPPIES_KEY, IPPIES_STATUS_KEY, etc.)
3. Update any code that referenced `Payable::IPPIES` constant
4. Consider migrating to an alternative payment provider (Stripe, Mollie, etc.)

### Removed

-   Dropped the `consumerDateOfBirth` field and the `completed` payment status
    (both Orders-API only).
-   Removed dead Mollie imports from the Buckaroo provider.
-   Removed unused `marshmallow/helpers` and `marshmallow/commands` dependencies
    (no references anywhere in the package).

### Deprecated

-   Legacy Mollie order ids (`ord_…`) can no longer be fetched, refunded or
    shipped. Those operations now throw a clear exception.

See [`UPGRADE.md`](UPGRADE.md) for upgrade instructions.


## [1.0.0] - 2021-01-26
