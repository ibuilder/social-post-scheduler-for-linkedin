# Contributing

Thanks for taking a look. This document covers getting a working local setup and the standards a change needs to meet.

## Repository layout

```
social-post-scheduler-for-linkedin/   the distributable plugin — nothing dev-only goes in here
docs/                                 GitHub Pages documentation
tests/                                PHPUnit integration suite
composer.json  phpcs.xml  phpunit.xml.dist    dev tooling, root only
```

Keeping tooling at the root is deliberate: the plugin directory is what ships, and Plugin Check flags stray development files (`.dist` extensions and dotfiles among them).

## Local setup

```bash
git clone https://github.com/ibuilder/social-post-scheduler-for-linkedin.git
cd social-post-scheduler-for-linkedin
composer install
```

That installs PHPCS, WordPress Coding Standards, PHPCompatibilityWP, and PHPUnit.

`composer.json` pins `config.platform.php` to **7.4**, the lowest supported version. Composer therefore resolves `composer.lock` as though it were running on 7.4, so the same lock file installs cleanly on every PHP version in the support window rather than only the one it happened to be generated on. Leave that setting alone unless the minimum supported PHP changes — without it, CI fails on the oldest matrix entry.

### A WordPress install to test against

The suite runs against a **real WordPress install**, not mocks. Any install works — point `WPLS_WP_ROOT` at it and make sure the plugin is active there:

```bash
export WPLS_WP_ROOT=/path/to/wordpress
wp plugin activate social-post-scheduler-for-linkedin --path="$WPLS_WP_ROOT"
```

If you have no MySQL to hand, a SQLite sandbox works well:

```bash
wp core download --path=.wp-sandbox
wp plugin install sqlite-database-integration --path=.wp-sandbox
# copy the plugin's db.copy to wp-content/db.php and set the implementation path
wp core install --path=.wp-sandbox --url=http://localhost:8899 \
  --title="Sandbox" --admin_user=admin --admin_password=admin \
  --admin_email=dev@example.test --skip-email
```

`.wp-sandbox/` is git-ignored.

## Before opening a pull request

All three must pass. CI runs them too.

```bash
composer run lint     # PHPCS — must be zero errors AND zero warnings
composer run test     # PHPUnit — all tests green
```

Plus Plugin Check, which needs a WordPress install:

```bash
wp plugin install plugin-check --activate --path="$WPLS_WP_ROOT"
wp plugin check social-post-scheduler-for-linkedin \
  --require="$WPLS_WP_ROOT/wp-content/plugins/plugin-check/cli.php" \
  --categories=general,plugin_repo,security,performance,accessibility \
  --include-experimental --path="$WPLS_WP_ROOT"
```

Zero findings is the bar, not "only warnings".

## Coding standards

WordPress Coding Standards, plus `WordPress-Docs` and `WordPress-Extra`, targeting PHP 7.4–8.4. `composer run lint:fix` handles formatting; it will not fix logic.

Two deliberate departures, both configured in `phpcs.xml`:

- **`WordPress.Files.FileName` is disabled.** Classes are namespaced and autoloaded PSR-4 style, which the autoloader depends on.
- **No `declare(strict_types=1)`.** WordPress core APIs are loosely typed and `get_post_meta()` / `get_option()` return `mixed`. Explicit casts are used instead.

### Suppressing a sniff

`phpcs:ignore` needs a real justification after `--`, explaining why the code is correct rather than restating the rule. If you cannot write that sentence, the code probably needs changing instead.

### Things that will fail review

- Raw `$_GET` / `$_POST` without `wp_unslash()` and a sanitiser
- Output that is not escaped at the point of output
- A state-changing action without both a capability check and a nonce
- `heredoc`, `goto`, backticks, `eval`, `error_log`, `ini_set`, or raw cURL — Plugin Check rejects all of them
- Translatable strings whose text domain is not `social-post-scheduler-for-linkedin`

## Tests

Add tests for behaviour, not implementation. LinkedIn is stubbed at the `pre_http_request` layer — the same seam WordPress uses — so everything below it is genuinely exercised.

`tests/TestCase.php` gives you `make_post()` (cleaned up automatically), `stub_http( $status, $body, $headers )`, and `stub_http_error()`.

```php
public function test_rate_limit_schedules_a_retry() {
    $this->stub_http( 429, array(), array( 'retry-after' => '120' ) );
    // ...
}
```

**Bug fixes need a regression test that fails before the fix.** `tests/DiagnosticsTest.php` exists because four defects passed every linter and only surfaced under direct probing — coverage of silent failures is worth more than coverage of the happy path.

## Commits and pull requests

Present-tense, imperative subject lines: `Fix dedupe hash persisting before enqueue succeeds`.

In the PR description, say what changed and **why**. For a bug fix, describe how you reproduced it. If you changed behaviour, say what a user will notice.

## Adding a hook

Public hooks are API. Anything you add needs:

1. A docblock with `@since`, every parameter, and what a filter is expected to return.
2. An entry in `docs/hooks.md` with a working example.
3. Validation of filter output where a bad value could cause a bad request — see how `wpls_linkedin_author` re-validates the URN it gets back.

## Reporting bugs

Include the output of `wp wpls status`, the relevant rows from **LinkedIn → Logs**, and your WordPress and PHP versions. **Redact tokens and your client secret.**

Security issues go through [SECURITY.md](SECURITY.md), not the public tracker.

## License

Contributions are licensed under [GPL-2.0-or-later](LICENSE), matching the project.
