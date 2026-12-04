<?php

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\Response;
use RuntimeException;

class PixelforgeException extends RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public static function fromResponse(Response $response): self
    {
        $error = $response->json('error') ?? [];
        $retryAfter = $response->header('Retry-After');

        return new self(
            status: $response->status(),
            errorCode: $error['code'] ?? 'http_'.$response->status(),
            message: $error['message'] ?? 'Unexpected response from Pixelforge.',
            retryAfter: is_numeric($retryAfter) ? (int) $retryAfter : null,
        );
    }

    /** Rate limits, concurrency limits, overloads and server errors are temporary. */
    public function isRetryable(): bool
    {
        if ($this->errorCode === 'daily_limit_exceeded') {
            return false;
        }

        return $this->status === 429 || $this->status >= 500;
    }

    /** What to show the user when we give up on this error. */
    public function userMessage(): string
    {
        return match ($this->errorCode) {
            'content_policy_violation' => 'Pixelforge rejected this prompt under its content policy.',
            'daily_limit_exceeded' => 'Pixelforge\'s daily generation limit has been reached. Please try again after midnight UTC.',
            'invalid_api_key' => 'The image service is misconfigured. Please contact support.',
            default => $this->getMessage(),
        };
    }
}
