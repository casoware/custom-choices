# Shipping, picking and building

## What a carrier sees

Before the shop asks a shipping method for its price, the parts of a configured product are put where they travel:

| A part that is | In the package |
|---|---|
| Installed in the main product | Is no item of its own. What was paid for it counts as value of the main product. |
| Supplied separately | An item of its own, with its own weight, dimensions and shipping class |
| A service | Is not in it |

So one box is not paid for twice, and the value of the package is what the customer pays for the goods in it, after coupons. The minimum amount for free shipping works as before.

WooCommerce notes at the shipping of an order which items are in the package. An installed part is not named there, because it is inside the main product. The order itself lists it as before.

Without a package rule, the **weight and the dimensions are those of the main product**. The weight of an installed part is not added: enter for the main product what it weighs when it is finished.

### Package rules

A definition can say how its products travel, with `package` in its [document](api.md#definitions):

| `mode` | What is shipped |
|---|---|
| `host` | The main product with the installed parts in it, as above |
| `assembled` | The same, with the weight, size and shipping class of the finished box |
| `loose` | Only the parts, installed ones too, each with its own weight. The main product stands for them and is not shipped; its price counts as value of the parts. |
| `virtual` | Nothing. The shop asks for no shipping address if nothing else in the cart needs one. |

In every mode, a part that is supplied separately is an item of its own, and a service is not shipped. With `assembled` you can also set:

| Key | Meaning |
|---|---|
| `weight` | `fixed` for the weight in `fixedGrams`. `tare_plus_parts` for the weight of the empty box in `tareGrams` and of the installed parts. Otherwise the weight of the main product counts. |
| `lengthMm`, `widthMm`, `heightMm` | Size of the box in millimeters, all three or none |
| `shippingClass` | ID of a shipping class of the shop |

For example, a box of 100 g with its parts in it:

```json
"package": { "mode": "assembled", "weight": "tare_plus_parts", "tareGrams": 100, "lengthMm": 300, "widthMm": 200, "heightMm": 100 }
```

Weight and size are for one finished product, in every shop in grams and millimeters. Shipping methods get them in the units of the shop. The products themselves do not change. When several definitions apply to a product, the first one with a rule counts.

An order keeps the packages of its purchase. A change of the rule is for carts and later orders.

## Pick lists and build sheets

**WooCommerce → Pick lists** shows the orders that wait. There are three ways to it:

- Open the screen and choose a status. The oldest order comes first, 100 orders on each page.
- In the list of orders, mark some, and choose the bulk action **Pick lists and build sheets**.
- In one order, press **Pick list** below its items.

Only orders with the status *Processing* or *Completed* are listed. [The settings](operate.md) can name others. When you ask for another one, the page names it and says why it is missing.

| Sheet | Has |
|---|---|
| Total | For more than one order: every SKU with all units, and how many go into which order |
| Pick list | For each order: units, SKU, product and what each item is for. Ordinary products are on it, services are not. |
| Build sheet | For each configured product: the build ID, the parts by their label, with the role in the build where the definition names one, and how they are supplied, every answer with its internal code and its instruction for production, and the revision of the choices |

**Show** leaves out what you do not need. **Print** gives the sheets without the menus, in black on white, with boxes to tick off. With **Print each order and build on its own page** you can hand them to different people. A list that is longer than a page repeats the number of the order.

![A pick list and a build sheet for an order with two configured cables](images/pick-list.png)

Prices, names and addresses of customers are on none of them. Private answers are on the build sheet, marked *private*, because it is for your staff.

### Which state of the order counts

| | Comes from |
|---|---|
| Items and units | The order as it is now. Units that were refunded are left out, however the refund was made. |
| Roles, answers, codes, instructions and the SKU | The [record of the purchase](orders.md). A later change of the choices or of a product changes nothing. |
| Size in the shop | The product as it is today, in the unit of the shop. The order does not record it. |

A sheet says in a box when something needs a look:

- Units were refunded, or money was refunded without saying for what.
- Somebody removed, added or changed an item after the purchase.
- The record of the purchase cannot be read. The items of the order are listed then, and you have to check them yourself.
- There is nothing to pick, for example because everything was refunded.

An ordinary product that was deleted stays on the list with its name. WooCommerce does not keep its SKU.

### CSV file

**Download CSV** has every line of the pick lists, of all pages at once. It is in UTF-8, with commas between the columns. The notes of an order are at each of its lines, so that sorting does not separate them. An order without anything to pick has one line with 0 units.

A text that a spreadsheet would take for a formula starts with an apostrophe in the file. If your SKUs consist of digits with a zero in front, import the column as text: spreadsheets drop the zero otherwise.

### Who may use it

The screen, the sheets and the file need the capability `cwchoice_fulfill`. Administrators and shop managers have it. For somebody who only packs, make a role with `read`, `view_admin_dashboard` and `cwchoice_fulfill`: it opens the pick lists, and neither orders nor prices.
