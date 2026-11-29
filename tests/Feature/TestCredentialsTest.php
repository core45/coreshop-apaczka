<?php

declare(strict_types=1);

/**
 * phpunit.xml blanks the Apaczka credentials, so a developer's real keys in .env never reach a
 * test (a stray call would hit the real account).
 */
it('runs every test without the Apaczka credentials from .env', function (): void {
    foreach (['apaczka.app_id', 'apaczka.app_secret'] as $key) {
        expect(config($key))->toBeEmpty("{$key} must be empty in tests");
    }
});
