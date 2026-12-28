=== Casoware Custom Choices ===
Contributors: casoware
Tags: product options, accessories, product fields, configurator
Requires at least: 7.1
Tested up to: 7.2
Requires PHP: 8.3
Requires Plugins: woocommerce
License: MIT
License URI: https://opensource.org/license/mit
Version marker: x-release-please-start-version
Stable tag: 0.0.0
Version marker: x-release-please-end

Product options and accessories for WooCommerce, where every paid or supplied choice is a real product with its own SKU, price and stock.

== Description ==

Let shoppers choose options and accessories on the product page. Whatever costs or supplies something is a real product with its own SKU, price and stock, so stock, tax and reports stay right.

* Fields: text, numbers, amounts, dropdowns, radio buttons, swatches, images, checkboxes and yes/no questions, with rules that hide, disable or require them. No dates, times or file uploads.
* Accessories with a price of their own and, if you like, a discount on the main product.
* Kits made of parts, and boxes that the shopper fills, with a stock for every part.
* Component-only products: parts and services that are sold only as part of another product.
* One configured product in the cart, edited or removed as a whole.
* Refunds of single units or an amount of a configured product.
* Order again, after the customer has reviewed the choices at today's price and stock.
* Pick lists and build sheets, on paper or as CSV.
* A pause for new configured products, checks in Site Health, export and erasure of private answers, and commands for WP-CLI.
* Import of option lists stored in the product field `_product_addons`, one product at a time, after a price comparison. It can be taken back. Percentage and flat fees, other field types and groups for many products are not converted.

It has no guided, step-by-step builds.

Works with High-Performance Order Storage and the older order storage, with the Cart and Checkout blocks and the shortcode pages.

Requires PHP 8.3, WordPress 7.1 and WooCommerce 11.3, or newer. Tested with WordPress 7.1.5 and WooCommerce 11.3.2, and with WordPress 7.2.0 and WooCommerce 11.4.1. When WooCommerce is missing or too old, the plugin stays inactive and shows one notice.

Documentation: https://casoware.github.io/custom-choices/

== Source code ==

The files in `build/` are compiled from the TypeScript in `assets/src/`, which is in the source repository: https://github.com/casoware/custom-choices

== Installation ==

1. Download `casoware-custom-choices.zip` from https://github.com/casoware/custom-choices/releases/latest
2. In WordPress, go to Plugins > Add Plugin > Upload Plugin.
3. Select the ZIP, install it, and activate Casoware Custom Choices.
4. Open Casoware > Custom Choices. The first configuration is explained at https://casoware.github.io/custom-choices/first-configuration/

== Changelog ==

See https://github.com/casoware/custom-choices/releases
