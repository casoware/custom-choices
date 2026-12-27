# Limits and compatibility

## Status

No version has been released. Guided builds are not included yet. A definition that already contains guided steps or questions inside a choice opens in the editor, and those parts stay unchanged.

## Compatibility

| | Required | Tested with |
|---|---|---|
| PHP | 8.3 or newer | 8.3, 8.4 and 8.5 |
| WordPress | 7.1 or newer | 7.1.5 and 7.2.0 |
| WooCommerce | 11.3 or newer | 11.3.2 and 11.4.1 |

WordPress 7.1.5 is tested with WooCommerce 11.3.2, and WordPress 7.2.0 with WooCommerce 11.4.1.

The plugin is compatible with High-Performance Order Storage, with the older storage of orders as posts, and with the Cart and Checkout blocks as well as the shortcode pages. Its tests place orders in stores of each kind.

## Products

- Every product and variation that is sold through a choice needs a SKU that no other product uses. A variation without its own SKU uses the one of its parent product. Extensions that give several products the same SKU on purpose, for example one per language, are not supported.
- A unit price with more decimals than the currency is rounded half up before it is multiplied. WooCommerce rounds the row total instead, so the two can differ by a few cents for such prices.
- Only simple and variable products can be hosts or choices.
- A product with [required choices of its own](accessories.md#an-accessory-with-choices-of-its-own), such as a kit, cannot be a part of another product.
- Attributes that a single product has on its own must be stored in the format that WooCommerce has used since version 2.4. Saving an old product once converts it.

## Component-only products

- Extensions that keep a search index, a product feed or a page cache of their own are not covered, except for what they read through WordPress queries. Most of them listen when a product changes. Check them after you change a mode.
- A menu entry, a text or a page that an author linked to a product keeps its link, which then leads to "not found".
- The Store API sends the link of every product in an order, and WooCommerce has no setting for it there. The plugin takes the links of parts out of the answer. Code that reads the order data from WooCommerce itself, in place of the API, still gets them.

## Product screen

- The [warning before a change](product-screen.md#before-something-breaks) belongs to the classic product form of WooCommerce. Changes in the product list, by an import or through the REST API are reported afterwards.
- After a change, the plugin looks at the parts of the published definitions. That a product with choices of its own lost its SKU, it says in the product form before saving, and not afterwards.

## Publishing for many products

- A definition can be for any number of products. They are checked in several requests of about ten seconds each. A single product is never divided: one with 5,000 variations took 6 seconds on the machine where this was measured, and one with many more can take longer than your server or a proxy allows.
- A product that changes during the check is checked again. That is noticed for its status, type, SKU, sales channel, attributes and enabled variations, for whether it has a price, and for other definitions and other plugins that charge for it. What another extension decides only in its code is looked at once, when the product is checked. Every quote and every order looks at the product again.
- Publishing a very large definition can need up to about 240 MB of memory. Set `memory_limit` of PHP to at least 256 MB for that.
- The [switch of an import](import.md) checks everything in one request. Its definition is for one product. When you have changed it to one for thousands of products, publish it in the editor after the old dropdowns are gone.

## Import of dropdowns

- The [import](import.md) reads lists of options that are stored in the product field `_product_addons`, on simple and variable products, with amounts for each unit. Groups for many products are counted and not converted. Options with a percentage, a flat fee or a discount, and other types of fields, are named and left alone.
- One product can have dropdowns of up to 1 MiB. A product file can have up to 16 MiB and 50,000 rows, and the dropdowns in it up to 8 MiB.
- The switch needs database tables that can change together (InnoDB, the standard of MySQL and MariaDB). Without them it is refused.
- The import and the other plugin cannot know of each other. When somebody edits the dropdowns of a switched product there and saves them, the product has both. The import shows the status *Dropdowns twice* for it, and [nobody can buy it](product-screen.md#options-of-two-plugins) while the other plugin is active. Fees that another plugin adds to the cart as a whole are not looked at.
- A cart from before the switch keeps an option that was not required, at its old price. The part behind the new option is not taken from the stock for it.
- A definition cannot be published, rolled back or resumed for a product while the plugin that made the dropdowns is active and charges for options of the product, with its own dropdowns or with a group for many products. When that begins later, the product cannot be bought until one of the two is gone. Only the main product counts: dropdowns or a group that the other plugin has for a part do not keep the part from being chosen. Nobody is asked for them there, not even for required ones, and they are not charged. The editor names these parts before you publish. Options of plugins that store them anywhere else are not recognized.

## Product form

- Dates, times and files cannot be asked for yet. [Fields](fields.md) lists what can.
- Defaults apply to the questions of the product itself, not to questions about a product that the shopper adds.
- The Add to Cart + Options block needs JavaScript to choose a variation. Without JavaScript, use the classic add form for products with variations.
- A page with the price of a shopper is never cached. The product page itself can be cached for guests.
- A few dozen products to choose from in one definition are quick, and hundreds are slow for a busy shop. In a measurement on two processors, with 100 fields and 50 rules, a price for 24 products took about 0.2 seconds, also with ten shoppers at once. For 500 products it took about 0.4 seconds with one shopper and 3 seconds with ten.
- For each visitor, the shop answers up to 60 price requests, 60 requests for controls and 30 changes of the cart per minute. Visitors without a session share 600 per address and minute. The address is the one of the connection: headers of a proxy do not count.

## Cart

- The Mini-Cart block has no interface for extensions that works without loading the scripts of the Cart block on every page. The plugin therefore hides the rows of choices and the remove link of a part there with a style. Where a theme overrides it, the shop refuses the removal with a message. For a product that has no page and no image, WooCommerce prints an empty link there; it looks like text, but the keyboard stops at it.
- The checks of the shortcode pages and of the blocks are the same. Extensions that replace the cart page with one of their own show the texts, which are ordinary item data, and may show controls that the shop then refuses.
- The Store API answers a checkout that a product keeps closed with the status 409, as WooCommerce does for every cart with an error. The reason is in the errors of the cart.
- A configured product is added, changed and removed as a whole. When something fails, the cart is put back as it was. What another extension did in the meantime outside the cart, for example a message that it sent when an item was added, cannot be undone.
- Every row of a configured product is charged what the shopper was shown. When another extension changes such a price in the cart afterwards, the checkout stays closed for that product instead of charging another amount. The shopper is asked to contact the shop. The log below WooCommerce > Status has one entry with the product, the amount that was expected and the one that was found.
- A price that goes down is applied with a notice. A price that goes up, or a choice that is no longer available, closes the checkout until the shopper agrees or changes the product.
- WooCommerce does not protect a cart that two browser tabs change with its own controls at the same moment: the last one wins. The configured products in it are complete either way.
- When a visitor without an account adds a first product and the answer is lost before the browser got its cookie, a second attempt starts another cart. The shopper sees one product.
- When the server stops in the middle of a change, the cart is as it was or completely changed. It can be busy for up to ten seconds afterwards.
- WooCommerce reports a stock that one order reserves twice within the same second as sold out. This can meet a script that repeats a declined payment at once; a second attempt works.

## Shipping and picking

- A shipping extension that adds up the prices of the products by itself, in place of reading the value of the package, does not count what was paid for installed parts.
- An extension that divides the cart into several packages can do so before or after the plugin puts installed parts into their main product. When it does so before and separates the two, the value goes to the package with the main product.
- The [pick lists](picking.md) show what other extensions note at an item of the order, as the order screen does. If such a note has a price or a name, it is on paper as well.

## Not planned

- A 3D or augmented reality designer
- A booking engine
- An external storage service
- A page builder
- Subscriptions
- Recommendations from order history
