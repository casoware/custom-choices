# First configuration

From an empty list to a product that a shopper configures and buys. The example is a desk lamp with a standard or a long arm, a dimmer, an engraving and a bulb. A gift box, a bike or a camera set works the same way.

## Before you start

Whatever adds something to the price or the parcel is a product of its own. Create these under **Products** first, each with a price and a SKU that no other product has:

| Product | SKU in the images | Price |
|---|---|---|
| Desk Lamp, in the finishes black and blue | `LAMP` | $40.00 and $45.00 |
| Long Arm | `ARM-LONG` | $9.00 |
| Touch Dimmer | `DIMMER` | $12.00 |
| Engraving Setup, virtual | `ENGRAVING` | $5.00 |
| LED Bulb | `BULB` | $8.00 |

The last four are offered by the first one. A product has to allow that, otherwise publishing names it as a problem. In each of them, open **Choices** and set **Sales channels**: **Component only** for parts that nobody can buy alone, and **Both** for the bulb. [Component-only products](component-only.md) explains the difference.

You can also skip this and create the parts later, where you need them: the search for a product in the editor has the button **Create a product…**.

## 1. Create a definition

Choices are kept in *definitions*. Go to **Casoware → Custom Choices** and choose **Fields**.

![The empty screen with the templates Fields, Accessories, Kit and Box, and the link to import dropdowns](images/first-library.png)

Enter a title. Only staff sees it. Every change is saved as a draft a moment later, and shoppers see nothing of it until you publish.

## 2. Say where it applies

Under **For these products** press **Product** and pick the lamp. A category, a tag or all products of a type work the same way: see [Which products get which choices](targets.md).

![The part Where it applies, with the desk lamp as the product](images/first-targets.png)

## 3. Add the choices

Press **Add** beside **Choices**, choose a type and enter the label that shoppers read.

1. **Dropdown**, label *Arm*, **Required**. The option *Standard* has the effect **Included in base**: it costs nothing and needs no product. The option *Long* has the effect **Adds products**. Press **Use existing product** and pick *Long Arm*. It is built in, so set **Supply** to **Installed in the product**.
2. **Yes or no**, label *Dimmer*, with the product *Touch Dimmer*, installed in the product as well.
3. **Text**, label *Engraving*, with the product *Engraving Setup*. Set **Counted** to **once per purchase**, so that ten lamps pay for one setup, **Supply** to **Service, nothing to ship**, and **Most characters** to 12.

![The dropdown Arm with its two options](images/first-options.png)

## 4. Offer an accessory

Add a choice of the type **Products**, label *Add a bulb*, and pick the bulb. Here it costs 90% of its price, $7.20, and whoever takes it gets 5% off the lamp.

![The settings of the accessory: products, units, price and discount](images/first-products.png)

The price stays connected to the catalog. When the bulb goes on sale, so does the offer. [Accessories and offers](accessories.md) explains the other settings.

## 5. Add a rule

A rule changes the form after an answer. Press **Add a rule**, then choose when it applies and what happens.

![A rule that hides the dimmer when the arm is Standard](images/first-rule.png)

## 6. Try it

The preview beside the settings is a working form of the draft. Choose a variation, a quantity and the kind of customer, and answer like a shopper. The preview lists the price in lines; shoppers read each price at its choice, and the total. Below the total you find what only staff sees: which rules apply, how each price came about, the SKUs, and where stock is counted.

![The preview with answers and a total of $71.20](images/first-preview.png)

## 7. Publish

**Publish…** checks the definition and its products, and shows what would change in the shop. A problem has a link to its place. What you may want to know, such as a kit that a carrier would get [without a weight](picking.md#when-a-carrier-would-get-no-weight), is below **To know before publishing** and stops nothing.

![The dialog with the products that get the choices and their prices](images/first-publish.png)

Press **Publish**. The form is on the product page now, and every part becomes an item of its own in the order. The shopper sees what comes with an answer [as a choice of the main product](cart.md).

A definition for thousands of products takes a while, because each of them is checked. The dialog says how many are done. Keep it open: the shop changes only at the end, all at once. **Cancel** stops the check and leaves the shop as it is, and so does closing the tab.

![The product page with the choices, the prices and the subtotal](images/first-product.png)

## Later

| You want to | Do this |
|---|---|
| Change something | Edit the definition and publish again. Until then the shop keeps the last published revision. |
| See what changed | **⋯ → Revisions** compares two revisions, or one with the draft |
| Go back | **Publish this revision again** in the same dialog. The draft stays as it is. |
| Take the choices off the shop for a while | **⋯ → Pause…**, later **⋯ → Resume…**. A product that needs parts from them [cannot be bought until then](operate.md#pause-or-remove-one-definition). |
| Get rid of a definition | **⋯ → Move to the trash…**. **Restore** in the list brings it back, paused if it was published before. To sell its products without the choices, take them out of **Where it applies** and publish first. |
| Start from a copy | **⋯ → Clone** makes an independent draft |
| Use a choice again in another definition | Select it, press ++ctrl+c++, open the other definition and press ++ctrl+v++ |
| Keep a copy outside the shop | **⋯ → Export** gives a JSON file. The editor cannot read it back in; there is [another way](command-line.md#bring-back-an-exported-definition). |

When somebody else changed the same definition in the meantime, the editor says so before it saves anything. You then load the other version or save yours as a copy.

Once you have a definition, **Casoware → Custom Choices** lists them all, with their status, what they apply to, the number of products, priority, owner and last change. You can search for a title or ID, the label of a choice or a SKU, and filter by status, product, offered product, category or tag.

## Keys

| Key | In the editor |
|---|---|
| ++ctrl+z++, ++ctrl+shift+z++ | Undo, redo |
| ++ctrl+s++ | Save now |
| ++alt+arrow-up++, ++alt+arrow-down++ | Move the selected choice or rule |
| ++ctrl+c++, ++ctrl+v++ | Copy and paste a choice |
| ++ctrl+d++ | Duplicate it |
| ++delete++ | Delete it |

On a Mac, use ++cmd++ in place of ++ctrl++ and ++option++ in place of ++alt++.
