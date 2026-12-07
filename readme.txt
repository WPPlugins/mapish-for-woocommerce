=== Mapish for WooCommerce ===
Contributors: appstechnz
Tags: woocommerce, inventory, specials, local, map
Requires at least: 6.6
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.1.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Show your WooCommerce products, sale prices and stock levels on Mapish, the map of local sales and specials. Needs a paid Mapish plan.

== Description ==

Mapish (mapish.app) is a map of sales and specials near you. People nearby see what your business has on special, what it costs and whether it is in stock.

This plugin keeps your Mapish listing in step with your WooCommerce website:

* Products you choose are added to your Mapish business, with name, category, price and currency.
* Sale prices show on Mapish as specials, with the regular price and the sale dates.
* Stock levels follow your website. Sold-out products show as sold out.
* Products you trash, unpublish, hide or untick are taken off Mapish.
* New items go live at once. Each product's Mapish status shows in your product list: Live on Mapish, Waiting for review, Waiting for your approval, Sold out, Hidden or Not sent.
* Up to five photos per product (the main image first, then the gallery) are sent once and removed again if you remove them. Mapish checks photos automatically before they show.
* The low-stock level you set in WooCommerce (per product or for the whole website) is sent too.

**A paid Mapish business plan is needed.** Business connections are not part of the free plan. If the plan lapses, syncing pauses and starts again when the plan is active.

= How it works =

1. Install and activate the plugin. Nothing is sent anywhere yet.
2. Go to WooCommerce > Mapish and press Connect to Mapish. You sign in to your Mapish business account, choose the locations, and come back. (You can also paste a key from the business portal instead.)
3. Choose which products to send: only ticked products, products in chosen categories, or all published products.
4. Press Check products. Mapish tests every product and saves nothing, so you can fix problems first.
5. Turn on Send products to Mapish and save. Changes are sent in the background within about a minute.

= What is supported =

* Simple and external/affiliate products. Variable and grouped products are not sent in this version.
* One website per connection. To list a second website, create a second connection in the Mapish business portal.
* Hidden, draft, private and password-protected products are never sent.

== Installation ==

1. Install from Plugins > Add New, or upload the `mapish` folder to `/wp-content/plugins/`.
2. Activate. WooCommerce must be active.
3. Go to WooCommerce > Mapish and follow the steps above.

== Frequently Asked Questions ==

= Do I need a Mapish account? =

Yes. You need a Mapish business account with an active paid plan. Sign up at https://business.mapish.app.

= Is any customer or order data sent? =

No. Only the product details listed under External services are sent. The plugin does not read orders, customers or visitors.

= What happens when I disconnect? =

The key is revoked on Mapish and deleted from your site, and updates stop. Your items are hidden on Mapish at once. They come back if you connect again within 30 days. After that they are archived for 30 more days, then deleted.

= What happens when I delete the plugin? =

The key is revoked on Mapish and deleted, scheduled jobs are removed, and the plugin's bookkeeping on products is deleted. Your settings, the activity log and the "Show on Mapish" ticks are deleted too if you ticked "Delete these settings and the activity log when the plugin is deleted".

= Where is the key stored? =

In your site's database, encrypted with your site's security keys. It is never shown again after connecting. If you change the security keys in wp-config.php, connect again.

= I copied my site to a staging site. Will the copy update Mapish? =

No. The connection belongs to the site address it was made on. A copy on another address sends nothing and never revokes the key, so the original site keeps working. Connect the copy only if it should update Mapish; that creates a new key for its address.

= Who can connect or disconnect? =

Connecting, disconnecting, pasting a key and the delete-on-uninstall choice need a site administrator. Users who can manage WooCommerce can choose products, run checks and see the activity log.

= Why is a product not on Mapish? =

Open WooCommerce > Products. The Mapish column shows each product's status and, if Mapish refused it, the reason. Items go live at once. A price that goes up five times or more, or drops to a fifth or less, waits for you to approve it in the Mapish business portal (Integrations, Price checks), and the item stays at its old price until then. The column says "Waiting for your approval in the Mapish business portal" while that happens, and the product screen shows the same link. The plugin never changes your website's own price. If you keep the old price, the column says "Mapish kept the old price" and shows both prices until your website price changes again. A change you do not decide on is dropped after 14 days: the column says "Not approved in 14 days" and the old price stays. The activity log records each step: held, approved, kept the old price, or dropped after 14 days. While any price change is held, the plugin asks Mapish for the answer every 15 minutes and when you open the product list or the product screen.

= Where does the Help link go? =

To the Mapish help site for the Mapish address the plugin uses (live, pre-release or development). Developers can set the help site with MAPISH_DOCS_BASE and the business portal with MAPISH_PORTAL_BASE in wp-config.php, on local, development or staging sites only.

== External services ==

This plugin connects to Mapish, a service run by APPSTECH LIMITED (New Zealand), to show your products on the Mapish map. Nothing is sent until an administrator connects the website. Product data is sent only after the administrator also turns on "Send products to Mapish", which is off by default.

**Mapish business portal (https://business.mapish.app)**

* When: only when an administrator presses Connect to Mapish or Reconnect.
* What: the administrator's browser is sent to the portal with a one-time security code (PKCE challenge), a random state value, the requested permissions, and the address of this site's settings screen to come back to. The administrator signs in on the portal; this site never sees the Mapish password.

**Mapish Partner API (https://api.mapish.app)**

* When connecting: the one-time code from the portal is exchanged for an API key.
* When "Send products to Mapish" is on: for each chosen product, its WooCommerce product ID, name, category, price, regular price and sale dates when on sale, currency, stock quantity or in-stock/sold-out state, low-stock level, and (if the options are ticked) the short description and the product page link. Sent when a chosen product changes, and once a day to check everything is in step.
* When you press Check products: the same product details, marked as a test, so Mapish saves nothing.
* When "Send products to Mapish" is on: up to five photos per chosen product (the main image and gallery images), each sent once when it is added (with the photo file name) and removed again when you remove it. Mapish checks photos automatically.
* About once an hour while connected and sending is on, once a day in the nightly check, and when you open the plugin page: the plugin asks Mapish for the connection status (business name, chosen locations, plan), the status of your items and the news list (item and photo results). While a price change is held, it also asks about those items only, every 15 minutes and when you open the product list or a product screen (at most once a minute). The plugin has no address of its own that Mapish calls.
* When you disconnect or delete the plugin: a request to revoke the key.
* Every request carries the API key and a user agent naming this plugin and the WordPress and WooCommerce versions. No customer, order or visitor data is ever sent.

Mapish terms of service: https://mapish.app/terms
Mapish privacy policy: https://mapish.app/privacy

== Screenshots ==

1. The settings screen while the sync is on: the link between your website and Mapish, with product counts.
2. Choose which products to send and match your categories to Mapish types.
3. The Mapish column in the product list shows each product's status.

== Changelog ==

= 1.1.2 =
* Sync status now shows only on the WooCommerce > Mapish screen and in the product list. Nothing is added to the WordPress dashboard or the Plugins screen.
* Product list messages state the status only.

= 1.1.0 =
* First release on WordPress.org.
* Connect with Mapish sign-in or a key from the business portal, choose which products to send, and check them first with Check products.
* Sends products, sale prices as specials, stock levels, the low-stock level and up to five photos per product, and removes items you trash, hide or untick.
* The product list shows each product's Mapish status, including price changes held for your approval in the Mapish business portal.
* A daily check keeps everything in step. Disconnect and delete revoke the key.
* A settings screen that shows the link between your website and Mapish, how many products are live, waiting for review, held for a price check or need attention, and a log of recent syncs.

== Upgrade Notice ==

= 1.1.2 =
Sync status shows only on the Mapish screen and the product list.

= 1.1.0 =
First release on WordPress.org.
