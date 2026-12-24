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
    "definitionRevision": "cable@7",
    "answers": {"length": "long", "sleeve": true, "label": "BENCH"},
    "choices": [{"path": "offer", "productId": 300, "units": 1}]
  }
}
```

| Part of the answer | Meaning |
|---|---|
| `sequence` | The number from the request. Ignore an answer that is older than your last request. |
| `valid`, `issues` | Whether this can be bought, and what is in the way: `error`, `path` and `message` |
| `lines`, `preCouponSubtotal` | Products, units and amounts |
| `summary` | The same as text, with tax as the shop displays it |
| `controls` | The controls for this selection. `state` changes when something about a control does. |
| `quoteFingerprint` | Needed to buy at this price |
| `ttlSeconds` | When to ask again |

Answers are text, `true` or `false`, or a list of option IDs. Numbers and amounts are text with a decimal point, such as `"1250.5"`, whatever the shop shows; see [Fields](fields.md#numbers).

A choice can say `"independent": true` where the merchant leaves it to the shopper whether an accessory becomes [an item of its own](accessories.md): the control has `link` with the value `shopper`. `aloneAmount` of a product is its unit price in that case, and `null` when it cannot be bought alone. `unitAmount` is the price of the offer. Asking for a part as an item of its own that has to stay with the main product is refused with `linked_item` or `component_only_detach`. A product that has required choices of its own is refused with `required_choices`; it is bought on its own page.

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
- `requestId` is a random text of your choice. Repeat a request that got no answer with the same ID and the same body: it is carried out once. Every other request needs a new ID.
- Nothing is changed when an operation is refused. The error has a code such as `cwchoice_quote_changed`, and the issues in `data.issues`.

The cart lists its configured products in `extensions["casoware-custom-choices"].groups`: `id`, `version`, `title`, `hostKey`, `keys`, `state`, `issues`, `subtotal`, `operations` and `offer`. Each row that belongs to one says so in its own `extensions`: `groupId`, `path`, `role`, `fulfillment`, `answers` and `removable`, which is `false` for a part that cannot go alone.

## Definitions

For staff with the capability `cwchoice_manage`, which administrators and shop managers have. The screen below WooCommerce uses the same routes. Without a login they answer 401, without the capability 403. A script in the browser sends `X-WP-Nonce`; other clients use an application password.

All routes begin with `/wp-json/casoware-custom-choices/v1/definitions`. A document travels as text in both directions: put the JSON of the definition into a string. It can have up to 1 MB.

| Route | Effect |
|---|---|
| `GET /` | The list. Filters: `status`, `search` (title and ID), `product`, `variation`, `category`, `tag`, `component` (IDs), `sku`, `field` (label or ID). Further: `page`, `perPage` up to 100, `orderby` (`updated`, `title`, `priority`), `order`. |
| `POST /` | A new draft from `title` and `document` |
| `GET /{id}` | One definition with its draft |
| `PUT /{id}` | Store `title` and `document` as the draft. It may be unfinished. Shoppers see no difference. |
| `POST /{id}/clone` | An independent draft with new IDs, called `title` |
| `POST /{id}/validate` | What would keep `document` from being published. It stores nothing. |
| `POST /{id}/impact` | What `change` would do to the products of the store: `publish`, `pause`, `resume`, `trash`, or `rollback` with `revision` |
| `POST /{id}/publish` | Put the stored draft in force as a new revision |
| `POST /{id}/rollback` | Put the content of `toRevision` in force as a new revision. The draft stays. |
| `POST /{id}/status` | Change to `paused`, `published`, `trashed` or `restored` |
| `GET /{id}/revisions` | All revisions, the latest first |
| `GET /{id}/revisions/{number}` | The document of one |
| `POST /{id}/preview` | What `document` would show and cost on the product `hostId`, for a guest or for a customer with a `role` |

`product` and `variation` find every definition that reaches the product, also through a category or the whole store. `category` and `tag` find those that name them. A definition is found when its draft or its published revision fits all filters. Without `status` the list leaves out the trash.

### Changes by several people

Every change sends the `lockVersion` of the definition that you have read. When somebody else changed it since, the answer is 409 with `stale_revision`, the message says who and when, and nothing is stored. `publish` and `rollback` also send `expectedRevision`, the revision that you believe to be published, or `null` for none.

### Checks

Publishing, rolling back and resuming check the document, the other definitions of the same products, and every product behind a choice. A problem is answered with 422: `issues` lists what is wrong and where, and `problems` names the products that do not fit. `validate` says the same beforehand. Both `validate` and `impact` look at some of the products at a time: send `next` as `cursor` until it is `null`, and for `impact` also the `basis` of the first part.

### Preview

The preview puts `document` in the place of the published revision, beside the other definitions of the product. It has the parts of a [quote](#quote) and a part `staff`: which rules hold, how each price came about, SKUs, stock and packages. Never pass that part on to shoppers. Your own cart does not count, and nothing is stored or reserved.

`selection` is text with `answers`, `choices` and `bindingAttributes`. Leave it out to see what is preselected.
