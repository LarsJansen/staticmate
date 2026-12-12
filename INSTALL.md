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
(
  umask 022
  git clone https://github.com/LarsJansen/staticmate.git /opt/staticmate
  cd /opt/staticmate
  composer install --no-dev --prefer-dist --no-interaction
)
cd /opt/staticmate
sudo install -d -m 0700 -o staticmate -g staticmate /srv/staticmate-state
sudo install -m 0640 -o root -g staticmate config.example.json /opt/staticmate/config.json
openssl rand -hex 32
sudoedit /opt/staticmate/config.json
```

Run Git and Composer as the checkout owner. The scoped `umask 022` lets
the dedicated PHP-FPM account traverse dependency directories and read PHP
source without write access. Keep the private state and configuration
permissions shown above. Reapply the restricted entrypoint permissions after a
checkout changes that file.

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

Run the [deployment smoke test](#deployment-smoke-test) as the service account
and through the FPM socket after the reload.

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

## Production security hardening

Treat the PHP worker as a separate trust boundary, not merely an authenticated application. On a shared VPS, a fault in one application should not expose the credentials or executable code of another. Prefer a dedicated service or isolated container/VM where practical. The following examples use the generic paths above; adapt them to the actual installation.

### Restrict the PHP-FPM pool

Add these settings to the dedicated StaticMate pool (not the global PHP configuration):

```ini
php_admin_flag[log_errors] = on
php_admin_value[memory_limit] = 128M
php_admin_value[max_execution_time] = 60
request_terminate_timeout = 90s
php_admin_value[open_basedir] = /opt/staticmate:/srv/www/example:/srv/staticmate-state:/tmp:/etc/ssl/certs
```

These are starting limits, not guarantees or universal sizing recommendations. Adjust memory, request duration and worker count for your image sizes, publication workload and available RAM. Include any required private template, custom configuration, CA bundle and upload/temp paths explicitly; resolve symlinks and test the effective paths. Prefer a dedicated private temporary directory where supported. Back up the pool configuration, run `sudo php-fpm8.3 -t`, then `sudo systemctl reload php8.3-fpm`. Restore the backup and reload if legitimate operations fail.

`open_basedir` is defence in depth for PHP filesystem operations, not an operating-system sandbox. It does not replace Unix permissions, process isolation, or network egress controls. Avoid granting the worker access to other applications' secrets even if this PHP restriction is active.

### Audit effective permissions

Run these read-only checks as an administrator; they report paths, not file contents:

```sh
id staticmate
sudo stat -c '%A %U:%G %n' /opt/staticmate/config.json /srv/staticmate-state
sudo -u staticmate find /opt/staticmate -writable -print
sudo -u www-data test ! -r /opt/staticmate/config.json
sudo -u www-data test ! -x /srv/staticmate-state
```

Expect no writable application files **or directories**. The final two commands should succeed (exit status zero). Check the actual Apache account if different. Verify application code and its ancestors cannot be replaced by the worker, and that secrets are readable only by the intended accounts.

For each unrelated application, inspect effective access to its private configuration, credentials, database files and writable paths. For example, using the actual private paths of another local application:

```sh
sudo -u staticmate test ! -r /srv/other-app/.env
sudo -u staticmate find /srv/other-app -writable -print
```

The first check should succeed for an existing secret file; the second should produce no writable paths. Inspect ACLs, group memberships and inaccessible ancestors as appropriate. A filename search alone is not a complete secrets audit. Do not print credentials, blindly change other applications' permissions or treat public HTML as secret.

### Keep executable code outside writable publishing trees

Disable PHP and other executable handlers, SSI, CGI, directory indexes and .htaccess overrides throughout the static tree on both HTTP and HTTPS virtual hosts. Redirect HTTP to HTTPS, including the service endpoint. Verify Apache's effective configuration, inherited handlers and any URL-specific exceptions. See [apache.example.conf](apache.example.conf).

A mixed static/dynamic site needs extra care: preferably keep executable scripts outside the publishing tree and route only explicit endpoints to them. If executable directories must remain inside the site, ensure the worker cannot modify files **or rename or replace any ancestor directory**, including through symlinks. A read-only child directory alone is insufficient when its parent is writable. A separate mount or properly designed filesystem permissions are preferable; on a supported Linux filesystem, an immutable attribute on a dedicated root-owned executable directory can provide additional protection where a writable publishing parent is unavoidable.

For example, only after reviewing the directory and its ownership, and only if it is not a publishing target:

```sh
sudo lsattr -d /srv/www/example/api
sudo chattr +i /srv/www/example/api
sudo lsattr -d /srv/www/example/api
```

This protects the directory entry against removal/replacement and blocks changes to its contents as directory entries; it does not make existing child files immutable or compensate for writable child files or replaceable higher ancestors. Verify all those boundaries separately. Do not apply this recursively or to the entire publishing tree. For authorised maintenance, temporarily remove the attribute with `sudo chattr -i /srv/www/example/api`, perform the update, then restore it and recheck permissions. Record this operational requirement and test backups and restores. If the filesystem does not support immutable attributes, choose a different isolation design.

### Verify after hardening

- Confirm the worker cannot write its application, configuration, executable directories, or unrelated applications, and cannot read unrelated private credentials.
- Confirm private state/configuration are outside web roots and inaccessible over HTTP; confirm unauthenticated MCP requests fail.
- Check Apache and PHP-FPM configuration and service health, HTTP-to-HTTPS redirection, and ordinary website pages.
- On a disposable site, exercise authentication, new and existing article previews, valid and malformed image inputs, publication preparation, independent approval, actual publication and rollback. Test remote downloads separately if enabled.
- Verify limits and logging, and keep rollback copies of configuration outside web roots. Recheck isolation after changes to hosting, paths or executable endpoints.

## Verification before live use

Verify that the public site still works without PHP-FPM, the MCP endpoint rejects unauthenticated requests, source/configuration/state are not served over HTTP, the worker cannot write its own source or other sites, and PHP/SSI/CGI execution is disabled throughout the static document tree. Test a new article, an existing edit, an incorrect password, a stale request and a rollback against a disposable site. Review proxy forwarding, TLS, request limits, resource limits and backups. Do not enable remote image downloads unless required; allow only necessary trusted hostnames and use egress restrictions where practical.

### Deployment smoke test

Run the test as the actual PHP-FPM worker account to catch unreadable
Composer files and directories:

```sh
sudo -u staticmate php8.3 /opt/staticmate/bin/deployment-smoke.php
```

To check the running FPM pool and its effective configuration, run the same
test over its private Unix socket. This example needs `cgi-fcgi` (the
`libfcgi-bin` package on Debian and Ubuntu). Use the socket configured for
your dedicated pool:

```sh
sudo timeout 30s env -i SCRIPT_FILENAME=/opt/staticmate/bin/deployment-smoke.php \
  SCRIPT_NAME=/deployment-smoke.php REQUEST_METHOD=GET STATICMATE_LOCAL_SMOKE=1 \
  /usr/bin/cgi-fcgi -bind -connect /run/php/staticmate.sock </dev/null
```

Both invocations should print `StaticMate Markdown preview smoke test passed.`
The test loads CommonMark and creates a Markdown preview with a standard
HTML template in a disposable site and state directory. The worker needs a
writable, private PHP temporary directory outside the document roots. With
`open_basedir` enabled, include that directory in the pool's allowed paths.
The script lives outside the document
root and uses no installation config, credentials, live drafts, public writes
or approvals.

Stop deployment validation if the CLI test fails, the socket response has a
failure status, or the success message is missing. In scripts, check the
socket response itself, since `cgi-fcgi` can exit successfully after
receiving an HTTP error status. An HTTP `401` from the
unauthenticated MCP endpoint checks routing and authentication. Use the smoke
test to check rendering separately. If the test reports a Composer or CommonMark
load failure, check dependency access under the worker account. Review the exact
package and its parent directories before repairing their permissions. Keep
unrelated application and site permissions in place.

## Upgrades and recovery

1. Pause publishing and other export writes. Back up application code, the
   active configuration, the site and private state together outside all web
   roots. Create backups in a separate process with `umask 077`, a
   `0700` backup directory and `0600` archive files. Preserve ownership,
   modes and ACLs inside the archives so a restore preserves the service
   account's access boundaries. Keep pending journals and publication
   rollback records with private state.
2. Review the changes and test on a disposable site. Fetch and check out the
   reviewed release as the existing Git checkout owner. Keep the live
   configuration and publishing policy. Avoid running Git or Composer with
   `sudo` against a checkout owned by a different account.
3. From the checkout, install the locked dependencies in a scoped subshell
   as the deployer and audit the lock file.

   ```sh
   (umask 022; composer install --no-dev --prefer-dist --no-interaction)
   composer audit --locked
   ```

4. Verify configuration and restore the restricted entrypoint mode if the
   checkout replaced it. Run the smoke test as the service account. Validate
   PHP-FPM and Apache configuration before reloading affected services.
   After reload, run the private FPM socket smoke test, check that the
   unauthenticated MCP URL returns `401`, and spot-check existing pages.

If a publishing transaction was interrupted, retain its journal and rollback
data for recovery. Use the saved state and ownership records when planning a
restore, accounting for any newer approved publications. Readers can observe
intermediate states during a multi-file publication. See [SECURITY.md](SECURITY.md).
