<?php

declare(strict_types=1);

namespace Quoin\Laravel\Components;

use Quoin\Laravel\Rendering\QuoinComponent;

/** @internal Engine detail, not public API. It may change in any release. */
final class Column extends QuoinComponent
{
    protected function aliases(): array
    {
        return ['align' => 'align-items'];
    }

    protected function ownAttributes(): array
    {
        return ['fit-content', 'min-text'];
    }

    protected function build(array $data): object
    {
        return $this->styled($this->fittedBox(\Quoin\Column::make(...$this->children($data)), $data), $data);
    }
}
