# StaticMate

[![CI](https://github.com/LarsJansen/staticmate/actions/workflows/test.yml/badge.svg?branch=main)](https://github.com/LarsJansen/staticmate/actions/workflows/test.yml) [![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/) [![Licence: GPL-3.0-only](https://img.shields.io/badge/licence-GPL--3.0--only-3DA639?style=flat-square)](LICENSE) [![MCP](https://img.shields.io/badge/protocol-MCP-5267A3?style=flat-square)](docs/MCP.md) [![Self-hosted](https://img.shields.io/badge/deployment-self--hosted-243746?style=flat-square)](INSTALL.md) [![Human approval](https://img.shields.io/badge/publishing-human%20approved-B7791F?style=flat-square)](SECURITY.md)

**AI-assisted publishing for an existing static website, without another CMS.**

StaticMate began as a small publishing backend for [Old Stack Journal](https://oldstackjournal.com/). After moving the site from WordPress to ordinary static HTML, I wanted to keep the convenience of publishing with an AI assistant without putting a database, content management system or AI service back in the public request path.

StaticMate is the result. It is a self-hosted PHP service exposing a narrowly scoped Model Context Protocol (MCP) interface. An authenticated AI client can inspect a site, prepare and revise articles, stage images and propose related file changes. The site owner independently reviews and approves the exact changes in a browser. The website itself remains ordinary static files: it continues to serve visitors even when StaticMate is stopped.

This is a developer-oriented source release, not a hosted product, a new site generator or a universal installer.

> **Release status:** early developer release. Regression and security scanning checks have passed for the release candidate, but installations require their own security review and testing. No independent penetration test or guarantee of security is claimed.

## How it works

```text
Existing static site <-- read -- Authenticated MCP client
                                    |
                            draft and staged images
                                    |
                           frozen publication request
                                    |
                       browser review + owner password
                                    |
                         locked filesystem publication
                                    |
                            updated static website
```

1. A local administrator configures the permitted article directory, optional Markdown template, existing files that can be replaced and optional image directory. The AI cannot change that policy.
2. The client uses `inspect_site` and `read_file` to discover the structure and current content hashes.
3. `create_preview` stages a new article; `edit_article` opens an existing article. Neither changes public files. `update_preview` revises the draft; optional images stay private.
4. `request_publication` freezes the exact revision, images and related changes into a short-lived review request.
5. The owner reviews the preview and every proposed change, then enters the independent owner password. The MCP credential and the review link cannot approve publication.
6. StaticMate validates current file hashes, serializes writes using a filesystem lock and records recovery information before changing public files.
7. `request_rollback` proposes the reverse operation. Rollback requires another independent owner approval and rejects files modified since publication.

## What is included

- Streamable HTTP MCP service with static bearer authentication and optional preconfigured public-client OAuth (including PKCE).
- New HTML or Markdown articles; existing-article editing using exact patches and supported metadata changes.
- Private previews, JPEG/PNG/WebP staging and explicit publication/rollback requests.
- Configured file boundaries, content checks, revision hashes, publication journals and recovery logic.
- An optional, deliberately site-specific Old Stack Journal publishing adapter as a real-world example. It is disabled by default and is not a universal theme or archive engine.
- GPL-3.0-only source, locked Composer dependencies and regression tests.

## Requirements and quick start

The reference deployment is PHP 8.3+ on a Linux VPS with Apache, PHP-FPM, Composer, DOM/XML and mbstring. GD is needed for images and cURL for remote image downloads. Use HTTPS, a dedicated low-privilege PHP-FPM account, and a local filesystem with normal locking, hard-link and atomic rename semantics. The site and private state must be on the same filesystem but in separate directory trees.

1. Clone the repository outside every public document root, then run `composer install --no-dev --prefer-dist --no-interaction`.
2. Copy [config.example.json](config.example.json) into private `config.json`. Set actual paths and HTTPS origins, generate a random MCP token and a separate owner password hash. Never commit the real configuration. Set `oauth` to `null` for static-token-only operation.
3. Create a private state directory, configure a dedicated PHP-FPM pool and choose one layout in [apache.example.conf](apache.example.conf). Only the intended public entrypoint should be routed to PHP.
4. Use `bin/configure-site.php` locally to validate and apply the site policy. Configure and test against a disposable site first.
5. Connect an MCP client, verify unauthenticated requests are rejected, and rehearse publication and rollback before allowing writes to a real site.

Read [INSTALL.md](INSTALL.md) for the full manual deployment and verification procedure, including [production security hardening](INSTALL.md#production-security-hardening). It is not safe to copy an example virtual host or permissions blindly onto a production server.

## Documentation

- [Installation and configuration](INSTALL.md)
- [Architecture and data flow](docs/ARCHITECTURE.md)
- [MCP tools and example workflows](docs/MCP.md)
- [Security model and disclosure guidance](SECURITY.md)
- [Production security hardening and permission checks](INSTALL.md#production-security-hardening)

## Scope and limitations

StaticMate is not an arbitrary filesystem editor, a shell, a multi-user CMS, a hosting control panel or a universal WordPress replacement. It does not automatically understand every site's layout. Generic sites must explicitly configure their publishable paths and related files; the OSJ adapter encodes conventions specific to that site. There is no browser installer or promise of shared-hosting compatibility.

The owner must trust and review the proposed HTML, including scripts: the preview sandbox is not a sanitizer for the published website. Preview and review URLs are unlisted capabilities, not suitable for sharing. A multi-file update is recoverable but is not an atomic snapshot for concurrent website readers. Backups of the website and private state are essential.

## Development and contributions

On a disposable development environment:

```sh
composer install
composer test
find src public bin tests -name '*.php' -print0 | xargs -0 -n1 php -l
composer audit --locked
```

The tests cover the generic publishing flow, OAuth, OSJ-specific publication, existing article editing and rollback. Linux Apache/PHP-FPM integration tests are in `tests/apache-smoke.sh`; run them only on an isolated disposable machine because they configure Apache and create service accounts. See the CI workflow for the intended environment.

Contributions should be focused, explain the problem, preserve the independent approval and filesystem boundaries, and include reproducible tests. No support or response-time guarantee is offered. Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).

## Licence

[GNU General Public License version 3 only](LICENSE). Composer records the resolved runtime dependencies and their licences in `composer.lock`.
