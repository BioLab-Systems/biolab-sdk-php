<?php

declare(strict_types=1);

namespace BioLabRun\Sdk\Exception;

/** A downloaded file's CRC32C did not match the one statFile gave. */
class ChecksumMismatchException extends BioLabException
{
    /**
     * @param string $expected The CRC32C the API reported, lowercase hexadecimal.
     * @param string $actual   The CRC32C of the bytes received.
     */
    public function __construct(public readonly string $expected, public readonly string $actual)
    {
        parent::__construct("CRC32C mismatch: expected {$expected}, got {$actual}");
    }
}
