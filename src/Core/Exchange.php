<?php

declare(strict_types=1);

namespace Msgmcp\Core;

/**
 * One HTTP request/answer exchange. The production implementation is CurlExchange; tests inject
 * a scripted fake so no network is involved. An implementation never follows a redirect, never
 * repeats a request, never asks for a compressed body and stops reading once the answer exceeds $limit
 * bytes (MsgmcpException protocol "response_too_large"). A transport failure is a sanitized
 * MsgmcpException of kind network.
 *
 * @internal
 */
interface Exchange
{
    /**
     * One attempt. $timeoutSeconds, when given, is what the attempt may take: it can be shorter than
     * the client's timeout when a retried call nears its deadline. An exchange that ignores it may
     * run its attempt longer; a new attempt still starts only inside the deadline.
     *
     * @param list<string> $headers "Name: value" lines
     */
    public function send(string $method, string $url, array $headers, ?string $body, int $limit, ?float $timeoutSeconds = null): Response;
}
