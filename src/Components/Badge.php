<?php

declare(strict_types=1);

namespace Quoin\Laravel\Components;

use Quoin\Exception\InvalidValue;
use Quoin\Laravel\Rendering\QuoinComponent;
use Quoin\Laravel\Tag;

/** @internal Engine detail, not public API. It may change in any release. */
final class Badge extends QuoinComponent
{
    /** @return list<string> */
    protected function ownAttributes(): array
    {
        return ['tone', 'type', 'variant'];
    }

    protected function build(array $data): object
    {
        ['own' => $own] = $this->attrs($data);
        $badge = \Quoin\Decorator\Badge::make($this->inlineText($data));
        $named = $this->toneOwn($own);
        if ($named !== null) {
            [$key, $tone] = $named;
            try {
                $badge = $badge->tone($tone);
            } catch (\InvalidArgumentException $e) {
                throw InvalidValue::for($key, $tone)->because('expected a tone name')->withContext($key)->within('on ' . Tag::of('badge'));
            }
            $this->requireThemeStyles(['badge.' . $badge->toneName()]);
        }

        return $this->styled($badge, $data);
    }
}
