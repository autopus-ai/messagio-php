<?php

declare(strict_types=1);

namespace Msgmcp\Core;

use Msgmcp\ErrorKind;
use Msgmcp\Generated\Defaults;
use Msgmcp\MsgmcpException;

/**
 * The ext-curl exchange: no redirects, http/https only, verified TLS, the answer bounded while
 * it streams in. Every transport failure becomes a sanitized network error with no URL,
 * credential or curl message attached.
 *
 * @internal
 */
final class CurlExchange implements Exchange
{
    public function __construct(
        private readonly float $timeout = Defaults::TIMEOUT_SECONDS,
        private readonly float $connectTimeout = 10.0,
    ) {
    }

    public function send(string $method, string $url, array $headers, ?string $body, int $limit, ?float $timeoutSeconds = null): Response
    {
        $timeout = $timeoutSeconds ?? $this->timeout;
        // Under a millisecond the cast below would be 0, which curl reads as no timeout at all.
        if ($timeout < 0.001) {
            throw new MsgmcpException(ErrorKind::Network);
        }
        $received = '';
        $overflow = false;
        $answer = [];
        $handle = curl_init();
        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => [...$headers, 'Expect:'],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT_MS => (int) (min($this->connectTimeout, $timeout) * 1000),
            CURLOPT_TIMEOUT_MS => (int) ($timeout * 1000),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_NOSIGNAL => true,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$answer): int {
                if (str_starts_with($line, 'HTTP/')) {
                    $answer = [];
                } elseif (($colon = strpos($line, ':')) !== false) {
                    $name = strtolower(trim(substr($line, 0, $colon)));
                    $answer[$name] ??= trim(substr($line, $colon + 1));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$received, &$overflow, $limit): int {
                if (strlen($received) + strlen($chunk) > $limit) {
                    $overflow = true;
                    return 0;
                }
                $received .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $ok = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        if ($overflow) {
            throw MsgmcpException::protocol('response_too_large');
        }
        if ($ok === false || $status === 0) {
            throw new MsgmcpException(ErrorKind::Network);
        }
        return new Response($status, $answer, $received);
    }
}
