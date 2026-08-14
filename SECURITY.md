# Security Policy

## Supported versions

| Version | Supported |
|---|---|
| 1.0.x | Yes |

## Reporting a vulnerability

**Please do not open a public issue for a security problem.**

Report it privately through GitHub's [private vulnerability reporting](https://github.com/ibuilder/social-post-scheduler-for-linkedin/security/advisories/new) on this repository.

Please include:

- What the issue is and roughly how severe you think it is
- Steps to reproduce, or a proof of concept
- Affected versions, and your WordPress and PHP versions
- Any mitigation you have found

You can expect an acknowledgement within a few days and an assessment shortly after. If the report is valid, a fix and an advisory follow, and you will be credited unless you prefer otherwise.

## Scope

**In scope** — anything in this repository: credential handling, the OAuth flow, capability and nonce checks, SQL construction, output escaping, and the uninstall routine.

**Out of scope**

- Vulnerabilities in WordPress core, other plugins, or the hosting environment
- Issues requiring an already-compromised administrator account, since that role can install arbitrary code anyway
- LinkedIn's own API or platform — report those to [LinkedIn](https://www.linkedin.com/help/linkedin/ask/dsapi)
- Filesystem read access defeating encryption at rest. This is a documented and inherent limitation: `wp-config.php` holds the key material. See the [security model](https://ibuilder.github.io/social-post-scheduler-for-linkedin/security)

## Known limitations

Documented rather than hidden, so you can judge whether something is a finding or a stated trade-off:

- **The per-post publish lock is atomic only with a persistent object cache.** Without Redis or Memcached it degrades to a read-then-write transient, leaving a narrow race between two workers starting within milliseconds. The stored post URN is the backstop, and Action Scheduler's atomic job claiming closes it properly.
- **Encryption at rest does not defend against filesystem read access or code execution**, as above.
- **The live LinkedIn API has never been exercised.** All tests stub HTTP at the `pre_http_request` layer.

## Hardening for operators

- Define `WPLS_CLIENT_ID` and `WPLS_CLIENT_SECRET` in `wp-config.php` to keep credentials out of the database.
- Define `WPLS_ENCRYPTION_KEY` to decouple secret storage from WordPress salt rotation — and back that value up.
- Keep `wp-config.php` unreadable by the web server.
- Restrict `manage_options` to people who should be able to connect and disconnect the LinkedIn account.
