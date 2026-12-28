<?php

declare(strict_types=1);

namespace Galantis;

/**
 * One page of a list: its rows are in `data`. Walk it with `foreach` to read every row from here on; the
 * next page is asked for when you get there.
 *
 * @template TItem
 * @template TMeta of object
 *
 * @implements \IteratorAggregate<int, TItem>
 */
final readonly class Page implements \IteratorAggregate
{
    /**
     * @param  list<TItem>  $data
     * @param  TMeta  $meta
     * @param  \Closure(): (self<TItem, TMeta>|null)  $next
     *
     * @internal The package makes it.
     */
    public function __construct(
        public array $data,
        public object $meta,
        private \Closure $next,
    ) {}

    /** @return \Generator<int, TItem> */
    public function getIterator(): \Generator
    {
        for ($page = $this; $page !== null; $page = ($page->next)()) {
            foreach ($page->data as $item) {
                yield $item;
            }
        }
    }
}
