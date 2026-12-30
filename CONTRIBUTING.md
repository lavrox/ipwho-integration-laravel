# Contributing to ipwho/laravel

Notes for maintainers. To use the package, see the [README](README.md).

## Development

```bash
composer install
vendor/bin/phpunit      # a real Laravel app (Orchestra Testbench) against a stand-in API
```

CI (`.github/workflows/ci.yml`) runs the tests on PHP 8.2 with Laravel 12 and PHP 8.5 with Laravel 13, then installs the package into a new Laravel app and runs `example/routes.php`. It has no API key and makes no calls to api.ipwho.org.

`tests/reply-91.0.0.1.json` is a reply captured from the live API.

## Publishing to Packagist

The repository has to be public. Submit its URL once at packagist.org, then tag a release on `main` (`git tag v0.1.0 && git push origin v0.1.0`). Keep `LookupClient::VERSION` (sent in the `User-Agent`) in step with the tag. Before the first release, delete the "Until the first release" block from the README.

## Layout

`src/LookupClient.php` (cache, pauses, the call) · `src/Ipwho.php` (config and hooks) · `src/Http/Middleware/` · `config/ipwho.php` · `tests/` · `example/routes.php`.
