<?php

declare(strict_types=1);

namespace Quoin\Laravel\Components;

use Quoin\Laravel\Rendering\QuoinComponent;

/** @internal Engine detail, not public API. It may change in any release. */
final class H3 extends QuoinComponent
{
    protected function ownAttributes(): array
    {
        return ['align', 'size', 'heading', 'fit-content', 'lines', 'min-text'];
    }

    protected function build(array $data): object
    {
        return $this->textStyled($this->headed($this->inlineText($data)->withPreset('h3'), $data), $data);
    }
}
