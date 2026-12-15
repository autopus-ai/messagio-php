<?php

declare(strict_types=1);

namespace Msgmcp\Core;

use Msgmcp\Generated\Defaults;
use Msgmcp\MsgmcpException;

/**
 * One bearer-authenticated HTTP exchange for the CRM ingest client, over an Exchange (ext-curl
 * by default). It never follows a redirect, never asks for a compressed body, bounds the answer
 * and turns every transport failure into a sanitized error. Generated operations use Runtime.
 *
 * @internal
 */
final class Transport
{
    /** The one User-Agent of this SDK; the version is written in Runtime only. */
    public const USER_AGENT = Runtime::USER_AGENT;
    public const JSON_LIMIT = 65536;

    private readonly Exchange $exchange;

    public function __construct(
        #[\SensitiveParameter] private readonly string $key,
        float $timeout = Defaults::TIMEOUT_SECONDS,
        float $connectTimeout = 10.0,
        ?Exchange $exchange = null,
    ) {
        $this->exchange = $exchange ?? new CurlExchange($timeout, $connectTimeout);
    }

    /** Validates an explicit origin: https, or http only for a literal loopback host. */
    public static function origin(string $value): string
    {
        $pattern = '~^(https?)://(\[::1\]|[A-Za-z0-9](?:[A-Za-z0-9.-]{0,251}[A-Za-z0-9])?)(?::([0-9]{1,5}))?/?$~D';
        if (preg_match($pattern, $value, $m) !== 1) {
            throw MsgmcpException::validation();
        }
        $port = $m[3] ?? '';
        if ($port !== '' && ((int) $port < 1 || (int) $port > 65535)) {
            throw MsgmcpException::validation();
        }
        $host = strtolower($m[2]);
        if ($m[1] === 'http' && !in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)) {
            throw MsgmcpException::validation();
        }
        return $m[1] . '://' . $m[2] . ($port === '' ? '' : ':' . $port);
    }

    public function rejectCredential(string $text): void
    {
        if ($this->key !== '' && str_contains($text, $this->key)) {
            throw MsgmcpException::protocol();
        }
    }

    public function request(string $url, string $method, ?string $body, ?string $idempotency, ?string $contentType, int $limit): Response
    {
        $headers = ['Accept: application/json', 'Cache-Control: no-store', 'User-Agent: ' . self::USER_AGENT,
            'Authorization: Bearer ' . $this->key];
        if ($idempotency !== null) {
            Params::visible($idempotency, 128);
            $headers[] = 'Idempotency-Key: ' . $idempotency;
        }
        if ($body !== null) {
            $headers[] = 'Content-Type: ' . $contentType;
        }
        $response = $this->exchange->send($method, $url, $headers, $body, $limit);
        $length = $response->header('content-length');
        if (($response->status >= 300 && $response->status < 400) || $response->header('content-encoding') !== null
            || ($length !== null && $length !== (string) strlen($response->body)) || strlen($response->body) > $limit) {
            throw MsgmcpException::protocol();
        }
        return $response;
    }
}
