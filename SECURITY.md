# Security policy

StaticMate is a single-owner publishing service. Its security relies on correct authentication, explicit local filesystem policy, independent browser approval, restrictive operating-system permissions and a trustworthy host. Source availability is not an access control.

## Deployment boundary

- Keep application code, `config.json`, OAuth state, site policy, drafts, journals and backups outside every document root. Use a dedicated PHP-FPM user with no shell privileges or access to unrelated applications. The worker must not be able to change the application, credentials, web-server configuration or other websites.
- Require HTTPS and use a dedicated service origin wherever practical. Configure a unique random MCP credential and a strong independent owner password. Never include live credentials in a repository, log or command argument. Rotate credentials and revoke OAuth grants if exposed.
- Treat bearer credentials as privileged. OAuth grants may be read-only or read/write; the static token is not read-only. Even a read-only grant can see permitted public text files. Do not store secrets in the site tree.
- Do not share unlisted preview or review URLs. They allow viewing without a login. Restrict access logs and avoid logging query strings, capability URLs, authorization headers or form bodies unnecessarily. The link is not approval authority.
- The preview is sandboxed, but approved HTML is served by the real website and may contain active content. Review complete source, not just the visual preview. Configure Apache to serve the site as static files, with PHP/SSI/CGI execution and overrides disabled. The example Apache entrypoint is intended to fail closed without FastCGI.
- Keep remote image downloads disabled unless needed, with exact trusted hosts and outbound firewall restrictions if available. Set PHP memory/time limits, worker and request-rate limits, and monitor disk use. Re-encoding images reduces risk but does not replace patching the image libraries.
- Use one instance per site tree. Coordinate other writers. Keep the private state directory on the same filesystem as the site, with no shared write access. Back up state and site together and test restoration.

## Additional production isolation

Follow the [production security hardening guide](INSTALL.md#production-security-hardening). Verify effective permissions as the service account, not just ownership or mode bits. In particular, protect executable files and every replaceable ancestor from the publishing worker; prefer keeping executable code outside writable publishing trees. Disable overrides and unintended execution on both HTTP and HTTPS hosts. Restrict PHP filesystem access using a pool-specific `open_basedir` where appropriate, but do not treat it as a sandbox. Use operating-system isolation and least privilege, including read restrictions on unrelated credentials. Resource limits and a private temporary directory are useful additional controls.

Optional Linux immutable directory protection is described in the installation guide for mixed sites; it is not required for a correctly isolated static-only deployment and must be accounted for during maintenance.

## Responsible disclosure

Please do not open a public issue containing a suspected exploit, live credentials, private site details or a proof of concept against a real installation. Contact the maintainer privately through a verified channel and include the affected version, a minimal reproduction using a disposable test site, and the impact. A dedicated reporting address has not been established here. No guaranteed response time is implied.

## Release status

The release candidate has passed automated regression tests, dependency scanning and source/history secret scanning. Its production-derived implementation has also undergone targeted security review and deployment hardening. These checks do not certify other installations or constitute a comprehensive security audit or independent penetration test. Administrators must verify their own deployment boundaries.
