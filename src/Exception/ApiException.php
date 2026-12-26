<?php

declare(strict_types=1);

namespace BioLabRun\Sdk\Exception;

/** The API answered with a non-2xx status. */
class ApiException extends BioLabException
{
    /**
     * @param int         $status    HTTP status.
     * @param string      $errorCode Machine-readable code, such as `not_found` or `scope_missing`.
     * @param string      $message   A sentence for people.
     * @param string|null $field     The request field the error is about, when there is one.
     * @param string|null $requestId Quote this when asking BioLab.run for help.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?string $field = null,
        public readonly ?string $requestId = null,
    ) {
        // Exception::$code is an int in PHP, so the API's string code lives in errorCode.
        parent::__construct($message, $status);
    }
}
