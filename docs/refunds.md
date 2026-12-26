# Refunds

An order with a configured product has a second button beside **Refund** on its screen: **Refund configured product**. It knows what the customer paid for each part, after coupons and with tax, and divides the money for you.

You need the same permission as for the refund of WooCommerce.

## Refund a part of the order

1. Open the order and choose **Refund configured product**. If the order has more than one, choose which.
2. Say what goes back:

    | Choice | Refunds |
    |---|---|
    | Units | As many units of each item as you enter. The parts that belong to every unit of the main product follow its number; you can change them. Accessories do not follow it, and neither does what belongs to them. |
    | Everything that is left | All units and all money that were not refunded yet |
    | An amount | Money without any unit, such as for a scratch. It is taken from every item in proportion to what is left of it. |

3. Decide whether the returned units go back into stock, and enter a reason if you like. The customer can read the reason.
4. Choose **Preview**. You see units, amounts and taxes of each item, what goes back into stock, and what is left afterwards.
5. Confirm. **Refund … via** *payment method* returns the money through the payment provider, if it can do that. The preview names the payment method and the transaction ID that it will ask. **Refund … manually** only notes the refund, and you return the money yourself.

![The preview of a refund of one cable with its length and sleeve, with tax, stock and what is left](images/refund.png)

Units go back into stock only where they were taken from. If the order names another product or variation now than the customer bought, or if the units are counted elsewhere since WooCommerce took them, for example because the variation has a stock of its own now, the preview says so. You can still refund the money. Correct the stock at the product yourself then. A new name, SKU or price of the product makes no difference.

Nothing happens before you confirm. If somebody changed or refunded the order, its payment method, transaction ID, currency or total, or changed where a product counts its stock, in the meantime, nothing is refunded, no provider is asked, and you see the new state. A double click makes one refund.

If somebody cancels the order or deletes its items while a refund runs, or afterwards, each unit still goes back into stock once. An order in the trash cannot be refunded; restore it first.

## How the money is divided

- Each unit has the share that was paid for it. Three units for 10.00 are 3.34, 3.33 and 3.33. All partial refunds together are exactly what was paid, for each tax rate as well.
- What was charged once for the whole product, such as a setup, shows **at the end**. It is refunded with the last unit of what it belongs to.
- [A kit](kits.md#refunds) comes back with its required parts, and a required box with everything in it. A box that the customer could leave out stays, like an accessory.
- An accessory that the customer could leave out can be returned alone, and it stays with the customer until you enter its units.
- Returning an accessory does not change the price of the rest, even if the accessory had made the main product cheaper.
- A part that cost nothing can go back into stock without money.
- After you refunded an amount, the units that are left share what remains.
- Shipping, fees and other products of the order are not part of it. Refund them with **Refund** of WooCommerce.

## Refunds that were made elsewhere

**Refund** of WooCommerce returns only the lines that you fill in. With a main product alone, its parts come back neither to the stock nor in the money. In an order with a configured product, that form says so and leads to **Refund configured product**; while a refund [is open](#when-a-refund-was-interrupted), it warns first that the money may have been returned already.

**Refund** of WooCommerce, the REST API and other extensions work as before, and their refunds are taken into account. As long as such a refund returned units for what they had cost, you can go on with all choices.

Otherwise the panel says why something is not possible, and offers what is still certain:

| What happened | What you can still do here |
|---|---|
| A refund returned units for another amount, or money without units | Refund everything that is left |
| A refund named no items, as when you set an order to *Refunded* | Nothing; use **Refund** of WooCommerce |
| More was refunded for an item than was paid for it | Nothing; use **Refund** of WooCommerce |
| Items were changed or deleted after the purchase | Nothing; use **Refund** of WooCommerce |
| The order has another currency than when it was made | Nothing; use **Refund** of WooCommerce |
| The order was made before the plugin recorded exact amounts | Nothing; use **Refund** of WooCommerce |
| Another extension reduced the order by a fee below zero, or the order has less left than the product | Refund an amount |

If you delete a refund that is complete, its units and its money are available again. Units that went back into stock stay there. The next refund does not know that they are the same ones: as long as units of the item still count as sold, it puts further units back. Clear **Put returned units back into stock** when no further units came back.

## When a refund failed after its units went back

Units go back into stock before other extensions hear about the refund. If one of them fails then, WooCommerce deletes the refund, but the units stay in stock. The message names them, and the shop remembers them for the next refund:

- Choose the same button again, or make a new preview. The preview says which units are **in stock again already**. Only the others go back.
- A refund of fewer units uses up as many of them. The rest is remembered.
- They also count when you clear **Put returned units back into stock**: that refund changes no stock, and these units are the ones that it returned. If they cannot be sold, correct the stock at the product.
- If you cancel the order instead, only the units that are still sold go back.

**Refund** of WooCommerce does not know about these units. If you use it instead, clear its box for the stock; otherwise it puts them back a second time.

## When a refund was interrupted

The payment provider can return the money and the shop still not finish the refund: the connection breaks, the server stops, another extension fails, or somebody deletes the refund before it is complete. WooCommerce often keeps no trace of it then, as if nothing had happened. So the plugin notes with the order that it is about to ask the provider, and removes that note only when the refund is complete or the provider has declined.

If a note is left, the button says **Refund configured product (answer needed)**, and the panel names the refund with its amount, date, items, payment method and transaction ID. These are the ones that were asked. If the order names another payment now, the panel shows that, too. Look it up in your account with the payment provider, and then choose:

| Button | What it does |
|---|---|
| The money was returned | Records the refund with the same units, amounts and stock. The provider is not asked again. |
| The money was not returned | Records nothing, deletes what is left of the refund, and lets you refund again. Units that are in stock already [do not go back twice](#when-a-refund-failed-after-its-units-went-back). |
| Complete the refund | Shown instead of both when the shop knows that the provider returned the money. Records it, too. |
| The money was returned, and the order has a refund for it | Only closes the question. It is shown when the order does not have those units and amounts left, because somebody refunded them in another way. |

The question stays when items of the product were deleted or changed since, even when none is left. **The money was returned** then records all of the money, but units and stock only for items that are still there. If the order has less left to refund than that, because its total was lowered with the items, or if it has another currency now, WooCommerce cannot record it. The button closes the question then, and the note on the order is the only record. If the order itself was deleted for good, the question is gone with it: the panel says so, and only your account with the payment provider shows whether the money was returned.

On the order screen, items of a product with an open refund cannot be deleted; answer first. The REST API and other extensions can still delete them.

The order gets a note with your name and answer. Until you have answered:

- No money of this product goes back through the payment provider from this panel. Other configured products of the order are not affected.
- You can still refund other units by hand, but not those that the open refund needs.
- Do not use **Refund** of WooCommerce for the same money. WooCommerce does not know about the open refund, and the customer could get it twice.

If the server stopped in the middle, WooCommerce may not have changed the status of the order or sent the email. Check both after you have completed the refund.

## Good to know

- Amounts are in the currency and with the decimals of the order, whatever the shop uses now.
- If the payment provider declines, there is no refund and stock stays as it is. The message of the provider is shown, and you can try again. A payment method that got no answer from its provider, or a server error, did not decline: that refund is [open](#when-a-refund-was-interrupted).
- If the connection breaks after you confirmed, choose the same button again. The refund is not made twice.
- If the server stops in the middle of a refund that you return yourself, the panel names that refund. Check the stock. If you delete that refund and make it again, units that are in stock already do not go back twice.
- Do not refund the same order here and with **Refund** of WooCommerce at the same moment, and do not delete its items meanwhile. WooCommerce does not wait for the other one, and units can go back into stock twice.
- In a shop that rounds taxes only once for the whole order (**Round tax at subtotal level** in WooCommerce), an order can have one cent less left than the items of the configured product after other items were refunded. Only an amount can be refunded here then; use **Refund** of WooCommerce when units shall go back into stock.
- In a shop that still uses the legacy order storage of WooCommerce, do not change the status of an order while a refund of it is running: WooCommerce writes the old status back when the refund is done, also with its own refund, so an order that was cancelled in that moment can say *Processing* again. Check the status then.
- If you cancel an order and set it back to *Processing*, WooCommerce takes all of its units from stock again, also those that were refunded. Correct the stock then.
- The division is stored with the order in the metadata `_cwchoice_refunds`, and what a refund returned in the metadata `_cwchoice_refund` of that refund. A refund that is open is in the metadata `_cwchoice_refund_attempt` of the order, and the ID of the last one that was completed through a payment provider in `_cwchoice_refund_last`. The item metadata `_cwchoice_stock` says which product or variation the units of the item were taken from, and `_cwchoice_restocked` how many went back for a refund that is not complete, by its ID.
