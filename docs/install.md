# Install and update

## Requirements

| | Minimum |
|---|---|
| PHP | 8.3 |
| WordPress | 7.1 |
| WooCommerce | 11.3 |

## Install

There is no release yet. To try the current code, build the zip from a clone of the [repository](https://github.com/casoware/custom-choices) with `bin/build-zip.sh`; it needs Git, Docker, Node 24 and Python 3. The result is `dist/casoware-custom-choices.zip`. Do not install GitHub's "Source code" archives: they lack the compiled scripts.

1. In WordPress, go to **Plugins → Add Plugin → Upload Plugin**, choose the zip and install it.
2. Activate WooCommerce, then **Casoware Custom Choices**.

## Who can do what

The plugin gives two permissions (WordPress calls them capabilities) to administrators and shop managers:

| Capability | For |
|---|---|
| `cwchoice_manage` | Choices, settings and the import of dropdowns |
| `cwchoice_fulfill` | [Pick lists and build sheets](picking.md#who-may-use-it) |

## Notices

| Notice says | What to do |
|---|---|
| WooCommerce is not running | Install and activate WooCommerce |
| A version of WooCommerce is too old | Update WooCommerce |
| WooCommerce loaded too late | Activate WooCommerce as a regular plugin and remove code that loads it after plugins have started |

## Updates

Once releases exist, the plugin checks them through WordPress's own update system, and a new version installs from the **Plugins** screen.

- Drafts and prereleases are ignored.
- A successful check is cached for one hour, a failed one for 15 minutes.
- If GitHub cannot be reached, that check is skipped. The store is not affected.
- The request to GitHub contains the plugin name and version. It does not contain your site's address.

## Remove

[Take component-only products off sale](operate.md#before-you-deactivate-the-plugin) first, or everybody can buy them.

Then deactivate and delete the plugin on the **Plugins** screen. Its database tables stay, and so do the two capabilities of the administrator and shop manager roles, so nothing is lost when you install it again. With the setting **Deletion**, definitions, revisions, the index, the settings and the capabilities go. The records in orders stay in both cases. If you [imported dropdowns](import.md#before-you-remove-custom-choices), go back to the old ones first.
