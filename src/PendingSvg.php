<?php

declare(strict_types=1);

namespace Quoin\Laravel;

use Illuminate\Support\Traits\Macroable;
use Quoin\Export\SvgPages;

/**
 * The document's pages as SVG, for showing them in a browser. The document renders once, when a page is first used.
 *
 * @implements \IteratorAggregate<int, PendingOutput>
 */
final class PendingSvg implements \Countable, \IteratorAggregate
{
    use Macroable;

    private ?SvgPages $pages = null;

    /**
     * @internal Built by the pending document's `svg()`.
     *
     * @param \Closure(): SvgPages $render
     */
    public function __construct(private readonly \Closure $render)
    {
    }

    /**
     * One page, counting from 1: return it from a route, store it, or print it with `{!! $page->toString() !!}`.
     * A page the document doesn't have throws InvalidArgument when it is used.
     */
    public function page(int $number): PendingOutput
    {
        return new PendingOutput(fn (): \Quoin\Export\Output => $this->pages()->page($number), "page-$number", 'svg', 'image/svg+xml');
    }

    public function count(): int
    {
        return count($this->pages());
    }

    /** @return \Generator<int, PendingOutput> */
    public function getIterator(): \Generator
    {
        for ($i = 1, $n = $this->count(); $i <= $n; $i++) {
            yield $this->page($i);
        }
    }

    private function pages(): SvgPages
    {
        return $this->pages ??= ($this->render)();
    }
}
