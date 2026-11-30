<?php

declare(strict_types=1);

namespace Core45\Apaczka\Filament\Concerns;

/**
 * The navigation group shared by the Apaczka panel pages: config('apaczka.filament.navigation_group'),
 * or none.
 */
trait HasApaczkaNavigation
{
    public static function getNavigationGroup(): ?string
    {
        $group = config('apaczka.filament.navigation_group');

        return is_string($group) && $group !== '' ? $group : null;
    }
}
