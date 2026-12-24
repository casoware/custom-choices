# Cart and checkout

A configured product is one thing in the cart, although it consists of several products. This is the same on the cart page and in the checkout, as shortcodes and as blocks.

| The shopper sees | Where |
|---|---|
| The answers, and "Total with choices" when there are parts, at the main product | Cart, checkout, small carts |
| "Part of" with the name of the main product at every part | Cart, checkout, small carts |
| Parts indented below their main product | Cart, checkout, Mini-Cart block |
| "Edit choices", which opens the form with everything filled in | Cart page, Checkout block, Mini-Cart block |

## Adding

Every add makes a configured product of its own, also with the same choices as one that is in the cart. A product with a required choice cannot be added without it: a button in a list, a link or a script that sends only the product is refused.

A customer who logs in has both the cart of the visit and the saved one. Where the saved cart holds an older state of a configured product that was changed since, the newer one stays.

## What can be changed

| | Main product | Part | Accessory that the shopper chose |
|---|---|---|---|
| Quantity | Yes, for all of it | No | No |
| Remove | Takes everything along | No | Yes; its discount goes, too |
| Undo | Brings everything back | | Brings it back with its discount |

An accessory [as an item of its own](accessories.md) is an ordinary row and has all the controls.

An undo calculates everything again. When a part is sold out in the meantime, nothing comes back, and the shopper learns why. In the Cart block, "Undo?" is offered until the next page; WooCommerce itself has none there.

## When something changed

A configured product that waits in a cart is checked again with every page.

| What happened | What the shopper sees |
|---|---|
| It became cheaper | The new price and a message. Nothing to do. |
| It became more expensive | "Please check", the new total, and "Accept new price" or "Reconfigure". The old price stays in the cart, and the checkout is closed. |
| A choice is gone or sold out | "Please check" with the reason and "Reconfigure". The checkout is closed. |
| Another plugin now charges for options of the product, too | "This product is not available at the moment." The checkout is closed. The choices stay in the cart and work again as soon as [one of the two is gone](product-screen.md#options-of-two-plugins). |

"Accept new price" agrees to the total that is written there. When the price changed once more since the page was loaded, nothing is accepted, and the page shows the newest one.

All of this works without JavaScript in the shortcode pages.

## Checkout and stock

The order has one item for every row of the cart, and WooCommerce holds and takes their stock as for any other product.

- When two shoppers check out the last unit of a part at the same time, one gets the order. The other one reads that there are not enough units, and nothing is charged. The classic checkout can leave that attempt as an order "Pending payment", which holds and takes no stock.
- With backorders allowed, both get their order.
- A cancelled order returns each part to stock once. A refund that restocks returns what it names, and a later cancellation the rest.
