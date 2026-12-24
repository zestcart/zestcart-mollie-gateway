<p align="center"><a href="https://zestcart.io/product/mollie/?utm_source=github&utm_medium=logo&utm_campaign=mollie-gateway"><img src="https://zestcart.io/wp-content/uploads/2026/11/mollie-gateway-300x300.png" width="96" height="96" alt="ZestCart Mollie"></a></p>

<h1 align="center">ZestCart Mollie</h1>

<p align="center"><b>Take payments with Mollie: cards, iDEAL, Bancontact, SEPA, Klarna, PayPal and more.</b></p>

<p align="center"><img src="https://img.shields.io/badge/version-1.0.1-ffcc00" alt="Version 1.0.1"> <img src="https://img.shields.io/badge/PHP-8.1%2B-777bb4" alt="PHP 8.1+"> <img src="https://img.shields.io/badge/WordPress-6.7%2B-21759b" alt="WordPress 6.7+"> <img src="https://img.shields.io/badge/licence-GPL--2.0--or--later-blue" alt="GPL-2.0-or-later"> <img src="https://img.shields.io/badge/price-free-2ea44f" alt="Free"></p>

<p align="center"><a href="https://zestcart.io/product/mollie/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=mollie-gateway">Product page</a> · <a href="https://zestcart.io/docs/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=mollie-gateway">Docs</a> · <a href="https://zestcart.io/add-ons/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=mollie-gateway">All add-ons</a> · <a href="https://zestcart.io/support/?utm_source=github&amp;utm_medium=readme&amp;utm_campaign=mollie-gateway">Support</a></p>

> A free add-on for **[ZestCart](https://zestcart.io/?utm_source=github&utm_medium=readme&utm_campaign=mollie-gateway)**, the free e-commerce plugin for WordPress with 0% transaction fees. Needs the [ZestCart plugin](https://github.com/zestcart/zestcart) (0.1 or newer) to be installed and active.

Take payments with Mollie, Europe’s favourite payment provider. Shoppers pay with cards, iDEAL, Bancontact, SEPA Direct Debit, Klarna, PayPal and more on Mollie’s secure page, so card details never touch your store.

## What you get

- **Every method on your Mollie account.** Cards, iDEAL, Bancontact, SEPA, Klarna, PayPal, EPS, Przelewy24 and more. Or choose which methods to offer yourself.
- **Hosted payment page.** Mollie handles card security (PCI), and your storefront loads no Mollie scripts.
- **Payments confirmed properly.** Every webhook re-fetches the payment from Mollie’s API, so a forged call can never mark an order paid.
- **Refunds from the order.** Full or partial refunds, straight from the order screen.
- **Subscriptions.** The first payment creates a Mollie mandate, and renewals are charged automatically against it.
- **Test badge.** The payments list says "Test" while a test key is saved, so you never go live on sandbox keys by accident.

## Screenshots

![Settings → Payments → Mollie: API key, webhook secret, payment methods and page language.](https://zestcart.io/wp-content/themes/zestcart-io/assets/product-shots/gw-mollie.webp?v=6b13853a)

*Settings → Payments → Mollie: API key, webhook secret, payment methods and page language.*

## How it works

1. Copy your API key from Mollie’s dashboard (Developers → API keys).
1. Paste it into Settings → Payments → Mollie and switch the gateway on.
1. Add the webhook URL shown under the settings to Mollie.

## Good to know

- If Mollie can’t create a mandate for a method, renewals fall back to a payment link by email.

[Read the guide in the docs →](https://zestcart.io/docs/payments/more-providers/?utm_source=github&utm_medium=readme&utm_campaign=mollie-gateway)

## Install

1. Install and activate the [ZestCart](https://github.com/zestcart/zestcart) plugin.
2. Download **zestcart-mollie-gateway.zip** from the [latest release](../../releases/latest) or from the [product page](https://zestcart.io/product/mollie/?utm_source=github&utm_medium=readme&utm_campaign=mollie-gateway).
3. In WordPress go to **Plugins → Add New → Upload Plugin**, choose the zip and click **Install Now**, then **Activate**.

Or install it in one click from **ZestCart → Add-ons** inside your store.

**Requires:** WordPress 6.7+, PHP 8.1+, ZestCart 0.1+.

## Setup and technical details

A free ZestCart add-on: take payments with [Mollie](https://www.mollie.com). Settings live in **Settings → Payments → Mollie**; no screen of its own.

### What shoppers can pay with

Whatever you enable on your Mollie account, or a list you set yourself: cards, iDEAL, Bancontact, SEPA direct debit, Klarna, PayPal, EPS, giropay, Przelewy24 and more. The shopper pays on Mollie's own page, so card details never touch the store and the storefront loads no Mollie scripts.

### Setup

1. In Mollie: **Developers → API keys**. Copy the **test** key while you set things up; swap in the **live** key when you go live.
2. In ZestCart: **Settings → Payments → Mollie**. Paste the key into **API key** and switch the gateway on.
3. In Mollie: **Developers → Webhooks**. Add the webhook URL shown under the setting — it ends in `/wp-json/zestcart/v1/webhooks/mollie`. Mollie sends no signature of its own, so this add-on puts a secret in the URL: copy the URL with `?secret=…` on the end, and paste that same secret into **Webhook secret**.
4. Optional: list the methods to offer under **Payment methods**, e.g. `ideal,creditcard,bancontact`. Blank shows everything your account has enabled.

The **Badge** on the payments list says *Test* while a `test_` key is saved, so a live store is never left on sandbox keys by accident.

### How payment is confirmed

Mollie's webhook only says "something changed" — it carries no payment status and no signature. So this add-on treats it as a nudge, never as proof:

- a webhook call re-fetches the payment from Mollie's API and settles the order from what the API says;
- the shopper's return to the store does the same thing, which covers a webhook that is slow or blocked;
- the webhook URL's own secret is checked first, and a call without it is refused.

A webhook body alone can never mark an order paid.

### Refunds and subscriptions

- **Refunds** go through Mollie's refunds API, partial or full, from the order screen.
- **Subscriptions**: when an order starts or renews a subscription, the add-on creates a Mollie **Customer** and a first payment, then saves the **mandate** it produces. Renewals are charged off-session against that mandate. Klarna and bank-transfer mandates stay `open` for a while; those renewals are left pending and the webhook completes them. If Mollie returns no mandate (some methods can't make one), the order gets a note and renewals fall back to ZestCart's payment-link email.

### Files

- `src/class-mollie-gateway.php`: the gateway — payment, return, webhook, refund, renewals.
- `src/bootstrap.php`: registers it with `zestcart_payment_gateways`.
- `zestcart.json`: the add-on manifest (version checks, permissions, crash protection).

Requires ZestCart 0.1, PHP 8.1 and WordPress 6.7.

## Changelog

### 1.0.1

- French, Spanish, Russian and Arabic translations.

### 1.0.0

- First release.

## Support

Questions or a bug? Open an [issue](../../issues) or ask on [zestcart.io/support](https://zestcart.io/support/?utm_source=github&utm_medium=readme&utm_campaign=mollie-gateway). Guides for every feature are in the [ZestCart docs](https://zestcart.io/docs/?utm_source=github&utm_medium=readme&utm_campaign=mollie-gateway).

## More from ZestCart

- [ZestCart](https://github.com/zestcart/zestcart): the free e-commerce plugin for WordPress
- [Free and paid add-ons](https://zestcart.io/add-ons/?utm_source=github&utm_medium=readme&utm_campaign=mollie-gateway): payments, shipping, marketing, bookings, subscriptions and more
- [Themes](https://zestcart.io/themes/?utm_source=github&utm_medium=readme&utm_campaign=mollie-gateway): store themes built for ZestCart
- [ZestCart One](https://zestcart.io/one/?utm_source=github&utm_medium=readme&utm_campaign=mollie-gateway): a complete store and website on your own hosting, no WordPress needed

## Licence

GPL-2.0-or-later. See [LICENSE](LICENSE). © ZestCart, [zestcart.io](https://zestcart.io/?utm_source=github&utm_medium=readme&utm_campaign=mollie-gateway).
