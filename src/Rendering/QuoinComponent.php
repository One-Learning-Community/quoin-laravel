<?php

declare(strict_types=1);

namespace Quoin\Laravel\Rendering;

use Quoin\Value\Length;
use Quoin\Support\Fit;
use Quoin\Laravel\{Tag, ThemeConfig};
use Closure;
use Illuminate\View\Component;
use Illuminate\View\ComponentSlot;
use Quoin\Decorator\Decorator;
use Quoin\Exception\InvalidArgument;
use Quoin\Exception\InvalidValue;
use Quoin\Exception\InvalidVariant;
use Quoin\Exception\InvalidStructure;
use Quoin\Style\Style;
use Quoin\Exception\UnknownAttribute;
use Quoin\Laravel\QuoinManager;
use Quoin\Laravel\Rendering\NodeRegistry;
use Quoin\Laravel\Rendering\{Segments, ThemeScope};
use Quoin\Style\{Theme, ThemeOverride};

/** @internal Engine detail, not public API. It may change in any release. */
abstract class QuoinComponent extends Component
{
    final public function render(): string
    {
        return '';
    }

    final public function resolveView(): Closure
    {
        /** @param array<string, mixed> $data */
        return function (array $data) {
            $scope = app(ThemeScope::class);
            $scope->begin();
            $built = false;
            try {
                $node = $this->build($data);
                $built = true;
                $scope->finish($node, $this->settlesEarlyChecks());

                return app(NodeRegistry::class)->register($node);
            } catch (\Throwable $e) {
                if (!$built) {
                    $scope->abort();
                }
                throw $e;
            } finally {
                if ($this->themePushed) {
                    $this->themePushed = false;
                    app(ThemeScope::class)->pop();
                }
            }
        };
    }

    private bool $themePushed = false;

    /**
     * Blade sets the attributes after resolveView() and before the children render, so this is where a
     * document's or page's `:theme` becomes visible to the early style checks of its children;
     * the closure from resolveView() takes it off again once the children are done.
     *
     * @param array<string, mixed> $attributes
     */
    public function withAttributes(array $attributes)
    {
        parent::withAttributes($attributes);
        $this->themeParsed = false;
        $override = $this->themeOverride();
        if ($override !== null && !$override->isEmpty() && !$this->themePushed) {
            app(ThemeScope::class)->push($override);
            $this->themePushed = true;
        }

        return $this;
    }

    /** Whether this tag decides the early checks left open below it: null no, false it drops those its theme meets, true it fails on the rest. */
    protected function settlesEarlyChecks(): ?bool
    {
        return null;
    }

    private bool $themeParsed = false;
    private ?ThemeOverride $parsedTheme = null;

    /** The tag's own `:theme` override, which applies to its children; only document and page take one. Parsed once per set of attributes. */
    final protected function themeOverride(): ?ThemeOverride
    {
        if (!$this->themeParsed) {
            $this->parsedTheme = $this->settlesEarlyChecks() !== null
                ? $this->parseTheme($this->attrs(['attributes' => $this->attributes])['own']['theme'] ?? null)
                : null;
            $this->themeParsed = true;
        }

        return $this->parsedTheme;
    }

    /**
     * Parses a `:theme` attribute into an override, naming this tag in every error.
     */
    final protected function parseTheme(mixed $value): ?ThemeOverride
    {
        if ($value === null) {
            return null;
        }
        $where = 'on ' . Tag::of($this->tag());
        if (!is_array($value)) {
            throw new InvalidArgument('Invalid theme ' . $where . ': ' . (is_scalar($value) ? var_export($value, true) : get_debug_type($value)) . '; expected an array such as [\'font_size\' => 11]');
        }

        return ThemeConfig::override($value, $where, app(QuoinManager::class)->fontFamilies());
    }

    /**
     * The tone a callout or badge names: `tone`, or `type` as its alias. Giving both is an error.
     *
     * @param array<string, mixed> $own
     * @return array{string, string}|null the attribute used and its value, or null when neither is given
     */
    final protected function toneOwn(array $own): ?array
    {
        if (isset($own['tone']) && isset($own['type'])) {
            throw new InvalidArgument('Use tone or type, not both on ' . Tag::of($this->tag()) . '.');
        }
        $key = isset($own['tone']) ? 'tone' : (isset($own['type']) ? 'type' : null);

        return $key === null ? null : [$key, $this->scalarOwn($own[$key], $key)];
    }

    /** @param array<string, mixed> $data */
    abstract protected function build(array $data): object;

    protected function tag(): string
    {
        $short = substr((string) strrchr('\\' . static::class, '\\'), 1);

        return strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $short));
    }

    /** Whether a string is MathML (`<math…`) or its safeXml form (`«math…`), as the equation and math components accept. */
    protected static function isMathml(string $s): bool
    {
        return preg_match('/^\s*(<|«)([\w-]+:)?math[\s>»:]/iu', $s) === 1;
    }

    /** @return list<string> */
    protected function ownAttributes(): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{own: array<string, mixed>, style: array<string, mixed>}
     */
    protected function attrs(array $data): array
    {
        $bag = $data['attributes'] ?? null;
        $all = $bag instanceof \Illuminate\View\ComponentAttributeBag ? $bag->getAttributes() : [];
        $own = [];
        $style = [];
        foreach ($all as $key => $value) {
            $key = (string) $key;
            // Blade passes bound and echoed values through e() on their way into the bag; undo it,
            // so a URL's "&" reaches a QR code or link as "&", not "&amp;".
            if (is_string($value)) {
                // A literal MathML string keeps its entities (&lt; inside mtext is text), so only other values are decoded.
                // That includes `tex`: a literal "&" (aligned columns) decodes to itself, and a bound one, escaped by Blade, is restored.
                if (!($key === 'math' && self::isMathml($value))) {
                    $value = htmlspecialchars_decode($value, ENT_QUOTES);
                }
                // Pre's compile-time start mark lands in a string attribute that only mentions a pre tag.
                $value = PreMark::unmark($value);
            }
            if ($key === 'style' || in_array($key, $this->ownAttributes(), true)) {
                $own[$key] = $value;
            } else {
                $style[$key] = $value;
            }
        }

        return ['own' => $own, 'style' => $style];
    }

    /** @return array<string, string> user attribute key => style key (container components only) */
    protected function aliases(): array
    {
        return [];
    }

    /**
     * Applies style attributes and a named style (string) or Style object, tagging errors with the tag.
     *
     * @template T of \Quoin\ListNode|\Quoin\ListItem|\Quoin\View|\Quoin\Link|\Quoin\Spacer|\Quoin\Text|\Quoin\PageNumber|\Quoin\Toc|\Quoin\Image|\Quoin\QrCode|\Quoin\Equation|\Quoin\Svg|\Quoin\PdfPage|\Quoin\Table|\Quoin\TableRow|\Quoin\TableCell|\Quoin\Decorator\Decorator
     * @param T $node
     * @param array<string, mixed> $style
     * @return T
     */
    protected function applyStyle(object $node, array $style, mixed $styleName = null): object
    {
        $location = 'on ' . Tag::of($this->tag());
        $aliases = $this->aliases();
        try {
            $plain = [];
            foreach ($style as $key => $value) {
                if (isset($aliases[$key])) {
                    try {
                        $node = $node->attributes([$aliases[$key] => $value]);
                    } catch (InvalidValue $e) {
                        $re = InvalidValue::for($e->kind, $e->input, $e->suggestion)->withContext($key);
                        throw $e->reason !== null ? $re->because($e->reason) : $re;
                    }
                } else {
                    $plain[$key] = $value;
                }
            }
            if ($plain !== []) {
                $node = $node->attributes($plain);
            }
            if (is_string($styleName)) {
                if (str_contains($styleName, '?')) {
                    throw InvalidValue::for('style', $styleName)->because('style names cannot contain "?"')->withContext('style');
                }
                app(ThemeScope::class)->early(static function (Theme $theme) use ($styleName, $location): void {
                    try {
                        $theme->named($styleName);
                    } catch (UnknownAttribute $e) {
                        throw $e->within($location);
                    }
                });
                $node = $node->apply($styleName);
            } elseif ($styleName instanceof Style) {
                $node = $node->apply($styleName);
            } elseif ($styleName !== null) {
                throw InvalidValue::for('style', is_scalar($styleName) ? (string) $styleName : get_debug_type($styleName))->withContext('style');
            }
        } catch (UnknownAttribute | InvalidValue $e) {
            throw $e->within($location);
        }

        return $node;
    }

    /**
     * @template T of \Quoin\ListNode|\Quoin\ListItem|\Quoin\View|\Quoin\Link|\Quoin\Spacer|\Quoin\Text|\Quoin\PageNumber|\Quoin\Toc|\Quoin\Image|\Quoin\QrCode|\Quoin\Equation|\Quoin\Svg|\Quoin\PdfPage|\Quoin\Table|\Quoin\TableRow|\Quoin\TableCell|\Quoin\Decorator\Decorator
     * @param T $node
     * @param array<string, mixed> $data
     * @return T
     */
    protected function styled(object $node, array $data): object
    {
        ['own' => $own, 'style' => $style] = $this->attrs($data);
        if ($node instanceof Decorator && isset($own['variant'])) {
            $node = $this->withVariants($node, $this->scalarOwn($own['variant'], 'variant'));
        }

        return $this->applyStyle($node, $style, $own['style'] ?? null);
    }

    /**
     * The own `fit-content`, alone or with the smallest scale (`fit-content="0.6"`), `min-text`, and on a text `lines`.
     *
     * @param array<string, mixed> $own
     */
    protected function fitOwn(array $own): ?Fit
    {
        $location = 'on ' . Tag::of($this->tag());
        $fit = $own['fit-content'] ?? false; // null counts as off
        if (is_string($fit) && !is_numeric($fit) && preg_match('/\d/', $fit) === 1) {
            throw InvalidValue::for('smallest scale', $fit)->because('expected a number from 0.1 to 1, such as 0.7 for 70%')->withContext('fit-content')->within($location);
        }
        if (!is_numeric($fit) && !$this->boolOwn($fit, 'fit-content')) {
            // Turned off with a value, it turns these off as well.
            foreach (array_key_exists('fit-content', $own) ? [] : ['min-text', 'lines'] as $name) {
                if (isset($own[$name])) {
                    throw new InvalidStructure("$name $location only works with fit-content; add fit-content or remove $name");
                }
            }

            return null;
        }
        $attribute = 'fit-content';
        try {
            $min = is_numeric($fit) ? (float) $fit : 0.7;
            Fit::of($min, null);
            $attribute = 'lines';
            $lines = $own['lines'] ?? 1;
            $lines = is_int($lines) || (is_string($lines) && ctype_digit($lines)) ? (int) $lines : throw InvalidValue::for('number of lines', is_scalar($lines) ? (string) $lines : get_debug_type($lines))->because('expected 1 or more');
            Fit::of($min, null, $lines);
            $attribute = 'min-text';
            $size = $own['min-text'] ?? null;

            return Fit::of($min, $size === null || $size instanceof Length ? $size : Length::parse(is_scalar($size) ? (string) $size : ''), $lines);
        } catch (InvalidValue $e) {
            throw $e->withContext($attribute)->within($location);
        }
    }

    /**
     * A box with its own `fit-content`.
     *
     * @param array<string, mixed> $data
     */
    protected function fittedBox(\Quoin\View $box, array $data): \Quoin\View
    {
        $fit = $this->fitOwn($this->attrs($data)['own']);

        return $fit === null ? $box : $box->fitContent($fit->min, $fit->minText);
    }

    /**
     * Applies the own `heading` attribute: the level a tagged PDF and the outline use, whatever the preset looks like;
     * and `fit-content`.
     *
     * @param array<string, mixed> $data
     */
    protected function headed(\Quoin\Text $text, array $data): \Quoin\Text
    {
        $own = $this->attrs($data)['own'];

        $fit = $this->fitOwn($own);
        $text = $fit === null ? $text : $text->fitContent($fit->min, $fit->lines, $fit->minText);

        return isset($own['heading']) ? $text->asHeading($this->headingOwn($own['heading'])) : $text;
    }

    /**
     * Like styled(), but maps the own `align` to text-align and `size` to font-size.
     *
     * @template T of \Quoin\Text|\Quoin\PageNumber
     * @param T $node
     * @param array<string, mixed> $data
     * @return T
     */
    protected function textStyled(object $node, array $data): object
    {
        ['own' => $own, 'style' => $style] = $this->attrs($data);
        $mapped = [];
        if (isset($own['align'])) {
            $mapped['text-align'] = $own['align'];
        }
        if (isset($own['size'])) {
            $mapped['font-size'] = $own['size'];
        }

        return $this->applyStyle($node, [...$mapped, ...$style], $own['style'] ?? null);
    }

    /**
     * @param array<string, mixed> $data
     * @return list<\Quoin\Node>
     */
    protected function children(array $data): array
    {
        /** @var list<\Quoin\Node> $nodes */
        $nodes = $this->rawChildren($data, []);

        return $nodes;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<class-string> $allow table-structure classes this parent accepts
     * @return list<object>
     */
    protected function rawChildren(array $data, array $allow): array
    {
        return Segments::nodes(app(NodeRegistry::class)->segments((string) ($data['slot'] ?? '')), $this->tag(), $allow);
    }

    /** @param array<string, mixed> $data */
    protected function text(array $data): string
    {
        return Segments::text(app(NodeRegistry::class)->segments((string) ($data['slot'] ?? '')), $this->tag());
    }

    /** @param array<string, mixed> $data */
    protected function inlineText(array $data): \Quoin\Text
    {
        return Segments::inline(app(NodeRegistry::class)->segments((string) ($data['slot'] ?? '')), $this->tag());
    }

    /**
     * A named slot's content as one inline Text, or null when the slot is absent.
     *
     * @param array<string, mixed> $data
     */
    protected function slotText(array $data, string $name): ?\Quoin\Text
    {
        $slots = $this->namedSlots($data);
        if (!isset($slots[$name])) {
            return null;
        }

        return Segments::inline(app(NodeRegistry::class)->segments($slots[$name]), $this->tag());
    }

    /**
     * The slot named $name, else the own attribute of that name (a string), else null.
     *
     * @param array<string, mixed> $data
     */
    protected function slotOrAttribute(array $data, string $name): \Quoin\Text|string|null
    {
        $slot = $this->slotText($data, $name);
        if ($slot !== null) {
            return $slot;
        }
        $value = $this->attrs($data)['own'][$name] ?? null;

        return $value === null ? null : $this->scalarOwn($value, $name);
    }

    /**
     * For tags that take only their own attributes: any other attribute (or `style`) is an error
     * with a suggestion drawn from the tag's own attribute names.
     *
     * @param array<string, mixed> $data
     */
    protected function rejectStyleAttributes(array $data): void
    {
        ['own' => $own, 'style' => $style] = $this->attrs($data);
        $unknown = array_keys($style);
        if (array_key_exists('style', $own)) {
            $unknown[] = 'style';
        }
        foreach ($unknown as $key) {
            $key = (string) $key;
            $best = null;
            $bestDistance = 3;
            foreach ($this->ownAttributes() as $candidate) {
                $d = levenshtein($key, $candidate);
                if ($d < $bestDistance) {
                    $best = $candidate;
                    $bestDistance = $d;
                }
            }
            throw UnknownAttribute::for($key, $best)->within('on ' . Tag::of($this->tag()));
        }
    }

    /** Parses a `heading` attribute: a level from 1 to 4. */
    protected function headingOwn(mixed $value): int
    {
        $raw = is_int($value) ? (string) $value : trim($this->scalarOwn($value, 'heading'));
        if (preg_match('/^[1-4]$/', $raw) !== 1) {
            throw InvalidValue::for('heading', $raw)->because('expected a heading level from 1 to 4')->withContext('heading')->within('on ' . Tag::of($this->tag()));
        }

        return (int) $raw;
    }

    /**
     * The alt attribute, or null when absent.
     *
     * @param array<string, mixed> $own
     * @throws InvalidStructure when alt is not a string
     */
    protected function altOwn(array $own): ?string
    {
        $alt = $own['alt'] ?? null;
        if ($alt !== null && !is_string($alt)) {
            throw new InvalidStructure(Tag::of($this->tag()) . ' alt must be a string');
        }

        return $alt;
    }

    protected function scalarOwn(mixed $value, string $name): string
    {
        if (!is_scalar($value)) {
            throw InvalidValue::for($name, get_debug_type($value))->withContext($name)->within('on ' . Tag::of($this->tag()));
        }

        return (string) $value;
    }

    /**
     * Applies `variant="..."`, failing early when the theme styles none of the decorator's parts for a variant.
     *
     * @template T of Decorator
     * @param T $decorator
     * @return T
     */
    private function withVariants(Decorator $decorator, string $names): Decorator
    {
        $where = 'on ' . Tag::of($this->tag());
        try {
            $decorator = $decorator->variant($names);
        } catch (InvalidVariant $e) {
            throw new InvalidStructure($e->getMessage() . ' ' . $where . '.');
        } catch (\InvalidArgumentException $e) {
            throw InvalidValue::for('variant', $names)->because('expected lowercase words of a-z, 0-9 and hyphens')->withContext('variant')->within($where);
        }
        $parts = $decorator->partNames();
        $variants = $decorator->variants();
        app(ThemeScope::class)->early(static function (Theme $theme) use ($parts, $variants, $where): void {
            foreach ($variants as $variant) {
                $looked = array_map(static fn (string $part): string => "$part.$variant", $parts);
                foreach ($looked as $name) {
                    try {
                        $theme->named($name);
                        continue 2;
                    } catch (UnknownAttribute) {
                        // try the next part
                    }
                }
                throw new InvalidStructure(sprintf('Variant "%s" %s styles nothing; define one of: %s.', $variant, $where, implode(', ', $looked)));
            }
        });

        return $decorator;
    }

    /**
     * Fails early, tagged with this tag, when a theme style name does not exist.
     *
     * @param list<string> $names
     */
    protected function requireThemeStyles(array $names): void
    {
        $where = 'on ' . Tag::of($this->tag());
        app(ThemeScope::class)->early(static function (Theme $theme) use ($names, $where): void {
            try {
                foreach ($names as $name) {
                    if (str_contains($name, '?')) {
                        throw UnknownAttribute::for($name, null, 'style');
                    }
                    $theme->named($name);
                }
            } catch (UnknownAttribute $e) {
                throw $e->within($where);
            }
        });
    }

    /**
     * Parses a boolean own attribute with the style bool rules (bare attribute, true/false, 1/0).
     */
    protected function boolOwn(mixed $value, string $name): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        try {
            return Style::fromAttributes(['keep-together' => $value])->keepTogether ?? true;
        } catch (InvalidValue $e) {
            $re = InvalidValue::for($e->kind, $e->input, $e->suggestion)->withContext($name);
            throw ($e->reason !== null ? $re->because($e->reason) : $re)->within('on ' . Tag::of($this->tag()));
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    protected function namedSlots(array $data): array
    {
        $out = [];
        foreach ($data as $name => $value) {
            if ($name !== 'slot' && $value instanceof ComponentSlot) {
                $out[(string) $name] = (string) $value;
            }
        }

        return $out;
    }
}
