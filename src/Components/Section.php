<?php

declare(strict_types=1);

namespace Quoin\Laravel\Components;

use Quoin\Laravel\Rendering\QuoinComponent;

/** @internal Engine detail, not public API. It may change in any release. */
final class Section extends QuoinComponent
{
    /** @return list<string> */
    protected function ownAttributes(): array
    {
        return ['title', 'number', 'rule', 'heading', 'variant'];
    }

    protected function build(array $data): object
    {
        ['own' => $own] = $this->attrs($data);
        $section = \Quoin\Decorator\Section::make(...$this->children($data));
        $title = $this->slotOrAttribute($data, 'title');
        if ($title !== null) {
            $section = $section->title($title);
        }
        if (isset($own['number'])) {
            $number = $own['number'];
            $section = $section->number(is_int($number) ? $number : $this->scalarOwn($number, 'number'));
        }
        if (isset($own['heading'])) {
            $section = $section->heading($this->headingOwn($own['heading']));
        }
        if (isset($own['rule'])) {
            $section = $section->rule($this->boolOwn($own['rule'], 'rule'));
        }

        return $this->styled($section, $data);
    }
}
