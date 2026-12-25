# Choices on the product screen

Every simple and variable product has the tab **Choices** in its product data. It shows where the product is sold, which choices it has, and where other products need it.

![The tab Choices of the patch cable, with its definition and the buttons](images/product-choices.png)

## Sales channels

Says whether the product is sold alone, as a part of others, both or not at all. A variation has the same field at the end of its own panel. [Component-only products](component-only.md) explains each value.

The field is saved with the product. Everybody who can edit the product sees it. The lists below it are for people who can manage definitions, which administrators and shop managers can.

## Choices of this product

The list has every definition that gives this product choices, and how it gets here: by its name, through a category or a tag, or because it is for the whole store.

| Button | Effect |
|---|---|
| **Add fields** | Starts a new definition for this product |
| **Recommend accessories** | The same, with a first choice of products |
| **Create a kit**, **Fill a box** | The same, for a [kit or a box](kits.md) |
| **Attach a definition…** | Adds this product to an existing definition |
| **Copy a definition…** | Makes a copy for this product alone, and opens it |

Attaching changes only the draft of the definition. The shop shows the choices when you publish it. Until then the list says *only in the draft*.

## Where used

The definitions that offer or add this product or one of its variations, also in drafts. Each entry names the main products, the choice, the price and whether the part can become an item of its own.

![Where the protective sleeve is used: on the patch cable, in the choice Sleeve](images/product-used.png)

## Create a part where you need it

You do not have to leave the definition when a part does not exist yet. In the editor, press **Add products** or **Use existing product**, then **Create a product…**.

![The dialog Create a product, with a summary of what will be created](images/product-create.png)

- A **part** is an article that is shipped. A **service** is work such as engraving, and is virtual.
- The new product is sold only as a part of others, and the shop never lists it.
- It stays a draft unless you choose **Publish it now**. A definition can be published only when all its products are.
- Its stock is not counted until you switch that on in the product.

## Before something breaks

A published definition needs its products as they were when it was published. The product form therefore asks before you save a change that breaks one: another sales channel, no price, no SKU, another product type, a draft, a private product, the trash, or the removal of a variation. It also asks when you switch the counting of stock on or off.

![The question before saving, with the definition, the main product and the reason](images/product-warning.png)

**Go back** saves nothing, and your entries stay in the form. **Save anyway** does what you asked for.

Changes in the list of products, by an import or by another program are never held up. When one of them breaks a published definition:

- a notice above the products and the definitions names the definition, the main products and the reason,
- the product has the note *Breaks published choices* in the list,
- the log of WooCommerce has an entry.

Notice and note go away when the product is repaired, or when the definition is paused or published without it.

Whatever breaks, shoppers are never sold a part that does not fit: the shop checks every choice again before it goes into the cart and before it is paid for. An optional part can then not be chosen. Where the part is required, the product cannot be bought until you repair it.

## Options of two plugins

When another plugin charges for options of a product that has choices, too, nobody can buy the product. The shopper would see the options of both, and could pay for something that is not in the box. The product page then says *This product is not available at the moment*, and so do the cart and the checkout. A variation that no definition is for is sold as before.

This also happens after a definition was published: somebody saves options in the other plugin, switches that plugin on, or moves a product into a category that a definition is for.

- a notice above the products and the definitions names the products,
- the product has the note *Has the options of two plugins* in the list,
- the log of WooCommerce names each product once.

The product screen checks its own product, and the list of products the ones it shows. A product that you have not opened is named as soon as a shopper was refused. The notice, the note and the log know up to 50 products at a time.

There are three ways out: [import the dropdowns](import.md), remove them in the other plugin, or exclude the product from the definition. The next page that a shopper opens sells the product again, and carts with it can be paid for. If the shop keeps finished pages in a cache, clear it, because it can hold the page from before.
