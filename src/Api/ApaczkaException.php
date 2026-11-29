<?php

declare(strict_types=1);

namespace Core45\Apaczka\Api;

use RuntimeException;

/**
 * An Apaczka call failed. Never carries request data or the secret.
 */
final class ApaczkaException extends RuntimeException
{
    public const int MAX_MESSAGE_LENGTH = 500;

    public function __construct(string $message, int $code = 0, public readonly bool $transient = false)
    {
        parent::__construct($message, $code);
    }

    /**
     * Apaczka answered, but the body status is not 200. The message is Apaczka's.
     */
    public static function refused(string $message, int $status): self
    {
        return new self(mb_substr($message, 0, self::MAX_MESSAGE_LENGTH), $status);
    }

    /**
     * No usable answer (connection failure or timeout): the outcome is unknown.
     */
    public static function unreachable(): self
    {
        return new self((string) __('apaczka::messages.errors.unreachable'), 0, true);
    }

    /**
     * The request was sent but the answer is a server error (an HTTP 5xx, or a body status of 500
     * or more) or not Apaczka's JSON: the outcome is unknown.
     */
    public static function unknownOutcome(int $status): self
    {
        return new self("Apaczka returned an unusable answer (status {$status}).", $status, true);
    }

    /**
     * True when the request may or may not have been executed (timeout, 5xx, unparseable body).
     * A non-idempotent call such as order_send must then not be treated as refused.
     * False only for a parsed Apaczka error response.
     */
    public function outcomeUnknown(): bool
    {
        return $this->transient;
    }

    public static function notConfigured(): self
    {
        return new self((string) __('apaczka::messages.errors.not_configured'));
    }
}
