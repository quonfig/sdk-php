# Quonfig PHP SDK

The PHP SDK for [Quonfig](https://quonfig.com) feature flags and dynamic config.

**Status:** pre-release. The first release will be `0.1.0`. Design: `project/plans/2026-12-15-sdk-php.md` in the Quonfig monorepo.

## Development

Requires PHP 8.2 or later and Composer.

```bash
composer install
composer test      # PHPUnit
composer phpstan   # PHPStan, level max on src/
composer cs        # php-cs-fixer dry run (composer cs-fix to apply)
```
