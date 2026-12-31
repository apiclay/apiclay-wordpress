# Privacy

This page explains what the ApiClay plugin for WordPress sends, what it stores, and how to remove it. ApiClay Team maintains the plugin. For questions, write to [hello@apiclay.com](mailto:hello@apiclay.com) or use the [contact page](https://apiclay.com/contact).

## What is sent to ApiClay

The plugin talks to `https://api.apiclay.com`. It sends data when an administrator uses a tool, when a page with a shortcode, block or widget is shown, and when a WooCommerce hook that you turned on runs.

| When | What is sent |
|---|---|
| An API is called (`/v1/api/`) | The route, its inputs and your API key. ApiClay passes the inputs, but not your key, to the provider of that API. |
| A web page is read (`/v1/api/apiclay/extract`) | The address of the page, how to read it, your API key, and your own proxy login if you saved one. |
| Credits or prices are shown (`/v1/account/status`, `/v1/pricing/catalog`) | Your API key. |
| An administrator searches for APIs, tests the connection, or manages widgets, monitors and bulk jobs (`/v1/catalog/`, `/v1/mcp`) | What was typed or chosen, and your API key. |
| An administrator publishes the site's own API (`/v1/import`, `/v1/apis`) | A description of the API, the listing details, your API key, and the Publisher token that ApiClay needs to read your site. |
| A visitor opens a page with a widget (`/v1/client-apps/device`, `/v1/client-apps/swap`, `/v1/api/`) | Your public App ID and the inputs of the widget, sent by the visitor's browser. ApiClay sees the visitor's IP address, as any website does. Your API key is not sent. |
| A bulk job is started | The chosen product details, such as name, SKU or barcode, and the product number. Customer and order data are not sent. |
| A monitor is made | The route, its inputs, and the address of your site that receives its messages. |

A widget keeps a short-lived pass in the browser's `sessionStorage`. The browser removes it when the tab is closed.

**Orders:** nothing is sent unless a developer turns it on with a filter. Then the order number, currency, total, billing country and number of items are sent. The developer can change this list.

**Publisher Bridge:** off by default. When it is on, anyone with your token can read the published posts of the types you chose. Posts with a password and fields that start with `_` are never included.

## What is stored in WordPress

- Your API key and your own proxy login, in the WordPress database. They are not sent to visitors. After you save them, only a few characters of the API key are shown, and the proxy password is not shown.
- A hash of the Publisher token, not the token itself.
- Saved widgets, monitors, bulk jobs, and the old prices needed for undo.
- The old values of the last product update, saved on each changed product until you undo it or start another one. Deleting the plugin removes them.
- Answers of APIs, in the WordPress cache for the time you set.
- Details that you save on posts, products and orders.

The plugin signs in to ApiClay with your API key only. It does not run an OAuth 2.1 flow inside WordPress.

## How to remove it

Deactivating the plugin pauses the monitors made on this site. Deleting it removes its settings, widgets, monitor and job lists, and cached answers, on every site of a multisite network. Posts and products stay, with the details that were saved on them.

ApiClay keeps its own records, such as request logs, under its [Privacy Policy](https://apiclay.com/privacy) and [Terms](https://apiclay.com/terms). You can revoke your API key in the [dashboard](https://apiclay.com/dashboard/keys) at any time. To ask for deletion of your data, write to [hello@apiclay.com](mailto:hello@apiclay.com).
