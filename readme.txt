=== Signet for Easy Digital Downloads ===
Contributors: signet
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.2.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sends paid, refunded and renewed Easy Digital Downloads orders to your Signet account, which issues the licenses.

== Description ==

This plugin tells your Signet account what happened in your Easy Digital Downloads store. Signet does the rest: it issues, extends and revokes the licenses, and emails the keys to your buyers.

* A paid order issues a license for every download you mapped to a plan, one per unit.
* A full refund revokes the licenses of the order. A partial refund revokes only the refunded items, if your connection in Signet is set to.
* A renewal of EDD Recurring Payments extends the license it belongs to.
* Every event is signed, so nobody else can send one in your store's name.
* Mapping and emails live in the Signet console. Here you enter two values, once.

You need a Signet account: signetzero.com.

== Installation ==

1. In the Signet console, open Connections, choose Easy Digital Downloads and download this plugin.
2. In WordPress, open Plugins, Add New, Upload Plugin, and choose the ZIP file.
3. Activate it and open Downloads, Signet.
4. Enter the webhook address and the secret from the console, and save.
5. Place a test order before you go live.

== Changelog ==

= 1.2.0 =
* Releases: a release published in Signet is fetched by this store, checked, and becomes the file of your downloads when you click "Publish in this store" (Downloads, Releases). Buyers keep their links, and the version before can be put back. Off until you let the connection fetch releases in Signet.

= 1.1.2 =
* The connection secret is no longer a password field, so browsers and password managers don't fill it with a saved sign-in.

= 1.1.1 =
* Icon and banner on the Plugins and Updates screens.
* View details opens the details of this plugin. Before, it opened an empty plugin search.
* WordPress shows which version the plugin was tested with.

= 1.1.0 =
* A settings page of its own under Downloads, Signet.
* The plugin updates itself from the Signet server it came from.

= 1.0.2 =
* A partial refund tells Signet which items it covers.

= 1.0.1 =
* The order note says why Signet did not issue a license, for example which download still needs mapping.

= 1.0.0 =
* First version.
