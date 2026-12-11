<?php

declare(strict_types=1);

namespace AlexanderPoellmann\LaravelPostPlc\Exceptions;

use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * A tracking request failed. A lookup only reads from Austrian Post, so it can
 * be repeated later.
 *
 * The exception carries Austrian Post's status and error texts, never the
 * credentials or the rest of the response, which can contain personal data.
 * It has no previous exception for the same reason: an HTTP client exception
 * holds the request with its Authorization header. Parameters that hold either
 * are marked sensitive, which keeps them out of the stack trace.
 */
class PostTrackingException extends RuntimeException
{
    /**
     * @param  ?int  $status  the HTTP status, or the response's Code when Austrian Post sent another Code with HTTP 200; null without a response
     * @param  ?string  $description  Austrian Post's Description
     * @param  list<string>  $exceptionList  Austrian Post's ExceptionList
     */
    public function __construct(
        string $message,
        public readonly ?int $status = null,
        public readonly ?string $description = null,
        public readonly array $exceptionList = [],
    ) {
        parent::__construct($message);
    }

    /**
     * Austrian Post responded with an error status.
     *
     * @param  array<array-key, mixed>  $body  the decoded response; empty when it is not JSON
     */
    public static function fromErrorResponse(int $status, #[SensitiveParameter] array $body): self
    {
        $description = $body['Description'] ?? null;
        $description = is_string($description) && trim($description) !== '' ? trim($description) : null;
        $exceptionList = [];

        foreach (is_array($body['ExceptionList'] ?? null) ? $body['ExceptionList'] : [] as $item) {
            if (is_string($item) && trim($item) !== '') {
                $exceptionList[] = trim($item);
            }
        }

        $details = implode(' ', $description === null ? $exceptionList : [$description, ...$exceptionList]);

        return new self(
            sprintf('The tracking request failed with status %d%s', $status, $details === '' ? '.' : ': '.$details),
            $status,
            $description,
            $exceptionList,
        );
    }

    /** No response: a timeout, or no connection. */
    public static function connectionFailed(#[SensitiveParameter] Throwable $cause): self
    {
        // Only the cURL error number: the message of the cause can contain the endpoint's user information.
        $error = preg_match('/cURL error (\d+)/', $cause->getMessage(), $matches) === 1 ? " (cURL error {$matches[1]})" : '';

        return new self("Austrian Post's tracking service did not respond: the connection failed or timed out{$error}.");
    }

    /** @param  string  $reason  what is wrong with the response, without any value from it */
    public static function unreadableResponse(string $reason): self
    {
        return new self("Austrian Post responded to the tracking request, but the response could not be read: {$reason}.", 200);
    }
}
