# Interfaces

For shops with a frontend of their own. All prices are integers in the smallest unit of the currency. No request carries a price: an unknown property, such as `unitPrice`, is refused with `unexpected_property`.

## Controls

`GET /wp-json/casoware-custom-choices/v1/products/{id}/form`

Optional: `variation` with the ID of the chosen variation, and `locale`, such as `de_DE`. The answer has the revision of the choices, the currency, and the controls in display order. A product that shoppers cannot see answers 404.

## Quote

`POST /wp-json/casoware-custom-choices/v1/quote`

```json
{
  "sequence": 12,
  "selection": {
    "hostId": 100, "variationId": 101, "attributes": {"pa_finish": "black"}, "quantity": 2,
    "definitionRevision": "lamp@7",
    "answers": {"arm": "long", "dimmer": true, "engraving": "FOR ALEX"},
    "choices": [{"path": "offer", "productId": 300, "units": 1}]
  }
}
```

| Part of the answer | Meaning |
|---|---|
| `sequence` | The number from the request. Ignore an answer that is older than your last request. |
| `valid`, `issues` | Whether this can be bought, and what is in the way: `error`, `path`, `message`, `place` and `soldOut`. `place` is the path of the choice that the message belongs to, or `host` for the main product. It is the same as `path`, except when products share a stock. `soldOut` is `true` when a required choice has nothing left that can be had, so that no other answer helps, or when the main product is out of stock. |
| `lines`, `preCouponSubtotal` | Products, units and amounts |
| `summary` | The same as text, with tax as the shop displays it. A product that comes with an answer is a line with the question and the answer, and `units` is `null` there, unless the question [shows it as an item](fields.md#what-every-field-can-have). Where [amounts are relative to an option](fields.md#amounts-relative-to-an-option), the line of the main product includes the amount of that option, and the line of the question is there for every answer and can be negative, such as `- $3.00`. `total` is the same. |
| `controls` | The controls for this selection. `state` changes when something about a control does. A question has `relativeTo` with the ID of an option while its amounts are to be shown relative to that one; `unitAmount` is always the full price. A product whose page the shopper cannot open has none, and `issues` only says why it is not sold: the answer is the same as for a product without choices. |
| `quoteFingerprint` | Needed to buy at this price |
| `ttlSeconds` | When to ask again |

Answers are text, `true` or `false`, or a list of option IDs. Numbers and amounts are text with a decimal point, such as `"1250.5"`, whatever the shop shows; see [Fields](fields.md#numbers).

A choice can say `"independent": true` where the merchant leaves it to the shopper whether an accessory becomes [an item of its own](accessories.md): the control has `link` with the value `shopper`. `aloneAmount` of a product is its unit price in that case, and `null` when it cannot be bought alone. `unitAmount` is the price of the offer. Asking for a part as an item of its own that has to stay with the main product is refused with `linked_item` or `component_only_detach`. A product that has [required choices of its own](accessories.md#an-accessory-with-choices-of-its-own) is refused with `required_choices`, also as a part of the main product; it is bought on its own page.

A selection that cannot be bought is answered with the status of its first issue, such as 422, and with the same parts. Add `groupId` when the selection replaces a product in the cart, so that its stock counts as free. Logged-in customers send the header `X-WP-Nonce`.

## Cart

`POST /wp-json/wc/store/v1/cart/extensions` of the Store API, with its nonce or cart token:

```json
{
  "namespace": "casoware-custom-choices",
  "data": {
    "op": "add",
    "requestId": "8d0f6f0f6a3c4c43a0d5f8f3f2f1c9b7",
    "selection": "{\"hostId\":100,\"quantity\":2}",
    "quoteFingerprint": "..."
  }
}
```

| `op` | Further fields | Effect |
|---|---|---|
| `add` | `selection`, `quoteFingerprint` | A new configured product |
| `replace` | `groupId`, `groupVersion`, `selection`, `quoteFingerprint` | Other choices for one in the cart |
| `quantity` | `groupId`, `groupVersion`, `quantity` | Another number of it |
| `remove` | `groupId`, `groupVersion` | Removes it |
| `undo` | `groupId` | Brings back what was removed last |
| `accept` | `groupId`, `groupVersion`, `quoteFingerprint` | Agrees to a new price, which `offer` in the cart names |

- `selection` is the selection as JSON **text**. WordPress would turn an empty object inside the request into a list.
- `requestId` is a random text of your choice, 8 to 64 letters, digits, `-` or `_`. It stands for one operation for seven days, also when the shopper logs in meanwhile.
- Nothing is changed when an operation is refused. The error has a code such as `cwchoice_quote_changed`, and the issues in `data.issues`.
- `owner_conflict` (409) means that nobody can buy the product for now, because [another plugin charges for options of it](product-screen.md#options-of-two-plugins). A quote has it as an issue, and the routes of WooCommerce answer with `cwchoice_owner_conflict`. A configured product in the cart is `blocked` until then and recovers by itself.
- `on_hold` (409) means that nobody can buy the product because its definition is [paused or in the trash](operate.md#pause-or-remove-one-definition) and it needs parts from it. The routes of WooCommerce answer with `cwchoice_on_hold`.

### When something goes wrong

| What came back | What to do |
|---|---|
| No answer, or a page that is not from the shop | Send the same body again with the same `requestId`. It is carried out once, however often it arrives. |
| `cwchoice_lease_busy`, `cwchoice_rate_limited` or `cwchoice_commit_failed` | The same, after a moment. An earlier attempt can still be running, or be done. |
| `cwchoice_cart_conflict` | Another request changed the cart first. `data.cart` is the cart as it is now. Show it, and send a new request with the `version` from there. |
| `cwchoice_group_gone` | The product was removed or bought. Repeating does not bring it back. |
| Any other code | The shop has decided. The next attempt is another request and needs a new `requestId`. |

An answer can be lost for good, for example when the page is closed. Each product in the cart names the `requestId` that it was added or last changed with, so you can look it up there.

The cart lists its configured products in `extensions["casoware-custom-choices"].groups`: `id`, `version`, `requestId`, `title`, `hostKey`, `keys`, `state`, `issues`, `subtotal`, `operations` and `offer`. `operations` names what is possible now: only `remove` while the product cannot be sold. Each row that belongs to one says so in its own `extensions`: `groupId`, `path`, `role`, `fulfillment`, `answers`, `shownIn` and `removable`, which is `false` for a part that cannot go alone.

**`shownIn` is the key of another row** when the product is there because of an answer and its question does not [show it as an item](fields.md#what-every-field-can-have), and `null` otherwise. The cart then shows it as a choice of that row:

- The amounts of the other row, `prices` and `totals`, include it, and its own are 0. So the rows still add up to the total of the cart. What it costs alone is in `lines` of a quote.
- Its `name` is the question and the answer, such as "Arm: Long".
- Leave it out when you list the cart, and keep it when you count what is sold: `id`, `sku` and `quantity` are those of the product.

An order has all items with their own amounts, in the Store API and in the REST API of WooCommerce.

## Definitions

For staff with the capability `cwchoice_manage`, which administrators and shop managers have. The screen below Casoware uses the same routes. Without a login they answer 401, without the capability 403. A script in the browser sends `X-WP-Nonce`; other clients use an application password.

All routes begin with `/wp-json/casoware-custom-choices/v1/definitions`. A document travels as text in both directions: put the JSON of the definition into a string. It can have up to 1 MB.

| Route | Effect |
|---|---|
| `GET /` | The list. Filters: `status`, `search` (title and ID), `product`, `variation`, `category`, `tag`, `component` (IDs), `sku`, `field` (label or ID). Further: `page`, `perPage` up to 100, `orderby` (`updated`, `title`, `priority`), `order`. |
| `POST /` | A new draft from `title` and `document` |
| `GET /{id}` | One definition with its draft |
| `PUT /{id}` | Store `title` and `document` as the draft. It may be unfinished. Shoppers see no difference. |
| `POST /{id}/clone` | An independent draft with new IDs, called `title` |
| `POST /{id}/validate` | What would keep `document` from being published. It stores nothing. |
| `POST /{id}/impact` | What `change` would do to the products of the store: `publish`, `pause`, `resume`, `trash`, or `rollback` with `revision`. `sale` of a row is `on_hold` when the product cannot be bought then because it needs parts, and `without_parts` when it is sold without them; `counts` has the numbers as `onHold` and `withoutParts`. |
| `POST /{id}/publish` | Put the stored draft in force as a new revision. The first one keeps the number in the document, which can be up to 1,000,000; later ones count on from there. |
| `POST /{id}/rollback` | Put the content of `toRevision` in force as a new revision. The draft stays. |
| `POST /{id}/status` | Change to `paused`, `published`, `trashed` or `restored` |
| `GET /{id}/revisions` | All revisions, the latest first |
| `GET /{id}/revisions/{number}` | The document of one |
| `POST /{id}/preview` | What `document` would show and cost on the product `hostId`, for a guest or for a customer with a `role` |

`product` and `variation` find every definition that reaches the product, also through a category or the whole store. `category` and `tag` find those that name them. A definition is found when its draft or its published revision fits all filters. Without `status` the list leaves out the trash.

### Changes by several people

Every change sends the `lockVersion` of the definition that you have read. When somebody else changed it since, the answer is 409 with `stale_revision`, the message says who and when, and nothing is stored. `publish` and `rollback` also send `expectedRevision`, the revision that you believe to be published, or `null` for none.

### Checks

Publishing, rolling back and resuming check the document, the other definitions of the same products, and every product behind a choice. A problem is answered with 422: `issues` lists what is wrong and where, and `problems` names the products that do not fit, also those for whose options another plugin charges (`owner_conflict`). `validate` says the same beforehand. Its first part also has `warnings`, each with `code` and `message`: what tax classes and coupons of the shop will do with the choices, products that a carrier would get without a weight (`no_weight`, `no_weight_with_parts`, `no_weight_packed`), and parts whose options in another plugin nobody is asked for (`options_left_out`). They keep nothing from being published. Both `validate` and `impact` look at some of the products at a time: send `next` as `cursor` until it is `null`, and for `impact` also the `basis` of the first part. `validate` also says how many products it has `checked` so far, of how many (`total`).

### Many products

Every product is checked before a definition is in force. A request works on that for about ten seconds. In most shops that is enough, and the answer is 200 with the definition. When there are more products, `publish`, `rollback` and `status` answer 202, and nothing has changed in the shop yet:

```json
{
    "message": "4,200 of 25,000 products are checked, and nothing has changed in the shop yet. Send the same request again to go on.",
    "checked": 4200,
    "total": 25000,
    "issues": [],
    "problems": []
}
```

Send the same request again, with the same body, until the answer is not 202. In the end the definition is in force (200), or refused with one of the errors above. `issues` and `problems` have what was found so far, so you need not wait for the refusal. After 100 problems it comes at once.

- What was checked stays on the server. It counts for the same user, definition, draft, `lockVersion` and operation, and is deleted 15 minutes after the last request. Whoever stops asking changes nothing.
- Products and other definitions can change meanwhile. The last requests compare every product with what was checked, and check again those that are different now. `checked` stays at `total` for that time. Stock and the amount of a price do not count.
- When an answer got lost, send the request again. When the lost answer was the last one, you get 409 with `stale_revision`, because the definition is already in force: read it to be sure.

### Preview

The preview puts `document` in the place of the published revision, beside the other definitions of the product. It has the parts of a [quote](#quote) and a part `staff`: which rules hold, how each price came about, SKUs, stock and packages. Never pass that part on to shoppers. Your own cart does not count, and nothing is stored or reserved.

`selection` is text with `answers`, `choices` and `bindingAttributes`. Leave it out to see what is preselected.

## Products for staff

The routes behind the search, **Create a product…** and **Where used**. The capability and the errors are those of the definitions. They begin with `/wp-json/casoware-custom-choices/v1/products`.

| Route | Effect |
|---|---|
| `GET /search` | Products of the store, with the hidden ones and drafts |
| `POST /` | Creates a part or a service. It also needs the right to create products. |
| `GET /{id}/usage` | The definitions that have to do with a product or variation |

### Search

| Parameter | Meaning |
|---|---|
| `search` | Words in the name, the attributes or the SKU, in any order, or the ID. Without `parent`, a product stands for its variations. |
| `ids` | Exactly these products and variations, up to 100 |
| `parent` | The variations of this product |
| `page`, `perPage` | From 1, and up to 100 rows (20) |

Each of `items` has `id`, `parentId`, `type`, `name`, `sku`, `isOwnSku` (`false` when a variation has the SKU of its product), `status`, `isHidden`, `isVirtual`, `price`, `stock`, `mode`, `attributes`, `image`, `editUrl` and `problems`. A price has `minor`, the amount in the smallest unit of the currency, and `text`. `problems` says why the product cannot be a part yet, with the same codes as the check before publishing; without any, it can be chosen. `required_choices` is not "yet": the product has required choices of its own.

### Create

| Field | Value |
|---|---|
| `kind` | `part`, or `service`, which is virtual |
| `name`, `sku` | Both required. No other product may have the SKU. |
| `price` | Decimal text such as `4.50`. A draft can be without one. |
| `publish` | `true` publishes it, if the user may do that. Otherwise it stays a draft. |
| `taxClass` | Slug of a tax class, or `standard` |

The new product is simple, hidden in the shop and component-only. The answer is 201 with a row as in the search. A field that is missing or wrong is answered with 422, a SKU that is taken with 409 and `duplicate_key`. The `path` in `issues` names the field.

### Usage

`role=component`, the default, lists the definitions that offer or add the product. `role=host` lists those that give it choices, whether they name it or reach it through a category, a tag, the product type or the whole store. Drafts and paused definitions are in the list, those in the trash are not. `page` and `perPage` work as in the search.

Each of `items` is a definition with `editUrl` and `targets`, the names of what it is for. `places` says where the product is: the field, the option, the price and the link. `reachedBy` has the targets that reach it as a host. Both say with `inDraft` and `inPublished` which version is meant. A definition with many places lists the first 50 and sets `hasMorePlaces`.

## Answers in orders

`GET /wp-json/wc/v3/orders/{id}` of WooCommerce, and its webhooks, have the public answers in the `meta_data` of each item, one entry for each answered question:

```json
{ "key": "Arm", "value": "Long", "display_key": "Arm", "display_value": "Long" }
```

[Orders](orders.md#answers-for-other-systems) has the value for each type of question. The names are those that the shop gives its questions, so they change when somebody rewrites a question, and another extension can have an entry with the same name. `_cwchoice_group` ties the items of a configured product together: `group` is the same for all of them, and `path` is `host` for the main product. Both also lead to its line in the [record of the purchase](orders.md#the-record-of-a-configured-product). Private answers and those to optional questions that were left empty are only in the [work order](#work-orders).

## Work orders

`GET /wp-json/casoware-custom-choices/v1/orders/{id}/builds`

What to pick and to build for an order, the same as on its [pick list and build sheets](picking.md#pick-lists-and-build-sheets). The user has to be allowed to edit the order; `cwchoice_fulfill` alone is not enough. A script in the browser sends `X-WP-Nonce`; other clients use an application password.

| Part of the answer | Meaning |
|---|---|
| `version` | 1. New parts can be added without a new number |
| `orderId`, `orderNumber`, `status` | The order |
| `revision` | The [revision of the order](picking.md#when-an-order-changes-the-revision). A higher number replaces everything that you have of the order. |
| `changes` | What the last five revisions changed, the latest first: `revision`, `buildId`, `path`, `sku`, `name`, `fromUnits`, `toUnits`. 0 stands for new or gone. When both are the same, only details changed. |
| `dimensionUnit` | Unit of all `dimensions`, as the shop has it: `mm`, `cm`, `m`, `in` or `yd` |
| `items` | What to take off the shelf, ordinary products included. Services are left out. |
| `builds` | Each configured product: `id`, `definition` with its revision, `locale` of the labels, `name`, `units` to build, `parts`, `answers`, `notes`, `isRecorded`, which is `false` when the record of the purchase cannot be read, and `container` |
| `notes` | What a person has to look at, as text |

Each of `items` and `parts` has `buildId` and `path` (`null` for an ordinary product; `host` is the main product), `role`, `label`, `productId`, `variationId`, `sku`, `name`, `details`, `units` after refunds, `fulfillment` (`installed`, `loose`, `virtual`, or `null`) and `dimensions` of the product today, with `length`, `width` and `height` as decimal text. A part also has `unitsEach`, the units in every finished product, or `null` when it is there once for all of them, and `package`: `assembly` for the main product and what is installed in it, `separate` for what lies beside it, `none` for what is not shipped, or `null` when the order does not say it. A part that was refunded stays with 0 units.

`container` is what the main product is packed in when the choices ask for [one package](picking.md#package-rules), otherwise `null`. It is as the order recorded it, and refunds do not change it: `unitsOrdered`, `gramsOrdered` for all of them together, `millimeters` of one with `length`, `width` and `height`, and `shippingClass` with `id` and `name`. What is `null` is not known or that of the main product.

Each of `answers` has `path`, `label`, `text` as the customer read it (`null` without an answer), `codes`, `instructions`, `isPrivate` and `isErased`. Private answers are included, as on the order screen: pass them on only to who makes the product. Who may not edit the orders of others gets `null` as their `text`, and no `codes` and `instructions`.

There are no prices, and no names or addresses of customers.

| Status | Meaning |
|---|---|
| 401, 403 | Not logged in, or not allowed. Whether there is such an order is not said. |
| 404 | There is no such order |
| 409, `cwchoice_order_not_listed` | The order has a status that the [settings](operate.md) do not name for pick lists. Do not work on it. |
| 503, `cwchoice_lease_busy` | The order is being changed. Ask again. |
