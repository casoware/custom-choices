# Fields

What a product can ask for, which answers it accepts, and what happens to an answer when another one rules it out.

Set them up in the [editor](first-configuration.md). The names in `code style` below are the ones of the definition, which code and an exported file use.

## Types

| Type | The shopper sees | Answer |
|---|---|---|
| `text` | One line of text | Text |
| `textarea` | Several lines of text | Text with line breaks, but without tabs |
| `email` | An email address | Text that is an email address |
| `url` | A web address | Text that starts with `https://` or `http://` |
| `number` | A number as the shop writes them | A decimal, such as `12.5` |
| `amount` | An amount of money that the shopper decides, such as a donation | A decimal, never negative, with at most the decimals of the currency |
| `select` | A list that opens | One option |
| `radio` | Options with round buttons, all in view | One option |
| `swatch` | Options in a grid with a color, an image or both | One option |
| `checkboxes` | Options with checkboxes, all in view | Several options |
| `multiselect` | The same in a box that scrolls, for long lists | Several options |
| `images` | Options in a grid with large images | Several options |
| `toggle` | One checkbox | Yes or no. An untouched one has no answer. |

- Every option has its label as visible text, a swatch or image too. A color or a picture alone says nothing to many people.
- A single choice that is not required starts with **No choice**.
- An option, a toggle, a text or a number can add products. Their prices are shown at the option, and each becomes a row of its own in the cart. When such a product has an open attribute, such as its color, the form asks for it below the answer.
- An `amount` is the price of a virtual product, for example a service or a donation. It needs a binding with the price mode `answer` and the fulfillment `virtual`.

These parts have no answer: `section` and `heading` for titles, `paragraph` for text, `image`, `separator`, and `html`. HTML is limited to what WordPress allows in posts. Shortcodes are not run. The label of an image is its alternative text.

## What every field can have

| Setting | In the form |
|---|---|
| `label` | The name of the field |
| `help` | Text below it. Options have their own. |
| `required` | The label ends with "(required)". Without an answer, nothing is added to the cart, whatever sends the request. |
| `default` | Chosen when the form is shown for the first time |
| `placeholder` | For typed answers: text in the empty field |

## Limits of an answer

| Constraint | For | Meaning |
|---|---|---|
| `minGraphemes`, `maxGraphemes` | Texts | Characters as people count them: a letter with its accents or an emoji is one |
| `charset` | Texts | `letters`, `digits` or `alphanumeric` |
| `min`, `max` | `number`, `amount` | Smallest and largest value |
| `step` | `number`, `amount` | Distance between values, counted from `min` |
| `scale` | `number`, `amount` | Most decimal places. More are refused, not rounded. |
| `minSelected`, `maxSelected` | `checkboxes`, `multiselect`, `images` | Fewest and most options, as soon as one is chosen |

The form says each limit in words below the label. It does not cut off or change what is typed: the server checks the answer, and a wrong one stays in its field with an error beside it.

## Numbers

Shoppers write numbers with the separators of the prices of the shop, **WooCommerce → Settings → General**.

| Entered | Decimal point, comma between thousands | Decimal comma, point between thousands |
|---|---|---|
| `12.5` | 12.5 | 12.5 |
| `12,5` | Refused | 12.5 |
| `1,250` | 1250 | 1.25 |
| `1.250` | 1.25 | 1250 |
| `1250` | 1250 | 1250 |

- Separators between thousands may be left out. Where they are used, they have to be in the right places. A point that is in no such place, in a shop that uses points there, is read as the decimal point.
- The routes and the Store API do not know the separators of the shop. They take decimals with a point and without anything between thousands, always as text: `"1250.5"`.
- The form shows numbers without separators between thousands when it comes back.

## What rules do in the form

| Effect | In the form |
|---|---|
| `hide` | The field, product list or option is not there |
| `disable` | It is there but cannot be used, with the reason of the rule |
| `require` | It is marked as required |
| `allowOnly`, `exclude` | The products that are ruled out cannot be chosen, with the reason |
| `units` | Other limits for the number of units |

Give every rule a `reason`. Shoppers read it at the disabled choice, and when an answer of theirs is removed.

## Answers that are no longer possible

When a changed answer rules out others, the form removes exactly those. It lists each one with the reason, right below the changed answer, and screen readers read the list once.

- Nothing takes the place of a removed choice, and it does not come back when the rule no longer applies. The shopper chooses again.
- A choice that is only out of stock stays selected, with an error. It may be available again in a moment.
- Defaults are there when the form is shown for the first time. A field that the shopper emptied stays empty.
- Without JavaScript, the first press of the button says above the fields what was removed. The next one shows the price, and the one after that buys.
- A purchase that still contains such an answer is refused, whether it comes from the form, a script or the Store API.
