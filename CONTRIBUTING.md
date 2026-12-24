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
| `npm run check` | ESLint, Stylelint, type check, Vitest, build, size limit |
| `bin/build-zip.sh` | Builds `dist/casoware-custom-choices.zip` from committed files |
| `pip install -r docs/requirements.txt && mkdocs build --strict` | Documentation site |

Do not weaken a check to make it pass. Add a test when a rule about money, stock, security or permissions needs one.

## Code rules

### Layout

| Path | Holds |
|---|---|
| `src/` | PHP, namespace `Casoware\CustomChoices`; one folder per module |
| `assets/src/` | TypeScript and styles, one folder per entry point |
| `build/` | Compiled scripts, not committed |
| `tests/` | Unit tests in `unit/`, Vitest tests in `js/` |

### Modules

Each folder under `src/` is a module with its own namespace. A module uses only the modules that the table in `bin/check-boundaries.php` allows, and the check fails otherwise. `Engine` is pure: it uses PHP and itself, with no WordPress, no WooCommerce, no clock and no globals. `Plugin` creates the objects in one place; there is no container library. A module registers its hooks in one `register()` method.

### Compatibility

- PHP 8.3, WordPress 7.1 and WooCommerce 11.3 or newer.
- When WooCommerce is missing, too old or loaded late: no fatal error, nothing that needs it is registered, and one notice says what to do.
- Declare compatibility with a WooCommerce feature only after it has been tested.
- Use WordPress and WooCommerce APIs; reach orders only through WooCommerce CRUD.

### Names, text and security

- Functions, hooks, options, tables, capabilities and transients start with `cwchoice_`, constants with `CWCHOICE_`, private meta with `_cwchoice_`, script and style handles and CSS classes with `cwchoice-`.
- Every string shown to people goes through a translation function with the literal text domain `casoware-custom-choices`, and is escaped on output.
- Check capabilities on every administrative action and treat all input as untrusted.

## WordPress.org rules

The plugin is released on GitHub. The WordPress.org directory forbids plugins that update from other servers, so nothing outside the line marked `GITHUB UPDATER` in the main file may refer to the updater class. A directory build leaves out that line, `src/Updater/` and the `Update URI` header.

## Commits and releases

Commit subjects follow [Conventional Commits](https://www.conventionalcommits.org/) (`feat:`, `fix:`, `docs:`, `chore:`, `ci:`), because [release-please](https://github.com/googleapis/release-please) derives the next version and the changelog from them.

release-please keeps a release pull request open on `main`. A maintainer merges it; that creates the tag and the GitHub release, and the workflow then runs the checks on the tag, builds `casoware-custom-choices.zip` and attaches it.

Do not edit version numbers or `CHANGELOG.md` by hand. release-please writes the version into the lines marked `x-release-please-version` or enclosed by `x-release-please-start-version` / `x-release-please-end`. Keep the markers on their own lines in the plugin header and `readme.txt`: text after a header value becomes part of it.
