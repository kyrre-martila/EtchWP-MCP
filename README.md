# Etch WP MCP

Connect your AI assistant to WordPress, Etch and Automatic.css.

Etch WP MCP extends the official WordPress MCP Adapter with OAuth 2.1 authentication and native Etch and Automatic.css authoring capabilities.

Build, inspect and manage websites using natural language through MCP-compatible AI assistants such as ChatGPT.

The plugin runs directly inside WordPress. No external server, subscription or additional runtime service is required by the plugin.


EtchWP MCP uses WordPress and Etch as the source of truth for authorization and authoring behavior. Query previews dispatch to the installed Etch REST routes as the authenticated user. Etch renders expressions, metadata, modifiers and shortcodes in their native context. See the [authoring guide](skills/etch-authoring.md) and [native parity notes](docs/native-authoring-parity.md).

## Features

- Create, edit, duplicate and publish pages.
- Inspect and modify native Etch block structures.
- Manage global styles and stylesheets.
- Create and manage components, slots and templates.
- Configure dynamic queries, loops and expressions.
- Manage Automatic.css settings and design tokens.
- Manage supported CMS definitions and content.
- Upload and manage supported media.
- Inspect and manage supported navigation structures.
- Preview supported changes through dry runs.
- Access revisions and supported recovery operations.
- Connect securely using OAuth 2.1 or WordPress Application Passwords.

The integration uses native WordPress, Etch and Automatic.css functionality rather than introducing a separate page builder or proprietary content format.

## Requirements

| Dependency | Version |
|---|---|
| WordPress | 6.9 or later |
| PHP | 8.1 or later |
| WordPress MCP Adapter | 0.7.2 or later (HTTP transport API must be compatible) |
| Etch | 1.9.2 minimum; 1.x releases accepted |
| Automatic.css | 4.0.3 tested, optional |
| HTTPS | Required for remote OAuth connections |

Etch and Automatic.css are commercial products and must be obtained separately.

The plugin does not include or distribute their source code or licenses.

## Installation

1. Install and activate the official [WordPress MCP Adapter](https://github.com/WordPress/mcp-adapter).
2. Install and activate your licensed copy of Etch.
3. Optionally install and activate Automatic.css.
4. Download `etchwp-mcp.zip` from the [Releases](https://github.com/kyrre-martila/EtchWP-MCP/releases) page.
5. In WordPress, navigate to **Plugins → Add New Plugin → Upload Plugin**.
6. Upload the ZIP file and activate the plugin.

Use the packaged release ZIP, not the GitHub source code archive.

## Connect your AI assistant

The plugin uses the native WordPress MCP Adapter endpoint:

`https://your-domain.com/wp-json/mcp/mcp-adapter-default-server`

### ChatGPT

1. Open the plugin or app settings in ChatGPT.
2. Create a custom MCP connection.
3. Enter your WordPress MCP endpoint.
4. Select OAuth authentication.
5. Connect and sign in to WordPress.
6. Review and approve the requested access.

Custom MCP connections require a compatible ChatGPT plan and configuration.

### Other MCP clients

MCP-compatible clients supporting remote HTTP connections can connect using OAuth or WordPress Application Passwords, depending on client capabilities.

Both authentication methods provide access according to the authenticated user's WordPress permissions.

## Available abilities

Etch WP MCP provides 26 focused abilities covering native Etch and Automatic.css authoring.

These abilities are exposed through the official WordPress MCP Adapter.

The adapter provides native tools for discovering, inspecting and executing available abilities:

- `mcp-adapter-discover-abilities`
- `mcp-adapter-get-ability-info`
- `mcp-adapter-execute-ability`

Existing MCP-exposed WordPress and third-party plugin abilities remain available through the same connection.

AI agents should discover available abilities and inspect their schemas before executing operations.

See the [Etch authoring guide](skills/etch-authoring.md) for technical guidance and examples.

## Security and permissions

Etch WP MCP respects WordPress user roles, capabilities and object-level permissions.

OAuth authentication does not grant additional WordPress privileges.

- Read and write operations require appropriate permissions.
- Private abilities are not automatically exposed.
- OAuth tokens are restricted to the MCP service.
- Supported mutations provide validation and revision checks.
- Global design changes require appropriate administrative permissions.
- Supported batch operations can be validated before execution.

OAuth connections can be revoked under **Users → Profile → MCP OAuth connections**.

Administrators can manage registered OAuth clients under **Tools → MCP OAuth clients**.

### Optional native JavaScript

Native Etch JavaScript authoring is available by default to authorized users. No configuration is required. Site owners may explicitly disable authoring in `wp-config.php`:

```php
define('ETCHWP_MCP_ALLOW_SCRIPTS', false);
```

The authenticated user must have WordPress's `unfiltered_html` capability and the normal permissions for the requested operation. OAuth does not grant these capabilities.

Native scripts execute in visitors' browsers with the site's origin privileges. They are not sandboxed or automatically audited. Review every script before publishing; use a staging site and trusted administrators only. Disabling authoring does not remove or stop scripts already saved in Etch. Existing scripts must be reviewed and removed separately if necessary.

See the authoring guide for input format and lifecycle restrictions.

## Compatibility and limitations

Etch WP MCP is an independent integration built around the native APIs of WordPress, Etch and Automatic.css.

Compatibility with future versions of these products is not guaranteed. Etch 1.x updates from 1.9.2 onward are accepted, with native route, response and permission checks retained; major releases require review. MCP Adapter releases are not blocked solely for being newer than a tested release: the minimum version and the HTTP transport methods required by the OAuth wrapper are checked at runtime. The integration suite covers adapter 0.7.3 and 0.7.4; API checks alone do not prove behavioral compatibility.

- Revision checks reduce the risk of conflicting edits but do not provide transactional locking against simultaneous manual editor changes.
- Not every feature available in the visual Etch editor is exposed through MCP.
- Automatic.css-generated stylesheets remain under Automatic.css ownership.
- Dynamic queries, CMS fields and media operations have defined security and functionality boundaries.
- Automated integration testing has been completed, but full manual visual editor validation remains pending.

## License

Etch WP MCP is released under the [MIT License](LICENSE).

## Disclaimer and limitation of liability

Etch WP MCP is an independent, unofficial, open-source integration.

It is not affiliated with, endorsed by or maintained by Digital Gravy, Etch, Automatic.css or the WordPress project.

All third-party products and trademarks belong to their respective owners.

**Use this plugin at your own risk.**

Connected AI assistants can create, modify, publish and delete website content, change global styles and perform other operations permitted by the authenticated WordPress user.

You are responsible for granting appropriate permissions, maintaining backups, reviewing AI-generated changes and ensuring the suitability of the plugin for your environment.

Testing on a staging website before use in production is strongly recommended.

The plugin is provided "as is", without warranty of any kind, express or implied.

To the maximum extent permitted by applicable law, the author, maintainers and contributors shall not be liable for any damage, data loss, website downtime, security incidents, financial loss or other direct or indirect consequences arising from the use, misuse or inability to use this plugin, including actions performed by connected AI assistants.

Nothing in this disclaimer excludes or limits liability where such exclusion or limitation is prohibited by applicable law.


### Plugin Check review

CI requires zero errors and warnings after the explicit trademark exception. Ordinary and licensed integration tests passed on WordPress 6.9.4 and 7.1.5.

- OAuthStore and OAuthAdmin use a dedicated OAuth table. Conditional updates, one-time consumption, rate budgets, revocation, registration administration and bounded cleanup require current database state. Do not cache authentication decisions or replace atomic SQL with read-modify-write option calls.
- MutationGuard uses conditional SQL on its lease option for acquisition, renewal and release. Cached lease reads would undermine ownership checks.
- ClassicNavigation, CmsAbilities, DynamicAbilities, LibraryAbilities, NavigationAbilities, PublicFields and StyleAbilities use direct queries for reference checks, content counts and bounded scans, including records outside normal published-content queries. Fresh results are needed before destructive operations. These scans can still be expensive on large sites; review performance with representative data before changing their semantics.
- Library metadata lookups and exclusion queries retain their current behavior; performance findings are deferred pending measurement.
- The mcp_adapter_create_default_server hook belongs to the upstream MCP Adapter and must retain its name.
- Plugin Check uses `--ignore-codes=trademarked_term` because the independent GitHub distribution retains WP in its name and slug. This exception applies to the entire finding code; the unfiltered report is retained for review. The plugin is not endorsed by the integrated products.
- Tested up to records the WordPress version actually tested, not an unverified newer release.

This review does not establish that every query is optimal or that the plugin is free of security defects. CI rejects every remaining finding; licensed integration tests remain necessary before release.
