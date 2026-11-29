# TLDers License Manager

Sell your own WordPress plugins and themes: license keys, site activation limits and expiry, and automatic updates that show up in your customers' **Dashboard → Updates** just like plugins from wordpress.org.

**Requires:** [TLDers Core](https://github.com/tlderscom/tlders-core-wordpress) **0.3.0 or newer**.
**Requirements:** WordPress 6.5+, PHP 8.0+. WooCommerce is optional.

## How it works
1. **TLDers → Licensed Products → Add.** Fill in the plugin slug, latest version, package ZIP, the "Requires", "Tested up to" and changelog fields, and the defaults for new licenses (sites per license, and length in days, where 0 means lifetime).
2. **Create licenses** in **TLDers → Licenses**, or let WooCommerce create them (see below). Keys look like `KU9DB-4JJVF-DMS43-PGNWZ`. They don't use 0/O/1/I, and customers can type them in lower case or with spaces.
3. **Add the client SDK to your plugin** (below). Customers enter their key under **Settings → Your Plugin License**. Updates then arrive automatically.

## Licenses screen
- Create a license, with optional overrides for the number of sites, the expiry and lifetime, plus notes and an email to the customer.
- Search by key, email or name.
- Edit the status (enable or disable, e.g. after a refund), sites, expiry, customer and notes. You can also resend the key.
- See the activated sites, with when each last checked in, and deactivate any of them.
- Delete a license.

**Development sites are free:** `localhost`, `*.local`, `*.test`, `staging.*`, `*.wpengine.com`, `*.kinsta.cloud` and similar sites don't use up an activation. You can turn this off in **TLDers → License Settings**.

## WooCommerce
In a WooCommerce product's **General** tab, choose the licensed product under **License**. When an order is **completed**, the plugin:
- creates one license per quantity, using the product's defaults
- emails the license to the customer
- shows it on the order page, in My Account and in order emails
- adds an order note

Completing the same order again doesn't create duplicate licenses. Variations use the setting of their parent product.

Other shops can call the same code:
```php
$license = TLDers\Core\Plugin::instance()->module( 'license-manager' )->issue( $product_id, 'buyer@example.com', 'Ann Buyer' );
```
The `tlders_lm_license_created` action fires for every new license.

## Client SDK
Copy `client/class-tlders-license-client.php` into the plugin you sell. It is standalone, works on PHP 7.0+, and is safe to bundle in several plugins.
```php
require_once __DIR__ . '/includes/class-tlders-license-client.php';
new TLDers_License_Client( array(
	'store'   => 'https://your-store.com',
	'file'    => __FILE__,
	'slug'    => 'my-plugin',   // = the product's slug in your store
	'version' => '1.2.0',
	'name'    => 'My Plugin',
) );
```
It adds a license page and a "License" link on the Plugins screen. It also handles:
- activating and deactivating the key
- update checks (cached for 12 hours)
- the "View details" popup with your changelog
- an "activate your license to update" message when the key is missing or expired

`$client->is_valid()` lets you lock premium features if you want to.

To use a license server of your own instead of a License Manager store, pass `'api' => 'https://licenses.example.com/api/license'`. The server must implement the same four endpoints: see the API table below, or the full contract in TLDers Pro's `docs/license-api.md`.

Other public methods:
- `$client->check()` re-checks the key with the store, for example from a daily cron. Network errors leave the stored status unchanged, and a key the store no longer knows is marked `invalid`.
- `$client->status()` returns the last known status.
- `$client->site()` returns the address reported to the store. Change it with the `tlders_license_client_site` filter, for multisite or reverse-proxy setups.

[TLDers Pro](https://tlders.com/) bundles this same file. Keep the copies identical, so there is only one licensing implementation.

## API
Every route lives under `/wp-json/tlders/v1/license/` and is rate limited. Lookups with the wrong key are throttled per IP, to stop people guessing keys.

| Route | Method | Params | Returns |
|---|---|---|---|
| `activate` | POST | key, site, slug | status, activations/limit, expiry; 409 when the limit is reached |
| `deactivate` | POST | key, site | the same; works on expired or disabled licenses too |
| `check` | GET/POST | key, site | the same |
| `update` | GET | key, site, slug | version, requires, tested, changelog, plus a **signed download link** (valid for 6 hours) only if the license is active on that site |
| `download` | GET | signed link | the ZIP |

Package ZIPs stored in the Media Library are streamed, so their real URL is never revealed. External URLs, such as S3 or a CDN, are redirected to.

## Free and Pro
Everything above is free and complete. [TLDers Pro](https://tlders.com/) adds:
- **Renewal reminders:** emails 30 and 7 days before expiry and on the day (days are configurable), with your renewal link (`{key}`, `{product}` and `{email}` are filled in) and an optional discount code.
- **Customer portal:** `[tlders_license_portal]`. Customers sign in with a link sent to their email (or are signed in already if their WordPress account uses that email). They see their keys, products, expiry and sites, can remove sites, and download the latest version.
- **Beta channel:** a beta version and ZIP per product. Licenses opted in (by you, or by the customer in the portal) are offered the beta.
- **Reports:** active sites per product, versions in use (from update checks), renewals due in 30, 60 and 90 days, and licenses by status.

**Hooks** (version 0.2.0):
- `tlders_lm_product_fields` filters the product fields; `tlders_lm_update_info` and `tlders_lm_download_package` filter update answers and downloads.
- `tlders_lm_request` runs on activate, check and update with the license, product, site and request; `tlders_lm_license_extra` adds tools to a license screen.

## Your data
License tables are removed on uninstall only if you choose to delete data. See `uninstall.php`.

## Install
Copy this folder to `wp-content/plugins/tlders-license-manager/` (the folder must be named `tlders-license-manager`), or zip it and upload it in **Plugins → Add New → Upload**. Then activate it.
