# Cart and checkout

A configured product is one thing in the cart, although it consists of several products. This is the same on the cart page and in the checkout, as shortcodes and as blocks.

![The cart with a configured product: the lamp with its answers, its full price and "Edit choices", and the accessory below it](images/cart.png)

What an answer adds is a choice of the main product: an option, a toggle, a text or a number with a product behind it. The shopper reads the question and the answer, such as "Arm: Long", and no name, picture or price of that product. Accessories, the parts of a kit and the content of a box are products that the shopper picked, and have rows. A question can give the products that it adds [rows of their own](fields.md#what-every-field-can-have), too. Such a row belongs to the main product: nobody can change its number or take it out alone. When you change this setting, products that wait in a cart look the new way with the next page, and nobody has to do anything.

| The shopper sees | Where |
|---|---|
| The answers at the main product, with the attributes that were chosen for them | Cart, checkout, small carts |
| The price of the main product with its choices, for one unit and for all | Cart, checkout, small carts |
| "($8.00 once)" at an answer whose product is there once, however many units are bought. The price of one unit leaves it out when there are more. | Cart, checkout, small carts |
| "Total with choices" at the main product, when there are rows for parts, too | Cart, checkout, small carts |
| "Part of" with the name of the main product at every row of a part | Cart, checkout, small carts |
| "Choice" with the name of the choice, when one product is there for two of them | Cart, checkout, small carts |
| Rows of parts below their main product, and indented; in the Cart block on a phone only below it | Cart, checkout, Mini-Cart block |
| A number that counts the main product and the rows of parts, and not the choices | Small carts |
| "Edit choices", which opens the form with everything filled in | Cart page, Checkout block, Mini-Cart block |

## Adding

Every add makes a configured product of its own, also with the same choices as one that is in the cart. A product with a required choice cannot be added without it: a button in a list, a link or a script that sends only the product is refused.

A rule can require a choice only for some numbers, such as a second mount from two shelves on. A product that is in the cart without any choices then keeps the number that is complete. This goes for the form, buttons in lists, both carts and an order that is bought again, and units that join a row count together with those that are there:

| The shopper wants | What happens |
|---|---|
| More units than can be sold without the choice | Nothing changes. The message says to choose on the page of the product, or to take fewer units. |
| Fewer units | Always possible |
| To pay for a row that got there earlier, such as before the rule was published | The checkout is closed until the shopper takes fewer units, or removes the row and orders the product on its page |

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

A configured product that waits in a cart is checked again with every page. The message stands at the main product and calls a choice by its question and answer, such as "Shade: Red is out of stock".

| What happened | What the shopper sees |
|---|---|
| It became cheaper | The new price and a message. Nothing to do. |
| It became more expensive | "Please check", the choices whose price is another one now, the new total, and "Accept new price" or "Reconfigure". The old price stays in the cart, and the checkout is closed. For a question with [amounts relative to an option](fields.md#amounts-relative-to-an-option), it says how much the choice costs more or less than before, such as "Arm: Long: $2.00 more than before". |
| A choice is gone or sold out | "Please check" with the reason and "Reconfigure". The checkout is closed. |
| A part comes in another fixed number now, such as 3 instead of 2 for each main product | The same. "Reconfigure" has the new number filled in and names it: there is nothing to choose. |
| The definition that brings its parts [is paused](operate.md#pause-or-remove-one-definition) | The same sentence as in the next row. The checkout is closed until the definition is back. |
| Another plugin now charges for options of the product, too | "This product is not available at the moment. Please remove it from your cart, or try again later." The checkout is closed. The choices stay in the cart and work again as soon as [one of the two is gone](product-screen.md#options-of-two-plugins). |

"Accept new price" agrees to the total that is written there. When the price changed once more since the page was loaded, nothing is accepted, and the page shows the newest one.

All of this works without JavaScript in the shortcode pages.

When the product itself cannot be configured now, because it is not for sale or it is sold out and has no form, there is no "Reconfigure". The shopper reads that it is not available and can remove it. When the product is still sold but its choices, all of them optional, are paused, or its definition no longer applies to it, the shopper reads that its choices are no longer offered, and "View product" leads to its page. As soon as the product or its choices are back, everything in the cart is in order again.

When a part is missing, for example because other code took its row out of the cart, the checkout is closed until the shopper chooses "Reconfigure", where all answers are still filled in, or "Remove". Without the main product there is nothing to configure, and "Remove" at any part removes what is left.

## Lost connections and several tabs

- When the shop does not answer, the product form asks twice more by itself. The product is added once, whatever arrived. If there is still no answer, the shopper reads that the change may have reached the cart, with "Try again" and a link to the cart.
- When a product was changed in another tab, the second tab says so and changes nothing. The next press of the button is about the cart as it is now.
- When the cart is paid for in one tab while another one is changing a product in it, the change is refused, and nothing that was bought comes back into the cart. When the change comes first, the checkout asks the shopper to look at the cart again.
- When an order is waiting for its payment, a change of the cart does not change the order.
- An unpaid order from a checkout cannot be paid for later when one of its products has been given a choice that this number of units needs. The shopper reads which one. Orders that staff or other systems wrote are paid as they are.

## Taxes

Every part, whether it is a choice or has a row, is a product with its own tax class, and WooCommerce calculates its tax like that of any other product: with prices entered with or without tax, several rates, another address in the checkout, or a customer who pays none.

- A part that costs extra is taxed at the rate of its own class. The cart and the order show each rate.
- A part that is included costs nothing in its own row. Its share of the price is taxed with the main product. Ask your tax adviser when the two have different rates, or give the part a price.

## Coupons

A coupon works on the products, not on the configured product as a whole. In this table, a choice counts as a row, too. It never changes what a choice costs, only what is taken off at the end.

| Coupon | Takes off |
|---|---|
| Percentage | The percentage of every row it applies to, the parts included |
| Fixed amount for the cart | The amount once, spread over all rows |
| Fixed amount for a product | The amount for every unit of every row it applies to: 2.00 is taken off the lamp and again off its bulb |
| Only for certain products or categories | Something only off the rows with these products. Name the main product and its parts to cover all of it. |
| Not for products on sale | Nothing off rows whose product is on sale in the shop. A part that is only cheaper here through an offer counts as not on sale. |
| Fixed amount for the cart, but not for products on sale or excluded ones | Nothing at all once such a product is in the cart: WooCommerce then refuses the coupon |
| For a limited number of items | Something off that many units, and every part counts as units of its own |

The editor says under "To know before publishing" when a tax class or one of your coupons does something like that with the definition, and says it again before publishing. You can publish all the same. It looks at up to 25 main products and the 100 newest coupons, and names coupons only to people who may edit them.

## Checkout and stock

The order has one item for every product, also for those that the shopper sees as a choice. WooCommerce calculates their tax, and holds and takes their stock, as for any other product.

- When two shoppers check out the last unit of a part at the same time, one gets the order. The other one reads that there are not enough units, and nothing is charged. This message is the only one that has the name of the product also when it is a choice. The classic checkout can leave that attempt as an order "Pending payment", which holds and takes no stock.
- With backorders allowed, both get their order.
- A cancelled order returns each part to stock once. A refund that restocks returns what it names, and a later cancellation the rest. See [refunds](refunds.md).
