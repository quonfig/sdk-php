# Quonfig PHP SDK

The PHP SDK for [Quonfig](https://quonfig.com) feature flags and dynamic config.

**Status:** pre-release. The first release will be `0.1.0`. Design: `project/plans/2026-12-15-sdk-php.md` in the Quonfig monorepo.

## Development

Requires PHP 8.2 or later and Composer.

```bash
composer install
composer test      # PHPUnit
composer phpstan   # PHPStan, level max on src/ and chaos/
composer cs        # php-cs-fixer dry run (composer cs-fix to apply)
```

### Failover chaos

`scripts/run-failover-chaos.sh` runs the shared failover (f01-f04) and
ordering (o01-o05) chaos scenarios from integration-test-data against the
SDK, with sibling checkouts of `integration-test-data` and `api-delivery`,
Go and Docker. The SDK runs in `chaos/app.php`, one long-lived PHP
process with the shipped defaults that emulates a stream of PHP-FPM requests
(it runs the SDK's after-response phase after each one, as FPM's shutdown
would); `chaos/failover-chaos.php` injects the faults through toxiproxy
and reads the host's shared snapshot store and the app's log. f05 (SSE never
fails over) does not apply, since there is no SSE:

```bash
CHAOS_SKIP=f05 ./scripts/run-failover-chaos.sh
```
