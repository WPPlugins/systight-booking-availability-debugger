=== Systight Booking Availability Debugger ===
Tags: woocommerce, bookings, availability, debugging
Requires at least: 6.8
Tested up to: 7.1
Stable tag: 0.1.8
Requires PHP: 7.4
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Read-only diagnostics that explain why a WooCommerce Bookings slot is available or unavailable.

== Description ==

Systight Booking Availability Debugger is an independent, read-only admin diagnostic tool for stores using WooCommerce and the commercial WooCommerce Bookings extension.

It helps an administrator investigate a specific date and time without changing products, bookings, availability rules, or customer data.

The plugin always treats the native WooCommerce Bookings result as authoritative. It reports exact attribution only when the relevant evidence can be checked safely against native Bookings behavior. Unsupported or ambiguous configurations fail closed to partial or unknown attribution rather than guessing.

Current compatibility validation covers WooCommerce Bookings 3.9.0 and 3.10.0. The WooCommerce Bookings 3.10.0 shared resource capacity mode is intentionally fail-closed for exact capacity attribution.

Main diagnostic areas include:

* Product, store, and selected resource availability rules.
* Existing bookings and in-cart holds that consume capacity.
* Simple persons quantity and capacity.
* Buffers and adjacent buffers when native capacity parity is safe.
* Minimum and maximum booking windows through native validation.
* Selected customer resources.
* Available-slot explanations when a safe winning rule or default can be identified.

The plugin does not make external HTTP requests, does not modify booking availability, and does not include or redistribute WooCommerce Bookings code.

= Requirements =

* WordPress 6.8 or later.
* PHP 7.4 or later.
* WooCommerce 10.6 or later.
* WooCommerce Bookings 3.9.0 or 3.10.0 for the currently validated exact-attribution envelope.

WooCommerce Bookings is a separate commercial product and is not bundled with this plugin.

= Trademark notice =

WooCommerce and WooCommerce Bookings are trademarks of their respective owners. This plugin is an independent extension and is not affiliated with or endorsed by WooCommerce or Automattic.

== Installation ==

1. Install and activate WooCommerce.
2. Install and activate WooCommerce Bookings separately.
3. Install and activate Systight Booking Availability Debugger.
4. Open WooCommerce > Availability Debugger.
5. Choose a bookable product, start date/time, optional resource, and persons count.
6. Run the diagnosis and review the native verdict, attribution level, evidence, warnings, and technical details.

== Frequently Asked Questions ==

= Does this plugin change availability or bookings? =

No. The diagnostic is read-only and does not repair, reschedule, create, or modify bookings.

= Does it replace WooCommerce Bookings availability logic? =

No. WooCommerce Bookings remains authoritative. The debugger only explains evidence around the native result.

= What happens with an unsupported configuration? =

The plugin fails closed. It lowers attribution certainty and shows a warning instead of claiming an exact cause that cannot be verified safely.

= Does the plugin send store or booking data to an external service? =

No. The plugin makes no external HTTP requests and has no SaaS backend.

== Changelog ==

= 0.1.8 =

* Prepared the existing 0.1.7 codebase for WordPress.org submission without expanding product scope.
* Added WordPress.org readme and GPL license declarations.
* Aligned the text domain with the WordPress.org-safe plugin slug.
* Corrected the admin compatibility notice to reflect the already validated WooCommerce Bookings 3.9.0 and 3.10.0 range.
* Kept WooCommerce Bookings 3.10.0 shared resource capacity attribution fail-closed.

== Upgrade Notice ==

= 0.1.8 =
WordPress.org packaging and metadata update based on the validated 0.1.7 diagnostic codebase.
