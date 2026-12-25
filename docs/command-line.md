# Command line

`wp help casoware-custom-choices <command>` lists the options of a command.

| `wp casoware-custom-choices …` | Does |
|---|---|
| `validate <definition>` or `validate --file=<file>` | Says what would prevent publishing |
| `explain <selection.json>` | Says what a selection buys now, and why |
| `simulate <definition> --product=<id>` | Says what the draft would do on a product |
| `publish <definition> --expected-revision=<number>` | Publishes the draft; 0 when nothing is published yet |
| `rollback <definition> --to-revision=<number> --expected-revision=<number>` | Publishes the content of an older revision as a new one |
| `rollback --product=<id>` | Gives an [imported](import.md) product its old dropdowns back |
| `export [<definition>…] [--draft]` | Writes definitions |
| `import --dry-run [--file=<products.csv>]` | Writes the plan of an import; stores nothing |
| `import --apply [--plan=<file>]` | Stores drafts of what is approved. Activate them on the import screen |
| `index status`, `index rebuild` | Compares the index with the definitions, or builds it again where it differs |
| `inspect-order <order> --redacted` | Shows the records of an order without what the customer entered |
| `policy report`, `policy lockdown`, `policy restore` | See [Before you deactivate the plugin](operate.md#before-you-deactivate-the-plugin) |
| `doctor` | The checks of Site Health |

- The answer is JSON on the standard output. Progress and warnings go to the error output. `-` as a file means the standard input.
- Commands that change something, and `inspect-order` without `--redacted`, need `--user=<login>` with the same rights as on the screen.
- `publish`, `rollback` and a plan change nothing when the store is not as you expect it.

| Exit code | Meaning |
|---|---|
| 0 | Done |
| 1 | Failed, not allowed, or `doctor` found something critical |
| 2 | The input is wrong, or the definition has errors |
| 3 | Conflict: somebody else has changed it, or shoppers have the product in their carts |

```
wp casoware-custom-choices import --dry-run > plan.json
wp casoware-custom-choices import --apply --plan=plan.json --user=admin
```
