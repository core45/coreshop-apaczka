<?php

declare(strict_types=1);

namespace Core45\Apaczka\Tracking;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Apaczka push times: Europe/Warsaw wall-clock time without an offset ("Y-m-d\TH:i:s", a space
 * is accepted too). The hour repeated when summer time ends is ambiguous; it always resolves to
 * the earlier (summer time) instant, so the same push always maps to the same moment.
 */
final class WarsawTime
{
    public const string ZONE = 'Europe/Warsaw';

    private const string PATTERN = '/^(\d{4}-\d{2}-\d{2})[T ](\d{2}:\d{2}:\d{2})\z/';

    /**
     * @throws InvalidArgumentException when the value is not a Y-m-d H:i:s time
     */
    public static function parse(string $local): CarbonImmutable
    {
        if (preg_match(self::PATTERN, trim($local), $parts) !== 1) {
            throw new InvalidArgumentException('Not an Apaczka push time.');
        }

        $wallClock = $parts[1].' '.$parts[2];
        $parsed = CarbonImmutable::createFromFormat('Y-m-d H:i:s', $wallClock, self::ZONE);

        if (!$parsed instanceof CarbonImmutable || $parsed->format('Y-m-d H:i:s') !== $wallClock) {
            throw new InvalidArgumentException('Not an Apaczka push time.');
        }

        // PHP resolves a repeated hour to the later (winter time) instant: one hour earlier
        // showing the same wall clock means the summer time instant exists and comes first.
        $earlier = CarbonImmutable::createFromTimestamp($parsed->getTimestamp() - 3600, self::ZONE);

        return ($earlier->format('Y-m-d H:i:s') === $wallClock ? $earlier : $parsed)->utc();
    }
}
