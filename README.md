# ApiClay: REST API Connector and Web Scraper Plugin for WordPress and WooCommerce

Connect WordPress to REST APIs without writing code. This free plugin shows live API data with a Gutenberg block or shortcode, turns web pages into drafts, imports WooCommerce products from links, bulk updates WooCommerce prices and stock by SKU, and sends price change alerts. The APIs come from [ApiClay](https://apiclay.com), and one API key works for all of them.

## Features

The **ApiClay** page in WordPress has these tabs:

| Tab | What you can do |
|---|---|
| Home | See your credits and what to do next. |
| Widgets | Choose an API and how its data looks, then use it on any page. |
| Read websites | Read web pages as clean text and save them as drafts. |
| Content | Make drafts from the items of an API answer, such as news or recipes. |
| WooCommerce | Add products from links, update products you already have from an API or web pages, change many prices at once, and fill in missing product details. |
| Monitors | Get an email, or update a product, when an API's answer changes. |
| Settings | API key, caching, allowed routes, proxy, and tools for developers. |

There are two more pages: **URL Importer** saves one web page as a draft, and **Publisher Bridge** offers your own posts or products as an API.

## Common uses

- Bulk update WooCommerce prices, buy prices and stock from a supplier API, by SKU or barcode
- Import WooCommerce products from a link, with your own price rule
- Show live weather, exchange rates or recipes on a WordPress page
- Turn web pages into WordPress drafts
- Get an email when a price changes
- Offer your WordPress posts or products as a REST API

## Requirements

- WordPress 6.3 or newer
- PHP 7.4 or newer
- An ApiClay account and API key
- WooCommerce, only for the product tools

## Install

1. Run `./package-zip.sh` to build the ZIP.
2. In WordPress, open **Plugins > Add New > Upload Plugin**, choose the ZIP and activate it.
3. Copy an API key from [apiclay.com/dashboard/keys](https://apiclay.com/dashboard/keys).
4. Open **ApiClay > Settings**, paste the key, press **Test Connection** (free), and save.

## Costs

Searching for APIs and testing the connection are free. Each API call costs the price shown next to that API. Reading a web page costs proxy data, plus a browser fee when a browser is needed. Failed calls are refunded.

Answers are cached, for 5 minutes unless you change it, so a busy page does not pay for every visit. A widget is different: it makes a call for each visitor who sees it.

## Shortcodes

The APIs in these examples are placeholders. Use the vendor and path of the API you chose.

Show one value from an API:

```text
[apiclay vendor="weather" path="forecast" query="city=London&units=metric" field="current.temp_c" cache="300" fallback="Weather unavailable"]
```

If a route has a part in braces, leave it as it is and give its value in `query`:

```text
[apiclay vendor="users" path="profile/{id}" query="id=42" field="name"]
```

Show the text of a web page:

```text
[apiclay_extract url="https://example.com/guide" format="markdown" render="auto" selector="article" cache="3600"]
```

- `format`: `markdown`, `text`, `semantic_tree`, `json`, `links`, `xhr_json` or `page_json`
- `render`: `static` (no browser), `js` (with a browser) or `auto`

Show a widget. The first form uses a widget saved in the Widgets tab:

```text
[apiclay_widget id="your_widget_id"]
[apiclay_widget app_id="app_your_public_id" route="recipeapi/search" params='{"q":"paneer"}' field="results" template="list" title="Recipes"]
```

The **ApiClay Data** block does the same in the editor, with a preview.

## For developers

Add data to a WooCommerce product. It is saved in the `_apiclay_product_enrichment` field:

```php
do_action( 'apiclay_wc_enrich_product', $product_id, 'catalog', 'specs', array( 'cache_ttl' => 3600 ) );

add_filter( 'apiclay_wc_enrich_product_data', function ( $data, $product_id, $product ) {
	return $data;
}, 10, 3 );
```

Call an API when an order starts processing. This is off until you add the filter:

```php
add_filter( 'apiclay_wc_order_enrichment_route', function ( $route, $order ) {
	return array(
		'vendor' => 'riskapi',
		'path'   => 'score',
		'method' => 'POST',
	);
}, 10, 2 );
```

Do something when a monitor reports a change:

```php
add_action( 'apiclay_monitor_changed', function ( $payload, $value, $rule ) {
	// Your code.
}, 10, 3 );
```

### Your content as an API

In **ApiClay > Publisher Bridge**, choose the post types to share. They are then available, read-only, to anyone with your token:

```bash
curl -H "Authorization: Bearer YOUR_PUBLISHER_TOKEN" \
  "https://your-site.example/wp-json/apiclay/v1/export/product?per_page=20&page=1"

curl -H "Authorization: Bearer YOUR_PUBLISHER_TOKEN" \
  "https://your-site.example/wp-json/apiclay/v1/openapi"
```

The same page can list this API on ApiClay for you, as private or public.

## Security

- Your API key stays on your server. It is not sent to visitors, and after you save it, only a few of its characters are shown.
- Widgets use a public App ID that works only for the routes you chose.
- **Allowed Routes** in Settings limits which APIs can be used in shortcodes and blocks. If the list is empty, anyone who can write posts can use any API with your credits.
- Publisher Bridge is off by default. It shares only published posts without a password, and never fields that start with `_`. WordPress stores only a hash of the token.
- Messages from monitors are signed. The plugin refuses a wrong signature or an old message.

Please report security problems to [hello@apiclay.com](mailto:hello@apiclay.com), not in a public issue. [PRIVACY.md](PRIVACY.md) lists the data that is sent.

## Working on the plugin

There is no build step. The Node tests need Node 18 or newer and use no network:

```bash
npm test
```

The PHP tests need PHP on your computer, but no WordPress and no database:

```bash
find . -name '*.php' -not -path './node_modules/*' -print0 | xargs -0 -n1 php -l
php tests/run-tests.php
```

`assets/js/vendor/apiclay-web.js` is a copy of the [@apiclay/web](https://www.npmjs.com/package/@apiclay/web) package. To update it, run `npm install` and then `npm run sync:sdk`.

## Help

- Questions: [hello@apiclay.com](mailto:hello@apiclay.com) or [apiclay.com/contact](https://apiclay.com/contact)
- Bugs: [GitHub issues](https://github.com/apiclay/apiclay-wordpress/issues)
- All APIs: [apiclay.com/discover](https://apiclay.com/discover)

## License

Copyright (C) 2026 ApiClay Team. GPL version 2 or later, see [LICENSE](LICENSE).
