<?php

declare(strict_types=1);

use Core45\Apaczka\Tests\Support\ApaczkaTesting;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;

function apaczkaScheduledEvent(string $command): ?Event
{
    return collect(app(Schedule::class)->events())->first(static fn (Event $event): bool => str_contains((string) $event->command, $command));
}

it('schedules the services, points and refresh commands', function (): void {
    ApaczkaTesting::configure();

    foreach (['apaczka:sync-services' => ['services', 180], 'apaczka:sync-points' => ['points', 180], 'apaczka:refresh-shipments' => ['refresh', 60]] as $command => [$key, $lockMinutes]) {
        $event = apaczkaScheduledEvent($command);

        expect($event)->not->toBeNull()
            ->and($event->expression)->toBe(config('apaczka.schedule.'.$key))
            ->and($event->withoutOverlapping)->toBeTrue()
            ->and($event->expiresAt)->toBe($lockMinutes)
            ->and($event->onOneServer)->toBeTrue()
            ->and($event->filtersPass(app()))->toBeTrue();
    }

    expect(apaczkaScheduledEvent('apaczka:sync-points')->expression)->toBe('40 3 * * *');

    // Nothing runs without credentials.
    ApaczkaTesting::configure(credentials: false);

    expect(apaczkaScheduledEvent('apaczka:refresh-shipments')->filtersPass(app()))->toBeFalse();
});
