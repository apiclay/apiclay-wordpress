=== ApiClay - REST API Connector, Web Extractor & WooCommerce Bridge ===
Contributors: apiclay
Tags: rest api, api connector, web scraper, woocommerce, gutenberg
Requires at least: 6.3
Tested up to: 7.0
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Connect WordPress and WooCommerce to 1,500+ REST APIs, extract webpages to Markdown, embed Client App widgets, and monetize CPTs via REST API.

== Description ==

**ApiClay** connects WordPress and WooCommerce to external REST APIs, live webpage extraction, browser-safe Client App widgets, and a read-only WordPress Publisher API bridge through one unified gateway (`https://api.apiclay.com`).

Instead of managing dozens of vendor SDKs, scattered API keys, and custom scraping scripts, use one ApiClay API key to call 1,500+ production APIs with automatic refunds on failed calls and built-in WordPress transient caching to protect your credits.

= Key Features =

* **Unified REST API Connector (`[apiclay]`)**: Call any ApiClay route (`https://api.apiclay.com/v1/api/<vendor>/<path>`) server-side with automatic WordPress transient caching, strict vendor and path sanitization, dot-path JSON field extraction, and optional route allowlists.
* **Webpage Scraper and HTML-to-Markdown Extractor (`[apiclay_extract]`)**: Extract clean Markdown, visible text, semantic trees (`semantic_tree`), structured DOM JSON, embedded page JSON (`page_json`), captured API JSON (`xhr_json`), or links from any public static or JavaScript-rendered webpage via `/v1/api/apiclay/extract` using `X-ApiClay-Html`, `X-ApiClay-Render` (`auto` by default, plus `static` and `js`), and `X-Proxy-Config`.
* **Browser-Safe Client App Widgets (`[apiclay_widget]`)**: Embed dynamic frontend widgets powered by the bundled local `@apiclay/web` SDK (`assets/js/vendor/apiclay-web.js`, zero CDN) using only a public App ID (`app_...`) and short-lived device passes (`/v1/client-apps/device` and `/v1/client-apps/swap`). Secret `apiclay_*` API keys and `apiclay/*` platform routes are rejected and never sent to browsers.
* **Live Account Balance and Pricing Catalog**: Inspect live credit balance (`/v1/account/status`) and current proxy pool per-GB rates, browser fees, and CAPTCHA fees (`/v1/pricing/catalog`) for 0 credits directly in **ApiClay > Settings**.
* **Admin MCP Studio Covering All 18 Hosted ApiClay MCP Tools**: Call all 18 ApiClay MCP tools (`apiclay_search_apis`, `apiclay_describe_api`, `apiclay_call_api`, `apiclay_extract_url`, `apiclay_client_apps_list`, `apiclay_client_app_create`, `apiclay_client_app_add`, `apiclay_client_app_update`, `apiclay_client_app_call`, `apiclay_monitor_list`, `apiclay_monitor_create`, `apiclay_monitor_update`, `apiclay_monitor_delete`, `apiclay_webset_create`, `apiclay_webset_status`, `apiclay_webset_results`, `apiclay_import_spec`, `apiclay_api_create`) directly inside **ApiClay > Settings** via `/v1/mcp` (gated on `manage_options` and WordPress nonces).
* **Gutenberg Block (`ApiClay Data`)**: Add live Gateway routes, URL extraction, or browser-safe Client App widgets directly in the WordPress Block Editor with live server-side previews.
* **Extract URL to Draft Post Tool**: Import public articles or documentation into sanitized WordPress Gutenberg draft posts from **ApiClay > URL Importer** (requires `edit_posts` capability and WordPress nonce verification).
* **Publisher Bridge + 1-Click Publish to ApiClay**: Expose selected published Custom Post Types and WooCommerce products through a read-only, token-authenticated REST API (`/wp-json/apiclay/v1/export/<post_type>`) and OpenAPI 3.0.3 schema (`/wp-json/apiclay/v1/openapi`), then publish directly to ApiClay via `POST /v1/import` and `POST /v1/apis` with your Bearer token sealed privately on every route.
* **Optional WooCommerce Integration**: Cleanly gated on `class_exists( 'WooCommerce' )`, providing product enrichment filters and actions (`apiclay_wc_enrich_product_data`, `apiclay_wc_product_enriched`), opt-in order enrichment hooks (`apiclay_wc_order_enrichment_route`), and optional live product specification tabs.

= Common Use Cases =

* Embed live external API data (weather, financial quotes, product feeds, directory listings) in posts and pages with automatic caching.
* Convert external web articles and JavaScript-rendered pages into clean WordPress Gutenberg draft posts.
* Render interactive frontend API widgets without building a custom proxy backend or leaking API keys.
* Enrich WooCommerce products and orders with external catalog or verification APIs.
* Publish your WordPress Custom Post Types or WooCommerce catalog as a metered, monetized API on ApiClay.

= Shortcode Examples =

Server-side REST API call with 5-minute transient cache and dot-path field extraction:
`[apiclay vendor="weather" path="forecast" method="GET" query="city=London" cache="300" field="current.temp_c"]`

Server-side webpage extraction into clean Markdown:
`[apiclay_extract url="https://example.com/blog/post" format="markdown" render="auto" cache="3600"]`

Browser-safe Client App widget (uses public `app_*` App ID only):
`[apiclay_widget app_id="app_your_public_id" route="recipeapi/search" params='{"q":"paneer"}' title="Live Recipes"]`

== External Services ==

This plugin connects to external services operated by ApiClay (`https://apiclay.com` and `https://api.apiclay.com`) to execute configured API requests, extract public webpages, test API credentials, and power browser-side Client App widgets.

* **ApiClay Gateway (`https://api.apiclay.com/v1/api/<vendor>/<path>`)**: When a page containing an `[apiclay]` shortcode, `ApiClay Data` block, or WooCommerce enrichment hook is rendered (and not served from WordPress transient cache), your WordPress server sends the configured vendor and path, query parameters or request body, and your server-side `Authorization: Bearer` API key to ApiClay.
* **ApiClay URL Extraction (`https://api.apiclay.com/v1/api/apiclay/extract`)**: When using `[apiclay_extract]`, the `ApiClay Data` block in extract mode, or the `URL Importer` admin tool, your WordPress server sends the target public URL, extraction headers (`X-ApiClay-Html`, `X-ApiClay-Render`, optional `X-ApiClay-Html-Selector`, and required `X-Proxy-Config`), and your server-side API key to ApiClay.
* **ApiClay `/v1/` REST API (`https://api.apiclay.com/v1/account/status`, `/v1/pricing/catalog`, `/v1/import`, `/v1/apis`, `/v1/catalog/*`)**: When an administrator refreshes credit balance, loads live pricing, or submits the 1-click **Import & Publish to ApiClay** form in **ApiClay > Publisher Bridge**, your WordPress server sends authenticated `Authorization: Bearer` requests to ApiClay.
* **ApiClay MCP Server (`https://api.apiclay.com/v1/mcp`)**: When an administrator clicks **Test Connection** or uses the **ApiClay > Settings** MCP Studio tools, your WordPress server sends authenticated JSON-RPC 2.0 requests (`ping` and any of the 18 hosted ApiClay MCP tools: `apiclay_search_apis`, `apiclay_describe_api`, `apiclay_call_api`, `apiclay_extract_url`, `apiclay_client_apps_list`, `apiclay_client_app_create`, `apiclay_client_app_add`, `apiclay_client_app_update`, `apiclay_client_app_call`, `apiclay_monitor_list`, `apiclay_monitor_create`, `apiclay_monitor_update`, `apiclay_monitor_delete`, `apiclay_webset_create`, `apiclay_webset_status`, `apiclay_webset_results`, `apiclay_import_spec`, and `apiclay_api_create`) using your server-side API key. For billed route or extraction tools, your request inputs are forwarded through ApiClay to the chosen upstream API provider or target webpage.
* **ApiClay Client Apps (`https://api.apiclay.com/v1/client-apps/device`, `/v1/client-apps/swap`, `/v1/api/<route>`)**: When a page includes `[apiclay_widget]` or an `ApiClay Data` block in Client App mode, the visitor's browser loads the bundled local `@apiclay/web` script and sends your public Client App ID (`app_...`) and configured route parameters directly to ApiClay to mint a device pass and fetch allowed vendor route data. No secret API key is ever sent to the browser.

Service links (maintained by ApiClay Team):

* ApiClay Website and Dashboard: [https://apiclay.com](https://apiclay.com)
* API Directory: [https://apiclay.com/discover](https://apiclay.com/discover)
* Terms of Service: [https://apiclay.com/terms](https://apiclay.com/terms)
* Privacy Policy: [https://apiclay.com/privacy](https://apiclay.com/privacy)
* Support Email: hello@apiclay.com
* Support Contact Page: [https://apiclay.com/contact](https://apiclay.com/contact)

== Installation ==

1. Upload the `apiclay` folder to `/wp-content/plugins/apiclay`, or install the ZIP file through **Plugins > Add New > Upload Plugin**.
2. Activate **ApiClay** on the **Plugins** screen in WordPress.
3. Navigate to **ApiClay > Settings** and enter your server-side ApiClay API key from [https://apiclay.com/dashboard/keys](https://apiclay.com/dashboard/keys). Click **Test Connection** to verify (uses 0 credits).
4. Optional: Enter your public Web Client App ID (`app_...`) from [https://apiclay.com/dashboard/client-apps](https://apiclay.com/dashboard/client-apps) to enable `[apiclay_widget]` in visitor browsers.
5. Optional: Configure **ApiClay > Publisher Bridge** to expose selected Custom Post Types or WooCommerce products as a token-authenticated REST API for monetization on ApiClay.

== Frequently Asked Questions ==

= Is my secret ApiClay API key ever exposed to site visitors? =

No. Your `apiclay_*` API key is stored server-side in WordPress options, never echoed back into admin HTML inputs, and never passed into frontend JavaScript. Frontend browser widgets (`[apiclay_widget]`) strictly require a public Client App ID (`app_...`) and reject `apiclay_*` keys.

= How does caching protect my ApiClay credits? =

Successful `GET` and `HEAD` responses are cached in WordPress transients for your configured Default Cache TTL (default 300 seconds) or per-shortcode `cache="..."` attribute. Failed responses and non-GET requests are never cached. You can clear all cached responses in one click from **ApiClay > Settings**.

= Can I restrict which API routes are allowed in shortcodes and blocks? =

Yes. Add one `vendor/path` or `vendor/*` pattern per line under **Allowed Routes Allowlist** in **ApiClay > Settings**. Any route outside the allowlist is blocked before an HTTP request is sent.

= Does this plugin require WooCommerce? =

No. WooCommerce hooks are cleanly gated on `class_exists( 'WooCommerce' )` and stay completely inactive on sites without WooCommerce.

= How do I monetize my WordPress content or WooCommerce catalog on ApiClay? =

Go to **ApiClay > Publisher Bridge**, enable the bridge, select the published post types (such as `post` or `product`) you want to export, and submit the **One-Click Publish to ApiClay Marketplace** form. WordPress sends your generated OpenAPI 3.0.3 spec to `POST /v1/import`, seals your Publisher Bearer token as a private route header, and creates your listing via `POST /v1/apis` (keeping only the SHA-256 hash in WordPress). Drafts, password-protected posts, and private `_` meta keys are never exposed.

= What happens when I delete the plugin? =

`uninstall.php` removes all `apiclay_*` options and cached transients from your WordPress database, including across multisite installations.

== Screenshots ==

1. ApiClay Settings screen with masked API key, Test Connection button, caching controls, route allowlist, and URL extraction proxy configuration.
2. Gutenberg ApiClay Data block with Gateway, URL Extraction, and Browser-Safe Client App modes.
3. Extract URL to Draft Post admin importer tool.
4. Publisher Bridge screen with post type selection, SHA-256 token rotation, and ApiClay connection setup instructions.

== Changelog ==

= 1.0.0 =
* Initial release.
* Server-side ApiClay Gateway client (`https://api.apiclay.com/v1/api/<vendor>/<path>`) with strict sanitization, route allowlist, and WordPress transient caching.
* Live Account Balance (`/v1/account/status`) and Proxy Pricing Catalog (`/v1/pricing/catalog`) panels inside **ApiClay > Settings**.
* Admin MCP client (`https://api.apiclay.com/v1/mcp`) covering all 18 hosted ApiClay MCP tools (API discovery, direct calls, URL extraction, Client Apps provisioning and management, Monitors, Websets, Spec Import, and API creation).
* Vendored `@apiclay/web` browser SDK (`assets/js/vendor/apiclay-web.js`, zero external CDN) powering `[apiclay_widget]`.
* URL Extraction support (`/v1/api/apiclay/extract`) with `X-ApiClay-Html` (`markdown`, `json`, `semantic_tree`, `text`, `links`, `xhr_json`, `page_json`), `X-ApiClay-Render` (`static`, `js`, `auto`), and `X-Proxy-Config`.
* Shortcodes: `[apiclay]`, `[apiclay_extract]`, and browser-safe `[apiclay_widget]`.
* Gutenberg `apiclay/data-block` block with server-side rendering.
* Admin URL-to-Draft Post Importer (`edit_posts` capability and nonce verification).
* Token-authenticated read-only Publisher Bridge REST API, OpenAPI 3.0.3 generator, and 1-click Publish to ApiClay (`POST /v1/import` to `POST /v1/apis`).
* Optional WooCommerce product and order enrichment hooks.

== Upgrade Notice ==

= 1.0.0 =
Initial release of the ApiClay WordPress plugin.
