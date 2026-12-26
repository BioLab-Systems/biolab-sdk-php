<?php

declare(strict_types=1);

namespace BioLabRun\Sdk;

use BioLabRun\Sdk\Exception\BioLabException;

/**
 * One HTTP answer, as the client received it.
 *
 * @internal
 */
final class Response
{
    /**
     * @param int                   $status  HTTP status.
     * @param array<string, string> $headers Header names in lowercase.
     * @param string                $body    The raw body.
     */
    public function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    /** @return array<mixed> The body as JSON, or [] for an empty body. */
    public function json(): array
    {
        if ($this->body === '') {
            return [];
        }
        try {
            $decoded = json_decode($this->body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw new BioLabException("the API answered {$this->status} with a body that is not JSON");
        }
        return is_array($decoded) ? $decoded : [];
    }
}
