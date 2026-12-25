# Which products get which choices

A definition holds the choices, and its targets say for which products they are. One definition can serve one product or the whole shop. Set them in the editor under **Where it applies**: **For these products** and **But never for**.

## Targets

| Target | Reaches |
|---|---|
| Variation | One variation. Its choices appear when the shopper has chosen it. |
| Product | The product with all its variations |
| Category | Every product in the category or in one below it |
| Tag | Every product with the tag |
| Product type | Every simple or every variable product |
| Whole shop | Every product |

**Narrow down** combines several of these in one target, and then all of them have to fit. A definition can have several targets, and one of them is enough. An exclusion (**But never for**) is written the same way and always wins.

The shop looks at the product at the moment of the purchase. A product that joins a category gets the choices of that category at once.

## Several definitions for one product

All definitions that reach a product apply together, and the shopper buys one product with all the choices. Their choices appear in the order of their **Priority**, the lower number first. Definitions with the same priority are ordered by their internal ID.

A definition can replace another one (**Replaces**). Where both reach a product, only the replacement applies. When several definitions replace the same one, this decides:

1. The narrowest target: variation, then product, then category or tag, then product type, then the whole shop.
2. The lower priority.

With the same target width and the same priority nobody can say which one is meant. Such a definition is not published. Neither is one with a question whose internal ID another definition of the same product already uses.

## Before a change

**Publish…** shows what would happen before anything does: the products that the change reaches, which prices come, go or change, and the products that nobody could buy afterwards, for example because a required part has no price or no SKU. It also names the products that are sold without their parts from then on, because they are no longer a target.

## When a definition is damaged

Each published definition is stored with a checksum. When its text was changed in the database, for example by a broken restore, the products of this definition cannot be bought until it is published again or rolled back. Pausing it does not help, because nobody can say which parts they need. All others sell as usual. In lists, the button of such a product leads to its page, and a cart that already has it cannot be paid for until it is removed. WooCommerce → Status → Logs names the definition and what to do.
