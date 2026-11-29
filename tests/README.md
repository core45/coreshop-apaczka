# Tests for core45/coreshop-apaczka

The behaviour tests live in `tests/Feature` (helpers in `tests/Support`, namespace
`Core45\Apaczka\Tests\`). Every Apaczka API call is faked with `Http::fake`; every test file calls
`ApaczkaTesting::configure()` in `beforeEach`, which also forbids stray requests.

The same tests run in two places.

## Standalone (in a clean clone of this package)

    composer install
    vendor/bin/pest
    vendor/bin/phpstan analyse

core45/coreshop-shipping-core is a private repository (`repositories` in `composer.json`), so
`composer install` needs SSH access to it (there is no hosted CI; run the checks locally).
`tests/TestCase.php` extends shipping-core's Testbench test case and reuses its Coreshop host
fixtures from `vendor/core45/coreshop-shipping-core/tests`.

## In the Coreshop host

    php artisan test --compact packages/coreshop-apaczka/tests

The host's root `tests/Pest.php`, `phpunit.xml` and `autoload-dev` run the tests on its own
`Tests\TestCase` and real kernel.
