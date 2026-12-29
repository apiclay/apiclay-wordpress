# ApiClay for WordPress: REST API Connector, Web Extractor, and WooCommerce Bridge

Connect WordPress and WooCommerce to external REST APIs, extract live webpages into Markdown or JSON, embed browser-safe API widgets, and publish your post types as a monetized REST API with one ApiClay account.

## Why Use ApiClay with WordPress

Most WordPress sites that display external data end up maintaining custom cURL wrappers, scattered vendor API keys, brittle scraping scripts, and ad hoc caching. ApiClay replaces that glue with one unified REST gateway (`https://api.apiclay.com/v1/api/<vendor>/<path>`):

- **One API key for 1,500+ production APIs:** Query weather, finance, search, ecommerce, and data APIs through a single WordPress client and unified error format.
- **Automatic refunds on failed calls:** Failed upstream requests are automatically refunded by ApiClay, and built-in WordPress transient caching protects your credit balance on repeat page views.
- **Live browser rendering and HTML-to-Markdown extraction:** Fetch static or JavaScript-rendered webpages through `/v1/api/apiclay/extract` and turn them into clean Markdown, visible text, semantic trees, links, or structured JSON.
- **Browser-safe Client Apps with no custom backend:** Render interactive frontend widgets in visitor browsers using a public `app_*` Client App ID and short-lived device passes, without ever exposing your secret `apiclay_*` API key.
- **Monetize WordPress content and WooCommerce catalogs:** Expose selected published Custom Post Types and WooCommerce products through a read-only, token-authenticated REST API and generated OpenAPI 3.0.3 schema ready for the ApiClay marketplace.

## Key Features

- **Server-side REST Gateway Client (`[apiclay]`):** Call any ApiClay route (`GET`, `HEAD`, `POST`, `PUT`, `PATCH`, `DELETE`) from WordPress with strict vendor/path validation, optional route allowlists, dot-path JSON field extraction, optional `X-ApiClay-Extract` and `X-ApiClay-Async` headers, and configurable WordPress transient caching. Also includes PHP REST companion helpers in `ApiClay_Client` for batch URL extraction, async run polling/cancellation/approval, Monitors, Websets, and Automations.
- **Webpage Extraction (`[apiclay_extract]`):** Extract public URLs as `markdown`, `text`, `semantic_tree` (or alias `semantic`), `json`, `links`, `xhr_json`, or `page_json` using `X-ApiClay-Html`, `X-ApiClay-Render` (`auto` by default, plus `static` and `js`), optional `X-ApiClay-Html-Selector`, and required `X-Proxy-Config` (ApiClay residential, datacenter, ISP, or mobile pools, or your own proxy credentials).
- **Browser-Safe Client App Widgets (`[apiclay_widget]`):** Load live vendor API data directly in the browser via the bundled local `@apiclay/web` SDK (`assets/js/vendor/apiclay-web.js`, zero external CDN) using a public `app_*` App ID (`/v1/client-apps/device` and `/v1/client-apps/swap`), `sessionStorage` pass caching, cross-tab pacing, clock-skew adjustment, and safe DOM rendering (`textContent` only, no `innerHTML`).
- **Live Account Balance and Pricing Catalog:** Check your live credit balance (`/v1/account/status`) and current proxy pool rates, browser rendering fees, and CAPTCHA fees (`/v1/pricing/catalog`) for 0 credits directly in **ApiClay > Settings**.
- **Admin MCP Studio Covering All 18 Hosted ApiClay MCP Tools:** Call all 18 ApiClay MCP tools directly from WordPress Admin over `/v1/mcp`:
  - Discovery and calls: `apiclay_search_apis`, `apiclay_describe_api`, `apiclay_call_api`, `apiclay_extract_url`
  - Client Apps: `apiclay_client_apps_list`, `apiclay_client_app_create`, `apiclay_client_app_add`, `apiclay_client_app_update`, `apiclay_client_app_call`
  - Monitors: `apiclay_monitor_list`, `apiclay_monitor_create`, `apiclay_monitor_update`, `apiclay_monitor_delete`
  - Websets: `apiclay_webset_create`, `apiclay_webset_status`, `apiclay_webset_results`
  - Spec import and API creation: `apiclay_import_spec`, `apiclay_api_create`
- **Gutenberg Block (`ApiClay Data`):** Visual block (`apiclay/data-block`, Block API v3) supporting Gateway, URL Extraction, and Client App widget modes with live server-side previews and zero frontend build steps.
- **Extract URL to Draft Post Tool:** Import any public webpage directly into a sanitized WordPress Gutenberg draft or pending post from **ApiClay > URL Importer**.
- **Publisher Bridge REST API + 1-Click Publish to ApiClay:** Export selected published Custom Post Types and WooCommerce products via `/wp-json/apiclay/v1/export/<post_type>`, `/wp-json/apiclay/v1/export/<post_type>/<id>`, and `/wp-json/apiclay/v1/openapi` with constant-time SHA-256 token authentication, then publish directly to ApiClay in one click via `POST /v1/import` (`kind: "openapi"`) and `POST /v1/apis` (`datasource_type: "custom_http_api"`) with your Publisher Bearer token sealed privately on every route.
- **Optional WooCommerce Integration:** Automatically activates only when WooCommerce is installed, adding product enrichment filters and actions, opt-in order enrichment hooks, and optional live product specification tabs.

## Common Use Cases

1. **Display live third-party API data in posts and pages:** Pull live pricing, weather, exchange rates, or directory feeds into any WordPress page with `[apiclay]` or the Gutenberg `ApiClay Data` block, cached via WordPress transients.
2. **Import web articles and documentation into WordPress drafts:** Use **ApiClay > URL Importer** to extract clean Markdown from public URLs (including JavaScript-rendered pages) into ready-to-edit Gutenberg blocks.
3. **Build interactive frontend API widgets without a proxy server:** Pair `[apiclay_widget]` with a domain-locked ApiClay Web Client App (`app_*`) to render live search or catalog data safely in visitor browsers.
4. **Enrich WooCommerce products and orders:** Fetch external product specifications, supplier inventory, or order risk scores via WordPress filters and actions without modifying WooCommerce core files.
5. **Turn a WordPress directory or WooCommerce store into a paid API:** Enable **ApiClay > Publisher Bridge**, select your Custom Post Types or `product` catalog, and use the 1-click **Import & Publish to ApiClay** form to import your generated OpenAPI 3.0.3 schema (`POST /v1/import`) and publish a Custom HTTP API listing (`POST /v1/apis`) with your Bearer token sealed privately.

## Quick Start and Installation

### Requirements

- WordPress 6.3 or higher (required for Block API v3 and deferred script loading)
- PHP 7.4 or higher
- An [ApiClay](https://apiclay.com) account and buyer API key (`apiclay_*`)

### Install the Plugin

1. Upload the `apiclay` plugin directory to `/wp-content/plugins/apiclay/`, or upload the plugin ZIP via **Plugins > Add New > Upload Plugin** in WordPress Admin.
2. Activate **ApiClay** from the **Plugins** screen.
3. Open **ApiClay > Settings** in WordPress Admin.
4. Create a buyer API key at [apiclay.com/dashboard/keys](https://apiclay.com/dashboard/keys), paste it into **Server-Side API Key**, and click **Test Connection** (uses `/v1/mcp` JSON-RPC `ping` and consumes 0 credits).
5. Click **Save ApiClay Settings**.

### Optional: Provision a Client App for Browser Widgets

You can provision a domain-locked Web Client App in one click directly from WordPress Admin:

1. In **ApiClay > Settings**, scroll to **API Discovery, 1-Click Client Apps & MCP Studio (18 Tools)**.
2. Search for an API, click **Inspect Routes**, and click **Add to App** on any vendor route.
3. Confirm the auto-detected `https://` site origin (leave blank on localhost, which ApiClay permits automatically) and click **Provision Client App**.
4. The plugin calls `apiclay_client_app_create` over `/v1/mcp`, saves your new public `app_*` App ID into Settings, and outputs a ready-to-paste `[apiclay_widget]` shortcode. You can also inspect live balance and pricing, manage existing apps, view Monitors and Websets, or run billed test calls from the same screen, or configure an App ID manually from [apiclay.com/dashboard/client-apps](https://apiclay.com/dashboard/client-apps).

## Configuration and Working Examples

### 1. Call Any REST API via Shortcode (`[apiclay]`)

Fetch a vendor API route on the server, cache the response for 5 minutes (300 seconds), and extract a nested JSON value using dot notation:

```text
[apiclay vendor="weather" path="forecast" method="GET" query="city=London&units=metric" cache="300" field="current.temp_c" fallback="Weather unavailable"]
```

### 2. Extract Live Webpage Content (`[apiclay_extract]`)

Extract a public webpage into sanitized HTML from Markdown with a 1-hour cache:

```text
[apiclay_extract url="https://example.com/guide" format="markdown" render="auto" selector="article" cache="3600"]
```

Supported `format` values: `markdown`, `text`, `semantic_tree` (alias `semantic`), `json`, `links`, `xhr_json`, `page_json`.
Supported `render` values: `static`, `auto`, `js`.

### 3. Embed a Browser-Safe Client App Widget (`[apiclay_widget]`)

Call a permitted vendor route directly from the visitor's browser using your public `app_*` App ID:

```text
[apiclay_widget app_id="app_your_public_id" route="recipeapi/search" method="GET" params='{"q":"paneer"}' field="results" template="list" title="Live Recipes"]
```

### 4. Use the Gutenberg Block (`ApiClay Data`)

Insert the **ApiClay Data** block in the WordPress Block Editor and choose one of three modes in the inspector sidebar:

- **Server-Side Gateway Route:** Configure `vendor`, `path`, `method`, `query`, optional `body` (JSON on non-GET), `field`, and `cacheTtl`.
- **URL Extraction:** Configure `extractUrl`, `extractFormat`, `extractRender`, `selector`, and `cacheTtl`.
- **Client App Widget (Browser-Safe):** Configure an optional public `appId` override, `widgetRoute`, `widgetParams` JSON, `field`, and `widgetTitle`.

### 5. WooCommerce Enrichment Hooks (Optional)

When WooCommerce is active, trigger product enrichment or opt in to automatic order enrichment from your theme or custom plugin:

```php
// Enrich a WooCommerce product on demand (saves to _apiclay_product_enrichment meta).
do_action( 'apiclay_wc_enrich_product', $product_id, 'catalog', 'specs', array(
	'cache_ttl' => 3600,
) );

// Filter returned product enrichment data before saving.
add_filter( 'apiclay_wc_enrich_product_data', function ( $data, $product_id, $product ) {
	return $data;
}, 10, 3 );

// Opt in to order enrichment when orders move to processing (disabled by default to protect credits).
add_filter( 'apiclay_wc_order_enrichment_route', function ( $route, $order ) {
	return array(
		'vendor' => 'riskapi',
		'path'   => 'score',
		'method' => 'POST',
	);
}, 10, 2 );
```

### 6. Publish WordPress Content as an ApiClay API (Publisher Bridge)

1. Open **ApiClay > Publisher Bridge**.
2. Enable the bridge, select the published Custom Post Types (such as `post` or WooCommerce `product`) you want to export, and save.
3. Fill in the **One-Click Publish to ApiClay Marketplace** form (choose your listing name, category, tags, price, visibility `private` or `public`, initial state Save Draft or Publish Immediately, and route proxy policy) and click **Import & Publish to ApiClay**.
4. WordPress sends your generated OpenAPI 3.0.3 JSON to `POST /v1/import` (`kind: "openapi"`), seals `Authorization: Bearer <token>` as a private header on every generated route, and creates your Custom HTTP API listing via `POST /v1/apis`. WordPress keeps only the SHA-256 hash of your publisher token.
5. For manual import or local verification (note that `/wp-json/apiclay/v1/openapi` requires your Bearer token, so unauthenticated URL fetchers receive HTTP 401), fetch your OpenAPI JSON or export route with `curl`:

```bash
curl -s -H "Authorization: Bearer YOUR_PUBLISHER_TOKEN" \
  "https://your-site.example/wp-json/apiclay/v1/openapi"

curl -H "Authorization: Bearer YOUR_PUBLISHER_TOKEN" \
  "https://your-site.example/wp-json/apiclay/v1/export/product?per_page=20&page=1"
```

## Security and Privacy

- **Strict server-side key isolation:** Your `apiclay_*` API key is stored server-side in WordPress options, never echoed back into admin HTML inputs, and never passed to frontend JavaScript.
- **Browser-safe Client Apps:** `[apiclay_widget]` loads the vendored `@apiclay/web` SDK (`assets/js/vendor/apiclay-web.js`) with the thin DOM wrapper (`assets/js/client-app-widget.js`). It accepts only public `app_*` App IDs, explicitly rejects `apiclay_*` keys and `apiclay/*` platform routes, supports cross-tab pacing and clock-skew-safe pass swaps, enforces a 256 KB body limit on non-GET calls, and renders output via `textContent` (zero `innerHTML`).
- **WordPress security primitives:** Every admin form and AJAX handler verifies WordPress nonces (`check_admin_referer`, `check_ajax_referer`) and capabilities (`manage_options`, `edit_posts`, and post-type `create_posts`). All inputs are unslashed and sanitized; all outputs are late-escaped with `esc_html`, `esc_attr`, `esc_url`, `esc_textarea`, and `wp_kses_post`.
- **Path and URL validation:** Vendor slugs, route paths, HTTP methods, and target extraction URLs are validated to block path traversal (`..`, encoded `%2e`/`%2f`), query injection, local/private hosts, and non-HTTP schemes. Query parameters are RFC 3986 percent-encoded via `rawurlencode()`.
- **Publisher Bridge protection:** REST endpoints fail closed when disabled, authenticate only via HTTP headers (`Authorization: Bearer` or `X-ApiClay-Publisher-Token`, never query strings) using constant-time `hash_equals()` over SHA-256 hashes, set `Cache-Control: private, no-store`, return only published non-password-protected items, and block private `_` meta keys.
- **Clean uninstall:** Deleting the plugin runs `uninstall.php`, removing all `apiclay_*` options and cached transients across single-site and multisite WordPress installs. See [PRIVACY.md](PRIVACY.md) for the full plugin privacy disclosure.

## FAQ

### Does ApiClay expose my secret API key to WordPress visitors?

No. Server-side shortcodes (`[apiclay]`, `[apiclay_extract]`), Gutenberg server-side rendering, the URL Importer, and WooCommerce hooks run strictly in PHP on your WordPress server. Frontend browser widgets (`[apiclay_widget]`) accept only public `app_*` Client App IDs and refuse `apiclay_*` secret keys.

### How does WordPress caching save ApiClay credits?

Successful `GET` and `HEAD` responses are cached in WordPress transients for your configured Default Cache TTL (default 300 seconds) or the shortcode's `cache` attribute. Non-2xx errors and `POST`/`PUT`/`PATCH`/`DELETE` calls are never cached. You can invalidate all cached entries in one click from **ApiClay > Settings**.

### Why does URL extraction use an `X-Proxy-Config` setting?

ApiClay's `/v1/api/apiclay/extract` endpoint fetches public webpages through either an ApiClay metered proxy pool (`residential` by default, plus `datacenter`, `isp`, or `mobile` with a configurable per-call byte cap) or your own proxy credentials (host and port, username, and password). You can pick a pool or configure your own proxy under **ApiClay > Settings**.

### Does this plugin work without WooCommerce?

Yes. WooCommerce hooks are gated behind `class_exists( 'WooCommerce' )` and remain inactive on sites that do not run WooCommerce.

### Can the Publisher Bridge leak drafts, private posts, or customer metadata?

No. The Publisher Bridge queries only `post_status = 'publish'` posts with no password, rejects requests without a valid Bearer token, and blocks all meta keys starting with `_` (such as WooCommerce customer or payment metadata).

### Can I restrict which ApiClay routes editors can call in shortcodes?

Yes. Add one `vendor/path` or `vendor/*` pattern per line in **Allowed Routes Allowlist** under **ApiClay > Settings**. Any route outside the allowlist is blocked before an HTTP request is sent.

## Local Development and Testing

Run syntax checks and unit tests directly from the plugin root directory (no live network requests or WordPress database required):

```bash
# PHP syntax lint and PHP CLI unit test suite (PHP 7.4+)
find . -name '*.php' -print0 | xargs -0 -n1 php -l
php tests/run-tests.php

# Refresh vendored @apiclay/web browser asset after upgrading @apiclay/web
npm run sync:sdk

# Node.js browser widget tests and static compliance checks (Node 18+)
node --test tests/client-app-widget.test.mjs tests/php-lint-and-verify.mjs
```

Build a clean WordPress.org release ZIP excluding test files and helper scripts:

```bash
./package-zip.sh
```

## Resources and License

Maintained by **ApiClay Team**.

- Website: [https://apiclay.com](https://apiclay.com)
- API Marketplace Directory: [https://apiclay.com/discover](https://apiclay.com/discover)
- API Keys Dashboard: [https://apiclay.com/dashboard/keys](https://apiclay.com/dashboard/keys)
- LLM Documentation Index: [https://apiclay.com/llms.txt](https://apiclay.com/llms.txt)
- Plugin Privacy Notice: [PRIVACY.md](PRIVACY.md)
- ApiClay Privacy Policy: [https://apiclay.com/privacy](https://apiclay.com/privacy)
- Terms of Service: [https://apiclay.com/terms](https://apiclay.com/terms)
- Support Email: [hello@apiclay.com](mailto:hello@apiclay.com)
- Contact Page: [https://apiclay.com/contact](https://apiclay.com/contact)

Licensed under the GNU General Public License v2.0 or later. See [LICENSE](LICENSE) for details.
