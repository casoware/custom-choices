# Import dropdowns

Some shops have dropdowns on their products that are stored in the product field `_product_addons`: a name, some options, and an amount for each. The import turns them into definitions, one product at a time. Every option that costs something becomes a real product with its own SKU and stock.

Nothing changes in the shop until you switch a product. Every switch can be taken back, and the product then has its old dropdowns exactly as they were.

Open **Casoware → Custom Choices → Import dropdowns**. You need the right to manage definitions, which administrators and shop managers have, and the right to edit the products.

## 1. Say where the dropdowns are

![The import screen with its source, the question about groups and the list of products](images/import-list.png)

| Source | When to use it |
|---|---|
| **The products of this store** | The normal case. The dropdowns are read directly. |
| **A product file (CSV)** | You want to review an export. In the product export of WooCommerce, switch on **Export custom meta**. |

A file is checked as a whole. When any part of it is damaged, the screen names the row and the column, and nothing is stored. Do not save the file in a spreadsheet first: it can take digits off long IDs, and the import refuses such a file. The file is not kept on the server; only the cells with dropdowns stay in the database until you choose another source.

A product from a file must have the same ID, SKU and dropdowns in this store. If it has others, the file is from another day, and the product cannot be imported from it.

## 2. Answer the question about groups

The plugin that made the dropdowns can also have groups that apply to all products or to categories. Such a group would go on charging beside the new definition. The import does not convert these groups. It counts the ones in this store and shows which products they apply to: a published group for all products, or for a category that the product itself is in. A category above that one does not count, because the other plugin does not look there either.

| Answer | Effect |
|---|---|
| **I do not know yet** | You can review and approve, but not switch. |
| **There are none** | You can switch. If the store has such groups, the import contradicts and refuses. |
| **There are some, and I know which products they are for** | You can switch every product to which none applies. |

## 3. Decide what each option is

Open a product in the list. Shoppers do not see any of this.

![The options of a product with a decision for each](images/import-options.png)

An option **without an amount** can be:

- **Only an answer**, such as "No, thank you".
- **Comes with the product**, such as a bracket that is in the box anyway. The answer stands in the order for whoever packs it.
- **A product with its own SKU**, when something is taken from the shelf.

An option **with an amount** always needs a product. Enter its SKU, or its ID as `#123`. While you type, products are suggested. A similar name does not prove that it is the same thing, so nothing is chosen for you.

- If the product does not exist yet, **create it** below the field. It is a draft, [sold only as a part of others](component-only.md), and opens in a new tab, where you finish it. The option waits for it: publish the product and reload the import screen. You need not save the decisions again. Its own price does not change what the customer pays for the option.
- When a product cannot be a part yet, the screen says why at the option, with a link to repair it: it or its variable product is a draft, private, scheduled or in the trash, it has no price or SKU, or it is not approved as a part. You can approve before that is done, but not switch. Above both buttons stands what is still missing, also at the main product, for example variations without a SKU. A part without a price is the exception, because nothing can be compared.
- **Price as this option** is what the customer pays when the option is chosen here. It starts with the amount of the old option, 0 for a free one, and you can change it. Beside it stands what the product costs on its own now, a sale included. Selling it on its own at that price goes on as before.
- The old option was only a text. From now on every sale takes one from the stock of the product, if its stock is counted.
- **The same for every undecided option with this name and amount** saves work when many products have the same option. You still approve each product.

Enter a price with the decimal separator of your shop and without one for thousands. When a price or a product cannot be used, the message stands at the option, what you typed stays in the form, and the decision from before is still there. The other options are saved.

A price that you have not touched follows the old dropdown: when somebody changes the amount there, the import takes the new one. A price that you have set stays as you set it. In both cases the approval ends, and the screen shows the old and the new price again.

The import does not ask for a percentage or an amount off the price of the product. Change the definition after the switch for that.

Hidden options stay hidden. The text, the order, the preselected option and whether an answer is required are taken over.

### When the shopper has to choose more

**One of several variations.** To let the shopper choose among the variations of a product, enter the product itself. After you save, its variations stand below with SKU, price, stock and a tick. All of them are ticked, except those that cannot be sold as a part yet, where the screen says why. Untick what this option does not offer, and save again.

The dropdown keeps one option. When a shopper picks it, a second list below asks for the variation, and nothing can be bought without an answer. The chosen variation is the part, with its own SKU and stock in the cart, in the order and on the pick list.

- **Price as this option** is the same for each of them, whatever they cost on their own. The comparison of prices has a line for each.
- A variation that is out of stock stays in the second list, marked as such. When all are out of stock, nobody can choose the option.
- A variation that you add to the product later is not offered by itself. Before you go live, tick it on the import screen. After that, add it to the second list in the editor.
- When only one is ticked, the option is simply that variation, without a second list.

**An attribute that is left open.** A variation can leave an attribute open: WooCommerce shows *Any color* for it. Enter the variation like any other product. When a shopper picks the option, a second list below it asks for the color, and nothing can be bought without an answer. The import screen names the values at the option.

- **Price as this option** is one amount, whichever value the shopper chooses.
- Such a variation has one SKU and one stock for all values. The value stands in the cart, in the order and on the pick list, so read it there when you pack. For a SKU or stock for each color, make a variation for each.
- When the product has another variation with a value of its own, for example *Blue* beside *Any color*, the shop finds that one for *Blue*. The screen then names *Blue* as a value that customers cannot choose with this option. They see it in the list, but are asked to choose something else. To offer that one as well, enter the product itself and tick both.
- The comparison of prices has a line for each value.

In both cases an open cart from before does not know the answer. It is treated like [any other open cart](#open-carts), and orders from before stay as they are.

### What cannot be imported

These stop the product, and the screen says why:

- amounts that are a percentage, a flat fee or a discount, and amounts with more decimals than the currency
- other fields than lists of options, for example text fields
- products that are not published, for example private ones, or neither simple nor variable. They are listed and left alone: their old dropdowns stay. Publish one to import it.
- a dropdown that customers have to answer although all its options are hidden
- data that does not have the expected form

Other settings of the dropdown that a customer would notice, such as a name that was shown as a heading, are listed at it. They do not stop the product.

## 4. Compare the prices

When every option has a decision, the import calculates the price of every selection, for one and for two units: once from the old dropdowns and once from the new definition. The two calculations share no code. If a single price differs, the product cannot be approved.

A price that you have changed on purpose is expected to differ, by exactly that change. The table shows the price of today beside the new one and says *Changed by you*. Any other difference still stops the product.

When a price cannot be calculated yet, the table says *not known yet*, and above it stands which option is the cause and what its product lacks. The product cannot be approved until then.

Of a product with very many combinations, up to 1,000 selections are compared, and every option is in at least one of them. The screen says so and asks whether you agree.

Taxes, coupons and shipping are not part of the comparison. If a part has another tax class than the main product, the screen warns you.

You can download the plan of all products, as a table for a spreadsheet or as JSON with every detail. *Price* is the amount of the old option, and *New price*, the last column, the one of the definition.

## 5. Approve and store the draft

**Approve** records that you have seen the options, the products behind them and the prices. Above the button is a list of every option whose price you have changed, with the old and the new amount. The approval ends by itself when any of this changes, for example the old dropdowns, a price as an option, the SKU of a part or your answer about the groups.

**Store the draft** creates the definition. It is for no product yet, so the shop does not change. You can open it in the editor and look at the preview. If you change it there, approve the import and store the draft again; this replaces your changes.

In the list you can approve and store several products together. The column *Prices* says where you have changed some.

## 6. Switch

![The last part of the screen, ready to switch](images/import-switch.png)

**Switch to the definition** publishes the definition for the product and puts the old dropdowns aside. Both happen in one step, so shoppers always have one or the other and never pay twice.

The switch is refused, and nothing changes, when:

- anything differs from what you approved
- a part is not published, has no price or is not approved as a part
- a group for many products applies to the product, or you have not answered the question about groups
- another plugin still offers the old dropdowns after they were put aside
- somebody has published the definition for other products, which would lose their choices
- the database of the store cannot make both changes in one step

If the server fails in the middle, the shop has either the old dropdowns or the definition. A minute later the plugin checks the product and clears up. You can also press **Finish or undo it now**.

### Open carts

The screen counts the carts that contain the product and asks you to confirm.

- If an answer is required, a cart from before the switch can only be paid for after the shopper has chosen again.
- If no answer is required, a cart from before keeps what was chosen in it, at the price that the shopper has seen. The stock of the new part does not change for it.

If a page cache or a delivery network holds your product pages, empty it for the product after the switch. A shopper with an old page would otherwise add the product without the option.

## 7. Go back

**Go back to the old dropdowns** takes the definition out of force for the product and gives it the old dropdowns back, byte by byte. This works at any time, also when a part has been deleted in the meantime.

- Orders stay as they are and show what was chosen.
- A cart with choices of the definition cannot be paid for. The shopper reads that these choices are no longer offered, removes the product and can choose it anew on its page, with the old dropdowns.
- The definition stays in the library, paused and for no product. It does not keep the product from being sold. Other products that you have put into its draft stay there. You can switch again later.
- An earlier revision of it was for the product. While the other plugin is active, the library refuses to publish that revision again, because both would then offer options. Use the switch, which puts the dropdowns aside in the same step.

Going back is refused when the product has got new dropdowns in the other plugin since the switch. Remove those first. While the product has both, its status is *Dropdowns twice*, and [nobody can buy it](product-screen.md#options-of-two-plugins) as long as the other plugin is active.

It is refused as well while the last published revision of the definition is also for other products, even if it is paused or in the trash, because those would lose their choices. Take them out of it first.

## A definition of your own instead

You can also write a definition by hand for a product that has old dropdowns, or for a category that contains such products. While the plugin that made the dropdowns is active, it cannot be published, rolled back or resumed for them, and the editor names each product. There are three ways out:

- import the dropdowns, as above
- remove the dropdowns of the product in the other plugin. If a group for many products applies to it, exclude the product from the group there.
- exclude the product from the definition, under **Where it applies**

When the dropdowns come after the definition, [the product cannot be bought](product-screen.md#options-of-two-plugins) until you take one of these ways.

## Before you remove the plugin

Go back to the old dropdowns on every product before you deactivate Custom Choices. Without the plugin, a switched product has neither the definition nor the dropdowns, and is sold without options. If the setting to delete the configuration on uninstall is on, deleting the plugin also gives the products their old dropdowns back.
