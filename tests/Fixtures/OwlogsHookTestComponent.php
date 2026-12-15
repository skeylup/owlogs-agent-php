<?php

declare(strict_types=1);

use Livewire\Component;

class OwlogsHookTestComponent extends Component
{
    public int $count = 0;

    public function increment(int $by = 1): void
    {
        $this->count += $by;
    }

    public function render(): string
    {
        return '<div>{{ $count }}</div>';
    }
}
