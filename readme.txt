=== Etch WP MCP ===
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 2.0.4
License: MIT
License URI: https://opensource.org/license/mit

Connect AI assistants to native Etch authoring through the WordPress MCP Adapter.

== Description ==

Independent integration providing OAuth 2.1 and native Etch and optional Automatic.css authoring abilities. Requires the WordPress MCP Adapter and a separately obtained licensed copy of Etch.

See README.md for installation, permissions, compatibility, limitations and recovery guidance. This plugin is not affiliated with or endorsed by the third-party products it integrates with.

== Changelog ==

= 2.0.4 =
* Accept Etch 1.9.3 and later 1.x releases while retaining native route, response and authorization checks.
* Keep the minimum Etch version at 1.9.2 and require review for major releases.

= 2.0.3 =
* Accept MCP Adapter 0.7.4 and later versions with the required HTTP transport API instead of requiring an exact adapter version.
* Retain the minimum adapter version and native authorization, and test both 0.7.3 and 0.7.4.

= 2.0.2 =
* Ignore generated REST class lists in content revision fingerprints to prevent false conflicts during native updates and taxonomy assignment.

= 2.0.1 =
* Fix native Etch navigation validation for loops, conditions and SVG arrows while retaining unsafe attribute and hierarchy checks.

= 2.0.0 =
* Use native Etch query preview and post-type discovery routes.
* Preserve native expressions, metadata paths, component values and shortcode syntax during authoring.
* Retain revision checks, recovery and WordPress object permission checks.

= 1.5.1 =
* Support native user query presets with existing loop permissions and dynamic inclusion parameters.

= 1.5.0 =
* Add native archive authoring, inherited queries and pagination controls.
* Support native shortcode blocks and expanded Etch dynamic authoring for administrators.
* Add reading and permalink settings management and regression coverage.

= 1.4.3 =
* Allow dynamic URL attributes from registered public metadata using native Etch rendering.

= 1.4.2 =
* Allow internal query loops for public post types without public single routes.

= 1.4.1 =
* Support MCP Adapter 0.7.3 and optional user email addresses.

= 1.4.0 =
* Add native Etch SVG icon authoring using inline SVG or authorized local SVG attachments.
* Validate static SVG sources and reuse native Etch sanitization; reject arbitrary remote sources and unsafe markup.
* Add licensed SVG rendering and negative security regression tests.

= 1.3.1 =
* Enable native JavaScript authoring by default for authorized users; retain explicit site opt-out.
* Provide directly installable versioned ZIP artifacts.

= 1.3.0 =
* Add opt-in native Etch JavaScript authoring and inspection with canonical Base64 storage and bounded source validation.
* Require explicit site opt-in and native unfiltered_html permission for executable content changes and protected lifecycle operations.
* Protect page revision recovery, component and template reuse, CMS publication and snapshot recovery.
* Add licensed Etch frontend execution and negative-control Chromium tests.
* Normalize trusted core presentation test fixtures using installed WordPress KSES without relaxing production validation.

= 1.2.0 =
* Add native WordPress user administration: listing, creation, profile updates, role assignment, opt-in welcome and password reset notifications, confirmed deletion with content reassignment, and profile recovery.
* Respect native user capabilities and editable roles; user mutations are single-site only.
* Add regression coverage for WordPress 6.9.4 and 7.2.

= 1.1.0 =
* Inspect, update, clear and restore registered non-REST post and user metadata using native WordPress permissions.
* Support verified featured image assignment, replacement and removal for supported content types.
* Improve verification of submitted REST metadata fields.
* Add native metadata and featured image regression tests and WordPress 7.2 compatibility testing.
