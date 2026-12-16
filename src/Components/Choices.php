<?php

declare(strict_types=1);

namespace Quoin\Laravel\Components;

use Quoin\Laravel\Rendering\NodeRegistry;
use Quoin\Decorator\ChoiceList;
use Quoin\Decorator\ChoiceOption;
use Quoin\Exception\InvalidValue;
use Quoin\Exception\InvalidStructure;
use Quoin\Laravel\Rendering\QuoinComponent;
use Quoin\Laravel\Tag;

/** @internal Engine detail, not public API. It may change in any release. */
final class Choices extends QuoinComponent
{
    /** @return list<string> */
    protected function ownAttributes(): array
    {
        return ['type', 'emphasize-selected', 'selected-text', 'unselected-text', 'variant'];
    }

    protected function build(array $data): object
    {
        ['own' => $own] = $this->attrs($data);
        $where = 'on ' . Tag::of('choices');
        $type = isset($own['type']) ? $this->scalarOwn($own['type'], 'type') : 'checkbox';
        $list = match ($type) {
            'radio' => ChoiceList::radio(),
            'checkbox' => ChoiceList::checkbox(),
            default => throw InvalidValue::for('type', $type)->because('expected one of radio, checkbox')->withContext('type')->within($where),
        };
        $options = [];
        foreach ($this->rawChildren($data, [ChoiceOption::class]) as $child) {
            if (!$child instanceof ChoiceOption) {
                throw new InvalidStructure(Tag::of('choices') . ' can only contain ' . Tag::of('choice') . NodeRegistry::staleHint($child));
            }
            $options[] = $child;
        }
        $list = $list->add(...$options);
        if (array_key_exists('emphasize-selected', $own)) {
            $list = $list->emphasizeSelected($this->boolOwn($own['emphasize-selected'], 'emphasize-selected'));
        }
        $list = $list->stateText(
            isset($own['selected-text']) ? $this->scalarOwn($own['selected-text'], 'selected-text') : self::translated('selected'),
            isset($own['unselected-text']) ? $this->scalarOwn($own['unselected-text'], 'unselected-text') : self::translated('unselected'),
        );

        return $this->styled($list, $data);
    }

    /** The locale's words for a marker state, else (no line in the locale or its fallback) the packaged English. */
    private static function translated(string $key): string
    {
        $line = 'quoin::choices.' . $key;
        $text = app('translator')->has($line) ? __($line) : null;

        return is_string($text) && trim($text) !== '' ? $text : ['selected' => 'selected', 'unselected' => 'not selected'][$key];
    }
}
