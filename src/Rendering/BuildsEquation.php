<?php

declare(strict_types=1);

namespace Quoin\Laravel\Rendering;

use Quoin\Exception\InvalidStructure;
use Quoin\Laravel\Tag;
use Phactorial\Math;
use Phactorial\Node\Node as MathNode;

/**
 * The shared build of the equation and math components: a `math` attribute (string or node) or a `tex` attribute (a TeX string),
 * an optional `alt` (what a tagged PDF gives a screen reader for the formula), and no content.
 *
 * @internal Engine detail, not public API. It may change in any release.
 */
trait BuildsEquation
{
    protected function ownAttributes(): array
    {
        return ['math', 'tex', 'alt'];
    }

    protected function build(array $data): object
    {
        $tag = Tag::of($this->tag());
        if (trim($this->text($data)) !== '') {
            throw new InvalidStructure("$tag must not have content; use the math or tex attribute");
        }
        ['own' => $own] = $this->attrs($data);
        $math = $own['math'] ?? null;
        $tex = $own['tex'] ?? null;
        $alt = $this->altOwn($own);
        if ($math !== null && $tex !== null) {
            throw new InvalidStructure("$tag takes either math or tex, not both");
        }
        if ($tex !== null) {
            if (!is_string($tex)) {
                throw new InvalidStructure("$tag needs the tex attribute to be a string of TeX");
            }

            $node = \Quoin\Equation::of(Math::tex($tex));

            return $this->styled($alt === null ? $node : $node->alt($alt), $data);
        }
        if (!is_string($math) && !$math instanceof MathNode) {
            throw new InvalidStructure("$tag requires a math attribute (a string, or a node built with Phactorial\\Math) or a tex attribute (a TeX string)");
        }

        if (is_string($math) && self::isMathml($math)) {
            $math = Math::mathml($math);
        }

        $node = \Quoin\Equation::of($math);

        return $this->styled($alt === null ? $node : $node->alt($alt), $data);
    }
}
