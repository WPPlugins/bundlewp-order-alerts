=== BundleWP Order Alerts for WooCommerce ===
Contributors: bundlewpofficial
Tags: woocommerce, order notifications, email alerts, smtp, abandoned cart
Requires at least: 6.0
Tested up to: 7.1
Requires PHP: 7.4
Stable tag: 1.3.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Instant WooCommerce order alerts by email — plus Telegram & WhatsApp alerts in the Pro plan.

== Description ==

BundleWP Order Alerts tells you the moment something happens in your WooCommerce store — a new order, a failed payment, a cancellation, a completion or a refund — by email, to you and to your customers. It can send every WordPress email through your own SMTP account, and there is no middleman service and nothing to subscribe to for the email alerts.

**Telegram and WhatsApp alerts are part of the Pro plan.** The Pro version (BundleWP Order Alerts Pro, $19 one-time at bundlewp.com) adds Telegram alerts and WhatsApp alerts for the admin, WhatsApp alerts for customers, and abandoned cart follow-ups by WhatsApp. Get it here: https://bundlewp.com/product/bundlewp-order-alerts-for-woocommerce/

The settings live in their own top-level **Order Alerts** menu in the WordPress admin, organised into tabs: Email & SMTP, Telegram, WhatsApp, Admin Alerts, Customer Alerts, Cart Follow-ups and Templates. The Telegram and WhatsApp tabs show what the Pro plan includes.

**What you get (free)**

* **Email alerts** to the store admin email (plus one optional extra recipient), with a built-in **SMTP settings** section so all WordPress email — order mails, password resets, everything — sends through your own mail account for free.
* **Events you choose:** new order, pending payment order, on-hold order, failed order, cancelled order, completed order, and refunds (full or partial, with the refund amount and reason).
* **Failed-order and pending-payment alerts always include the customer's pay link**, so you can follow up and recover the sale.
* **High-value order alerts:** set a threshold and get a special email alert for big orders.
* **Daily sales summary:** one email a day (at the time you choose) with the day's order count, total sales and refunds.
* **Review alerts:** get told the moment a product review is approved, with the star rating and review text.
* **Stock alerts:** low-stock and out-of-stock alerts per product (at most one per product every 12 hours, so no spam).
* **Customer email alerts with the same event rules as the admin alerts:** optionally email the customer too — order confirmed, pending payment (always with their pay link), order on hold, order completed, order cancelled, refund processed, and failed payment (always with their pay link) — using its own friendly template.
* **Abandoned cart email follow-ups:** when a customer fills a cart but does not check out, the plugin remembers the cart and follows up by email — a reminder after the delay you set, a price-drop alert when an item in the cart gets cheaper, and a low-stock alert when an item is about to run out. Each cart gets at most one of each message, and follow-ups stop the moment the customer orders. Tracked carts are listed under **Order Alerts → Pending Carts**.
* **One message template** for the admin email alerts with placeholders: {site_name}, {order_id}, {status}, {total}, {currency}, {customer_name}, {customer_email}, {items}, {pay_link}, {order_date}, plus a separate customer template and separate cart follow-up templates.
* **A test button** for email — save your settings, send a test, and know it works before the first real order.
* Duplicate protection: each order event is only ever sent once per order, for admin and customer alerts alike.

**What the Pro plan adds**

* Telegram alerts for the admin, through the free Telegram Bot API.
* WhatsApp alerts for the admin, through your own Meta WhatsApp Cloud API account.
* WhatsApp alerts to customers for their own orders.
* Abandoned cart follow-ups by WhatsApp.
* Extra high-value alert recipients on Telegram and WhatsApp, and test buttons for both channels.

Pro is a one-time $19 purchase at bundlewp.com — no subscription and no license key; installing the Pro plugin is all it takes, and your settings from this free version carry over: https://bundlewp.com/product/bundlewp-order-alerts-for-woocommerce/

**Private by design**

BundleWP Order Alerts has no tracking, no analytics, no external assets and no account on any third-party server. Email is sent through your own WordPress site and the mail account you configure. The external services are documented in the External services section below.

== External services ==

This free version sends email only. It connects to the mail server you configure yourself in the plugin settings (your hosting mailbox, Gmail, or any SMTP provider). Email is sent through your own mail account only; the plugin does not route email through any server of its own, and it contains no tracking or analytics.

The **Pro version** additionally connects to the following third-party services, only when you enable them there and only with your own accounts and credentials:

**Telegram Bot API** (api.telegram.org)
The Pro version connects to the Telegram Bot API to send alert messages to the store admin's own Telegram chat, using a bot the admin creates with @BotFather. When an enabled order event happens (or the admin clicks the Telegram test button), the Pro version sends the admin's bot token (for authentication), the chat ID from the settings, and the message text — which contains order details such as the order number, status, total, customer name and email, and the items bought.
Service terms: https://telegram.org/tos
Privacy policy: https://telegram.org/privacy

**Meta WhatsApp Cloud API** (graph.facebook.com)
The Pro version connects to Meta's WhatsApp Cloud API to send alert messages to the admin's own WhatsApp number and, when customer alerts are enabled, to customers' WhatsApp numbers, using the admin's own Meta app. When an enabled event happens (or a test message is sent), the Pro version sends the admin's access token (for authentication), the recipient's phone number, and the message text — which contains order details such as the order number, status, total, customer name and email, and the items bought.
Service terms: https://www.whatsapp.com/legal/business-terms
Privacy policy: https://www.facebook.com/privacy/policy

== Installation ==

1. Upload the `bundlewp-order-alerts` folder to `/wp-content/plugins/`, or install the zip via Plugins → Add New → Upload.
2. Activate the plugin. (WooCommerce must be installed and active.)
3. Go to **Order Alerts** in the WordPress admin menu.
4. Email alerts are on by default. Optionally enable SMTP and fill in your mail server details, then send a test email.
5. Choose which order events notify the admin (Admin Alerts tab), adjust the message template if you like (Templates tab), and save.
6. Optional extras: high-value order threshold and the daily sales summary time (Admin Alerts tab), customer email alerts with the same event rules (Customer Alerts tab), and abandoned cart email follow-ups (Cart Follow-ups tab).
7. For Telegram and WhatsApp alerts, get the Pro plan — the Telegram and WhatsApp tabs inside the settings explain what it includes.

== Frequently Asked Questions ==

= Is BundleWP Order Alerts really free? =

Yes. This plugin is free and open source (GPLv2), and every feature listed as free above — all email alerts, customer email alerts, abandoned cart email follow-ups, SMTP settings, the daily summary, review and stock alerts — works without paying anything. Telegram and WhatsApp alerts are the Pro plan: a one-time $19 purchase at bundlewp.com, no subscription.

= How do I get Telegram and WhatsApp alerts? =

They are part of BundleWP Order Alerts Pro ($19 one-time): https://bundlewp.com/product/bundlewp-order-alerts-for-woocommerce/ — install the Pro plugin and your settings from this free version carry over. In Pro, Telegram works through a bot you create with @BotFather (the Telegram Bot API itself is free), and WhatsApp works through your own Meta WhatsApp Cloud API app (free to create; Meta's own pricing rules for conversations may apply to your account, and outside the 24-hour customer service window WhatsApp may require an approved template message).

= What is the daily sales summary? =

One email per day, at the time you pick (default 21:00, your site timezone), with the day's paid order count (processing, completed and on-hold), total sales, and the number and total of refunds. It uses WP-Cron, so it runs whenever your site gets traffic or a real cron.

= How do customer alerts work? =

Turn on Customer alerts and choose the events — the same rules as the admin alerts: order confirmed, pending payment (which always includes the customer's pay link), order on hold, order completed, order cancelled, refund processed and failed payment (which always includes the customer's pay link). Customers are reached by email (their billing email, sent through your SMTP settings when enabled). Customer alerts by WhatsApp are a Pro feature.

= How do abandoned cart follow-ups work? =

When a signed-in customer changes their cart, or a guest types their email at checkout, the plugin saves the cart (email, phone if known, items, total). After the delay you set (default 2 hours), an hourly check sends at most one message per cart per run: first a price-drop alert if an item got cheaper, otherwise a low-stock alert if an item is nearly out of stock, otherwise a one-time reminder. Each alert type is sent at most once per cart, follow-ups stop as soon as the customer places an order, and in this free version the messages go out by email. (WhatsApp follow-ups are a Pro feature.) You can see every tracked cart under Order Alerts → Pending Carts.

= What counts as a high-value order? =

Any order whose total reaches the threshold you set, when it becomes processing, on-hold or completed. The alert is sent once per order, marked as a high-value order.

= Which SMTP settings should I use? =

Use the outgoing mail settings of your mail provider. Common choices: TLS with port 587, or SSL with port 465. For Gmail, use smtp.gmail.com, port 587, TLS, your Gmail address as the username and an App Password as the password.

= Will a failed notification break my checkout? =

No. Every send is checked and wrapped so failures are only logged (when WP_DEBUG is on). Checkout and order processing always continue normally.

= Does it work with HPOS (High-Performance Order Storage)? =

Yes. BundleWP Order Alerts declares compatibility with WooCommerce custom order tables (HPOS).

== Changelog ==

= 1.3.0 =
* Telegram and WhatsApp alerts are now part of the Pro plan (BundleWP Order Alerts Pro, $19 one-time at bundlewp.com). The Telegram and WhatsApp tabs in Settings now show a Pro panel with a link to buy it, instead of the credential forms.
* This free version now sends alerts by email only — admin alerts, customer alerts and abandoned cart follow-ups by email all keep working in full, including SMTP settings, the daily sales summary, review alerts, stock alerts and high-value order alerts.
* Settings saved by older versions for Telegram and WhatsApp are simply ignored by this version (nothing is sent on those channels, and no errors are shown). If you buy Pro, install the Pro plugin and your settings carry over.
* Fixed the readme short description being longer than the 150 characters wordpress.org allows.

= 1.2.0 =
* Renamed from OrderPing to BundleWP Order Alerts for WooCommerce (new plugin file and text domain; all settings, order meta and cron hooks are unchanged, so existing setups keep working).
* External services are now fully documented in the readme: the Telegram Bot API and the Meta WhatsApp Cloud API, what data is sent and when, with links to their terms and privacy policies.
* Customer alerts now follow the same full event rules as the admin alerts: pending payment (always with the customer's pay link), on-hold and cancelled events join order confirmed, completed, refund processed and failed payment.
* New abandoned cart follow-ups: carts are remembered and customers get a reminder after a configurable delay, a price-drop alert when a cart item gets cheaper, and a low-stock alert when a cart item is almost out of stock — by email and/or WhatsApp, each at most once per cart, stopping as soon as the customer orders.
* Settings moved to a separate top-level "Order Alerts" admin menu with feature tabs (Email & SMTP, Telegram, WhatsApp, Admin Alerts, Customer Alerts, Cart Follow-ups, Templates) and a new read-only Pending Carts page.
* Removed the load_plugin_textdomain() call (no longer needed for WordPress.org-hosted plugins).

= 1.1.0 =
* New admin alerts: pending payment orders (with pay link) and on-hold orders as their own events.
* High-value order alerts with a configurable threshold, plus optional extra Telegram chat and WhatsApp number that receive only these alerts.
* Daily sales summary via WP-Cron at a configurable time: order count, total sales and refunds for the day.
* New product review alerts (product, star rating, reviewer, excerpt).
* Low-stock and out-of-stock alerts, duplicate-guarded to one per product every 12 hours.
* Customer alerts: order confirmed, order completed, refund processed and failed payment (with pay link) sent to the customer by email and WhatsApp, with their own message template and a default country code setting for phone numbers.
* Uninstall now also clears the daily summary cron event and the stock-alert transients.

= 1.0.0 =
* First release.
* Email order alerts with built-in free SMTP settings and a test email button.
* Telegram order alerts via the free Bot API, with a test message button.
* WhatsApp order alerts via your own Meta WhatsApp Cloud API account, with a test message button.
* Events: new, failed (with pay link), cancelled, completed and refunded orders.
* One shared message template with order placeholders.
* Duplicate-alert protection per order and event.
* HPOS compatible.
