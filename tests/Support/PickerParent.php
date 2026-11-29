<?php

declare(strict_types=1);

namespace Core45\Apaczka\Tests\Support;

use Livewire\Component;

/**
 * Test-only host stand-in: mounts the picker once with a static key, like shopping-cart-v2 does,
 * so a change of the parent's public $cod must reach the picker through its reactive prop.
 */
final class PickerParent extends Component
{
    public string $handlerKey = '';

    public bool $cod = false;

    public function render(): string
    {
        return <<<'BLADE'
            <div><livewire:apaczka-point-picker :handler="$handlerKey" :cash-on-delivery="$cod" wire:key="static-picker" /></div>
            BLADE;
    }
}
