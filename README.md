# StaticMate

[![CI](https://github.com/LarsJansen/staticmate/actions/workflows/test.yml/badge.svg?branch=main)](https://github.com/LarsJansen/staticmate/actions/workflows/test.yml) [![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?style=flat-square&logo=php&logoColor=white)](https://www.php.net/) [![Licence: GPL-3.0-only](https://img.shields.io/badge/licence-GPL--3.0--only-3DA639?style=flat-square)](LICENSE) [![MCP](https://img.shields.io/badge/protocol-MCP-5267A3?style=flat-square)](docs/MCP.md) [![Self-hosted](https://img.shields.io/badge/deployment-self--hosted-243746?style=flat-square)](INSTALL.md) [![Human approval](https://img.shields.io/badge/publishing-human%20approved-B7791F?style=flat-square)](SECURITY.md)


**A self-hosted PHP publishing backend for people who want a static website and a bit of help from AI.**

## Why I built StaticMate

I recently moved [Old Stack Journal](https://oldstackjournal.com/) away from WordPress. I wanted the entire public site to be static, without having to give up the convenience of a publishing system. I also wanted to be able to work on an article with an AI assistant and get it onto the website without copying and pasting everything into a CMS.

The obvious question was whether I needed a conventional CMS at all. If an AI assistant could inspect the existing website, understand its structure and prepare the files needed to publish an article, what was the point of putting another CMS in between?

That's where StaticMate came from. It's a PHP backend that gives an AI assistant access to a website through the Model Context Protocol (MCP). The assistant can create and edit articles, upload images and prepare changes to related files, but it can't publish those changes without the website owner's approval.

The public website is still just static files. If I turn StaticMate off, the site carries on working.

## Why I'm sharing it

Getting StaticMate working for my own website was the easy part. Making it into something that anyone could install on any website turned out to be a considerably bigger job. I started going down that road and eventually decided that I'd rather share what I've built than spend months turning it into another product.

So that's what this repository is. It's an early developer release of the software behind my publishing workflow, including the optional adapter I use for OSJ. If you've got a static website and you're comfortable with PHP and server configuration, you might find it useful as it is, or as a starting point for something of your own.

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

Before connecting an AI assistant, you configure which directories it can publish into, which existing files it can propose changes to, and where images and private drafts are stored. You can also configure an article template for Markdown. The AI can't change those rules.

A typical publishing session looks something like this:

1. The assistant uses `inspect_site` and `read_file` to understand the website and get the current content hashes of files it needs to work with.
2. It creates a private draft with `create_preview`, or opens an existing article with `edit_article`. It can revise that draft with `update_preview` and stage images along the way. Nothing on the live website has changed at this point.
3. When the article is ready, `request_publication` freezes the exact revision, selected images and related file changes into a short-lived request and returns a browser review link.
4. I open the link, look through the proposed changes and enter my owner password if I'm happy with them. Neither the MCP credential nor the review link is sufficient to publish anything.
5. StaticMate checks that the original files haven't changed, locks the publishing operation, records recovery information and writes the approved changes to the website.

If I need to undo a publication, `request_rollback` prepares a separate review of the reverse operation. That requires another owner approval and won't overwrite files that have subsequently changed.

## What can it do?

- Connect to compatible AI assistants over Streamable HTTP MCP, using a bearer token or optional preconfigured OAuth with PKCE.
- Create articles from HTML or Markdown and edit existing articles using exact patches and supported metadata changes.
- Stage JPEG, PNG and WebP images privately.
- Preview and revise articles without changing the live site.
- Prepare related file changes within the locally configured publishing policy.
- Require independent browser approval for every publication and rollback.
- Track revisions, verify file hashes and recover from interrupted publishing operations.

There's also an [optional OSJ publishing adapter](docs/MCP.md#optional-tag-archives) that understands my site's article templates and archive conventions. It's disabled by default. It's included because it's a useful example of how StaticMate can be adapted to a real website, not because I expect everyone to use my site's structure.

## Getting it running

I've kept the stack fairly familiar: PHP 8.3 or later, Apache, PHP-FPM and Composer on Linux, with DOM/XML and mbstring. You'll need GD for image processing and cURL for remote image downloads.

You'll also need HTTPS, a dedicated low-privilege PHP-FPM account and a local filesystem that supports locking, hard links and atomic renames. The website and private state need to be on the same filesystem, but in separate directory trees.

The basic setup is:

1. Clone the repository outside every public document root as the deployment account. Run `(umask 022; composer install --no-dev --prefer-dist --no-interaction)` so PHP-FPM can read the dependencies.
2. Copy [config.example.json](config.example.json) to a private `config.json`, configure your actual paths and HTTPS origins, and generate a random MCP token and a separate owner password hash. Don't commit your real configuration. Set `oauth` to `null` if you're only using bearer token authentication.
3. Create the private state directory, configure a dedicated PHP-FPM pool and adapt the appropriate layout from [apache.example.conf](apache.example.conf). Only the intended entrypoint should be routed to PHP.
4. Use `bin/configure-site.php` locally to establish and validate your site's publishing policy.
5. Run the [deployment smoke test](INSTALL.md#deployment-smoke-test), then test MCP authentication, independent approval, publication and rollback on a disposable site.

I've put the detailed commands in [INSTALL.md](INSTALL.md), including a [production security hardening section](INSTALL.md#production-security-hardening). Please read that before installing it on a live server. The example configuration and permissions need to be adapted to your environment, not blindly copied.

## A word about security

Giving any application write access to a live website deserves a bit of thought, particularly when that application is connected to an AI assistant.

Before sharing StaticMate, I've put it through regression tests, dependency auditing, secret scanning and a targeted security review. I've also hardened the installation at OSJ. That doesn't mean it's been independently penetration tested or that every installation will be secure.

The publishing approval step is important, but so are the server permissions around it. StaticMate shouldn't be able to modify its own code, read another application's private credentials or write executable PHP into your public website. Keep private state and configuration outside the document root, and don't share preview or review links.

The preview is sandboxed, but that doesn't sanitise the HTML you're approving for publication. Read the actual proposed source changes, including scripts. Publishing several files is recoverable, but visitors may see intermediate states while those files are being updated. Keep backups of both the site and private state.

## What it isn't

StaticMate isn't a shell, a general-purpose filesystem editor, a multi-user CMS or a hosting control panel. It won't automatically work out how to publish to every website on the internet. Generic sites need explicit publishing paths and file rules, and more complicated sites may need their own adapter.

There's no browser installer and I'm not promising compatibility with every shared hosting provider. If you're after something you can upload, click through a wizard and forget about, this probably isn't it.

## Documentation

- [Installation and configuration](INSTALL.md)
- [Production security hardening and permission checks](INSTALL.md#production-security-hardening)
- [Architecture and data flow](docs/ARCHITECTURE.md)
- [MCP tools and example workflows](docs/MCP.md)
- [Security model and vulnerability reporting](SECURITY.md)

## Development and contributions

If you want to have a look around the code or make changes, you can run the following on a disposable development environment:

```sh
composer install
composer test
find src public bin tests -name '*.php' -print0 | xargs -0 -n1 php -l
composer audit --locked
```

The tests cover the generic publishing workflow, OAuth, OSJ publishing, existing article editing and rollback. There are also Linux Apache/PHP-FPM integration tests in `tests/apache-smoke.sh`. Those configure Apache and create service accounts, so only run them on an isolated disposable machine. The CI workflow shows the intended test environment.

I'm interested in what other developers make of this. If you find a bug or have a useful improvement, feel free to contribute. Keep changes focused, explain what problem they solve and include reproducible tests, particularly where authentication, filesystem access or publication approval are involved. I can't promise support or a particular response time. If you find a security issue, please report it privately as described in [SECURITY.md](SECURITY.md).

## Licence

StaticMate is released under the [GNU General Public License version 3 only](LICENSE). Runtime dependencies and their licences are recorded in `composer.lock`.
