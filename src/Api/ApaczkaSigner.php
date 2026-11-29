<?php

declare(strict_types=1);

namespace Core45\Apaczka\Api;

/**
 * Apaczka API v2 request signing and push (webhook) signature verification.
 */
final class ApaczkaSigner
{
    /**
     * HMAC-SHA256 over "app_id:route:request:expires"; request is the exact JSON string sent.
     */
    public static function sign(string $appId, string $route, string $request, int $expires, string $secret): string
    {
        return hash_hmac('sha256', "{$appId}:{$route}:{$request}:{$expires}", $secret);
    }

    /**
     * A push is signed as "app_id::json:" (empty route and expires).
     */
    public static function verifyPush(string $appId, string $json, string $signature, string $secret): bool
    {
        return hash_equals(hash_hmac('sha256', "{$appId}::{$json}:", $secret), $signature);
    }
}
