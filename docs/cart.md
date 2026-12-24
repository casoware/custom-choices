# Cart and checkout

A configured product is one thing in the cart, although it consists of several products. This is the same on the cart page and in the checkout, as shortcodes and as blocks.

| The shopper sees | Where |
|---|---|
| The answers and "Total with choices" at the main product | Cart, checkout, small carts |
| "Part of" with the name of the main product at every part, which is indented | Cart, checkout, small carts |
| "Edit choices", which opens the form with everything filled in | Cart page, Checkout block, Mini-Cart block |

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

"Accept new price" agrees to the total that is written there. When the price changed once more since the page was loaded, nothing is accepted, and the page shows the newest one.

All of this works without JavaScript in the shortcode pages.
