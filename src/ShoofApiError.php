<?php

declare(strict_types=1);

namespace ShoofAI;

/**
 * The API answered with an error. $errorCode is the API's error code
 * (https://docs.shoofai.com/api/errors/), and $retryAfter, on a 429, the seconds
 * the API asked to wait.
 */
final class ShoofApiError extends \RuntimeException implements ShoofException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly mixed $details = null,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message, $status);
    }
}
