<?php
declare(strict_types=1);

namespace Zimamoto;

/** Application error that maps cleanly to an HTTP JSON response. */
class ApiException extends \RuntimeException
{
    /** @var array<string, list<string>> */
    public array $errors;

    /**
     * @param array<string, list<string>> $errors
     */
    public function __construct(
        public readonly int $status,
        string $message,
        array $errors = [],
        public readonly ?string $errorCode = null,
    ) {
        parent::__construct($message);
        $this->errors = $errors;
    }
}
