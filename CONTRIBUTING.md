# Contributing to Casoware Custom Choices

Bug reports and pull requests are welcome. For a larger change, open an issue first so the approach can be agreed before you write it.

## Setup

You need Git, Docker, Node 24 (24.15 or newer) and Python 3. PHP and Composer run in containers.

```bash
git clone https://github.com/casoware/custom-choices.git casoware-custom-choices
cd casoware-custom-choices
bin/composer install
npm ci
```

Neither language has a runtime dependency. Composer and npm packages are for development only, their versions are exact, and both lockfiles are committed.

## Checks

CI runs these on every pull request.

| Command | What it does |
|---|---|
| `bin/composer check` | Composer validation, `php -l`, PHPCS, PHPStan, module boundaries, unit tests |
| `CWCHOICE_PHP=8.4 bin/composer check` | The same on PHP 8.4 (or 8.5); the default is 8.3 |
| `bin/composer integration`, `bin/composer http`, `npm run e2e` | The suites that need a [test store](#test-stores) |
| `npm run check` | ESLint, Stylelint, type check, Vitest, build, size limit |
| `node tests/fixtures/verify.cjs` | Checks the [test vectors](#schemas-node-kinds-and-test-vectors); needs Node and nothing installed |
| `bin/build-zip.sh` | Builds `dist/casoware-custom-choices.zip` from committed files |
| `pip install -r docs/requirements.txt && mkdocs build --strict` | Documentation site |

Do not weaken a check to make it pass. Add a test when a rule about money, stock, security or permissions needs one.

## Test stores

`bin/test-env` starts a complete WooCommerce store in containers. It takes less than a minute once the images are on your machine, publishes no port and cannot reach the network. Leave about 6 GB of memory free for each store.

```bash
npm ci && npm run build
bin/test-env up                  # current WordPress and WooCommerce, PHP 8.3, classic theme, HPOS
bin/composer integration
bin/composer http
npm run build && npm run e2e
bin/test-env down
```

| Command | What it does |
|---|---|
| `bin/test-env up --pair min --php 8.5 --theme block --storage legacy --cache` | Another combination; every option has a default. `--zip FILE` installs a built plugin instead of the checkout. |
| `bin/test-env run -- vendor/bin/phpunit --testsuite integration --filter Cart` | Any command next to the store, WP-CLI included |
| `npm run e2e -- --grep "Checkout block"` | Part of the browser suite |
| `bin/test-env reset` | Back to the freshly seeded store, in a second |
| `bin/gate <ID>` | A release gate: its PHPUnit group and Playwright tag in every environment it needs, with the result in `test-results/<ID>.json`. `bin/gate smoke` checks the test stores themselves. |

Set `CWCHOICE_SLOT` or pass `--slot 1` to run a second store beside the first. The checkout is mounted read-only, so an edited file is used at once; edited TypeScript needs `npm run build`. The exact versions are in `tests/env/versions.env`.

The store answers as `http://shop.test` inside its own network. Users are `admin`, `manager` and `customer`, each with its name as password. The products, with fixed IDs, come from the test vectors in `tests/fixtures/`. Cart and checkout exist as blocks (`/cart/`, `/checkout/`) and as shortcodes (`/classic-cart/`, `/classic-checkout/`); the theme decides which pair the store uses.

| Suite | Base | Use it for |
|---|---|---|
| `integration` | `StoreTestCase` | Everything that one PHP process can show. Each test runs in a transaction that is rolled back; `next_request()`, `rest()`, `capture()` and `submit_classic_checkout()` stand in for web requests. |
| `http` | `HttpTestCase` | Parallel requests, nonces, cookies, redirects and killed processes. The store is restored before each class. `Worker` runs a method of `Tasks` in a PHP process of its own, for code that no page reaches yet. |
| `e2e` | `test` from `tests/e2e/store.ts` | What needs a browser. The store is restored before each test. |

Tag the tests of a gate with `#[Group( 'Q01' )]` and `{ tag: '@Q01' }`. The doubles in `tests/doubles/` are off until a test switches them on; `store.php` lists them. A test fails when the plugin sends a request to another system or causes a PHP error.

## Schemas, node kinds and test vectors

`schemas/` describes the two documents that the engine reads: a definition, and the selection of a shopper. Both files ship with the plugin, which does not load them: the readers in `src/Engine/Validation/` enforce in PHP what the schemas say, and more, and `SchemaAgreementTest` compares the two.

`tests/fixtures/` holds the test vectors, which are worked examples with the result that each one must have:

| File | Holds |
|---|---|
| `BUILDER-CASES.json`, `CHOICE-CASES.json` | The vectors with what is expected of each, and the products that they use |
| `definitions.json` | The definitions of the vectors, and the changes that single vectors make to them |
| `definition.schema.json`, `selection.schema.json` | Copies of the files in `schemas/`; a unit test fails when they differ |
| `coverage.json` | Which tests run which vector |
| `verify.cjs` | The checker |

The checker validates the definitions and selections against the schemas. For most vectors it also works out the result with a small calculation of its own and compares it with the expected one; it lists the other vectors as runtime only. Its calculation shares no code with the plugin, so the two have to agree. Keep it that way.

To add a vector:

1. Add the case to one of the two case files under the next free ID of its series, and any new definition to `definitions.json`.
2. Add the ID to the list at the end of `verify.cjs`, and raise the number of vectors in `tests/unit/CoverageTest.php`.
3. Add its entry to `coverage.json` and write the tests that the entry names. A vector whose `milestone` is listed in `finished` needs a test in `tests/integration/` or `tests/http/`.
4. Run the checker. Its calculation knows only what the vectors have needed so far: teach it first when yours needs more, such as another rule operator or node kind.

Never change a vector or the checker to make a test pass.

A node kind is a class in `src/Engine/Node/` that implements `NodeType`: how its nodes are written in a definition and how they are evaluated. To add one:

1. Write the class, and a subclass of `Definition\Node` when no existing one holds its data.
2. Register it in `NodeKinds::built_in()`. The evaluator needs no change; `tests/unit/Support/RatingType.php` is a small example.
3. Add the kind, its types and any new property to both copies of the definition schema.
4. Give it a template in `templates/fields/`, and teach `Storefront\FormView` its values if they differ from those of the existing kinds.
5. Add a vector that uses it.

## Code rules

### Layout

| Path | Holds |
|---|---|
| `src/` | PHP, namespace `Casoware\CustomChoices`; one folder per module |
| `templates/` | Markup of the form, which themes can replace. The script writes none of its own for a control: it asks the server for the template. |
| `assets/src/` | TypeScript and styles, one folder per entry point |
| `build/` | Compiled scripts, not committed |
| `tests/` | Unit tests in `unit/`, Vitest tests in `js/`, tests against a store in `integration/`, `http/` and `e2e/` |
| `tests/perf/` | Scripts that measure large catalogs in a test store, remove them again, and fail over their limit |
| `tests/env/`, `tests/doubles/` | The test store: containers, versions, seed data, and stand-ins for a gateway, a carrier and other plugins |

### Modules

Each folder under `src/` is a module with its own namespace. A module uses only the modules that the table in `bin/check-boundaries.php` allows, and the check fails otherwise. `Engine` is pure: it uses PHP and itself, with no WordPress, no WooCommerce, no clock and no globals. `Plugin` creates the objects in one place; there is no container library. A module registers its hooks in one `register()` method.

### Compatibility

- PHP 8.3, WordPress 7.1 and WooCommerce 11.3 or newer.
- When WooCommerce is missing, too old or loaded late: no fatal error, nothing that needs it is registered, and one notice says what to do.
- Declare compatibility with a WooCommerce feature only after it has been tested.
- Use WordPress and WooCommerce APIs; reach orders only through WooCommerce CRUD.

### Stored data

- All statements go through `Storage\Database`, which prepares them and turns every failure into an exception. Texts of people need its `insert()` or `update()`.
- A change of the tables is a new step in `Storage\Schema` with the next number. A released step never changes, every step can run twice, and a new table joins `Schema::TABLES`.
- The index of `Storage\References` is a hint. A purchase may use it to leave out a document only when the entry carries the hash of the published document and its own checksum fits; otherwise it reads the document. When nobody can say which definitions apply, the product is not sold.
- `Catalog\Targets::shown()` keeps for the request which definitions apply to a product, for what a page shows. A check before a purchase asks `for_host()` or `for_hosts()`, which read the store again. A new way to change a definition has to count in `Definitions::changes()`. Never keep a price, a stock or whether a product can be bought.
- Every change of a definition compares its lock version in the statement that writes. A published revision is never changed or deleted.
- A request that looks at every product of a store works for a limited time and is then sent again by its caller. `Catalog\PublicationRun` does so before a definition is in force. What it has found so far is stored on the server by `Storage\CheckRecords` and never comes from the caller. A new rule in `Catalog\PublicationCheck` that depends on another property of a host needs that property in `Catalog\HostFacts` as well, otherwise a change between two requests goes unnoticed.
- A change of the cart is stored in `Cart\StoredCart::write()`: the last comparison with the stored cart, the session and the request are one transaction. Never call a function in it that starts or ends a transaction, `wc_transaction_query()` included: everything in it would fail.
- Work that only one process may do at a time holds a lease of `Storage\Leases`. A holder cannot take the same lease again.

### Names, text and security

- Functions, hooks, options, tables, capabilities and transients start with `cwchoice_`, constants with `CWCHOICE_`, private meta with `_cwchoice_`, script and style handles and CSS classes with `cwchoice-`.
- Every string shown to people goes through a translation function with the literal text domain `casoware-custom-choices`, and is escaped on output.
- Read the time from `Clock::now()` and nowhere else, so that tests can hold it still.
- Check capabilities on every administrative action and treat all input as untrusted.

## WordPress.org rules

The plugin is released on GitHub. The WordPress.org directory forbids plugins that update from other servers, so nothing outside the line marked `GITHUB UPDATER` in the main file may refer to the updater class. A directory build leaves out that line, `src/Updater/` and the `Update URI` header.

## Commits and releases

Commit subjects follow [Conventional Commits](https://www.conventionalcommits.org/) (`feat:`, `fix:`, `docs:`, `chore:`, `ci:`), because [release-please](https://github.com/googleapis/release-please) derives the next version and the changelog from them.

release-please keeps a release pull request open on `main`. A maintainer merges it; that creates the tag and the GitHub release, and the workflow then runs the checks on the tag, builds `casoware-custom-choices.zip` and attaches it.

Do not edit version numbers or `CHANGELOG.md` by hand. release-please writes the version into the lines marked `x-release-please-version` or enclosed by `x-release-please-start-version` / `x-release-please-end`. Keep the markers on their own lines in the plugin header and `readme.txt`: text after a header value becomes part of it.
