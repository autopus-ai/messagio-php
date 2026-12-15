<?php

declare(strict_types=1);

namespace Msgmcp\Operations;

use Msgmcp\Core\Json;
use Msgmcp\Core\Params;
use Msgmcp\Models\Composition;
use Msgmcp\Models\MessageFilter;
use Msgmcp\Models\MessageType;
use Msgmcp\Models\MetricsWindow;
use Msgmcp\Models\QuoteInput;
use Msgmcp\MsgmcpException;

/**
 * Per-operation input checks and request encoding - the layer a contract generator may replace.
 * Every refusal here is a validation failure raised before any request is issued.
 *
 * @internal
 */
final class Requests
{
    public const STATES = ['accepted', 'dispatching', 'provider_accepted', 'sent', 'delivered', 'failed', 'delivery_unknown'];

    public static function e164(mixed $value): bool
    {
        return is_string($value) && preg_match('/^\+[1-9][0-9]{7,14}$/D', $value) === 1;
    }

    public static function composition(Composition $c): string
    {
        Params::text($c->senderId, 128, true);
        MsgmcpException::require(in_array($c->requestedType, [MessageType::Sms, MessageType::Lms, MessageType::Mms, MessageType::Auto], true));
        MsgmcpException::require(self::e164($c->recipient));
        Params::text($c->body, 2000, true);
        MsgmcpException::require(count($c->variables) <= 16);
        foreach ($c->variables as $name => $value) {
            MsgmcpException::require(is_string($name) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,31}$/D', $name) === 1 && is_string($value));
            Params::text($value, 512, false);
        }
        $map = ['sender_id' => $c->senderId, 'recipient' => $c->recipient];
        if ($c->variables !== []) {
            $map['variables'] = $c->variables;
        }
        $map += ['classification' => $c->classification->value, 'mode' => $c->mode->value,
            'requested_type' => $c->requestedType->value, 'body' => $c->body];
        if ($c->title !== null) {
            Params::text($c->title, 64, false);
            $map['title'] = $c->title;
        }
        if ($c->assetId !== null) {
            Params::visible($c->assetId, 128);
            MsgmcpException::require($c->requestedType === MessageType::Mms || $c->requestedType === MessageType::Auto);
            $map['media'] = [['asset_id' => $c->assetId]];
        } else {
            MsgmcpException::require($c->requestedType !== MessageType::Mms);
        }
        AdProjections::write($c, $map);
        $body = Json::encode($map);
        MsgmcpException::require(strlen($body) <= 16384);
        return $body;
    }

    public static function quote(QuoteInput $input): string
    {
        MsgmcpException::require(in_array($input->productCode, ['message.sms', 'message.lms'], true)
            && $input->quantity >= 1 && $input->quantity <= 1000000);
        return Json::encode(['product_code' => $input->productCode, 'quantity' => $input->quantity]);
    }

    /** @return array<string,string> */
    public static function page(?int $limit, ?string $cursor, string $cursorName, int $cursorMax): array
    {
        $values = [];
        if ($limit !== null) {
            MsgmcpException::require($limit >= 1 && $limit <= 100);
            $values['limit'] = (string) $limit;
        }
        if ($cursor !== null) {
            Params::visible($cursor, $cursorMax);
            $values[$cursorName] = $cursor;
        }
        return $values;
    }

    /** @return array<string,string> */
    public static function walletEntries(?int $limit, ?string $cursor): array
    {
        $values = self::page($limit, null, 'cursor', 512);
        if ($cursor !== null) {
            MsgmcpException::require(self::walletCursor($cursor));
            $values['cursor'] = $cursor;
        }
        return $values;
    }

    /** The ledger cursor is the signed envelope "<payload>.<signature>", both base64url, at most 512 characters. */
    public static function walletCursor(string $cursor): bool
    {
        return strlen($cursor) <= 512 && preg_match('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/D', $cursor) === 1;
    }

    public static function walletSort(?string $sort, ?string $order): void
    {
        MsgmcpException::require(($sort === null || $sort === 'created_at')
            && ($order === null || $order === 'asc' || $order === 'desc'));
    }

    /** @return array<string,string> */
    public static function filter(MessageFilter $filter, string $toName = 'to'): array
    {
        $from = $filter->from->getTimestamp();
        $to = $filter->to->getTimestamp();
        MsgmcpException::require($filter->from < $filter->to && $to - $from <= 31 * 86400);
        $values = ['from' => Params::time($filter->from), $toName => Params::time($filter->to)];
        if ($filter->status !== null) {
            MsgmcpException::require(in_array($filter->status, self::STATES, true));
            $values['status'] = $filter->status;
        }
        if ($filter->type !== null) {
            MsgmcpException::require(in_array($filter->type->value, MessageType::CHANNELS, true));
            $values['type'] = $filter->type->value;
        }
        return $values;
    }

    /** @return array<string,string> */
    public static function metrics(MetricsWindow $window): array
    {
        MsgmcpException::require($window->months >= 1 && $window->months <= 12);
        $values = ['until' => Params::time($window->until), 'months' => (string) $window->months];
        if ($window->type !== null) {
            MsgmcpException::require(in_array($window->type->value, MessageType::CHANNELS, true));
            $values['type'] = $window->type->value;
        }
        return $values;
    }
}
