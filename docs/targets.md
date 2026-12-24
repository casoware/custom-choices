# Which products get which choices

A definition holds the choices, and its targets say for which products they are. One definition can serve one product or the whole shop.

## Targets

| Target | Reaches |
|---|---|
| Variation | One variation. Its choices appear when the shopper has chosen it. |
| Product | The product with all its variations |
| Category | Every product in the category or in one below it |
| Tag | Every product with the tag |
| Product type | Every simple or every variable product |
| Whole shop | Every product |

A target can combine several of these, and then all of them have to fit. A definition can have several targets, and one of them is enough. An exclusion is written the same way and always wins.

The shop looks at the product at the moment of the purchase. A product that joins a category gets the choices of that category at once.

## Several definitions for one product

All definitions that reach a product apply together, and the shopper buys one product with all the choices. They appear in the order of their priority, the lower number first, and with the same priority in the order of their keys.

A definition can replace another one by its key. Where both reach a product, only the replacement applies. When several definitions replace the same one, this decides:

1. The narrowest target: variation, then product, then category or tag, then product type, then the whole shop.
2. The lower priority.

With the same target width and the same priority nobody can say which one is meant. Such a definition is not published, and neither is one that uses the ID of a question that another definition of the same product has.

## Before a change

The impact report lists the products that a change reaches, which prices come, go or change, and the products that nobody could buy afterwards, for example because a required part has no price or no SKU. It changes nothing.

## When a definition is damaged

Each published definition is stored with a checksum. When its text was changed in the database, for example by a broken restore, the products of this definition cannot be bought until it is published again, rolled back or paused. A paused one can go to the trash like any other. All others sell as usual. In lists, the button of such a product leads to its page, and a cart that already has it cannot be paid for until it is removed. WooCommerce → Status → Logs names the definition and what to do.
