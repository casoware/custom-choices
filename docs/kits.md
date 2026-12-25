# Kits and boxes

A kit is a product made of other products: a cable kit with a left and a right end, for example. A box is a product that the shopper fills with a number of items, such as any six of ten kinds. In both, every part is a real product with its own SKU, price and stock, and one click puts all of it into the cart.

Both are ordinary definitions that start with a template. Whatever [other choices](fields.md) and [accessories](accessories.md) can do works in them, too.

## Create a kit

1. Create a simple product for the kit. Its price is what the kit costs with everything that is included.
2. Open the tab **Choices** of the product and press **Create a kit**. Or go to **WooCommerce → Custom Choices**, choose **Kit** and pick the product yourself.
3. Open the first part, name it, and press **Add products**. With one product the part is fixed. With several, the shopper takes one of them.
4. For every other part, press **Add** and choose **Products**. Or open the first one, press **Duplicate** and exchange the product.
5. Look at the kit in the preview and publish it.

The first part of the template is **Required**, **Included, no charge** and **Installed in the product**, one for each kit. Change what does not fit:

| You want | Setting |
|---|---|
| A part that costs extra | **Price**: "Catalog price", or an amount or percentage off |
| An optional extra | **Required** off, **Fewest products** 0 |
| Two of a part in every kit | **Fewest units**, **Most units** and **Units at first**: 2 |
| A part that is only put into the package | **Supply**: "Supplied separately" |
| A part that nobody can buy alone | [**Sales channels**](component-only.md) of that product: **Component only** |

## Create a box

1. Create a simple product for the box. Its price is what the empty box costs. It can be 0.
2. Press **Fill a box** in the tab **Choices** of the product, or choose **Box** under **WooCommerce → Custom Choices**.
3. Open the box, name it, and press **Add products** for everything that can go in.
4. Under **Items in one box** enter how many items it takes. The same number twice is a box that has to be full.
5. Choose the **Price** of the items. With "Included, no charge" the box always costs the same.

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
| Have [rules](first-configuration.md), or questions of their own | "Configure for price" |

The same goes for every product with a required choice that can cost something, such as a dropdown with a longer cable. An optional extra never changes this price, and neither does what is in stock. The price of a variable product with such parts is "Configure for price" until the shopper has chosen a variation.

## Stock

How many kits there are follows from the parts that every kit needs: see [How many are in stock](accessories.md#how-many-are-in-stock).

[Shipping, picking and building](picking.md) explains how a kit is packed and what the pick list says.
