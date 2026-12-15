<?php

declare(strict_types=1);

namespace Msgmcp;

use Msgmcp\Core\Exchange;
use Msgmcp\Core\Params;
use Msgmcp\Core\Part;
use Msgmcp\Core\RetryClock;
use Msgmcp\Core\Runtime;
use Msgmcp\Generated\Defaults;
use Msgmcp\Generated\Model;
use Msgmcp\Generated\MsgmcpApi;
use Msgmcp\Models\Composition;
use Msgmcp\Models\Download;
use Msgmcp\Models\MediaAsset;
use Msgmcp\Models\Message;
use Msgmcp\Models\MessageFilter;
use Msgmcp\Models\MetricsWindow;
use Msgmcp\Models\Page;
use Msgmcp\Models\PageQuery;
use Msgmcp\Models\Preview;
use Msgmcp\Models\Quote;
use Msgmcp\Models\QuoteInput;
use Msgmcp\Models\SuppressionQuery;
use Msgmcp\Models\WalletBalance;
use Msgmcp\Models\WalletEntriesPage;
use Msgmcp\Models\WalletEntriesQuery;
use Msgmcp\Operations\AdProjections;
use Msgmcp\Operations\Projections;
use Msgmcp\Operations\Requests;

/**
 * The original synchronous API-key client, kept for its friendlier inputs and projections.
 * Every method validates its input, then delegates to the generated operation of the same name
 * (Msgmcp\Generated\MsgmcpApi) and projects the answer. Message and media routes go to the P5
 * origin; senders, suppressions, wallet and pricing to the public origin. It retries only the
 * calls the contract marks safe ($maxRetries, default 2; 0 is one attempt) and never follows a
 * redirect: after an ambiguous mutation failure, reconcile with the same persisted idempotency
 * key - a new key can duplicate the effect.
 */
final class MsgmcpClient
{
    private const XLSX = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    private readonly MsgmcpApi $api;

    public function __construct(
        string $publicOrigin,
        string $p5Origin,
        #[\SensitiveParameter] string $apiKey,
        float $timeoutSeconds = Defaults::TIMEOUT_SECONDS,
        float $connectTimeoutSeconds = 10.0,
        ?Exchange $exchange = null,
        int $maxRetries = Runtime::DEFAULT_MAX_RETRIES,
        float $totalTimeout = Runtime::DEFAULT_TOTAL_TIMEOUT,
        ?RetryClock $clock = null,
    ) {
        MsgmcpException::require(strlen($apiKey) <= 249 && preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $apiKey) === 1);
        $this->api = new MsgmcpApi(new Runtime($publicOrigin, $p5Origin, null, $apiKey,
            timeoutSeconds: $timeoutSeconds, connectTimeoutSeconds: $connectTimeoutSeconds, exchange: $exchange,
            maxRetries: $maxRetries, totalTimeout: $totalTimeout, clock: $clock));
    }

    /** The generated operations (every family of the contract) on the same runtime. */
    public function api(): MsgmcpApi
    {
        return $this->api;
    }

    /** POST /v1/messages. The caller persists and reuses idempotencyKey for reconciliation. */
    public function send(Composition $input, string $idempotencyKey): Message
    {
        Params::visible($idempotencyKey, 128);
        $answer = $this->api->messages->send(self::composition($input), $idempotencyKey);
        return AdProjections::accepted(self::plain($answer));
    }

    public function preview(Composition $input): Preview
    {
        return Projections::preview(self::plain($this->api->messages->preview(self::composition($input))));
    }

    public function getMessage(string $messageId): Message
    {
        Params::segment($messageId);
        return Projections::message(self::plain($this->api->messages->getMessage($messageId)));
    }

    public function listMessages(?PageQuery $query = null): Page
    {
        Requests::page($query?->limit, $query?->cursor, 'after_id', 128);
        $page = $this->api->messages->listMessages($query?->cursor, $query?->limit);
        return Projections::page(self::plain($page), 'messages', 'next_after_id', $query?->limit);
    }

    /**
     * GET /v1/messages/search. $sort is 'identifier' (the default, ascending by id) or 'recent'
     * (newest first, whose cursor is the compound "<created_at micros>:<message_id>").
     */
    public function searchMessages(MessageFilter $filter, ?PageQuery $query = null, string $sort = 'identifier'): Page
    {
        $values = Requests::filter($filter);
        MsgmcpException::require($sort === 'identifier' || $sort === 'recent');
        $recent = $sort === 'recent';
        Requests::page($query?->limit, $query?->cursor, 'after_id', $recent ? 256 : 128);
        $page = $this->api->messages->searchMessages($values['from'], $values['to'], afterId: $query?->cursor,
            limit: $query?->limit, sort: $recent ? Model\MessageSearchSort::RECENT : null, status: self::status($values),
            type: self::type($values));
        return Projections::page(self::plain($page), 'messages', 'next_after_id', $query?->limit, $recent);
    }

    /** @return array<string,mixed> */
    public function summarizeMessages(MessageFilter $filter): array
    {
        $values = Requests::filter($filter);
        $summary = $this->api->messages->summarizeMessages($values['from'], $values['to'],
            status: self::status($values), type: self::type($values));
        return Projections::summary(self::plain($summary), $values);
    }

    /**
     * GET /v1/messages/metrics: monthly totals for 1-12 Korean calendar months ending with the
     * month of the window's until instant.
     *
     * @return array<string,mixed>
     */
    public function messageMetrics(MetricsWindow $window): array
    {
        $values = Requests::metrics($window);
        $metrics = $this->api->messages->messageMetrics($values['until'], $window->months,
            isset($values['type']) ? Model\MessageSearchMessageType::from($values['type']) : null);
        return Projections::metrics(self::plain($metrics), $window->months);
    }

    public function exportMessages(MessageFilter $filter): Download
    {
        $values = Requests::filter($filter);
        $bytes = $this->api->messages->exportMessages($values['from'], $values['to'],
            status: self::status($values), type: self::type($values));
        return self::download($bytes, 'message-results.xlsx');
    }

    /** POST /v1/media: one JPEG of at most 200,000 bytes, sent as multipart/form-data. */
    public function createMedia(string $jpeg, string $idempotencyKey): MediaAsset
    {
        Params::visible($idempotencyKey, 128);
        MsgmcpException::require($jpeg !== '' && strlen($jpeg) <= 200000);
        $answer = $this->api->messages->createMedia([new Part('media', 'image/jpeg', $jpeg)], $idempotencyKey);
        return Projections::media(self::plain($answer));
    }

    public function getMedia(string $assetId): MediaAsset
    {
        Params::segment($assetId);
        return Projections::media(self::plain($this->api->messages->getMedia($assetId)));
    }

    public function listSenders(?PageQuery $query = null): Page
    {
        Requests::page($query?->limit, $query?->cursor, 'cursor', 256);
        $page = $this->api->senders->listSenders($query?->cursor, $query?->limit);
        return Projections::page(self::plain($page), 'senders', 'next_cursor', $query?->limit);
    }

    public function listSuppressions(?SuppressionQuery $query = null): Page
    {
        Requests::page($query?->limit, $query?->cursor, 'cursor', 256);
        if ($query?->senderId !== null) {
            Params::visible($query->senderId, 128);
        }
        $page = Projections::page(self::plain($this->api->suppressions->listSuppressions($query?->cursor, $query?->limit, $query?->senderId)),
            'suppressions', 'next_cursor', $query?->limit ?? 50);
        foreach ($page->items as $row) {
            Projections::check($query?->senderId === null || ($row['sender_id'] ?? null) === $query->senderId);
        }
        return $page;
    }

    public function getWalletBalance(): WalletBalance
    {
        return Projections::wallet(self::plain($this->api->billing->getWalletBalance()));
    }

    /**
     * One ledger page sorted by $sort ("created_at" or null) in $order ("asc", "desc" or null for newest
     * first). A cursor only continues the sort and order it was made for.
     */
    public function listWalletEntries(?WalletEntriesQuery $query = null, ?string $sort = null, ?string $order = null): WalletEntriesPage
    {
        Requests::walletEntries($query?->limit, $query?->cursor);
        Requests::walletSort($sort, $order);
        $page = $this->api->billing->listWalletEntries($query?->cursor, $query?->limit, $order, $sort);
        return Projections::walletEntries(self::plain($page), $query?->limit);
    }

    public function exportWalletEntries(\DateTimeInterface $from, \DateTimeInterface $until): Download
    {
        $values = Requests::filter(new MessageFilter($from, $until), 'until');
        return self::download($this->api->billing->exportWalletEntries($values['from'], $values['until']), 'wallet-ledger.xlsx');
    }

    /** @return array<string,mixed> */
    public function getCurrentPricing(): array
    {
        return Projections::pricing(self::plain($this->api->billing->getCurrentPricing()));
    }

    /** POST /v1/pricing/quotes: 201 is a fresh quote, 200 a replay of the same idempotency key. */
    public function createQuote(QuoteInput $input, string $idempotencyKey): Quote
    {
        Params::visible($idempotencyKey, 128);
        $body = Model\BillingPublicQuoteRequest::fromJson(json_decode(Requests::quote($input), true));
        $answer = $this->api->billing->createQuote($body, $idempotencyKey);
        return Projections::quote($answer->replayed ? 200 : 201, self::plain($answer), $input);
    }

    public function __debugInfo(): array
    {
        return ['credentials' => 'redacted'];
    }

    private static function composition(Composition $input): Model\MessageComposition
    {
        return Model\MessageComposition::fromJson(json_decode(Requests::composition($input), true));
    }

    /** A generated model as decoded JSON, the shape the projections check. */
    private static function plain(\JsonSerializable $model): array
    {
        return json_decode(json_encode($model, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), true);
    }

    private static function status(array $values): ?Model\MessageSearchStatus
    {
        return isset($values['status']) ? Model\MessageSearchStatus::from($values['status']) : null;
    }

    private static function type(array $values): ?Model\MessageSearchMessageType
    {
        return isset($values['type']) ? Model\MessageSearchMessageType::from($values['type']) : null;
    }

    private static function download(string $bytes, string $filename): Download
    {
        Projections::check(str_starts_with($bytes, "PK\x03\x04"));
        return new Download($bytes, $filename, self::XLSX);
    }
}
