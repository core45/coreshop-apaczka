<?php

declare(strict_types=1);

namespace Core45\Apaczka\Support;

/**
 * The path token of the push webhook (/webhooks/apaczka/{token}), derived from APACZKA_APP_SECRET
 * so no extra secret is needed: 40 hex characters of an HMAC, which never reveals the secret.
 * Rotating the secret moves the URL; orders sent before keep pushing to the old one, and the
 * scheduled refresh picks their status up instead.
 */
final class WebhookSecret
{
    private const string CONTEXT = 'coreshop-apaczka-webhook';

    public const int LENGTH = 40;

    /**
     * The token, or '' while no secret is configured (the webhook then answers 404).
     */
    public static function path(): string
    {
        $secret = config('apaczka.app_secret');

        if (!is_string($secret) || trim($secret) === '') {
            return '';
        }

        return substr(hash_hmac('sha256', self::CONTEXT, $secret), 0, self::LENGTH);
    }
}
