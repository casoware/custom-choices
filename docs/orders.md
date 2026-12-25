# Orders

Every choice that costs or supplies something is an ordinary item of the order, with its own product, SKU, price, tax and stock. Reports, exports, the REST API and extensions for shipping or accounting see such items as they see any other.

The order also keeps a record of each configured product: its choices and answers, names as the customer saw them, the revision of the choices, and what was charged for each part. Order pages and emails read this record. They stay the same when a product is renamed or deleted, or when the choices change.

## What people see

| Place | Shows |
|---|---|
| Order pages and emails to the customer | The main product with the answers, its parts below it. Parts have no link to a product page. |
| Emails to the shop | The same as the customer gets |
| Order screen of the staff | In addition private answers, codes, production instructions, questions without an answer, how each part is supplied, the revision of the choices, and the SKU when ordered if the product has another one now, and accessories that the customer bought as [items of their own](accessories.md) |

An answer to a question that is set to private appears only on the order screen of the staff. It is in no email, because an email can be forwarded.

To pack an order and to build what is in it, print its [pick list and build sheets](picking.md). They say when an order was corrected.

## Order again

The button **Order again** of WooCommerce puts the ordinary items of the order into the cart. A configured product waits above the cart until the customer has reviewed it, because its price, stock and choices can have changed.

![Above the cart: "From your earlier order", with the buttons "Review and add" and "Remove from this list"](images/order-again.png)

1. **Review and add** opens the form with the choices of that order and the price of today.
2. The form lists what is different: another price or quantity, products that are new or no longer included, answers that could not be taken over. A choice that is sold out is marked.
3. The customer changes what is needed and adds the product. The price and the stock of that moment count, never those of the old order.

- When the product no longer has choices, or when it is not for sale now, the list says so.
- Only the customer who placed the order can repeat it, after logging in. Staff cannot do it for them.
- An order with nothing but configured products leaves the cart as it is. Otherwise WooCommerce replaces the cart with the items of the order, as always.
- WooCommerce shows the button for completed orders.

## Good to know

- The record is made when the order is created, from the same calculation that the customer paid. When another extension changes the items or their amounts in between, the checkout stops with a message and the log names the reason.
- The record says for each part what the customer paid after coupons, the tax by rate included, rounded to the smallest coin. Together with the other items and shipping, these amounts are the total of the order, also when the shop rounds taxes only once for the whole order. [Refunds](refunds.md) start from them.
- WooCommerce creates the items of an unpaid order again when the cart changed. The record is then replaced as well.
- Staff can remove an item from an order that is not paid. The order screen then names the missing part; the record of the purchase stays.
- The record is stored in the order metadata `_cwchoice_snapshot_…`, private answers included. The REST API and the webhooks of WooCommerce hand it out with the order: give keys and webhooks for orders only to systems that may know private answers. [Erasure and retention](operate.md#personal-data) remove them.
- Extensions that write their own emails or order pages show the items without the indentation. The answers appear wherever an extension uses the function of WooCommerce for item metadata.
