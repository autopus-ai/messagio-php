<?php

declare(strict_types=1);

namespace Msgmcp\Operations;

use Msgmcp\Models\MediaAsset;
use Msgmcp\Models\Message;
use Msgmcp\Models\MessageType;
use Msgmcp\Models\Mode;
use Msgmcp\Models\Money;
use Msgmcp\Models\Page;
use Msgmcp\Models\Preview;
use Msgmcp\Models\Quote;
use Msgmcp\Models\QuoteInput;
use Msgmcp\Models\WalletBalance;
use Msgmcp\Models\WalletEntriesPage;
use Msgmcp\Models\WalletEntry;
use Msgmcp\MsgmcpException;

/**
 * Projects answers, already decoded and shape-checked by the generated operations, into the
 * hand-written result types. A semantic drift - a total that does not add up, a quote that does
 * not match its request - is a protocol failure rather than a partially trusted value.
 *
 * @internal
 */
final class Projections
{
    private const ID = '/^[!-~]{1,128}$/D';

    public static function check(bool $ok): void
    {
        if (!$ok) {
            throw MsgmcpException::protocol();
        }
    }

    public static function string(array $m, string $key): string
    {
        self::check(isset($m[$key]) && is_string($m[$key]));
        return $m[$key];
    }

    public static function count(array $m, string $key): int
    {
        self::check(isset($m[$key]) && is_int($m[$key]) && $m[$key] >= 0);
        return $m[$key];
    }

    public static function object(mixed $value): array
    {
        self::check(is_array($value) && ($value === [] || !array_is_list($value)));
        return $value;
    }

    public static function type(array $m): MessageType
    {
        $type = self::string($m, 'resolved_type');
        self::check(in_array($type, MessageType::CHANNELS, true));
        return MessageType::from($type);
    }

    public static function message(array $m): Message
    {
        self::check(is_bool($m['replayed'] ?? false));
        $id = self::string($m, 'message_id');
        $state = self::string($m, 'state');
        $mode = self::string($m, 'mode');
        $mask = self::string($m, 'recipient_mask');
        self::check(preg_match(self::ID, $id) === 1 && in_array($state, Requests::STATES, true)
            && in_array($mode, ['NORMAL', 'TEST'], true) && preg_match('/^\*{8}[0-9]{4}$/D', $mask) === 1);
        return new Message($id, $state, $m['replayed'] ?? false, self::type($m), Mode::from($mode),
            self::count($m, 'title_bytes'), self::count($m, 'body_bytes'), self::count($m, 'media_count'), $mask);
    }

    public static function preview(array $m): Preview
    {
        return new Preview(self::type($m), self::string($m, 'title'), self::string($m, 'body'),
            self::count($m, 'title_bytes'), self::count($m, 'body_bytes'), self::count($m, 'media_count'),
            self::string($m, 'composition_digest'), AdProjections::warnings($m), AdProjections::keywords($m),
            AdProjections::advertising($m), AdProjections::price($m));
    }

    public static function media(array $m): MediaAsset
    {
        $id = self::string($m, 'asset_id');
        $size = self::count($m, 'byte_count');
        self::check(preg_match(self::ID, $id) === 1 && $size > 0 && $size <= 200000
            && self::string($m, 'mime_type') === 'image/jpeg');
        return new MediaAsset($id, 'image/jpeg', $size);
    }

    public static function money(mixed $value, bool $signed = false): Money
    {
        $m = self::object($value);
        self::check(($m['currency'] ?? null) === 'KRW' && ($m['scale'] ?? null) === 2
            && is_int($m['amount_minor'] ?? null) && ($signed || $m['amount_minor'] >= 0));
        return new Money('KRW', 2, $m['amount_minor']);
    }

    public static function wallet(array $m): WalletBalance
    {
        self::check(count($m) === 3);
        $posted = self::money($m['posted'] ?? null);
        $held = self::money($m['held'] ?? null);
        $available = self::money($m['available'] ?? null);
        self::check($posted->amountMinor - $held->amountMinor === $available->amountMinor);
        return new WalletBalance($posted, $held, $available);
    }

    /** Binds a quote to its request: product, quantity, exact total and 201-fresh/200-replayed. */
    public static function quote(int $status, array $m, QuoteInput $input): Quote
    {
        self::check(is_bool($m['replayed'] ?? null));
        $id = self::string($m, 'quote_id');
        $unit = self::money($m['unit'] ?? null);
        $total = self::money($m['total'] ?? null);
        $quantity = self::count($m, 'quantity');
        $expected = $unit->amountMinor * $quantity;
        self::check(preg_match(self::ID, $id) === 1 && self::string($m, 'product_code') === $input->productCode
            && $quantity === $input->quantity && $unit->amountMinor > 0 && is_int($expected)
            && $expected === $total->amountMinor
            && (($status === 201 && !$m['replayed']) || ($status === 200 && $m['replayed'])));
        return new Quote($id, $input->productCode, $quantity, $unit, $total, self::string($m, 'expires_at'), $m['replayed']);
    }

    public static function walletEntries(array $m, ?int $limit): WalletEntriesPage
    {
        self::check(is_array($m['entries'] ?? null) && array_is_list($m['entries']) && count($m['entries']) <= ($limit ?? 50));
        $entries = [];
        foreach ($m['entries'] as $row) {
            $row = self::object($row);
            $id = self::string($row, 'entry_id');
            self::check($id !== '');
            $entries[] = new WalletEntry($id, self::money($row['delta'] ?? null, true), self::string($row, 'created_at'));
        }
        $cursor = null;
        if (array_key_exists('next_cursor', $m)) {
            $cursor = self::string($m, 'next_cursor');
            self::check(Requests::walletCursor($cursor));
        }
        return new WalletEntriesPage($entries, $cursor);
    }

    /** A cursor page of `rows`; message pages must name their last row as the next cursor. */
    /** A recent-order message page's cursor is "<created_at micros>:<message_id>" of its last row. */
    public static function page(array $m, string $rows, string $cursorKey, ?int $limit, bool $recent = false): Page
    {
        self::check(is_array($m[$rows] ?? null) && array_is_list($m[$rows]) && count($m[$rows]) <= ($limit ?? 100));
        $items = array_map([self::class, 'object'], $m[$rows]);
        $next = $m[$cursorKey] ?? null;
        self::check($next === null || (is_string($next) && preg_match('/^[!-~]{1,256}$/D', $next) === 1));
        foreach ($items as $item) {
            if ($rows === 'messages') {
                $row = $item;
                unset($row['created_at']);
                self::message($row + ['replayed' => false]);
                self::string($item, 'created_at');
            } else {
                self::check(preg_match(self::ID, $item[$rows === 'senders' ? 'sender_id' : 'suppression_id'] ?? '') === 1);
            }
        }
        if ($rows === 'messages' && $next !== null) {
            self::check($items !== []);
            $last = $items[count($items) - 1];
            $expected = $last['message_id'];
            if ($recent) {
                try {
                    $at = new \DateTimeImmutable($last['created_at']);
                } catch (\Exception) {
                    $at = null;
                }
                self::check($at !== null && (int) $at->format('U') >= 0);
                $expected = $at->format('U') . $at->format('u') . ':' . $expected;
            }
            self::check($next === $expected);
        }
        return new Page($items, $next);
    }

    /** Every declared state is counted and the counts add up to the stated total. */
    public static function counts(array $m): int
    {
        $counts = self::object($m['state_counts'] ?? null);
        $sum = 0;
        foreach (Requests::STATES as $state) {
            $sum += self::count($counts, $state);
        }
        self::check(is_int($sum) && $sum === self::count($m, 'total'));
        return $sum;
    }

    public static function summary(array $m, array $window): array
    {
        self::check(($m['from'] ?? null) === $window['from'] && ($m['to'] ?? null) === $window['to']);
        self::channels($m['channels'] ?? null, self::counts($m));
        return $m;
    }

    public static function metrics(array $m, int $months): array
    {
        self::check(is_string($m['from'] ?? null) && is_string($m['to'] ?? null)
            && is_array($m['months'] ?? null) && array_is_list($m['months']) && count($m['months']) === $months);
        $total = 0;
        $previous = '';
        foreach ($m['months'] as $month) {
            $month = self::object($month);
            $label = self::string($month, 'month');
            self::check(strcmp($label, $previous) > 0);
            $previous = $label;
            $sum = self::counts($month);
            self::channels($month['channels'] ?? null, $sum);
            $total += $sum;
        }
        self::check($total === self::count($m, 'total'));
        return $m;
    }

    private static function channels(mixed $value, int $total): void
    {
        $map = self::object($value);
        $sum = 0;
        foreach ($map as $slice) {
            $slice = self::object($slice);
            $sum += self::counts($slice);
        }
        self::check($sum === $total);
    }

    public static function pricing(array $m): array
    {
        self::check(is_string($m['as_of'] ?? null) && is_array($m['rates'] ?? null)
            && array_is_list($m['rates']) && count($m['rates']) >= 2 && count($m['rates']) <= 3);
        $seen = [];
        foreach ($m['rates'] as $rate) {
            $rate = self::object($rate);
            $code = self::string($rate, 'product_code');
            self::check(in_array($code, ['message.sms', 'message.lms', 'message.mms'], true)
                && !isset($seen[$code]) && in_array($rate['scope'] ?? null, ['GLOBAL', 'WORKSPACE'], true)
                && self::money($rate['unit'] ?? null)->amountMinor > 0);
            $seen[$code] = true;
        }
        self::check(isset($seen['message.sms'], $seen['message.lms']));
        return $m;
    }
}
