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

## Bring back an exported definition

Neither the editor nor a command reads an exported definition: `import` is only for [dropdowns of another plugin](import.md). The [route for definitions](api.md#definitions) does. It needs an application password, which you make in your profile in WordPress. With `curl` and `jq`:

```
jq -n --rawfile document d_4k2m9x7q1abc.json '{title: "Patch cable", $document}' |
  curl -u admin:APPLICATION-PASSWORD --json @- https://shop.example/wp-json/casoware-custom-choices/v1/definitions
wp casoware-custom-choices publish d_4k2m9x7q1abc --expected-revision=0 --user=admin
```

- The first command stores a draft with the ID of the file. The second one publishes it; you can also open it in the editor, look at it and publish it there.
- The file from **⋯ → Export** in the editor is one definition. The command `export` writes several into one file: `jq '.definitions[0]' choices.json > d_4k2m9x7q1abc.json` takes out the first.
- The title is not in the file, and neither are older revisions.
- The file names products by their ID, so it belongs to the store that it comes from.
- When a definition with this ID exists, also in the trash, the answer is 409 with `duplicate_key`. Take it out of the trash instead, go back to an [older revision](first-configuration.md#later), or replace its draft with `PUT` and the same body with its `lockVersion`.
