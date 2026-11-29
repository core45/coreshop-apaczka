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
     * No usable answer (connection failure or timeout): safe to retry.
     */
    public static function unreachable(): self
    {
        return new self((string) __('apaczka::messages.errors.unreachable'), 0, true);
    }

    public static function notConfigured(): self
    {
        return new self((string) __('apaczka::messages.errors.not_configured'));
    }
}
