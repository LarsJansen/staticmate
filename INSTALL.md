# Installation and configuration

This reference procedure targets a disposable Linux VPS first. Review every path and permission before adapting it to a real site. Keep the service account unable to modify application code, credentials, server configuration or other sites. Do not use a shared account or make directories world-writable. The paths below are examples, not production settings.

## Requirements

- Ubuntu 24.04 or another system with PHP 8.3+
- PHP CLI, PHP-FPM, DOM/XML, cURL, GD, and Composer. GD and cURL are required only when image uploads are enabled.
- Apache modules `alias`, `dir`, `headers`, `proxy`, `proxy_fcgi`, `setenvif`, and `ssl`
- The public site and private state directory on the same local filesystem, so locks, hard links, and atomic rename have normal filesystem semantics
- A valid HTTPS certificate for the service URL

The examples below use `/opt/staticmate` for code, `/srv/www/example` for an existing static site, `/srv/staticmate-state` for private state, and a dedicated `staticmate` PHP-FPM user.

## Install

```sh
sudo apt update
sudo apt install apache2 php8.3-cli php8.3-fpm php8.3-xml php8.3-mbstring php8.3-curl php8.3-gd composer git unzip
sudo adduser --system --group --no-create-home staticmate
sudo install -d -m 0755 -o "$(id -un)" -g "$(id -gn)" /opt/staticmate
git clone https://github.com/LarsJansen/staticmate.git /opt/staticmate
cd /opt/staticmate
composer install --no-dev --prefer-dist --no-interaction
sudo install -d -m 0700 -o staticmate -g staticmate /srv/staticmate-state
sudo install -m 0640 -o root -g staticmate config.example.json /opt/staticmate/config.json
openssl rand -hex 32
sudoedit /opt/staticmate/config.json
```

Put the generated 64-character value in `mcp_token`. Keep `config.json`, `state_dir`, drafts, journals, and backups outside every document root and out of Git. The state directory and site root must be separate directories on the same filesystem.

The PHP-FPM worker needs read access to public files and write access only to directories where StaticMate may create or replace files. For example:

```sh
sudo chgrp staticmate /srv/www/example /srv/www/example/articles /srv/www/example/images
sudo chmod g+rwx /srv/www/example /srv/www/example/articles /srv/www/example/images
sudo -u staticmate test -r /srv/www/example/index.html
sudo -u staticmate test -w /srv/www/example/articles
sudo -u staticmate test -w /srv/www/example/images
```

Create `/etc/php/8.3/fpm/pool.d/staticmate.conf`:

```ini
[staticmate]
user = staticmate
group = staticmate
listen = /run/php/staticmate.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 4
php_admin_flag[display_errors] = off
```

Install [apache.example.conf](apache.example.conf), keeping its common `Directory` block and one of these layouts:

| Layout | `site_url` | `service_url` | `service_path_prefix` | MCP URL |
| --- | --- | --- | --- | --- |
| Dedicated service host | `https://www.example.com` | `https://mate.example.com` | `""` | `https://mate.example.com/mcp` |
| Existing site host | `https://www.example.com` | `https://www.example.com` | `/_staticmate` | `https://www.example.com/_staticmate/mcp` |

For the same-host layout, reserve the prefix exclusively for StaticMate and keep the three matching aliases in the example. Keep the PHP entrypoint readable by the `staticmate` worker but not by Apache's `www-data` user:

```sh
sudo chown root:staticmate /opt/staticmate/public/index.php
sudo chmod 0640 /opt/staticmate/public/index.php
sudo -u staticmate test -r /opt/staticmate/public/index.php
sudo -u www-data test ! -r /opt/staticmate/public/index.php
sudo a2enmod alias dir headers ssl proxy proxy_fcgi setenvif
sudo apache2ctl configtest
sudo systemctl reload php8.3-fpm apache2
```

The Apache example explicitly selects StaticMate's dedicated PHP-FPM socket, remains compatible with mod_php used elsewhere, denies PHP-like files in the static site, and returns 503 if FastCGI is unavailable. Do not remove those fail-closed guards: the entrypoint must never be served as source.

An unauthenticated request to the MCP URL should return `401` and `WWW-Authenticate: Bearer`. The public static site should continue to work independently. Set `STATICMATE_CONFIG` in the PHP-FPM pool only if the private configuration is not `/opt/staticmate/config.json`.

Configure the site policy locally after installing or upgrading. The command preserves every setting you do not mention, validates the proposed paths first, and defaults to a dry run:

```sh
sudo -u staticmate env STATICMATE_CONFIG=/opt/staticmate/config.json \
  php /opt/staticmate/bin/configure-site.php --show
sudo -u staticmate env STATICMATE_CONFIG=/opt/staticmate/config.json \
  php /opt/staticmate/bin/configure-site.php --images-directory images
sudo -u staticmate env STATICMATE_CONFIG=/opt/staticmate/config.json \
  php /opt/staticmate/bin/configure-site.php --images-directory images --apply
```

Use `--article-directory`, `--template-file`, `--add-editable`, and `--remove-editable` for the other policy fields. The final `--apply` is explicit; MCP has no equivalent configuration tool. StaticMate validates an existing images directory but never creates it or broadens its permissions.

## Configuration

[config.example.json](config.example.json) is a complete placeholder configuration. It contains no usable credentials. Replace every angle-bracket placeholder before starting StaticMate:

```json
{
    "site_root": "/srv/www/example",
    "state_dir": "/srv/staticmate-state",
    "site_url": "https://www.example.com",
    "service_url": "https://mate.example.com",
    "service_path_prefix": "",
    "max_file_bytes": 262144,
    "max_replacements": 32,
    "max_publication_bytes": 2097152,
    "max_image_bytes": 5242880,
    "max_image_pixels": 24000000,
    "max_images_per_draft": 16,
    "max_approval_bytes": 33554432,
    "approval_request_ttl": 1800,
    "image_download_hosts": [],
    "mcp_token": "<replace-with-64-random-hex-characters>",
    "owner_password_hash": null,
    "oauth": {
        "client_id": "staticmate-chatgpt",
        "redirect_uris": ["https://chatgpt.com/connector_platform_oauth_redirect"],
        "owner_password_hash": "<replace-with-password_hash-output>",
        "read_scope": "staticmate:read",
        "write_scope": "staticmate:write"
    }
}
```

`site_url` and `service_url` must be HTTPS origins without paths. `service_path_prefix` is empty on a dedicated service host or a reserved path such as `/_staticmate` on the site host. The `mcp_token` must be 32–128 URL-safe characters.

Limits are intentionally bounded:

- `max_file_bytes`: 1–2,097,152 bytes; default 262,144. Raise this for text assets such as static search indexes.
- `max_replacements`: 1–100; default 32.
- `max_publication_bytes`: 1–4,194,304 bytes; default 2,097,152. This counts the article plus both old and new replacement snapshots.
- `max_image_bytes`: 1–20,971,520 bytes; default 5,242,880 per compressed, normalized image.
- `max_image_pixels`: default 24,000,000 decoded pixels; the hard maximum is 80,000,000.
- `max_images_per_draft`: 1–64; default 16.
- `max_approval_bytes`: 1–134,217,728 bytes; default 33,554,432 for the complete frozen text-and-image package.
- `approval_request_ttl`: 60–86,400 seconds; default 1,800.
- `image_download_hosts`: exact ASCII hostnames permitted for untrusted HTTPS file downloads. Leave this empty to disable remote URL downloads (Base64 image staging is independent); never add broad suffixes or IP literals.
- MCP request bodies remain limited to 8 MiB.

The 8 MiB request limit also bounds Base64 uploads below the configured binary maximum after encoding and JSON overhead. File-object downloads can use the full `max_image_bytes` limit.

The publication budget must accommodate approximately twice the total size of replaced files because rollback snapshots are part of the transaction.

### Static bearer authentication only

To disable OAuth, set:

```json
"oauth": null
```

Configure an MCP client to send `Authorization: Bearer <mcp_token>` on every request. A Codex configuration can use an environment variable:

```toml
[mcp_servers.staticmate]
url = "https://www.example.com/_staticmate/mcp"
bearer_token_env_var = "STATICMATE_MCP_TOKEN"
```

Static bearer authentication does not provide an owner login. To enable publication and rollback, generate a password hash with the command in the next section and set it as top-level `owner_password_hash`. If neither that setting nor OAuth's existing owner hash is configured, review pages remain visible but approval fails closed. The MCP token is never accepted as the owner password.

### ChatGPT OAuth

StaticMate supports one preconfigured public OAuth client and does not implement dynamic client registration.

Generate the separate owner-login hash without putting the password in shell history:

```sh
read -rsp 'OAuth owner password: ' STATICMATE_OWNER_PASSWORD; echo
printf %s "$STATICMATE_OWNER_PASSWORD" | php -r '$p=stream_get_contents(STDIN); echo password_hash($p, PASSWORD_DEFAULT), PHP_EOL;'
unset STATICMATE_OWNER_PASSWORD
```

In ChatGPT, add the MCP URL, choose OAuth with a user-defined/public client, use the exact configured `client_id`, no client secret, and token endpoint authentication method `none`. Copy the callback shown by ChatGPT into `redirect_uris` exactly. StaticMate requires HTTPS callbacks without fragments and compares the complete URI case-sensitively; it accepts no wildcard or prefix matches.

Owner login and consent are separate steps. Authorization uses PKCE S256, CSRF tokens, exact resource and redirect validation, short-lived authorization codes, rotating refresh tokens, and filesystem locking. Read-only grants can call only `inspect_site` and `read_file`; all other tools require both read and write scopes. Refresh cannot add scopes. Reuse of a rotated refresh token revokes its grant family.

Browser publication approval reuses `oauth.owner_password_hash` unless a top-level `owner_password_hash` is explicitly configured. The owner must enter that password for every publication and rollback approval; an OAuth login, bearer token, review URL, or chat instruction cannot substitute for it.

To inspect or revoke grants without exposing token values:

```sh
sudo -u staticmate env STATICMATE_CONFIG=/opt/staticmate/config.json php /opt/staticmate/bin/revoke-oauth.php --list
sudo -u staticmate env STATICMATE_CONFIG=/opt/staticmate/config.json php /opt/staticmate/bin/revoke-oauth.php --grant <grant-id>
sudo -u staticmate env STATICMATE_CONFIG=/opt/staticmate/config.json php /opt/staticmate/bin/revoke-oauth.php --all
```

OAuth clients may also use the advertised revocation endpoint. Before disabling OAuth, revoke its grants and then set `oauth` to `null`; do not delete `state_dir/oauth` while PHP-FPM is running.


## Establish the local policy

Create the intended article and image directories before granting permissions. For example, run `bin/configure-site.php` as the dedicated service account with `--article-directory articles --add-editable index.html` (dry run first, then repeat with `--apply`). Add `--template-file /path/to/private/template.html` for Markdown with `{{title}}` and one `{{content}}` placeholder. Only add existing files you actually want the service to be able to replace. Choose an appropriate `--images-directory` for optional image staging. Keep the site's other files read-only to this account wherever possible.

## Verification before live use

Verify that the public site still works without PHP-FPM, the MCP endpoint rejects unauthenticated requests, source/configuration/state are not served over HTTP, the worker cannot write its own source or other sites, and PHP/SSI/CGI execution is disabled throughout the static document tree. Test a new article, an existing edit, an incorrect password, a stale request and a rollback against a disposable site. Review proxy forwarding, TLS, request limits, resource limits and backups. Do not enable remote image downloads unless required; allow only necessary trusted hostnames and use egress restrictions where practical.

## Upgrades and recovery

Back up the site, config and private state together while publishing is stopped. Preserve ownership and permissions, review source and dependency changes, run tests, then install locked dependencies and verify the service. Never overwrite your real config with an example. Preserve the private journal and rollback data if a transaction is interrupted. Avoid external writes during publication; readers may observe intermediate states. See [SECURITY.md](SECURITY.md).
