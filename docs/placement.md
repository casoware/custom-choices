# Placing the form

The choices of a product appear inside the add form on its product page. Nothing has to be placed for that.

You can put the form somewhere else, for example on a page that explains how to build the product. In the editor, under **Where it applies**, set **Place on the product page** to **Where the block or shortcode is**. The product page then leaves the add form out and has a button "Configure" that leads to that page.

## Block and shortcode

| | |
|---|---|
| Block | "Product configurator". Choose the product in the settings of the block. Inside a product page or a list of products it can take the product from there. |
| Shortcode | `[cwchoice_configurator product="100"]`, with the ID of the product. In the description of a product the ID can be left out. |

Both show the complete add form of WooCommerce for that product: attributes, choices, quantity and button. It works without JavaScript like the one on the product page, with the same exception for [the Add to Cart + Options block](limits.md#product-form).

- A page has one form for each product. A second one for the same product stays empty. Forms of different products do not affect each other.
- The product has to be published, simple or variable, and have choices. Otherwise the place stays empty, and only staff see the reason there.
- "Edit choices" in the cart leads back to the page with the form.

## Which page the shop links to

A page is found when the block or the shortcode is in its own content. The product itself comes first, then the page with the lowest ID. Drafts, private pages and pages with a password do not count.

- A form in a widget, in a template of the theme or in a synced pattern works, but no link leads to it.
- A page that is older than the plugin has to be saved once.

## When the form is missing

When no page has the form, the product page says that the product cannot be configured at the moment and asks the shopper to contact the shop. Staff see the shortcode to add. The product cannot be bought around the form when it has a required choice: the shop refuses it wherever it is added.

To change the message or the button, copy `templates/elsewhere.php` into the theme. See [Templates](extend.md#templates).
