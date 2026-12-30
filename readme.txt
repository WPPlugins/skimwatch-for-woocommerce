=== SkimWatch for WooCommerce ===
Contributors: wpexpertshub, jodhavishalsingh
Tags: woocommerce, checkout, security, pci dss, content security policy
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 7.4
WC requires at least: 10.0
WC tested up to: 11.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lists every script on your WooCommerce checkout, shows which plugin or setting added it, and emails you when one appears or changes.

== Description ==

Card skimmers ("Magecart" attacks) hide a few lines of JavaScript on the checkout page and copy what customers type. They usually get in through a setting, a widget, a code-snippet plugin or a hacked plugin file, and the shop owner finds out weeks later from the bank.

SkimWatch keeps an eye on the pages where customers pay. It keeps a list of every script on them, tells you where each one came from, and emails you as soon as a script is added, changed or removed. You approve the scripts you expect, with a short reason, and keep that list as evidence for PCI DSS requirements 6.4.3 and 11.6.1.

Your customers see nothing: the plugin adds no banner, no field and no step to the checkout. Everything is under **WooCommerce → SkimWatch**, for shop managers only.

### ⭐ [Get SkimWatch Pro](https://wpexpertshub.com/plugins/skimwatch-pro-for-woocommerce/)

> **Want to stop a skimmer, not only hear about it?**
> SkimWatch Pro blocks scripts you have not approved, limits where scripts may send data, and refuses fake orders and stolen-card testing.
> **[👉 See all Pro features and screenshots](https://wpexpertshub.com/plugins/skimwatch-pro-for-woocommerce/)**

= How it works =

1. **It reads the payment pages as they are sent.** Checkout (block and classic), Pay for order, Add payment method and any extra checkout addresses you list (for example a FunnelKit or CartFlows checkout). The cart and the order-received page can be watched too.
2. **It lists every script, with its owner.** Scripts loaded through WordPress are named by their plugin or theme. Scripts printed another way are traced to the plugin that printed them, or to the exact setting they are stored in (a widget, a code-snippet plugin's footer box, a page builder setting, a theme option).
3. **You approve what belongs there.** A first review approves the scripts your plugins and theme load through WordPress in one step, with a reason; anything printed another way is shown one by one. After that you decide on each new script. The reason, the person and the date are kept.
4. **It tells you when something changes.** A new script, a changed script or a script that is gone sends one email, with what changed, where it came from and a link to review it. Several changes become one email, with an hourly limit.
5. **It checks on its own.** Weekly, daily, twice a day or every hour, as you choose. A scheduled check loads your checkout with a product in the cart (and your extra checkout addresses, the cart and a product page when you watch them), compares what it finds with your list and records the result, so a change is found even on a quiet shop. The request looks like a normal shopper's, because skimmers often stay silent for scanners. Pay for order and Add payment method pages are recorded when customers use them. It creates no order, customer or product.
6. **The browser reports too (report-only).** Payment pages carry a report-only Content Security Policy: the shopper's browser reports scripts that are not on your list, but nothing is blocked and the checkout works exactly as before.

= Features =

* **Script list for every payment page** - external files, inline code, modules, inline event handlers (onclick and similar), `javascript:` links, and frames and forms that point to other sites.
* **File fingerprints** - many skimmers are written into a script file the page already loads, so the address and version stay the same. SkimWatch keeps a SHA-384 fingerprint of every script file of your own site on these pages, reads the files again at every check and once a day, and sends a critical alert when one was edited without an update.
* **Compared with the originals (optional)** - when you switch it on, files of WordPress and of plugins from WordPress.org are compared with the published checksums of the same version. A normal update of an approved file needs no new approval and sends no email; a file that is not the original is reported, even if it was changed before you installed SkimWatch.
* **Who added it** - the plugin, the theme, WordPress itself, or the stored setting a script was hidden in.
* **Approve or reject with a reason** - the decision, the reason, the person and the date are kept for every script.
* **Change alerts by email** - new, changed and removed scripts, failed scheduled checks, and missing security headers.
* **No false alarms from normal checkouts** - cart contents, customers and security tokens change on every visit; the plugin recognises the same script with different data, while one added line of code is reported.
* **Every visit counts on a small shop** - the first 200 views of the payment pages each day are all recorded (you choose the number), because some skimmers show themselves to few visitors only. On busy days a share of the views is recorded after that.
* **Scheduled check** - weekly, daily, twice a day or hourly, with a history of every run (and a button to run it now).
* **Report-only Content Security Policy** with a fresh random nonce on every page view, and a report endpoint that is rate limited and stores no personal data.
* **Evidence export** - the script register as a CSV file (script, page, owner, status, reason, who approved it, when it was first and last seen).
* **WP-CLI** - `wp wphub-skimwatch status|check|mode|scripts|approve|reject|baseline|export`.
* **Fast** - pages that are not payment pages get no extra work; a typical checkout page is read in about 5 ms, and on a busy shop only a share of the views is read.

= ⭐ Upgrade to SkimWatch Pro =

**From watching to protecting.** This free plugin lists, checks and alerts, and never blocks anything. SkimWatch Pro is a separate, complete plugin that also takes action. It takes over your script list, decisions and history.

* ✅ **Script blocking** - a script you have not approved does not run on your payment pages, with a readiness list, one-click undo and an automatic fall-back if orders drop.
* ✅ **Destination policy** - choose the outside addresses that scripts on the payment pages may send data to.
* ✅ **Fake orders and card testing** - refuse orders from bots that try stolen cards, with limits, block and allow lists and a list of every attempt.
* ✅ **Fake payment form detection** - an alert when card fields or a payment frame appear that are not on your list.
* ✅ **Payment presets** - Stripe, WooPayments, PayPal, Square, Braintree, Authorize.net and more.
* ✅ **Watch the hiding places** - code added to settings, snippets, widgets, page builders and must-use plugins, with who added it.
* ✅ **Evidence pack** - one ZIP with the register, changes, checks and a printable summary for your payment provider or assessor.
* ✅ **Webhook and daily summary** - more ways to be told.

One-time payment, with updates and support included.

### [👉 Get SkimWatch Pro](https://wpexpertshub.com/plugins/skimwatch-pro-for-woocommerce/)

= Privacy =

SkimWatch stores no personal data of shoppers. Browser reports keep only the kind of page (for example Checkout), the website a script belongs to and the kind of rule. The address of the page, the path of an outside address, code samples and the sender's IP address are not kept; a script that is already on your list is named with the address on that list. Reports are counted together with identical ones and deleted after 90 days. A suggested paragraph for your privacy policy is added under Settings → Privacy.

= For developers =

* `wphub_skimwatch_current_page` - decide which page key (checkout, pay, add_payment_method, extra, cart, product, thankyou) a request is.
* `wphub_skimwatch_script_directives` - add sources to the script policy.
* `wphub_skimwatch_stored_settings` - teach the setting search about your plugin's option names.
* `wphub_skimwatch_sample` - decide whether a page view is read.
* `wphub_skimwatch_time_budget` - seconds a page may take to read (default 1); a slower page is served unchanged.
* `wphub_skimwatch_emailed_types` - which kinds of change are emailed.
* `wphub_skimwatch_headers` - the headers a watched page sends.
* `wphub_skimwatch_headers_sent` (action) - runs after those headers were sent, with the list and the page key.
* `wphub_skimwatch_emailed_severities` - which severities are emailed right away (default: warning and critical).
* `wphub_skimwatch_event_added` (action) - runs when a new change is recorded, with its id, type, severity and page key.
* `wphub_skimwatch_report_stored` (action) - runs after a browser report was stored, with the cleaned report.
* `wphub_skimwatch_overview_cards`, `wphub_skimwatch_policy_cards`, `wphub_skimwatch_evidence_cards` (actions) - print more cards on those tabs.

= Documentation and links =

* [Documentation](https://wpexpertshub.com/docs/skimwatch-for-woocommerce/index.html)
* [Plugin page](https://wpexpertshub.com/plugins/skimwatch-for-woocommerce/)
* [Guide: monitor WooCommerce checkout scripts for PCI DSS](https://wpexpertshub.com/monitor-woocommerce-checkout-scripts-pci-dss/)
* [Support forum](https://wordpress.org/support/plugin/skimwatch-for-woocommerce/)

== External services ==

By default SkimWatch contacts no outside server.

If you tick **Compare the files of WordPress and of plugins from WordPress.org with their originals** on the Settings tab, it compares the script files of WordPress and of plugins from WordPress.org with the originals. For that your site asks WordPress.org for lists of checksums, in the background, when a script file is new or changed, after an update, and again after a week when there was no answer:

* `https://api.wordpress.org/core/checksums/` - sends your WordPress version and language.
* `https://downloads.wordpress.org/plugin-checksums/` - sends the folder name and version of the plugin the file belongs to.

As with any request, WordPress.org sees your server's IP address. No site address, shop data or customer data is sent. Untick the setting to stop. WordPress.org: [privacy policy](https://wordpress.org/about/privacy/).

== Installation ==

1. Install and activate WooCommerce (10.0 or later).
2. Install SkimWatch from Plugins → Add Plugin, or upload the zip, and activate it.
3. Open **WooCommerce → SkimWatch** and click **Run the check now** (or visit your checkout once with a product in the cart) to build the list.
4. Do the **First review** on the Overview tab: approve the scripts your plugins and theme load through WordPress, with a reason, and look at the others one by one on the **Scripts** tab.
5. On the **Settings** tab, enter the email addresses for alerts and any extra checkout addresses.

== Frequently Asked Questions ==

= Will my customers see anything? =

No. The plugin adds nothing visible to the checkout. Customers' browsers receive one extra header and the scripts get a nonce attribute; both are invisible. The admin screens are only for users who can manage WooCommerce.

= Does it block scripts? =

No. It lists, reports and alerts. The browser policy is report-only, so nothing is ever blocked and the checkout behaves exactly as before. Blocking is part of [SkimWatch Pro](https://wpexpertshub.com/plugins/skimwatch-pro-for-woocommerce/), a separate plugin.

= Does this make my store PCI compliant? =

No plugin can do that on its own. SkimWatch gives you the inventory, the written reasons and the regular change check that PCI DSS 6.4.3 and 11.6.1 ask for, as evidence for your self-assessment or your assessor. Whether that is enough for your store is for your acquirer or assessor to decide.

= Will it slow down my checkout? =

Pages other than payment pages get no extra work (measured at under 0.01 ms). On payment pages a typical checkout is read in about 5 ms; the first 200 views of a day are read, then one view in ten (both can be changed). Script files are fingerprinted after the page was sent. A page larger than 4 MB, or one that takes longer than one second to read, is served unchanged and the problem is logged.

= Does the plugin contact any outside server? =

Not by default. Only when you switch on the comparison of script files with their originals does your site ask WordPress.org for checksums (see External services). Nothing about your shop or your customers is sent. The scheduled check loads your own payment pages from your own site. Browser reports are sent by shoppers' browsers to your own site. Alerts are sent with your site's normal email.

= I get an alert that a script file was edited. What now? =

If you or your developer changed the file, approve it with a reason. If nobody did, treat it as a break-in: put the original file back (install the plugin or theme again), change the passwords of all administrators and your hosting, and ask your host or a specialist to look for the way in.

= Can an attacker hide from the scheduled check? =

It is harder than with a scanner: the request uses a common browser's name, normal headers and no mark that names SkimWatch. It still comes from your own server's address, which careful code could recognise. That is why shoppers' own page views are recorded too, and script files are read straight from the disk.

= What happens when a new script appears? =

You get one email that names the page, the script, where it came from (a plugin, the theme or a stored setting) and a link to review it. On the Scripts tab you approve or reject it with a reason. Until you decide, it is marked **Needs review**.

= My checkout is on its own page (FunnelKit, CartFlows, a page builder). =

Pages with the WooCommerce checkout block or shortcode are found automatically. Other checkout addresses can be added on the Settings tab under **Extra checkout addresses**.

= The scheduled check says the page came from a cache. =

Payment pages must not be served from a page cache. Exclude the checkout, cart and My Account pages in your cache plugin or at your host (most caching plugins do this already for WooCommerce).

= Where can I get support? =

Please open a topic in the [support forum](https://wordpress.org/support/plugin/skimwatch-for-woocommerce/). For SkimWatch Pro, please [contact us](https://wpexpertshub.com/contact-us/) directly: the WordPress.org forum is for the free plugin only.

= What does uninstalling delete? =

By default nothing: your script list, decisions and history are kept in case you reinstall. Switch off **Keep the script list and history when the plugin is deleted** on the Settings tab first if you want the plugin's tables and settings deleted.

== Screenshots ==

1. Overview: the payment pages, how many scripts are approved or waiting for review, and the latest scheduled check.
2. Scripts on the payment pages, each with the plugin, theme or setting that added it and its status.
3. One script: where it was found, who added it, its history, and approve or reject with a reason.
4. Changes: new, changed and removed scripts, browser reports and failed checks, by importance.
5. The report-only Content Security Policy the payment pages send, and the browser reports it collected.
6. Evidence: the scheduled check with its history and the script register to export as CSV.
7. Settings: mode, extra checkout addresses, alert emails, the scheduled check and what to keep on uninstall.
8. The alert email for a new script, with the page, the script, where it came from and a link to review it.
9. The same screens on a phone.

== Changelog ==

= 1.0.0 - 2026-12-30 =
* First release: script inventory for the payment pages with the plugin, theme or setting that added each script; approvals with reasons; email alerts for new, changed and removed scripts; scheduled checks; fingerprints of script files, with an optional comparison with the originals on WordPress.org; report-only Content Security Policy with a report endpoint; CSV export of the script register; WP-CLI commands.

== Upgrade Notice ==

= 1.0.0 =
First release.
