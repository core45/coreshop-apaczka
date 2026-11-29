<?php

declare(strict_types=1);

namespace Core45\Apaczka\Tests;

use Core45\Apaczka\ApaczkaServiceProvider;
use Core45\Shipping\Tests\TestCase as ShippingTestCase;

/**
 * The standalone (Testbench) test case. The Coreshop host never loads it: inside the host the
 * same tests run on the host's own Tests\TestCase and real kernel (root tests/Pest.php).
 *
 * Standalone it reuses the Coreshop host fixtures of core45/coreshop-shipping-core (its
 * tests/Fixtures, mapped by autoload-dev): the App\ models, policies, admin panel and host tables.
 */
abstract class TestCase extends ShippingTestCase
{
    protected function packageRoots(): array
    {
        return [...parent::packageRoots(), 'coreshop-apaczka' => dirname(__DIR__)];
    }

    protected function getPackageProviders($app): array
    {
        return [ApaczkaServiceProvider::class, ...parent::getPackageProviders($app)];
    }
}
