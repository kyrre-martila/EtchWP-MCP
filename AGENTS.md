# Native authorization and functionality parity

EtchWP MCP is an alternative interface to WordPress and Etch. Treat their installed APIs, REST permissions, registered abilities and runtime behavior as the source of truth. Preserve the effective permissions of the authenticated user, including custom capabilities and per-object WordPress capability mapping. When a direct call skips a native permission or sanitization boundary, prefer the native operation.

Allow native values by default. Discovery, examples and documentation describe what is available. Avoid turning them into allowlists for expressions, metadata, modifiers, attributes, query types, shortcodes or data sources. Etch can access metadata independently of REST registration.

Keep the bridge small. Delete redundant checks and use a native implementation wherever possible. Preserve authentication, lossless serialization, revision conflicts, concurrency controls, destructive-action acknowledgement, recovery and resource limits. Document the technical evidence for any remaining MCP-specific restriction.

Compare same-user native and MCP results for both allowed and denied operations. Use synthetic fixtures and keep licensed source outside this repository. Run the public checks and the licensed integration suite where available.

Verify where a native boundary runs. A route can authorize the collection while its callback calls a low-level API without checking the target object. Keep that object check and test it separately from route access. Verify render-time sanitization after expression resolution and attribute merging before removing an authoring guard.
