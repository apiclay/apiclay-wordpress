# Privacy Notice for ApiClay WordPress Plugin

Maintained by **ApiClay Team** ([https://apiclay.com](https://apiclay.com)).
Privacy and support contact: [hello@apiclay.com](mailto:hello@apiclay.com) | [https://apiclay.com/privacy](https://apiclay.com/privacy) | [https://apiclay.com/contact](https://apiclay.com/contact)

## Overview

This plugin connects your WordPress and WooCommerce site to ApiClay services (`https://api.apiclay.com` and `https://apiclay.com`) to execute configured REST API calls, extract public webpages, check live account balance and proxy pricing, manage Client Apps, Monitors, and Websets over MCP, and optionally publish selected WordPress content through a token-authenticated REST API.

## Data Sent to ApiClay and Upstream API Providers

All outbound requests occur only when triggered by an administrator action, a shortcode or Gutenberg block placed on a page, or an opted-in WooCommerce hook:

1. **Unified REST Gateway (`https://api.apiclay.com/v1/api/<vendor>/<path>`):** When a server-side `[apiclay]` shortcode, Gutenberg `ApiClay Data` block, or WooCommerce enrichment hook executes (and is not served from WordPress transient cache), your WordPress server sends the configured vendor slug, route path, query parameters or request body, and your server-side `Authorization: Bearer` API key to ApiClay. ApiClay forwards the declared public route inputs to the selected upstream API provider to fulfill the request and never forwards your ApiClay API key upstream.
2. **URL Extraction (`https://api.apiclay.com/v1/api/apiclay/extract`):** When using `[apiclay_extract]`, the Gutenberg block in extract mode, or **ApiClay > URL Importer**, your WordPress server sends the target public URL, extraction control headers (`X-ApiClay-Html`, `X-ApiClay-Render`, optional `X-ApiClay-Html-Selector`, and required `X-Proxy-Config`), and your server-side API key to ApiClay. Localhost and private IP targets are blocked before requests are sent.
3. **ApiClay `/v1/` REST API (`https://api.apiclay.com/v1/account/status`, `/v1/pricing/catalog`, `/v1/import`, `/v1/apis`, `/v1/catalog/*`):** When an administrator with `manage_options` capability refreshes account balance, loads live proxy pricing, searches catalog routes, or submits the 1-click **Import & Publish to ApiClay** form in **ApiClay > Publisher Bridge**, your WordPress server sends authenticated `Authorization: Bearer` requests to ApiClay. For 1-click publishing, WordPress sends your generated OpenAPI 3.0.3 JSON to `/v1/import` and creates a Custom HTTP API listing via `/v1/apis` with your WordPress Publisher Bearer token stored as a private header on ApiClay.
4. **Hosted MCP Server (`https://api.apiclay.com/v1/mcp`):** When an administrator with `manage_options` capability clicks **Test Connection** or invokes any of the 18 hosted ApiClay MCP tools (`apiclay_search_apis`, `apiclay_describe_api`, `apiclay_call_api`, `apiclay_extract_url`, `apiclay_client_apps_list`, `apiclay_client_app_create`, `apiclay_client_app_add`, `apiclay_client_app_update`, `apiclay_client_app_call`, `apiclay_monitor_list`, `apiclay_monitor_create`, `apiclay_monitor_update`, `apiclay_monitor_delete`, `apiclay_webset_create`, `apiclay_webset_status`, `apiclay_webset_results`, `apiclay_import_spec`, and `apiclay_api_create`), your WordPress server sends authenticated JSON-RPC 2.0 requests using your server-side API key. For billed route or extraction tools, the inputs you provide are forwarded through ApiClay to the chosen upstream API provider or target webpage.
5. **Browser-Safe Client Apps (`https://api.apiclay.com/v1/client-apps/device`, `/v1/client-apps/swap`, `/v1/api/<route>`):** When a visitor loads a page containing `[apiclay_widget]` or a Client App block, the visitor's browser loads the bundled local `@apiclay/web` script (`assets/js/vendor/apiclay-web.js`, zero external CDN), sends your public Client App ID (`app_*`) to ApiClay to receive an anonymous device pass stored in browser `sessionStorage`, and calls only the vendor routes allowed by that Client App's permission group.

## Credential and Token Handling

- **Server-side Bearer API keys:** This WordPress plugin authenticates server-side requests exclusively using your buyer API key (`apiclay_*`) created at [https://apiclay.com/dashboard/keys](https://apiclay.com/dashboard/keys). It does not run an OAuth 2.1 flow inside WordPress (ApiClay's OAuth 2.1 server is used separately by compatible MCP AI assistants). Your API key is stored only in WordPress server-side options (`apiclay_settings`), is never echoed back into admin HTML inputs, and is never passed into frontend HTML or JavaScript.
- **Public Client App IDs:** Browser widgets accept only public `app_*` IDs and reject `apiclay_*` secret keys and `apiclay/*` platform routes before any network request is made.
- **Own-proxy credentials:** If you choose to route webpage extraction through your own proxy in **ApiClay > Settings**, your proxy host and port, username, and password are stored server-side in WordPress options (`apiclay_settings`), never echoed back into password inputs or frontend JavaScript, cleared automatically if you switch to a different proxy host without supplying a new password, and transmitted only over HTTPS to ApiClay when an extraction request executes.
- **Publisher Bridge tokens:** When you enable **ApiClay > Publisher Bridge**, WordPress stores only the SHA-256 hash of your publisher token and verifies incoming `Authorization: Bearer` or `X-ApiClay-Publisher-Token` headers in constant time via `hash_equals()`. Tokens passed in URL query strings are rejected. If you use 1-click **Import & Publish to ApiClay**, the plaintext token is sent server-side over HTTPS directly into your ApiClay listing's private header configuration while WordPress continues storing only the SHA-256 hash.

## WordPress Content and WooCommerce Data Minimization

- **Publisher Bridge (`/wp-json/apiclay/v1/export/<post_type>`):** Disabled by default. When enabled, it exports only administrator-selected post types with `post_status = 'publish'` and no post password, responds with `Cache-Control: private, no-store`, and blocks all private meta keys starting with `_` (preventing accidental exposure of WooCommerce billing, customer, or payment metadata).
- **WooCommerce hooks:** Inactive unless WooCommerce is installed. Order enrichment is disabled by default and sends only minimal non-PII fields (`order_id`, `currency`, `total`, `billing_country`, `item_count`) unless explicitly customized by the site owner via WordPress filters.
- **Caching:** Successful `GET` and `HEAD` responses are cached locally in WordPress transients for the configured TTL to minimize external requests and protect credits.

## Data Retention and Removal

- **Inside WordPress:** Uninstalling the plugin runs `uninstall.php`, which deletes `apiclay_settings`, `apiclay_publisher_settings`, `apiclay_cache_version`, and all `_transient_apiclay_*` records across single-site and multisite installations.
- **On ApiClay:** Request logs, Client App telemetry, and account records processed by ApiClay are governed by the ApiClay Privacy Policy ([https://apiclay.com/privacy](https://apiclay.com/privacy)) and Terms of Service ([https://apiclay.com/terms](https://apiclay.com/terms)). You can revoke API keys or pause Client Apps immediately in your ApiClay dashboard.

## Contact

For privacy inquiries, data deletion requests, or security reports, contact **ApiClay Team** at [hello@apiclay.com](mailto:hello@apiclay.com) or visit [https://apiclay.com/contact](https://apiclay.com/contact).
