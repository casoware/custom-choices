# Fields

What a product can ask for, which answers it accepts, and what happens to an answer when another one rules it out.

Set them up in the [editor](first-configuration.md): press **Add** beside **Choices** and choose a type. The names in `code style` below are only needed in code and in exported files.

![The page of a mug with color swatches, radio buttons, a dropdown, a yes or no, a text, an accessory, pictures and a long text](images/form-fields.png)

## Types

| Type in the editor | In code | The shopper sees | Answer |
|---|---|---|---|
| Text | `text` | One line of text | Text |
| Long text | `textarea` | Several lines of text | Text with line breaks, but without tabs |
| Email address | `email` | A field for an email address | An email address |
| Web address | `url` | A field for a web address | An address that starts with `https://` or `http://` |
| Number | `number` | A number as the shop writes them | A number, such as `12.5` |
| Amount of money | `amount` | An amount that the shopper decides, such as a donation | An amount, never negative, with at most the decimals of the currency |
| Dropdown | `select` | A list that opens | One option |
| Radio buttons | `radio` | Options with round buttons, all in view | One option |
| Swatches | `swatch` | Options in a grid with a color, a picture or both | One option |
| Checkboxes | `checkboxes` | Options with checkboxes, all in view | Several options |
| Long list of checkboxes | `multiselect` | The same in a box that scrolls | Several options |
| Images | `images` | Options in a grid with large pictures | Several options |
| Yes or no | `toggle` | One checkbox | Yes or no. An untouched one has no answer. |

- Every option has its label as visible text, a swatch or image too. A color or a picture alone says nothing to many people.
- A choice of one option that is not required offers **No choice**.
- Radio buttons and checkboxes stand in columns, as many as there is room for, as long as every option is only a label and a price. With a help text, a picture, a reason or an open attribute at one of them, each option has a row.
- An option, a toggle, a text or a number can add products. Their prices are shown at the option, and each is an item of its own in the order. In the cart, the shopper sees it as [a choice of the main product](cart.md). When such a product has an open attribute, such as its color, the form asks for it below the answer.
- An amount of money is the price of a virtual product, for example a service or a donation. Give the product the **Price** "Amount that the shopper enters" and the **Supply** "Service, nothing to ship".

These parts have no answer: **Section title** and **Heading** for titles, **Paragraph** for text, **Picture**, **Line** and **HTML**. HTML is limited to what WordPress allows in posts. Shortcodes are not run.

## What every field can have

| Setting | Effect |
|---|---|
| **Label** | The name of the field |
| **Help text** | Text below it. Options have their own. |
| **Required** | The label ends with "(required)". Without an answer, nothing is added to the cart, whatever sends the request. |
| **Selected at first**, **Value at first**, **Text at first** | The answer that is there when the question appears: with the form, or when another answer shows it. See [below](#answers-that-are-there-at-first). |
| **Example in the empty field** | A hint inside an empty field, for typed answers |
| **Hidden from shoppers** | Takes the choice out of the form without deleting it |
| **Private answer** | Only staff, and systems that may read orders, see the answer after the purchase. It is in no email and no receipt. See [Orders](orders.md#what-people-see). |

When answers add products, there is also **Show in the cart**. "As a choice of the product" is the default: the shopper reads the question and the answer, and the price is in the one of the main product. "As an item of its own" gives each of these products a [row](cart.md) with its own name and price. What is charged, the stock and the items of the order are the same either way.

An option can also have a color or a picture, an **Internal code** and a **Note for production** for your staff, such as which arm to mount. **Not offered any more** keeps an option for older orders without offering it.

As soon as one option of a question costs something, all of them show an amount: "+ $9.00", and "+ $0.00" for one that costs nothing. A question in which nothing costs anything shows no amounts.

### The price below the form

Below the form stands one price: the one of the product with everything that is chosen, with the words that your shop adds to its prices. What each choice costs is at the choice. Near the price stands only what nothing else says:

| The form says | When |
|---|---|
| "Subtotal for 3" | The quantity is more than one |
| "You save $2.00 because of your choices." | A choice makes the [main product cheaper](accessories.md#discount-on-the-main-product) |
| "Bulb: Available on backorder." | A part can only be had later |
| "Bulb: Added to the cart as an item of its own." | An accessory [does not belong to the main product](accessories.md) |

As long as something required is missing, there is no price, and the form says what is missing. An amount that is there once, however many units are bought, says "once" at the choice.

### Amounts relative to an option

Normally each amount is what the option adds to the price of the product. With **Show amounts relative to** (`relativeTo`), one option is the reference, and the others say how much more or less they cost. An example with a lamp for $40.00 and arms that cost $0.00, $3.00 and $8.00:

| | The price of the product (default) | Relative to "Medium" |
|---|---|---|
| Short | + $0.00 | - $3.00 |
| Medium | + $3.00 | + $0.00 |
| Long | + $8.00 | + $5.00 |
| Price below the form with "Short" | $40.00 | $40.00 |

- Only what the page says changes. The total, the cart, the order and the price in lists are the same either way.
- The option stays the reference when it is sold out, or disabled by a rule. While a rule hides it, or while its price is not known, the question shows its amounts as by default.
- Several questions can have a reference.
- This is for questions with one answer: **Dropdown**, **Radio buttons**, **Swatches**, and **Images** with 1 as the most options. The products have to be shown as a choice of the product, and none that costs something may be there "once per purchase". A definition with the setting elsewhere, or with an option that is not offered any more, cannot be published.
- To select the reference at first as well, set **Selected at first**.

## Limits of an answer

| Setting in the editor | In code | For | Meaning |
|---|---|---|---|
| Fewest and Most characters | `minGraphemes`, `maxGraphemes` | Texts | Characters as people count them: a letter with its accents or an emoji is one |
| Characters | `charset` | Texts | Letters, digits, or letters and digits |
| Smallest and Largest value | `min`, `max` | Numbers and amounts of money | The range |
| In steps of | `step` | Numbers and amounts of money | Distance between values, counted from the smallest value |
| Decimal places | `scale` | Numbers and amounts of money | Most decimal places. More are refused, not rounded. |
| Fewest and Most options | `minSelected`, `maxSelected` | Checkboxes, long lists and images | Applies as soon as one is chosen |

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

| Effect in the editor | In the form |
|---|---|
| Hide | The field, product list or option is not there |
| Disable | It is there but cannot be used, with the reason of the rule |
| Require | It is marked as required. Without the choice, the product cannot be bought in any other way either; with a condition on the quantity, that goes for [these numbers](cart.md#adding). |
| Allow only these products, Exclude these products | The products that are ruled out cannot be chosen, with the reason |
| Limit the units | Other limits for the number of units |

Give every rule a reason (**Reason that the shopper reads**). Shoppers read it at the disabled choice, and when an answer of theirs is removed.

## Answers that are there at first

A question gets the answer that you set whenever it comes into the form: when the page opens, when another answer shows it, and when it comes back after it was hidden. Such an answer can show the next question, which then gets its own. The new price is shown, and read by screen readers, as after any other change.

- A field that the shopper emptied stays empty as long as it is in the form. A question that was only disabled was in the form all the time.
- An answer that is sold out, or that a rule does not allow, is not selected. Neither is one that would remove an answer of the shopper.
- Only the form does this. A purchase through a script or the Store API without the answer is taken, or refused, as it is. A configured product that is opened from the cart, and an order that is bought again, are not changed.
- Without JavaScript, the question and its answer are there after the first press of the button, together with the price to confirm.

## Answers that are no longer possible

When a changed answer rules out others, the form removes exactly those. It lists each one with the reason, right below the changed answer, and screen readers read the list once.

- Nothing takes the place of a removed choice while its question is in the form, and it does not come back when the rule no longer applies. The shopper chooses again. A question that was hidden starts again with [the answer that you set](#answers-that-are-there-at-first), or empty.
- An answer that you set, that costs nothing and that goes because its question is hidden is not listed. It comes back with the question.
- A choice that is only out of stock stays selected, with an error. It may be available again in a moment.
- Without JavaScript, the first press of the button says above the fields what was removed. The next one shows the price, and the one after that buys.
- A purchase that still contains such an answer is refused, whether it comes from the form, a script or the Store API.

## Other languages

When WordPress has more than one language installed, the part **Translations** of the editor has a field for every text that a shopper reads: labels, help texts, options and reasons of rules. Shoppers who see the shop in that language read the translation. Where a field is empty, they read the original.
