<?php

declare(strict_types=1);

namespace BioLabRun\Sdk;

/**
 * One page of a list. Pass `next` as `after` for the following page.
 *
 * Records are associative arrays exactly as the API sends them, so fields a
 * newer server adds reach you without an SDK update.
 */
final class Page
{
    /**
     * @param list<array<string, mixed>> $data The records on this page.
     * @param string|null                $next Null on the last page.
     * @param string|null                $last For events only: the newest event id, to poll from next time.
     */
    public function __construct(
        public readonly array $data,
        public readonly ?string $next,
        public readonly ?string $last = null,
    ) {
    }
}
