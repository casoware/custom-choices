# Products that are only sold as part of another

A spare part, a gift wrap or a service can be a real product with its own SKU, price and stock without being for sale alone. Shoppers choose it at the products that offer it, and nowhere else.

## Modes

Each product has one mode. Choose it in the product under **Choices → Sales channels**, and for a single variation in the field of the same name at the end of its panel. A variation takes the mode of its product until it gets its own. For many products at once, use **Bulk edit** in the list of products.

| Sales channels | Stored as | Sold alone | Sold through choices |
|---|---|---|---|
| Follow WooCommerce | nothing | yes | no |
| Retail only | `retail` | yes | no |
| Both | `both` | yes | yes |
| Component only | `component_only` | no | yes |
| Disabled | `disabled` | no | no |

- The product is the limit for its variations: no variation of a component-only product can be sold alone.
- A single variation can be component-only while the others are sold as usual. It is then missing from the form of the product and from its price range.
- Any other stored value counts as disabled. The field shows it, and keeps it until you choose another one.
- The plugin never changes the mode of a product by itself.

In code, for example for an import:

```php
$product = wc_get_product( 123 );
$product->update_meta_data( '_cwchoice_sales_mode', 'component_only' );
$product->save();
```

The change is effective with the next request. A cart that already has the product cannot be paid for until the shopper removes it.

## What visitors see

| Place | Behavior |
|---|---|
| Shop, search, categories, tags, collections, related products, upsells, feeds, sitemap | The product is missing |
| Its page, its entry in the Store API and in the WordPress REST API, embeds, its reviews | Not found (404) |
| Configurator, cart, checkout, emails, orders | The name without a link |
| Every way to buy: form, AJAX, link, Store API, order again, checkout link, saved list | Refused with an explanation |

Whoever can edit products sees everything, with a notice in place of the add button on the page of the product. In the order editor, such a product cannot be added to an order by hand. WP-CLI, scheduled tasks and the REST API with keys of staff work with the whole catalog.

## Good to know

- Only the active plugin protects these products. [Take them off sale](operate.md#before-you-deactivate-the-plugin) before you deactivate it.
- This is a rule for sales and keeps nothing secret. A customer reads the name of a chosen part in the order.
- The plugin also sets the catalog visibility of WooCommerce to "Hidden", for exports that run as a scheduled task. When a product is opened again, choose yourself where it is shown.
- A product with a required choice has the button "Configure" in lists. It leads to the product page.
- When a product gets a required choice while it waits in a cart, the checkout asks the shopper to choose or to remove it.
