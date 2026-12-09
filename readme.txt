=== Etch WP MCP ===
Requires at least: 6.9
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.2.0
License: MIT
License URI: https://opensource.org/license/mit

Connect AI assistants to native Etch authoring through the WordPress MCP Adapter.

== Description ==

Independent integration providing OAuth 2.1 and native Etch and optional Automatic.css authoring abilities. Requires the WordPress MCP Adapter and a separately obtained licensed copy of Etch.

See README.md for installation, permissions, compatibility, limitations and recovery guidance. This plugin is not affiliated with or endorsed by the third-party products it integrates with.

== Changelog ==

= 1.2.0 =
* Add native WordPress user administration: listing, creation, profile updates, role assignment, opt-in welcome and password reset notifications, confirmed deletion with content reassignment, and profile recovery.
* Respect native user capabilities and editable roles; user mutations are single-site only.
* Add regression coverage for WordPress 6.9.4 and 7.2.

= 1.1.0 =
* Inspect, update, clear and restore registered non-REST post and user metadata using native WordPress permissions.
* Support verified featured image assignment, replacement and removal for supported content types.
* Improve verification of submitted REST metadata fields.
* Add native metadata and featured image regression tests and WordPress 7.2 compatibility testing.
