<?php
declare(strict_types=1);

namespace Zimamoto;

/** Raised when the AI provider fails or returns unusable output. */
final class AiException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $errorCode, public readonly int $status = 502)
    {
        parent::__construct($message);
    }
}
