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

Without a package rule, the **weight and the dimensions are those of the main product**. The weight of an installed part is not added: enter for the main product what it weighs when it is finished. When the main product is virtual, so not shipped, its installed parts are items of their own, each with its own weight.

### Package rules

A definition can say how its products travel. Open it below **Casoware → Custom Choices**, select **Settings** and look for **Shipping**. The preview shows the packages for the answers that you try.

| **Package** | What is shipped |
|---|---|
| **Like the main product** | The main product with the installed parts in it, as above |
| **Assembled in one package** | The same, with the weight, size and shipping class of the finished box |
| **Only the parts, loose** | Only the parts, installed ones too, each with its own weight. The main product stands for them and is not shipped; its price counts as value of the parts. |
| **Nothing to ship** | Nothing. The shop asks for no shipping address if nothing else in the cart needs one. |

Except with the last one, a part that is supplied separately is an item of its own. A service is never shipped. An assembled package has more settings, which are removed when you choose another one:

| Setting | Meaning |
|---|---|
| **Weight** | That of the main product, a fixed one, or the empty box and the installed parts together. A fixed weight has to be more than 0 before you can publish. |
| **Length**, **Width**, **Height** | Size of the box, all three or none. Without them, the size of the main product counts. |
| **Shipping class** | One of the shop, or that of the main product |

Weight and size are for one finished product, in every shop in grams and millimeters. Shipping methods get them in the units of the shop. The products themselves do not change. When several definitions apply to a product, the first one with a rule counts.

An order keeps the packages of its purchase. A change of the rule is for carts and later orders.

Some shipping methods read the weight of the whole cart instead of its packages. They get what the packages weigh together: an installed part does not count twice, and a finished box counts with its own weight. What other extensions change about that weight, and ordinary products, stay as they are.

### When a carrier would get no weight

A carrier that charges by weight asks for too little when a package weighs 0. Before you publish, and next to the settings for shipping, the editor names the products for which that happens:

| The package weighs | Warning when | What to do |
|---|---|---|
| As much as the main product | The main product has no weight | Enter it at the product. For a kit, choose **Assembled in one package** and **Packaging and installed parts** instead. |
| As much as its packaging and the installed parts | No part that is always in it has a weight, and **Packaging in grams** is 0 | Enter the weight of the parts that it names, or that of the packaging |

It is a warning, because a shop may have products without a weight on purpose, and you can publish all the same. The editor looks at up to 100 main products, and says nothing when shipping is switched off in the shop. It does not try out your [rules](first-configuration.md#5-add-a-rule), so look at the packages in the preview when a rule hides a part.

## Pick lists and build sheets

**Casoware → Custom Choices → Pick lists** shows the orders that wait. There are three ways to it:

- Open the screen and choose a status. The oldest order comes first, 100 orders on each page.
- In the list of orders, mark some, and choose the bulk action **Pick lists and build sheets**.
- In one order, press **Pick list** below its items.

Only orders with the status *Processing* or *Completed* are listed. [The settings](operate.md) can name others. When you ask for another one, the page names it and says why it is missing.

| Sheet | Has |
|---|---|
| Total | For more than one order: every SKU with all units, and how many go into which order |
| Pick list | For each order: units, SKU, product and what each item is for. Ordinary products are on it, services are not. |
| Build sheet | For each configured product: the build ID, the parts by their label, with the role in the build where the definition names one, units in all and in each, and how they are supplied, every answer with its internal code and its instruction for production, the revision of the choices and that of the order |

A product that came into the order [without the parts that it needs](orders.md#orders-that-staff-or-other-systems-change) says so on the pick list. In place of its build sheet there is a sheet that asks to call the customer first.

The main product of a definition with **Assembled in one package** says how it is packed: "Packed with everything that is installed, as ordered: 210 g each, 300 × 200 × 100 mm, Bulky". That is what the order recorded, and a refund of a part does not change it. What is not named there, such as a size, is that of the main product. A part that is in no package says "not shipped".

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
- A [refund](refunds.md) of a configured product was interrupted, and nobody has settled it. Nothing is off the list for it, although the money may be paid back already: look at the order first.
- The main product was refunded or removed, and its parts were not. The build sheet then says that nothing is to be built and does not list them. They stay on the pick list, because the customer still gets them.
- Somebody removed, added or changed an item after the purchase.
- The record of the purchase cannot be read. The items of the order are listed then, and you have to check them yourself.
- There is nothing to pick, for example because everything was refunded.

A product that was deleted from the shop stays on the list with its name. A part or a main product that is still the one that was bought has its recorded SKU. An ordinary product, or one that staff put in the place of a part, has none: the list says that it was deleted, because WooCommerce does not keep its SKU.

### When an order changes: the revision

Each sheet has an **order revision**. The first is 1. The number goes up when there is something else to pick or to build:

- Units were refunded, or a refund was deleted.
- Somebody added, removed or replaced an item, or changed its units, its name or a note at it, such as a color.

A new status, a second attempt to pay, another address, a refund of money without units and changes in the catalog, such as a new SKU, leave it as it is. So a sheet on the bench is still right as long as its number is that of the order.

From revision 2 on, a box at the top says **Correction: replaces revision 1** and what is different: what was added, what was taken off, and "Now 1 instead of 2". A product that is in two places of a build is named with its place. The changes before that follow, for whoever holds an older sheet; the last five revisions are kept. The box on a build sheet names only its own parts, or says that nothing is different in this build. Throw the older sheets of the order away.

- The number counts from the first time that the order has one of the [statuses for pick lists](operate.md). What happens before that, or while the order has another status, counts once, when it is back.
- An order that is cancelled or refunded as a whole leaves the list. It gets no correction: the list names its status.
- When a sheet says that the revision could not be stored, load the page again before you use it.

Another system can fetch [the same as data](api.md#work-orders), and, for orders with a configured product, [hears of every new revision](extend.md#work-orders-cwchoice_work_order_v1). After an interrupted request that can take up to a day; the pick list itself is always right. The plugin itself sends nothing.

### CSV file

**Download CSV** has every line of the pick lists, of all pages at once. It is in UTF-8, with commas between the columns. The notes of an order are at each of its lines, so that sorting does not separate them. An order without anything to pick has one line with 0 units. The column **Order revision** has the number of the order; what a correction changed is in the notes.

The last three columns come from the build sheet: the units in each finished product (empty for a part that is there once), and the codes and instructions of the answers. What belongs to a part that is not on the list, such as a service, is at the first line of its build. The file does not have the codes and instructions of private answers. It says "private, see the build sheet" instead.

A text that a spreadsheet would take for a formula starts with an apostrophe in the file. If your SKUs consist of digits with a zero in front, import the column as text: spreadsheets drop the zero otherwise.

### Who may use it

The screen, the sheets and the file need the capability `cwchoice_fulfill`. Administrators and shop managers have it. For somebody who only packs, make a role with `read`, `view_admin_dashboard` and `cwchoice_fulfill`: it opens the pick lists, and neither orders nor prices. For them, **Casoware → Custom Choices** opens the pick lists right away. The [work order as data](api.md#work-orders) needs the right to edit the order.
