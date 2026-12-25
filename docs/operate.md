# Settings, health and shutdown

**WooCommerce → Custom Choices → Settings**, or **Settings** in the row of the plugin on the **Plugins** screen. It needs the capability `cwchoice_manage`, which administrators and shop managers have.

![The settings: pause, statuses for pick lists, log, private answers, deletion, and what to do before deactivating](images/settings.png)

| Setting | Default | Effect |
|---|---|---|
| Pause | off | Nobody can configure a new product. Carts, also changes of what is in them, orders, refunds and component-only products go on as before |
| Pick lists | Processing, completed | Orders with these statuses are on the [pick lists and build sheets](picking.md#pick-lists-and-build-sheets) |
| Log | Errors | How much is written under **WooCommerce → Status → Logs**, source `casoware-custom-choices` |
| Private answers | kept with the order | Remove them from finished orders that are older than this number of days |
| Deletion | off | Delete definitions, revisions, the index and the settings together with the plugin |

While paused, a product with required choices cannot be bought and says so. A product with optional choices is sold without them.

## Health

**Tools → Site Health** checks the tables, the daily cleanup, the index, the products behind the choices, whether two plugins charge for the options of one product, and whether a pause or a lockdown is in force. `doctor` on the [command line](command-line.md) gives the same answers.

Each log entry ends with an ID in brackets, which is the same for all entries of one request. The log never contains what a shopper entered.

## Personal data

- **Export Personal Data** includes the answers in the orders of a person and in the saved cart of their account.
- **Erase Personal Data** always empties the configured products out of the saved cart. From orders, it removes private answers together with the rest of the personal data, so only when **WooCommerce → Settings → Accounts & Privacy** says to remove personal data from orders on request. The retention periods there do the same.
- Amounts, items, SKUs and stock never change. The order screen and the build sheet show "removed" in place of the answer.
- Other answers, such as a color, stay with the order. Set a question to private when people may enter something about a person.
- Copies in emails that were sent, backups and connected systems are out of reach. WooCommerce sends the webhook for a changed order after an erasure.

## Before you deactivate the plugin

[Component-only products](component-only.md) are protected by this plugin. Without it, everybody who has their address can buy them, and choices are gone from the product pages. The row on the **Plugins** screen says what that means for your store. To prevent it:

1. Turn **Pause** on and wait for open carts, if you can.
2. Go to **Settings → Before you deactivate the plugin** and choose **Take these products off sale**. Products become drafts, variations are disabled, and each remembers its status.
3. Deactivate the plugin.

To go back, activate the plugin and choose **Give them back the status that they had**. Each product gets exactly its old status. If somebody has changed the status since, that change stays.

Between steps 2 and 3, and for as long as the lockdown lasts, configured products that contain one of these products cannot be bought.
