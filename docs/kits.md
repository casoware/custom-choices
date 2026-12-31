# Kits and boxes

A kit is a product made of other products: a camera set with a body, a lens and a bag, for example. A box is a product that the shopper fills with a number of items, such as any six of ten kinds. In both, every part is a real product with its own SKU, price and stock, and one click puts all of it into the cart.

Both are ordinary definitions that start with a template. Whatever [other choices](fields.md) and [accessories](accessories.md) can do works in them, too.

## Create a kit

1. Create a simple product for the kit. Its price is what the kit costs with everything that is included.
2. Open the tab **Choices** of the product and press **Create a kit**. Or go to **Casoware → Custom Choices**, choose **Kit** and pick the product yourself.
3. Open the first part, name it, and press **Add products**. With one product the part is fixed. With several, the shopper takes one of them.
4. For every other part, open the first one, press **Duplicate** and exchange the product. Or press **Add** and choose **Products**. Such a choice starts as an optional extra at the catalog price, supplied separately and counted **for each main product**, so that three kits get three of it. For something that is there once, however many kits are bought, set **Counted** to **once per purchase**.
5. Look at the kit in the preview and publish it. [What the kit weighs](#what-it-weighs) follows its parts.

The first part of the template is **Required**, **Included, no charge** and **Installed in the product**, one for each kit. Change what does not fit:

| You want | Setting |
|---|---|
| A part that costs extra | **Price**: "Catalog price", or an amount or percentage off |
| An optional extra | **Required** off, **Fewest products** 0 |
| Two of a part in every kit | **Fewest units**, **Most units** and **Units at first**: 2 |
| A part that is only put into the package | **Supply**: "Supplied separately" |
| A part that nobody can buy alone | [**Sales channels**](component-only.md) of that product: **Component only** |

A kit cannot be a part of another kit. Nobody would be asked for its choices, and its own parts would be missing in the order. That goes for every product with [required choices of its own](accessories.md#an-accessory-with-choices-of-its-own).

## Create a box

1. Create a simple product for the box. Its price is what the empty box costs. It can be 0.
2. Press **Fill a box** in the tab **Choices** of the product, or choose **Box** under **Casoware → Custom Choices**.
3. Open the box, name it, and press **Add products** for everything that can go in.
4. Under **Items in one box** enter how many items it takes. The same number twice is a box that has to be full.
5. Choose the **Price** of the items. With "Included, no charge" the box always costs the same.

The items start as **Installed in the product**: they travel in the box and count for its weight.

## What it weighs

The product of a kit seldom has a weight of its own. So a new kit or box starts with **Assembled in one package** and the weight **Packaging and installed parts**, below **Settings → Shipping**: it weighs as much as the parts in it. Enter the weight of the empty box in **Packaging in grams**, and make sure that every part has a weight.

A definition from before this was the start keeps its setting. Without one, a kit is shipped [like its main product](picking.md#package-rules), with the weight of that product. When that is empty, a carrier gets a weight of 0, and the editor [warns you](picking.md#when-a-carrier-would-get-no-weight).

## Fill it in the shop

The product page marks each part as "(required)" or "(optional)", and parts without a charge as "included". A required part with a single product is chosen from the start.

In a box, the shopper ticks products and enters how many of each. The form counts along, "4 of 6", and a box with the wrong number of items cannot be bought. Two boxes in the cart hold the same items; for different ones, the shopper adds the box twice.

## The price in the shop

A kit or box with required parts that cost extra cannot be bought at the price of the product alone. Its page, the lists of the shop and the data for search engines then show what it costs with them:

| Required parts | Shown |
|---|---|
| Are all included | The price of the product, as always |
| Cost extra, and there is no choice | The price with these parts |
| Cost extra, and the shopper chooses between them | The lowest and the highest price that is possible |
| Are asked for, or have fewer options, depending on the answer to a dropdown, radio buttons, swatches, or a yes or no | The lowest and the highest price of all answers that go together |
| Depend on anything else, or have questions of their own | "Configure for price" |

Such an answer can open any number of questions, and these can open others. What the answer costs and what the questions after it cost is added up. "Anything else" is a [rule](first-configuration.md#5-add-a-rule) for a required choice with a price that reads the quantity, a date, the customer, a variation, a product that was chosen or a question with several answers, or that changes the products or the units that can be chosen. Rules for other choices do not matter.

The same goes for every product with a required choice that can cost something, such as a dropdown with a longer cable. An optional extra never changes this price, and neither does what is in stock.

A variable product shows the price of its cheapest variation with the cheapest of these choices, up to its dearest variation with the dearest. Once a variation is chosen, its own price stands above the form, and the total with the choices below it. It says "Configure for price" until a variation is chosen when:

- its variations do not have the same choices,
- a choice costs a percentage of the product, and the variation with the lowest price is not the one with the lowest regular price or price before tax, or the same with the highest,
- the customer has a price list of their own.

## Stock

How many kits there are follows from the parts that every kit needs: see [How many are in stock](accessories.md#how-many-are-in-stock). When one of them is sold out, the page says "Out of stock", the form names the part, and nobody can add the kit.

A box, and a kit in which the shopper chooses between products for a required part, shows only the stock of its main product. What is sold out is marked in the form.

## The build sheet

An order with a kit or a box has a [build sheet](picking.md#pick-lists-and-build-sheets), on the screen, on paper and as data. For each part it says:

- how many units are in every kit, "2 each", and how many there are in all. "once" is a part that is there once, however many kits were bought.
- its SKU and its label, such as "Lens",
- how it travels: "Installed in the main product", "Supplied separately", or "Not shipped",
- the codes and instructions of the answers that the customer gave.

When the kit is [assembled in one package](picking.md#package-rules), the line of the main product has the weight, size and shipping class of that package, as they were when the kit was bought.

A box has a line for each product in it. With two boxes, "4" and "2 each" are two of this product in either box.

## Refunds

[Refund configured product](refunds.md) knows the parts of a kit. Enter how many kits come back, and the panel fills in the rest:

| Part | When you enter units of the kit |
|---|---|
| Required, for each kit | Its units follow, also those of a part that was included for nothing |
| In a required box | Follows with everything that is in one box |
| Optional: a spare part, or a whole box that the customer could leave out | Stays with the customer until you enter its units |
| Required, and there once for all kits | Comes back with the last kit |
| Optional, and there once for all kits | Stays with the customer until you enter its units, also when the last kit comes back |

You can change every number, for example when a part of a returned kit is missing. A single part can be returned alone. One that was included has no price of its own: it goes back into stock and returns no money. If the customer should get something for it, choose **An amount**.

What a kit with all its refunds returns is exactly what was paid for it, after coupons and with tax.

[Shipping, picking and building](picking.md) has more about packages and pick lists.
