# Casoware Custom Choices

Product options, accessories, kits and guided builds for WooCommerce, in which every paid or supplied choice is a real product with its own SKU, price and stock.

!!! warning "In development"

    No version has been released. The parts below work.

## What it does today

- Has a screen below **WooCommerce → Custom Choices** in which a merchant writes, tries and publishes choices: see [First configuration](first-configuration.md).
- Shows in every product where it is sold, which choices it has and where it is used, creates missing parts, and warns before a change breaks published choices: see [Choices on the product screen](product-screen.md).
- Starts only with WooCommerce 11.3 or newer. Otherwise it stays inactive and shows one notice to users who can activate plugins.
- Shows the choices of a product inside the add form of WooCommerce, in the classic template and in the Add to Cart + Options block: [every type of field](fields.md), and products to add.
- Applies one definition to a product, a variation, a category, a tag, a product type or the whole shop, and several to one product: see [Which products get which choices](targets.md).
- Updates the price after every change. Without JavaScript, the first press of the button shows the price and the second one buys.
- Puts every paid or supplied choice into the cart as a product of its own, tied to the main product. An edit, a new quantity or a removal applies to all of them together, [in the cart page and in the Cart block](cart.md).
- Sells accessories with a price of their own and a discount on the main product, or, when the shopper prefers that, as ordinary items: see [Accessories and offers](accessories.md).
- Records in each order what was chosen and charged, and shows it to the customer and the staff even after products change or go.
- Ships installed parts inside their main product, and prints [pick lists and build sheets](picking.md).
- On activation, gives administrators and shop managers the capabilities `cwchoice_manage`, for the screen, and `cwchoice_fulfill`, for the pick lists.

## Where to go next

- [Install and update](install.md)
- [First configuration](first-configuration.md)
- [Which products get which choices](targets.md)
- [Accessories and offers](accessories.md)
- [Orders](orders.md)
- [Limits and compatibility](limits.md)
- [Interfaces for shops with their own frontend](api.md)
- [Extend](extend.md)
