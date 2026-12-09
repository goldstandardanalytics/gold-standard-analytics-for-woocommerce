# COA Library – Certificates of Analysis for WooCommerce

A COA library for WooCommerce: certificates of analysis (COAs) and lab test results on product pages, in a searchable lab results page, in order emails, on receipts and on invoices. It works with certificates from any laboratory. It can also connect to [Gold Standard Analytics](https://www.goldstandardanalytics.com), an independent analytical laboratory in Houston, Texas, so that laboratory's certificates attach to the right product and lot on their own.

This repository is the public source of the plugin. The files at its root are exactly the package submitted to the WordPress.org Plugin Directory (slug `gold-standard-analytics-for-woocommerce`), with no self-updater and no `Update URI` header.

**Source code:** https://github.com/goldstandardanalytics/gold-standard-analytics-for-woocommerce (this repository). The plugin's `readme.txt` links here under Source code.

## Install

- **From WordPress.org** (once the plugin is approved): Plugins > Add New Plugin, search for "COA Library", install and activate.
- **From a release zip:** download `gold-standard-analytics-for-woocommerce-<version>-wordpress-org.zip` from [Releases](https://github.com/goldstandardanalytics/gold-standard-analytics-for-woocommerce/releases), then in WordPress use Plugins > Add New Plugin > Upload Plugin.
- **From goldstandardanalytics.com:** the copy at [goldstandardanalytics.com/woocommerce](https://www.goldstandardanalytics.com/woocommerce) is the same plugin with its own updater, for stores that do not install from WordPress.org.

Requires WordPress 6.5+, WooCommerce 8.2+ (HPOS compatible) and PHP 7.4+.

How to set it up from a fresh install is in [`readme.txt`](readme.txt), under Installation.

## External services, privacy and terms

Certificates from any laboratory never leave the store. The plugin contacts Gold Standard Analytics only after an administrator saves an API key and chooses to connect, and each feature sends data only while it is turned on. Every request (what is sent, and when) is listed in the **External services** section of [`readme.txt`](readme.txt).

- Terms of service: https://www.goldstandardanalytics.com/terms
- Privacy policy: https://www.goldstandardanalytics.com/privacy

The plugin adds no links or credits to a store on its own: attribution, badges and the "Verified by Gold Standard Analytics" link are each off until an administrator turns them on.

## Development

The plugin is developed in Gold Standard Analytics' main repository and published here by its build (`scripts/build-woocommerce-plugin.sh`, then `scripts/sync-woocommerce-plugin-github.sh`). Each release commit here is the WordPress.org build of that version. Issues and pull requests are welcome; accepted changes are applied upstream and come back in the next release.

| Path | What it is |
|---|---|
| repository root | the plugin, exactly as shipped to WordPress.org |
| `.wordpress-org/` | directory banners, icons and screenshots (the SVN `assets/` folder) |
| `CHANGELOG.md` | the developer changelog (`readme.txt` holds the user-facing one) |
| `.distignore` | files that stay out of the WordPress.org package |
| `.github/workflows/` | deployment to WordPress.org SVN |

Checks run on every release:

- Plugin Check (all categories, including `plugin_repo`)
- phpcs with WordPress-Extra (prefixes `goldstan` and `GoldStandardAnalytics`)
- PHPCompatibilityWP for PHP 7.4+
- an end-to-end test in WordPress Playground

Everything the plugin stores or registers globally uses the `goldstan_` prefix; classes live in `GoldStandardAnalytics\WooCommerce`.

## Releasing to WordPress.org (maintainers)

Two workflows deploy to the WordPress.org SVN repository with [10up's actions](https://github.com/10up/action-wordpress-plugin-deploy):

- **Deploy to WordPress.org** (`deploy-wordpress-org.yml`): on a version tag `vX.Y.Z`, or run by hand for an existing tag. It commits the plugin to `trunk/` and `tags/X.Y.Z/`, and `.wordpress-org/` to `assets/`. It first checks that the tag, the plugin's `Version:` header and the readme's `Stable tag:` agree.
- **Update WordPress.org readme and assets** (`update-wordpress-org-assets.yml`): on a push to `main` that changes only `readme.txt` or `.wordpress-org/`. It updates those without a new release.

Both read two repository secrets, which the owner adds **after WordPress.org approves the plugin**:

- `SVN_USERNAME`: the WordPress.org username (`goldstandardanalytics`)
- `SVN_PASSWORD`: the SVN password set under Account & Security in the WordPress.org profile (not the login password)

Until both secrets exist, every run stops at its first job and nothing is sent to WordPress.org.

For the first deployment after approval, run **Deploy to WordPress.org** by hand with tag `v2.1.0`.

## License

GPLv2 or later. See [`LICENSE`](LICENSE) and the full text in [`COPYING`](COPYING).
