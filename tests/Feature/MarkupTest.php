<?php

declare(strict_types=1);

use Core45\Apaczka\Pricing\Markup;

it('applies the percent first, rounds up to a whole minor unit, then adds the fixed markup', function (int $gross, string $percent, int $fixed, int $expected): void {
    expect(Markup::apply($gross, $percent, $fixed))->toBe($expected);
})->with([
    'no markup' => [1000, '0', 0, 1000],
    'percent with decimals' => [1000, '10.50', 0, 1105],
    'percent rounded up' => [999, '12.34', 0, 1123],
    'fixed only' => [1000, '0', 250, 1250],
    'minus 100 percent' => [1000, '-100', 0, 0],
    'below minus 100 percent is clamped to 0' => [1000, '-150', 0, 0],
]);
