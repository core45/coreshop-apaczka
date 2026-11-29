<?php

declare(strict_types=1);

use Core45\Apaczka\Api\ApaczkaClient;
use Core45\Apaczka\Api\ApaczkaException;
use Core45\Apaczka\Api\ApaczkaSigner;
use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function (): void {
    ApaczkaTesting::configure();
});

afterEach(function (): void {
    Carbon::setTestNow();
});

it('posts the signed form fields and signs the exact request string', function (): void {
    Carbon::setTestNow('2026-11-29 12:00:00');
    Http::fake([ApaczkaTesting::url('order_send/') => Http::response(['status' => 200, 'message' => 'Success', 'response' => ['order' => ['id' => 7]]])]);

    $result = (new ApaczkaClient)->orderSend(['service_id' => '21', 'note' => 'zażółć/gęślą']);

    expect($result)->toBe(['order' => ['id' => 7]]);

    Http::assertSent(function (Request $request): bool {
        $data = $request->data();
        $expires = Carbon::now()->addSeconds(300)->getTimestamp();

        return $request->url() === ApaczkaTesting::url('order_send/')
            && $data['app_id'] === ApaczkaTesting::APP_ID
            && $data['request'] === '{"order":{"service_id":"21","note":"zażółć/gęślą"}}'
            && (int) $data['expires'] === $expires
            && $data['signature'] === ApaczkaSigner::sign(ApaczkaTesting::APP_ID, 'order_send/', $data['request'], $expires, ApaczkaTesting::APP_SECRET);
    });
});

it('uses the sandbox or production base URL', function (bool $sandbox, string $base): void {
    ApaczkaTesting::configure(sandbox: $sandbox);
    Http::fake([$base.'service_structure/' => Http::response(['status' => 200, 'response' => ['services' => []]])]);

    expect((new ApaczkaClient)->serviceStructure())->toBe(['services' => []]);

    Http::assertSent(fn (Request $request): bool => $request->url() === $base.'service_structure/');
})->with([
    'sandbox' => [true, 'https://panel-sandbox.apaczka.pl/api/v2/'],
    'production' => [false, 'https://www.apaczka.pl/api/v2/'],
]);

it('throws the Apaczka message when the body status is not 200', function (): void {
    Http::fake([ApaczkaTesting::url('order_send/') => Http::response(['status' => 400, 'message' => 'Błędny kod pocztowy'], 200)]);

    try {
        (new ApaczkaClient)->orderSend(['service_id' => '21']);
        $this->fail('Expected an ApaczkaException.');
    } catch (ApaczkaException $e) {
        expect($e->getMessage())->toBe('Błędny kod pocztowy')
            ->and($e->getCode())->toBe(400)
            ->and($e->transient)->toBeFalse();
    }
});

it('cuts the Apaczka message to 500 characters', function (): void {
    Http::fake([ApaczkaTesting::url('order_send/') => Http::response(['status' => 400, 'message' => str_repeat('a', 900)])]);

    expect(fn () => (new ApaczkaClient)->orderSend([]))->toThrow(ApaczkaException::class);

    try {
        (new ApaczkaClient)->orderSend([]);
    } catch (ApaczkaException $e) {
        expect(mb_strlen($e->getMessage()))->toBe(500);
    }
});

it('marks a connection failure as transient', function (): void {
    Http::fake(fn () => throw new ConnectionException('cURL error 28: timeout'));

    try {
        (new ApaczkaClient)->me();
        $this->fail('Expected an ApaczkaException.');
    } catch (ApaczkaException $e) {
        expect($e->transient)->toBeTrue();
    }
});

it('never puts the secret in an exception or a log line', function (): void {
    Log::spy();
    Http::fake([
        ApaczkaTesting::url('order_send/') => Http::response(['status' => 400, 'message' => 'Bad request']),
        ApaczkaTesting::url('me/') => fn () => throw new ConnectionException('timeout'),
    ]);

    foreach ([fn () => (new ApaczkaClient)->orderSend(['service_id' => '21']), fn () => (new ApaczkaClient)->me()] as $call) {
        try {
            $call();
        } catch (ApaczkaException $e) {
            expect((string) $e)->not->toContain(ApaczkaTesting::APP_SECRET);
        }
    }

    Log::shouldNotHaveReceived('error');
    Log::shouldNotHaveReceived('warning');
});

it('refuses to call without credentials', function (): void {
    ApaczkaTesting::configure(credentials: false);

    expect(ApaczkaClient::isConfigured())->toBeFalse()
        ->and(fn () => (new ApaczkaClient)->me())->toThrow(ApaczkaException::class);

    Http::assertNothingSent();
});

it('decodes the waybill PDF bytes', function (): void {
    Http::fake([ApaczkaTesting::url('waybill/55/') => Http::response(['status' => 200, 'response' => ['waybill' => base64_encode('%PDF-1.4 x')]])]);

    expect((new ApaczkaClient)->waybill('55'))->toBe('%PDF-1.4 x');
});
