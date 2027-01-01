=== ApiClay - Live Data, Automation & REST API Connector for WooCommerce ===
Contributors: apiclay
Tags: rest api, automation, woocommerce, product import, gutenberg
Requires at least: 6.3
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Bring the whole world of data into WordPress, without code: flights, football, stocks, weather, news and prices for your pages, posts and shop.

== Description ==

ApiClay brings the whole world of data into WordPress, without code: flights, football, stock prices, exchange rates, hotels, jobs, homes for sale, movies, events, weather, news, recipes, product prices and much more. Search for what you need, choose it, and put it on your page, in your posts or in your WooCommerce shop.

The data comes from the REST APIs on [ApiClay](https://apiclay.com), and one API key works for all of them. The plugin also reads web pages, so you can turn a page into a draft or a product.

= What you can do =

These are examples of what you can do with the data:

* **Widgets**: choose an API, choose how its data looks, and add it to a page with the ApiClay Data block or a shortcode.
* **Read websites**: turn web pages into clean text and save them as drafts.
* **Content**: make drafts from the items of an API answer, such as events, jobs, movies, news or recipes.
* **WooCommerce**: add products from links, update products you already have from an API or web pages, change many prices with a preview and undo, and fill in missing product details.
* **Monitors**: get an email, or update a product, when a price or another value changes.
* **Publisher Bridge**: offer your own posts or products as a read-only API, and list it on ApiClay if you like.

New posts and products are saved as drafts, so you can check them first. Price changes are shown before you save them.

= What it costs =

The plugin is free. API calls use the credits of your ApiClay account, and each API shows its price before you use it. Searching and testing the connection are free, and failed calls are refunded. Answers are cached, so a busy page does not pay for every visit. A widget makes a call for each visitor who sees it.

= Shortcodes =

The APIs in these examples are placeholders. Use the vendor and path of the API you chose.

Show one value from an API:
`[apiclay vendor="weather" path="forecast" query="city=London" field="current.temp_c" cache="300"]`

Show the text of a web page:
`[apiclay_extract url="https://example.com/blog/post" format="markdown" cache="3600"]`

Show a widget that you saved in the Widgets tab:
`[apiclay_widget id="your_widget_id"]`

== External Services ==

This plugin needs ApiClay, a service run by ApiClay Team. It sends data to `https://api.apiclay.com` in these cases:

* **API calls** (`/v1/api/`): when a page with an `[apiclay]` shortcode, an ApiClay Data block or a WooCommerce hook is shown and no cached answer exists, or when an administrator uses a tool that calls an API. Your server sends the route, its inputs and your API key. ApiClay passes the inputs, but not your key, to the provider of that API.
* **Reading web pages** (`/v1/api/apiclay/extract`): when you read a page in a tool, a shortcode or a block. Your server sends the address of the page, how to read it, your API key, and your own proxy login if you saved one.
* **Account and prices** (`/v1/account/status`, `/v1/pricing/catalog`): when an administrator opens a screen that shows credits or prices. Your server sends your API key.
* **Search and account tools** (`/v1/catalog/`, `/v1/mcp`): when an administrator searches for APIs, tests the connection, or manages widgets, monitors and bulk jobs. Your server sends what was typed and your API key.
* **Publishing your own API** (`/v1/import`, `/v1/apis`): when an administrator submits the publish form in Publisher Bridge. Your server sends a description of your API and the token that ApiClay needs to read it.
* **Widgets** (`/v1/client-apps/device`, `/v1/client-apps/swap`, `/v1/api/`): when a visitor opens a page with a widget. The visitor's browser sends your public App ID and the inputs of the widget to ApiClay. As with any website, ApiClay sees the visitor's IP address. Your API key is not sent.
* **Bulk jobs**: when an administrator starts one. The chosen product details, such as name, SKU or barcode, and the product number are sent to ApiClay and the chosen API. Customer and order data are not sent.
* **Monitors**: when an administrator makes one. The route, its inputs and the address `/wp-json/apiclay/v1/monitor` of your site are sent to ApiClay, which sends a signed message there when the answer changes.

[Terms of Service](https://apiclay.com/terms) | [Privacy Policy](https://apiclay.com/privacy) | [Contact](https://apiclay.com/contact) | hello@apiclay.com

= Source code =

All code in this plugin is readable. `assets/js/vendor/apiclay-web.js` is the ApiClay browser library, version 1.0.3, MIT License. Its source is [@apiclay/web on npm](https://www.npmjs.com/package/@apiclay/web).

== Installation ==

1. In WordPress, open **Plugins > Add New**, install ApiClay and activate it.
2. Copy an API key from [apiclay.com/dashboard/keys](https://apiclay.com/dashboard/keys). You can make an account there too.
3. Open **ApiClay > Settings**, paste the key, press **Test Connection** (free), and save.
4. Open **ApiClay > Home** and choose what to do first.

== Frequently Asked Questions ==

= How do I connect an API to WordPress without code? =

Install the plugin, paste your ApiClay API key, search for an API and press **Get data**. Then choose what to show or save.

= How do I show live data on a WordPress page? =

Open **ApiClay > Widgets**, search for the data, for example the weather, choose what to show and save the widget. Then add the ApiClay Data block to your page and choose your widget. It gets the data again each time the page opens.

= How do I update WooCommerce prices in bulk? =

Open **ApiClay > WooCommerce**, go to **Update existing products**, and choose an API or web pages with the new prices. The plugin finds your products by SKU or barcode and shows the old and new values before you save. You can put the old values back.

= Can visitors see my API key? =

No. The key stays on your server. Widgets use a public App ID that works only for the routes you chose.

= Will a busy page use up my credits? =

Answers are cached for 5 minutes unless you choose another time, so most visits cost nothing. A failed call on a page is remembered for one minute. Widgets are not cached this way: each visitor who sees one makes a call.

= Can other people on my site use my credits? =

Anyone who can write posts can add a shortcode or block. To limit them, list the routes you use under **Allowed Routes Allowlist** in Settings. Every other route is then refused.

= Do I need WooCommerce? =

Only for the product tools. Everything else works without it.

= Which of my posts can Publisher Bridge share? =

Only published posts, without a password, of the types you choose. Fields that start with `_`, where WooCommerce keeps customer and payment data, are never shared. It is off until you turn it on.

= What happens when I deactivate or delete the plugin? =

Deactivating it pauses the monitors made on this site, so they use no credits. Deleting it removes its settings and cached answers. Your posts and products stay, with the details that were saved on them.

== Screenshots ==

1. Home: choose what you want to do.
2. Widgets: choose an API and show its data on a page.
3. Add WooCommerce products from links, with your own price rule.
4. Update existing products: see the old and new values before you save them.
5. Read web pages and save them as drafts.
6. Monitors: get an email or update a product when a value changes.

== Changelog ==

= 1.2.1 =
* Fixed: monitors could not be paused or continued, and kept running after the plugin was deactivated.
* Fixed: a widget showed empty values on the public page when an API labels its data as plain text.
* Fixed: a bulk job now says when an answer is over 64 KB and was cut off. The product stays as it is.

= 1.2.0 =
* WooCommerce: "Update existing products" brings prices, buy prices, stock, texts and other details from an API or web pages to products you already have. Products are matched by SKU or barcode, you see old and new values before saving, and you can put the old values back.

= 1.1.0 =
* New tabs on the ApiClay page: Home, Widgets, Read websites, Content, WooCommerce, Monitors and Settings. All earlier settings and tools stay in the Settings tab.
* Search box for APIs, with "Paste cURL", in every form and in the ApiClay Data block.
* Saved widgets: choose an API, choose how it looks, and use it by name in the block or with `[apiclay_widget id="..."]`.
* Read several web pages at once, and save them as drafts.
* Make drafts from the items of an API answer.
* WooCommerce: add products from links, change many prices with a preview and undo, and fill in many products with a bulk job.
* Monitors: get an email, or change a product, when the answer of an API changes. Messages are signed and checked.
* A refreshing widget makes no calls while its browser tab is hidden.

= 1.0.0 =
* First release: shortcodes, the ApiClay Data block, URL Importer, Publisher Bridge and WooCommerce hooks.

== Upgrade Notice ==

= 1.2.1 =
Fixes monitors that could not be paused, and widgets with empty values.

= 1.2.0 =
Adds "Update existing products" for WooCommerce. Your settings, shortcodes and blocks keep working.

= 1.1.0 =
Adds tools for widgets, web pages, content, products and monitors. Your settings, shortcodes and blocks keep working.
