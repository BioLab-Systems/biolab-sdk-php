<?php

declare(strict_types=1);

namespace BioLabRun\Sdk\Exception;

/** No answer came within the client's timeout. */
class TimeoutException extends NetworkException
{
}
