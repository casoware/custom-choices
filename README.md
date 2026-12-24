# Casoware Custom Choices

Product options, accessories, kits and guided builds for WooCommerce, in which every paid or supplied choice is a real product with its own SKU, price and stock.

**In development.** No version has been released. The current code installs and activates, and changes nothing in the store.

**[Documentation](https://casoware.github.io/custom-choices/)**: [installation](https://casoware.github.io/custom-choices/install/) and [limits and compatibility](https://casoware.github.io/custom-choices/limits/).

Requires WordPress 7.1, WooCommerce 11.3 and PHP 8.3 or newer.

## Development

You need Docker and Node 24; PHP runs in containers.

```bash
bin/composer install
bin/composer check
npm ci
npm run check
```

[CONTRIBUTING.md](CONTRIBUTING.md) has the rules for changes and the release process.

## License

[MIT](LICENSE)
