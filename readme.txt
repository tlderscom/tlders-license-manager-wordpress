=== TLDers License Manager ===
Contributors: tlders
Tags: license, license keys, software licensing, updates, woocommerce
Requires at least: 6.5
Tested up to: 7.1
Requires PHP: 8.0
Requires Plugins: tlders-core
Stable tag: 0.2.3
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Sell your own plugins and themes: license keys, site activation limits, expiry, and automatic updates delivered to your customers' dashboards.

== Description ==

* licensed products with slug, latest version, ZIP package, requirements and changelog
* license keys with site limits and expiry (or lifetime), created by hand or by WooCommerce orders, and emailed to customers
* free activations on development sites (localhost, .local, .test, staging)
* a REST API for activate, deactivate, check and update, with signed, expiring download links; ZIPs in the Media Library are streamed, never revealed
* a drop-in client SDK for your plugins: license screen, update checks and the "View details" popup
* expired licenses keep working; only updates stop

= TLDers Pro =

Everything above is free and complete. The optional TLDers Pro add-on adds:
* renewal reminder emails with a renewal link and discount code
* a customer portal: my licenses, manage sites, downloads
* a beta release channel for opted-in customers
* reports: active sites, versions in use, renewals due

= Your data =

Licenses and activations live in their own tables. Deleting the plugin keeps them unless you tick **Delete a TLDers plugin's data when the plugin is deleted** on the TLDers dashboard first.

= External services =

This plugin does not connect to any external service. Your customers' sites connect to your site to activate licenses and check for updates; they send the license key, site address, plugin slug and version.

== Changelog ==

= 0.2.3 =
* Fix: real domains such as test.com or dev.to no longer count as development sites.
* Fix: activations sent at the same moment can no longer pass the site limit.

= 0.2.2 =
* Tested with WordPress 7.1. Code fixes found by Plugin Check.

= 0.2.0 =
* New: filters and actions for TLDers Pro (product fields, update info, download package, license requests, customer portal).
* Free vs Pro: Pro feature declarations and hooks for TLDers Pro.
* Requires TLDers Core 0.3.0.

= 0.1.0 =
* First release.
