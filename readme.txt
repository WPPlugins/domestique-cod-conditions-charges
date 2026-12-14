=== Domestique COD Conditions & Charges for WooCommerce ===
Contributors: domestiqueapps
Tags: cash on delivery, cod, woocommerce, payment fee, checkout
Requires at least: 6.7
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Hide Cash on Delivery by location, cart or customer, and add a COD fee. Imports your Smart COD settings in one click.

== Description ==

COD Conditions & Charges adds the controls WooCommerce's built-in **Cash on delivery** payment method is missing:

**Hide or allow COD by**

* country, state/region, postcode (wildcards like `00*` and ranges like `55400...55600`) and city
* shipping zone and shipping method (any method type or one specific method in one zone)
* products, product categories and shipping classes — when at least one item or all items match
* customer role, including guests
* minimum and maximum order total, maximum weight
* carts with only virtual products

Each rule can work both ways: "hide COD for these" or "allow COD only for these".

**COD fee**

* fixed amount or percentage of the order (products, or products + shipping)
* minimum and maximum for percentage fees, optional rounding
* no fee above an order total
* a different fee (or no fee) per shipping method, e.g. free for local pickup
* custom label, taxable with a tax class of your choice

**Tell customers why**

Show a message when COD is unavailable — one default message or a different one per reason.

**Moving from Smart COD**

The Smart COD plugin was closed on WordPress.org. Its settings are still stored in your WooCommerce database. COD Conditions & Charges detects them and imports countries, states, postcodes, cities, zones, shipping methods, products, categories, shipping classes, roles, messages and fees in one click. Your old data is not changed.

**Works with**

* the classic checkout and the Cart & Checkout blocks
* High-Performance Order Storage (HPOS)

**Privacy**

The plugin does not send any data outside your store. No tracking, no external services, no account needed.

== Installation ==

1. Install and activate the plugin (WooCommerce must be active).
2. Make sure WooCommerce → Settings → Payments → **Cash on delivery** is enabled.
3. Go to **WooCommerce → COD Conditions & Charges**, set your rules and fee, and save. If you used Smart COD, click **Import Smart COD settings** first.

== Frequently Asked Questions ==

= Does it replace WooCommerce's Cash on delivery? =

No. It works with the built-in Cash on delivery method and only decides when it is shown and what fee it adds. WooCommerce's own "Enable for shipping methods" setting keeps working too.

= Which address is used? =

The shipping address, or the billing address when the order does not need shipping.

= Is the order total with or without tax? =

Products after discounts, without shipping. Tax is included when your cart displays prices including tax.

= What happens to my Smart COD settings? =

They stay where they are. The import copies them; you can import again at any time.

= Developers =

Filters: `codrf_context`, `codrf_blocked_reason`, `codrf_fee`, `codrf_unavailable_message`, `codrf_extra_reasons` (add your own reason key and label, so it gets its own message field). Actions: `codrf_settings_rules_tab` (print extra rules in the Rules tab), `codrf_save_settings` (save them).

== Screenshots ==

1. Rules: hide Cash on delivery by country, region, postcode, city, shipping zone or shipping method. Smart COD settings are imported in one click.
2. Cart and customer rules: products, categories, shipping classes, customer roles, order total and weight.
3. COD fee: fixed or percentage, free above an amount, a different fee per shipping method, tax.
4. Messages shown to customers when Cash on delivery is not available, one per reason if you like.
5. Checkout block: the COD fee is added as soon as the customer picks Cash on delivery.
6. Checkout block: Cash on delivery is hidden for electronics and the customer sees why.

== Changelog ==

= 1.0.0 =
* First release.
