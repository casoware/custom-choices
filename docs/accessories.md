# Accessories and offers

A product can offer others to go with it: an adapter for a cable, or a case for a device. The shopper ticks one, and both are in the cart with one click. The merchant decides what the accessory costs there, whether it makes the main product cheaper, and whether it belongs to the main product.

In the [editor](first-configuration.md), an offer is a choice of the type **Products**.

## Part of the main product, or an item of its own

The setting **In the cart** of an offer decides it: **Belongs to the main product**, **An item of its own, at the catalog price**, or **The shopper decides**.

| | Belongs to the main product | An item of its own |
|---|---|---|
| Price | The one of the offer | The usual price of the shop |
| Discount on the main product | Yes, when the offer has one | No |
| In the cart | Is removed with the main product | An ordinary row. It merges with the same product, can be changed freely, and stays when the main product goes. |
| Another quantity of the main product | Changes the number of accessories when they are counted for each main product | Changes nothing |
| **Sales channels** of the accessory | **Both** or **Component only** | **Both** only |

With **The shopper decides**, the form has the box "Add as an item of its own", which starts empty. The text below it names the usual price and says that the item stays in the cart. An accessory that is only sold as a component never gets this box and always belongs to the main product.

An accessory with required choices of its own cannot be added as an item of its own either. The shopper has to buy it on its own page. With **The shopper decides** it can still be added as part of the main product. With **An item of its own** nobody could add it, so a definition that offers it like that is not published, and neither is one that gives required choices to a product that another published definition offers like that. Let the accessory belong to the main product, or make its choices optional.

## Price

The offer can use the current price of the accessory or its regular price as its basis, and take an amount or a percentage off, or set a fixed price. With **Never above its current price**, a sale of the accessory counts, too: when it is on sale for less, the shopper pays the sale price.

The form shows the price of the offer, and next to it the price that the shop asks for the accessory alone when that is higher. For a product that cannot be bought alone there is no such price.

## Discount on the main product

An offer can take a percentage or an amount off the main product. It counts once per unit of the main product, however many accessories are chosen. When several chosen accessories bring a discount, only one applies: that of the definition that comes first by [priority](targets.md#several-definitions-for-one-product), and within one definition the one whose choice has the first internal ID. It is gone when the last accessory that brings one is removed.

## Quantity

| Rule | The form says |
|---|---|
| For each main product, up to the shopper | "Quantity for each main product" |
| Once, up to the shopper | "Quantity in total" |
| A fixed number for each main product | "2 for each main product"; nothing for one |
| A fixed number, once | "1 in total, however many main products you buy" |

Limits and steps apply to the number in the field, not to the total.

## In the order

An accessory that belongs to the main product is an item of the configured product. An item of its own is an ordinary item without any mark. The order screen names it at the main product: "Chosen as an item of its own". That is a note about the moment of the choice; the customer may have changed the item in the cart afterwards.
