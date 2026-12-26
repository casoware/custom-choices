# Import dropdowns

Some shops have dropdowns on their products that are stored in the product field `_product_addons` by another plugin, here called the old plugin: a name, some options, and an amount for each. The import turns them into options of Custom Choices, one product at a time. Every option that costs something becomes a real product with its own SKU and stock.

Shoppers see no change until a product goes live. You can take every product back, and it then has its old dropdowns exactly as they were.

Open **Casoware → Custom Choices → Import dropdowns**. You need the right to manage definitions, which administrators and shop managers have, and the right to edit the products.

## The five steps

| Step | What it means | What shoppers see |
|---|---|---|
| **Decide** | You say what each option is. | The old dropdowns |
| **Check prices** | The import compares every price before and after. | The old dropdowns |
| **Approve** | You confirm the options, their products and the prices. | The old dropdowns |
| **Prepare** | The new options for the product are made ready. No new product is made. | The old dropdowns |
| **Go live** | The new options take the place of the old dropdowns. | The new options |

Do the products one at a time, in any order. Each goes live by itself, also when you [take a step for several together](#several-products-together). At the top of a product stand the five steps, with a tick at those that are done, and the one thing to do now: *Next*, with a link to its place, or *Waiting for*, with the cause and a link to repair it. In the list, the line above the products counts where they stand, and the status of each leads to its next step.

## 1. Say where the dropdowns are

![The import screen with its source, the question about global add-ons and the list of products](images/import-list.png)

| Source | When to use it |
|---|---|
| **The products of this store** | The normal case. The dropdowns are read directly. |
| **A product file (CSV)** | You want to review an export. In the product export of WooCommerce, switch on **Export custom meta**. |

A file is checked as a whole. When any part of it is damaged, the screen names the row and the column, and nothing is stored. Do not save the file in a spreadsheet first: it can take digits off long IDs, and the import refuses such a file. The file is not kept on the server; only the cells with dropdowns stay in the database until you choose another source.

A product from a file must have the same ID, SKU and dropdowns in this store. If it has others, the file is from another day, and the product cannot be imported from it.

## 2. Answer the question about global add-ons

Under **Products → Add-ons**, the old plugin can also have add-ons for all products or for whole categories. Such an add-on would go on charging beside the new options, and the import does not take it over. The screen names those in this store and what they apply to: a published one for all products, or for a category that the product itself is in. A category above that one does not count, because the old plugin does not look there either.

| Answer | Effect |
|---|---|
| **I have to check first** | You can decide, approve and prepare, but no product goes live. |
| **Right, there are none** | Products can go live. If somebody adds a global add-on later, the import asks again. |
| **I have seen them** | Every product to which none applies can go live. |

Answer it once before the first product goes live. A product that was approved with another answer has to be approved again.

## 3. Decide what each option is

Open a product in the list. Shoppers do not see any of this.

![The options of a product with a decision for each](images/import-options.png)

An option **without an amount** can be:

- **Only an answer**, such as "No, thank you".
- **Comes with the product**, such as a bracket that is in the box anyway. The answer stands in the order for whoever packs it.
- **A product with its own SKU**, when something is taken from the shelf.

An option **with an amount** always needs a product. Enter its SKU, or its ID as `#123`. While you type, products are suggested. A similar name does not prove that it is the same thing, so nothing is chosen for you.

- If the product does not exist yet, **create it** below the field. It is a draft, [sold only as a part of others](component-only.md), and opens in a new tab, where you finish it. The option waits for it: publish the product and reload the import screen. You need not save the decisions again. Its own price does not change what the customer pays for the option.
- When a product cannot be a part yet, the screen says why at the option, with a link to repair it: it or its variable product is a draft, private, scheduled or in the trash, it has no price or SKU, or it is not approved as a part. You can approve before that is done, but the product cannot go live. Above both buttons stands what is still missing, also at the main product, for example variations without a SKU. A part without a price is the exception, because nothing can be compared.
- **Price as this option** is what the customer pays when the option is chosen here. It starts with the amount of the old option, 0 for a free one, and you can change it. Beside it stands what the product costs on its own now, a sale included. Selling it on its own at that price goes on as before.
- The old option was only a text. From now on every sale takes one from the stock of the product, if its stock is counted.
- **The same for every undecided option with this name and amount** saves work when many products have the same option. You still approve each product.

Enter a price with the decimal separator of your shop and without one for thousands. When a price or a product cannot be used, the message stands at the option, what you typed stays in the form, and the decision from before is still there. The other options are saved.

A price that you have not touched follows the old dropdown: when somebody changes the amount there, the import takes the new one. A price that you have set stays as you set it. In both cases the approval ends, and the screen shows the old and the new price again.

The import does not ask for a percentage or an amount off the price of the product. Change the new options in the editor for that.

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
- products that are neither simple nor variable
- products in the trash. Restore one to import it.
- a dropdown that customers have to answer although all its options are hidden
- data that does not have the expected form

Other settings of the dropdown that a customer would notice, such as a name that was shown as a heading, are listed at it. They do not stop the product.

## 4. Compare the prices

When every option has a decision, the import calculates the price of every selection, for one and for two units: once from the old dropdowns and once from the new options. The two calculations share no code. If a single price differs, the product cannot be approved.

A price that you have changed on purpose is expected to differ, by exactly that change. The table shows the price of today beside the new one and says *Changed by you*. Any other difference still stops the product.

When a price cannot be calculated yet, the table says *not known yet*, and above it stands which option is the cause and what its product lacks. The product cannot be approved until then.

Of a product with very many combinations, up to 1,000 selections are compared, and every option is in at least one of them. The screen says so and asks whether you agree.

Taxes, coupons and shipping are not part of the comparison. If a part has another tax class than the main product, the screen warns you.

You can download the plan of all products, as a table for a spreadsheet or as JSON with every detail. *Price* is the amount of the old option, and *New price*, the last column, the one of the new option.

## 5. Approve and prepare

**Approve** records that you have seen the options, the products behind them and the prices. Above the button is a list of every option whose price you have changed, with the old and the new amount. The approval ends by itself when any of this changes, for example the old dropdowns, a price as an option, the SKU of a part or your answer about global add-ons.

**Prepare the new options** gets the new options for this product ready. It makes no new product, and shoppers see no change yet. You can open the new options in the editor and look at the preview. If you change them there, approve and prepare again; this replaces your changes.

In the list you can do both for [several products together](#several-products-together). The column *Prices* says where you have changed some.

## 6. Go live

![The last part of the screen, ready to go live](images/import-switch.png)

**Go live with this product** shows shoppers the new options in place of the old dropdowns from now on. Both changes happen in one step, so shoppers always have one or the other and never pay twice.

The product does not go live, and nothing changes, when:

- anything differs from what you approved
- a part is not published, has no price or is not approved as a part
- a global add-on applies to the product, or you have not answered the question about them
- another plugin still offers the old dropdowns after they were put aside
- somebody has published the new options for other products too, which would lose their choices
- the database of the store cannot make both changes in one step

If the server fails in the middle, shoppers see either the old dropdowns or the new options. A minute later the plugin checks the product and clears up. You can also press **Finish or undo it now**.

### Products that are not published yet

You can import a product that is a draft, waiting for review, private or scheduled. Every step and every check is the same as for a published one, so a missing SKU or price shows now and not on the day you publish it. The import never changes the status of a product.

After such a product has gone live, it has the new options in place of the old dropdowns, but shoppers see it only once you publish it. Nothing more has to be done here then. Publishing it, or taking it back to a draft, does not end the approval either.

**Try it in the shop now**, on the page of the product here, opens it with the new options and their prices. Whoever may edit the product can choose and put it into the cart. Nobody else learns that it has options.

- Do not remove the SKU or the price of the product between going live and publishing it. It is checked when it goes live, and not again when you publish it: without them nobody could buy it.
- To change the new options in the editor and publish them again, publish the product first. The library refuses to publish options for a product that is not for sale.

### Several products together

Go live with one product first, look at it in the shop and place an order. Then do the rest together:

1. Tick the products in the list, published or not. The box at the top ticks all that the page shows, a click with the Shift key ticks a range, and *Tick all 12 prepared*, beside a count, ticks exactly those. The number beside the buttons says how many are ticked.
2. **Approve and prepare** does both steps for each product. There is a button for each step alone, too. A product whose prices could not all be compared has to be approved on its own page.
3. **Go live with the chosen products** first shows what will happen to each: *goes live*, or *stays as it is* with the cause. Where open carts have some of the products, it names them with the number of carts and asks once. Nothing changes before you confirm.

Each product takes the step by itself, with the same checks as on its own page. When one is refused, it stays as it was, the others go on, and its row says why. A product that has got its first open cart since you were asked is refused, too. The ticks stay for the next step.

A request treats products for about ten seconds. If some are left after that, the screen says how many: they are still ticked, so press the button again.

**Go back to the old dropdowns for the chosen products** works in the same way.

### Open carts

The screen counts the carts that contain the product and asks you to confirm.

- If an answer is required, a cart from before can only be paid for after the shopper has chosen again.
- If no answer is required, a cart from before keeps what was chosen in it, at the price that the shopper has seen. The stock of the new part does not change for it.

If a page cache or a delivery network holds your product pages, empty it for the product after it has gone live. A shopper with an old page would otherwise add the product without the option.

## 7. Go back

**Go back to the old dropdowns** takes the new options away from the product and gives it the old dropdowns back, byte by byte. This works at any time, also when a part has been deleted in the meantime.

- Orders stay as they are and show what was chosen.
- A cart with choices of the new options cannot be paid for. The shopper reads that these choices are no longer offered, removes the product and can choose it anew on its page, with the old dropdowns.
- The new options stay in the library as a [definition](first-configuration.md) that is paused and for no product. It does not keep the product from being sold. Other products that you have put into its draft stay there. You can go live again later.
- An earlier revision of it was for the product. While the old plugin is active, the library refuses to publish that revision again, because both would then offer options. Use **Go live with this product**, which puts the dropdowns aside in the same step.

Going back is refused when the product has got new dropdowns in the old plugin since it went live. Remove those first. While the product has both, its status is *Dropdowns twice*, and [nobody can buy it](product-screen.md#options-of-two-plugins) as long as the old plugin is active.

It is refused as well while the last published revision of the new options is also for other products, even if it is paused or in the trash, because those would lose their choices. Take them out of it first.

## A definition of your own instead

You can also write a definition by hand for a product that has old dropdowns, or for a category that contains such products. While the plugin that made the dropdowns is active, it cannot be published, rolled back or resumed for them, and the editor names each product. There are three ways out:

- import the dropdowns, as above
- remove the dropdowns of the product in the old plugin. If a global add-on applies to it, exclude the product from it there.
- exclude the product from the definition, under **Where it applies**

When the dropdowns come after the definition, [the product cannot be bought](product-screen.md#options-of-two-plugins) until you take one of these ways.

## Before you deactivate the old plugin

When every product that can be imported is live, the end of the list says so. It names the products that were left out, with the cause, and what to look at before you deactivate the old plugin:

- products that were left out still use its dropdowns and other fields, such as texts, files and dates, and would lose them
- global add-ons would end as well
- open carts with choices of the old dropdowns, with their number
- order one of the live products as a shopper would, and look at the order
- to go back to old dropdowns later, the old plugin has to be active again

Custom Choices never deactivates it by itself.

## Before you remove Custom Choices

Go back to the old dropdowns on every product before you deactivate Custom Choices. Without it, a live product has neither the new options nor the dropdowns, and is sold without options. If the setting to delete the configuration on uninstall is on, deleting the plugin also gives the products their old dropdowns back.
