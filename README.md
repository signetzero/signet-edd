# Signet for Easy Digital Downloads

A WordPress plugin that sends paid, refunded and renewed Easy Digital Downloads orders to your [Signet](https://signetzero.com/) account, which issues the licenses.

**Version 1.2.0.** Needs WordPress 6.0 or newer, PHP 7.4 or newer and Easy Digital Downloads. GPL-2.0-or-later, see [LICENSE](LICENSE).

The full guide is at [signetzero.com/docs/stores/easy-digital-downloads](https://signetzero.com/docs/stores/easy-digital-downloads/).

## What It Does

The plugin tells Signet what happened in your store. Signet issues, extends and revokes the licenses, and emails the keys to your buyers.

* A paid order issues a license for every download you mapped to a plan, one per unit.
* A full refund revokes the licenses of the order. A partial refund revokes only the refunded items, if your connection in Signet is set to.
* A renewal of EDD Recurring Payments extends the license it belongs to.
* Every event is signed, so nobody else can send one in your store's name.
* Mapping and emails live in the Signet console. Here you enter two values, once.

You need a Signet account, see [pricing](https://signetzero.com/pricing/).

## Install

1. In the Signet console, open **Connections**, choose **Easy Digital Downloads** and download this plugin.
2. In WordPress, open **Plugins > Add New > Upload Plugin**, and choose the ZIP file.
3. Activate it and open **Downloads > Signet**.
4. Enter the webhook address and the secret from the console, and save.
5. Place a test order before you go live.

The console's download is the code in this repository. Updates then arrive in WordPress like any other plugin's.

## Releases Into Your Store

A release you publish in Signet can become the file of your downloads, and buyers keep their links. [Publish in your store](https://signetzero.com/docs/releases/publish-in-your-store/) explains the steps.

## Other Stores

Selling on WooCommerce instead? Use the [Signet WooCommerce Bridge](https://github.com/signetzero/signet-woocommerce). Stripe, Paddle, Lemon Squeezy, Gumroad and the [other stores](https://signetzero.com/stores/) connect without a plugin.

## Security

Please report a weakness privately to security@signetzero.com, as [SECURITY.md](SECURITY.md) explains.

## Changelog

See [readme.txt](readme.txt).
