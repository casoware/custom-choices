# Orders

Every choice that costs or supplies something is an ordinary item of the order, with its own product, SKU, price, tax and stock. Reports, exports, the REST API and extensions for shipping or accounting see such items as they see any other.

The order also keeps a record of each configured product: its choices and answers, names as the customer saw them, the revision of the choices, and what was charged for each part. Order pages and emails read this record. They stay the same when a product is renamed or deleted, or when the choices change. An order from before the shop showed answers as choices lists all of its items, as it always did.

## What people see

| Place | Shows |
|---|---|
| Order pages and emails to the customer | The main product with the answers, and its price with the [choices](cart.md). Accessories and the parts of a kit or box are below it, without a link to a product page. |
| Emails to the shop | Every item with its own price and SKU, so that you can pack from them. No private answers. |
| Order screen of the staff | In addition private answers, codes, production instructions, questions without an answer, how each part is supplied, the revision of the choices, and the SKU when ordered if the product has another one now, and accessories that the customer bought as [items of their own](accessories.md) |

An answer to a question that is set to private is not shown to customers and is in no email, because an email can be forwarded. Staff see it on the order screen and on the build sheet. **Other systems that may read orders get it too**: the REST API and the webhooks of WooCommerce, and extensions that export orders with their metadata, hand it out with the order. Give access to orders only to systems that may know private answers.

To pack an order and to build what is in it, print its [pick list and build sheets](picking.md). They say when an order was corrected.

## Answers for other systems

A system that reads orders line by line, such as one for production, finds the answers in the metadata of the item that a question is about: the main product, or the accessory or part of a kit. The name of an entry is the question, and its value is the answer, as plain text and without a price:

| Question | Value |
|---|---|
| One choice, also one without a product of its own | The option as it is written: `None`, `Large (12" shade)` |
| Several choices | One entry with all of them: `Navy blue, Sand` |
| Yes or no | `Yes` or `No`, in the language of the order |
| Text, email address, web address | What the customer typed |
| Number, amount | As the shop writes it: `12.5`, `$25.00` |
| Private, or not answered | No entry |

- Names and values never begin or end with a space, also when the choices do.
- Two questions with the same name give two entries. A question gives none when its name starts with an underscore or is longer than 255 characters.
- They are in the first message of the webhook "Order created", from both checkouts. The REST API has them at the item in [`meta_data`](api.md#answers-in-orders).
- People still see every answer once. The order screen shows them in its own list, where they cannot be edited, and saving the order keeps them.
- The metadata `_cwchoice_answers` of the item says which entries these are. Leave it as it is.
- They say what was bought. Orders from before this version do not have them and stay as they are.

### The record of a configured product

What was bought is also in the metadata of the order, once for each configured product, as `_cwchoice_snapshot_` with the `group` behind it. A system that wants to know what to pick and to pack can read the [work order](api.md#work-orders), which follows refunds and corrections. The record says what was ordered:

- The value is JSON text with `"schema": 1`. New keys can be added without a new number, so ignore those that you do not know. A changed or removed key raises it.
- Each of `lines` belongs to the item of the order whose `_cwchoice_group` has the same `group` and `path`. There is none for a line with `"independent": true`, which became an ordinary item, and for an item that staff deleted.
- `units` are for all main products of that line together, as ordered. Refunds do not change them.
- `fulfillment` says how a part is supplied. It is `null` for the main product.

    | `fulfillment` | To pick | To pack |
    |---|---|---|
    | `installed` | Take it off the shelf and build it into the main product | It goes with the main product. When the package `separate` in `packages` has its path, it travels as a part of its own: the main product is not shipped, or only stands for its parts. |
    | `loose` | Take it off the shelf | Put it beside the main product |
    | `virtual` | Nothing, it is a service | Nothing |

- `shownIn` is the path of the line that shows this one as a choice. It is missing when the line is an item of its own, and in orders from before this key existed. It says what the customer sees, not what has to be packed: a loose part can have it.
- The record stays as it is when staff change a paid order. When an unpaid order is made again from the cart, it is replaced.
- It holds private answers, until they are [erased](operate.md#personal-data). Take out what you need, and do not copy the record as a whole.

## Orders that staff or other systems change

The order screen of WooCommerce has no place to choose parts, so it does not let a configured product get out of step:

| On the order screen | What happens |
|---|---|
| **Add product** with a product that needs parts | It is not added, and the message has the address of its page, where it can be ordered |
| Another quantity for a main product or for one of its parts | It is not saved. Delete the main product and order it again on its page, or use [Refund configured product](refunds.md). |
| Deleting the main product | Its parts are deleted with it, and WooCommerce puts the stock of each back once. [Items of their own](accessories.md) stay. |
| Deleting one part | Only this part goes. The order screen and the [build sheet](picking.md#pick-lists-and-build-sheets) name it. |

Orders that come over the REST API or from another plugin, such as those of a marketplace, are never refused, because they would be lost. Instead, the order gets a private note:

- when a product was added that needs parts. The order screen, the pick list and the build sheets say it at the item, too. Ask the customer for the choices before anybody packs it.
- when the quantities of a main product and its parts do not fit together any more after a change, or one of them was deleted or replaced by another product. The build sheet names the difference.

The same state is noted once, however often the order is saved, and also when the other system stores only the item. The checkout, **Order again** and refunds are not affected.

### An unpaid order that the customer pays later

When a payment failed, or the customer came back without paying, you can change the order before the next attempt. What the customer pays then is decided by WooCommerce, for configured products as for any other:

| The customer pays | What happens |
|---|---|
| On the payment page of the order | The amount that the order says now. When you change the total while the page is open, the first attempt is stopped: the page comes back with the new total and a message, and the customer pays it with the next one. |
| In the Checkout block, with the same cart | The block shows the cart. When the order has another total, higher or lower, the payment is stopped. The message names both totals and what was changed, removed or added, and links to the payment page of the order, where the customer sees everything and agrees by paying. |
| In the Checkout block, after the cart, a coupon or the address changed | What the cart says, in a new order. The changed order stays unpaid. |
| In the classic checkout | What the cart says. The items of the order are made again from it. |

- The whole order counts: ordinary products, fees and shipping, too. An order without a configured product is left to WooCommerce, which charges a changed order in the Checkout block without a word.
- Nothing is charged by a stopped attempt, and every further one in the block is stopped as well, until the customer has paid on the payment page or changed the cart.
- A stopped attempt no longer holds the stock, and the payment page of WooCommerce does not check the stock of a pending order again. So units that somebody else bought meanwhile can be sold twice.
- A change that leaves the total as it is, such as another product at the same price, does not stop the payment. Tell the customer about it.
- When you lower the total to zero, the order is completed without a stop.
- A theme can have a payment page of its own. When its form lacks the hook `woocommerce_pay_order_before_submit`, the page charges what the order says without a stop.
- Other clients of the Store API get the error `cwchoice_total_changed` (409) for a stopped `POST /checkout`, with `id`, `paymentUrl`, `currency`, `shownTotal` and `total` in `data.order`. The totals are in the smallest unit of the currency. `POST /checkout/{id}`, which pays an order by its number, has no field for the total that a client has shown. It charges what the order says, so read the order right before.

The record stays what the customer had bought before your change. The pick list and the build sheet name the units, parts and products that differ, and after a change of an amount, or a deleted part, [the refund](refunds.md#refunds-that-were-made-elsewhere) is that of WooCommerce. Stock is taken for the items as they are when the order is paid.

## Order again

The button **Order again** of WooCommerce puts the ordinary items of the order into the cart. A configured product waits above the cart until the customer has reviewed it, because its price, stock and choices can have changed.

![Above the cart: "From your earlier order", with the buttons "Review and add" and "Remove from this list"](images/order-again.png)

1. **Review and add** opens the form with the choices of that order and the price of today.
2. The form lists what is different: another price or quantity, products that are new or no longer included, answers that could not be taken over. A choice that is sold out is marked.
   A number that only you decide, such as exactly 3 of a part for each main product, is taken over as it is today, and so is the quantity of a product that can only be bought once. A number that the customer chose and that is not possible any more stays in its field, for the customer to correct.
3. The customer changes what is needed and adds the product. The price and the stock of that moment count, never those of the old order.

- When the product no longer has choices, or when it is not for sale now, the list says so. It then also names [accessories](accessories.md) that were ordered with it as items of their own and that only the review would have added.
- A private answer that was [removed from the order](operate.md#personal-data) is named as missing. The customer has to enter it again.
- Only the customer who placed the order can repeat it, after logging in. Staff cannot do it for them.
- An order with nothing but configured products leaves the cart as it is. Otherwise WooCommerce replaces the cart with the items of the order, as always.
- WooCommerce shows the button for completed orders.

## Good to know

- The record is made when the order is created, from the same calculation that the customer paid. When another extension changes the items or their amounts in between, the checkout stops with a message and the log names the reason. The next attempt starts with a new order from the cart.
- The record says for each part what the customer paid after coupons, the tax by rate included, rounded to the smallest coin. Together with the other items and shipping, these amounts are the total of the order, also when the shop rounds taxes only once for the whole order. [Refunds](refunds.md) start from them.
- WooCommerce creates the items of an unpaid order again when the cart changed. The record is then replaced as well. With the same cart, the Checkout block keeps the items, and [your changes to them](#an-unpaid-order-that-the-customer-pays-later).
- When staff delete items, the record of the purchase stays.
- The record is stored in the order metadata `_cwchoice_snapshot_…`, private answers included. The REST API and the webhooks of WooCommerce [hand it out with the order](#what-people-see). [Erasure and retention](operate.md#personal-data) remove them.
- Extensions that write their own emails or order pages show the items without the indentation. The answers appear wherever an extension uses the function of WooCommerce for item metadata.
