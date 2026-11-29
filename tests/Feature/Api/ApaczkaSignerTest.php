<?php

declare(strict_types=1);

use Core45\Apaczka\Api\ApaczkaSigner;

it('signs app_id:route:request:expires with HMAC-SHA256', function (): void {
    $expected = hash_hmac('sha256', 'app_123:order_send/:{"order":{"service_id":"21"}}:1764421200', 'secret_xyz');

    expect(ApaczkaSigner::sign('app_123', 'order_send/', '{"order":{"service_id":"21"}}', 1764421200, 'secret_xyz'))
        ->toBe($expected)
        ->toMatch('/^[0-9a-f]{64}$/');
});

it('verifies a push signed as app_id::json:', function (): void {
    $json = '{"order_id":"1"}';
    $signature = hash_hmac('sha256', 'app_123::{"order_id":"1"}:', 'secret_xyz');

    expect(ApaczkaSigner::verifyPush('app_123', $json, $signature, 'secret_xyz'))->toBeTrue()
        ->and(ApaczkaSigner::verifyPush('app_123', '{"order_id":"2"}', $signature, 'secret_xyz'))->toBeFalse()
        ->and(ApaczkaSigner::verifyPush('app_123', $json, $signature, 'other_secret'))->toBeFalse();
});
