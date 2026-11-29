<?php

declare(strict_types=1);

namespace Core45\Apaczka\Tests\Support;

use Illuminate\Support\Facades\Http;

/**
 * Fixtures for the Apaczka tests. Every call is faked; preventStrayRequests() makes an
 * unexpected call fail the test.
 */
final class ApaczkaTesting
{
    public const string SANDBOX_BASE = 'https://panel-sandbox.apaczka.pl/api/v2/';

    public const string APP_ID = 'app_test_123';

    public const string APP_SECRET = 'secret-test-abcdef0123456789';

    public static function configure(bool $credentials = true, bool $sandbox = true): void
    {
        Http::preventStrayRequests();

        config([
            'apaczka.app_id' => $credentials ? self::APP_ID : null,
            'apaczka.app_secret' => $credentials ? self::APP_SECRET : null,
            'apaczka.sandbox' => $sandbox,
            'system-settings' => [],
        ]);
    }

    /**
     * The full URL of an API route in the configured environment.
     */
    public static function url(string $route): string
    {
        $base = config(config('apaczka.sandbox') ? 'apaczka.base_urls.sandbox' : 'apaczka.base_urls.production');

        return $base.ltrim($route, '/');
    }
}
