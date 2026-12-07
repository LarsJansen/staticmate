# Architecture

StaticMate is a single-site, self-hosted PHP MCP service. Its document root exposes only `public/index.php`; the application, configuration and state remain outside all document roots. The public website does not execute StaticMate when serving ordinary pages.

| Component | Responsibility |
| --- | --- |
| `App` / `SecuredTool` | HTTP routing, MCP authentication, tool schemas and OAuth scope enforcement. |
| `OAuthConfig`, `OAuthServer`, `OAuthStore` | Optional preconfigured public client, owner login, consent, code exchange, token rotation and revocation. |
| `Site` | Site policy, static file reads, draft revisions, image staging, frozen requests, transactions and recovery. |
| `ApprovalServer`, `ApprovalStore` | Independent browser review, password/CSRF checks and request state. |
| `ArticleEditing` | Targeted article and metadata editing. |
| `ImageDownloader`, `ImageProcessor` | Restricted remote retrieval and image decoding/re-encoding. |
| `OsjPublishing` | Opt-in theme-specific rendering and listing/archive updates for the original site. |

## Authority and data flow

A static bearer has the full MCP tool set; OAuth can restrict tool access to read or read/write scopes. Neither can call the browser approval operation as an MCP tool. Drafts and images live in private state. The service stores a frozen manifest and blobs with hashes when a publication is requested. The approval handler checks an exact Origin, session-bound CSRF token and owner password, then consumes the approval session and executes the request. The site validates hashes and permitted targets under its publication lock, stores recovery information and applies changes. Reversal uses saved before/after data and requires new approval.

This is a recoverable multi-file transaction, not a database transaction or atomic visibility guarantee for visitors. Locking assumes cooperative writers and normal local filesystem semantics. The service account and local administrator are trusted; its OS-level access must not exceed the intended site and private state. Preview links and review links are secret capabilities for viewing content, not authorization to publish.

## Deployment trust boundary

The publishing worker needs only the application, configured static site, private state and necessary runtime resources. Its operating-system permissions must protect unrelated private data, executable code and replaceable ancestors, not just individual files. Pool-specific filesystem restrictions and resource limits are additional controls, not substitutes for OS isolation. See the [production security hardening guide](../INSTALL.md#production-security-hardening) for verification and mixed-site precautions.

## Optional site adapter

The OSJ profile is disabled unless `site_profile` is explicitly set to `osj` in private configuration. It uses site-specific categories, author/theme identity, template markup, archive, feed, sitemap and search-index conventions. It is included as an example rather than a general abstraction. Inspect `src/OsjPublishing.php` and `tests/osj.php`/`tests/editing.php` if adapting it. The optional OSJ CLI rehearsal scripts are intended for operators working with a compatible local export, not generic installation. Never run a staging rehearsal against an unverified production configuration.
