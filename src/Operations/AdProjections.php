<?php

declare(strict_types=1);

namespace Msgmcp\Operations;

use Msgmcp\Core\Params;
use Msgmcp\Models\AdvertisingComposition;
use Msgmcp\Models\Classification;
use Msgmcp\Models\ComplianceWarning;
use Msgmcp\Models\Composition;
use Msgmcp\Models\Deferral;
use Msgmcp\Models\Message;
use Msgmcp\Models\MessagePrice;
use Msgmcp\Models\PriceBefore;
use Msgmcp\MsgmcpException;

/**
 * The advertising members of the preview and send answers, and the advertising request fields.
 *
 * @internal
 */
final class AdProjections
{
    /** The contract's compliance_warning enum in answer order. */
    public const WARNING_CODES = ['ad_prefix_missing', 'ad_optout_missing', 'ad_sender_missing', 'ad_night_window',
        'ad_label_changed_type', 'ad_night_deferred', 'looks_like_advertisement'];
    private const LABEL_FIXES = ['exact', 'leading_space_removed', 'lookalike_replaced', 'inserted'];
    private const SEND_TYPES = ['SMS', 'LMS', 'MMS'];

    /** Writes the advertising request fields; any of them on a TRANSACTIONAL send is refused locally. */
    public static function write(Composition $c, array &$map): void
    {
        $ad = $c->advertising;
        if ($ad === null || ($ad->compose === null && $ad->senderName === null && $ad->nightPolicy === null)) {
            return;
        }
        MsgmcpException::require($c->classification === Classification::Advertisement);
        if ($ad->compose !== null) {
            MsgmcpException::require(in_array($ad->compose, ['auto', 'manual'], true));
            $map['ad_compose'] = $ad->compose;
        }
        if ($ad->senderName !== null) {
            Params::text($ad->senderName, 60, true);
            MsgmcpException::require(self::chars($ad->senderName) <= 20);
            $map['ad_sender_name'] = $ad->senderName;
        }
        if ($ad->nightPolicy !== null) {
            MsgmcpException::require(in_array($ad->nightPolicy, ['defer', 'refuse', 'allow'], true));
            $map['night_policy'] = $ad->nightPolicy;
        }
    }

    /** A send answer: the read projection plus the scheduled state and the advertising members. */
    public static function accepted(array $m): Message
    {
        $state = Projections::string($m, 'state');
        $read = Projections::message($state === 'scheduled' ? ['state' => 'accepted'] + $m : $m);
        $deferred = self::deferral($m);
        Projections::check($deferred === null || $state === 'scheduled');
        return new Message($read->messageId, $state, $read->replayed, $read->resolvedType, $read->mode,
            $read->titleBytes, $read->bodyBytes, $read->mediaCount, $read->recipientMask, $deferred,
            self::warnings($m), self::advertising($m), self::price($m));
    }

    /** @return list<ComplianceWarning> */
    public static function warnings(array $m): array
    {
        if (!array_key_exists('compliance_warnings', $m)) {
            return [];
        }
        $rows = $m['compliance_warnings'];
        Projections::check(is_array($rows) && array_is_list($rows) && $rows !== [] && count($rows) <= count(self::WARNING_CODES));
        $warnings = [];
        foreach ($rows as $row) {
            $row = Projections::object($row);
            $code = Projections::string($row, 'code');
            $severity = Projections::string($row, 'severity');
            Projections::check(in_array($code, self::WARNING_CODES, true) && !isset($warnings[$code])
                && in_array($severity, ['ADVISORY', 'ENFORCED'], true));
            $warnings[$code] = new ComplianceWarning($code, $severity);
        }
        return array_values($warnings);
    }

    /** @return list<string>|null */
    public static function keywords(array $m): ?array
    {
        if (!array_key_exists('ad_keywords', $m)) {
            return null;
        }
        $rows = $m['ad_keywords'];
        Projections::check(is_array($rows) && array_is_list($rows) && $rows !== [] && count($rows) <= 32);
        foreach ($rows as $word) {
            Projections::check(is_string($word) && $word !== '' && self::chars($word) <= 32);
        }
        return $rows;
    }

    public static function advertising(array $m): ?AdvertisingComposition
    {
        if (!array_key_exists('advertising', $m)) {
            return null;
        }
        $a = Projections::object($m['advertising']);
        $compose = self::optional($a, 'compose');
        $name = self::optional($a, 'sender_name');
        $number = self::optional($a, 'opt_out_number');
        $titleFix = Projections::string($a, 'title_label_fix');
        $labelFix = self::optional($a, 'label_fix');
        Projections::check(in_array($compose, [null, 'auto', 'manual'], true)
            && ($labelFix === null || in_array($labelFix, self::LABEL_FIXES, true))
            && ($titleFix === '' || in_array($titleFix, self::LABEL_FIXES, true))
            && ($name === null || ($name !== '' && self::chars($name) <= 20))
            && ($number === null || preg_match('/^080[0-9]{5,10}$/D', $number) === 1)
            && is_int($a['added_bytes'] ?? null));
        return new AdvertisingComposition(self::flag($a, 'applied'), $compose, $name, $number, $titleFix, $labelFix,
            self::flag($a, 'sender_inserted'), self::flag($a, 'footer_appended'), Projections::string($a, 'rendered_prefix'),
            Projections::string($a, 'rendered_suffix'), $a['added_bytes'], self::sendType($a, 'type_before', true),
            self::sendType($a, 'type_after', true));
    }

    public static function price(array $m): ?MessagePrice
    {
        if (!array_key_exists('price', $m)) {
            return null;
        }
        $p = Projections::object($m['price']);
        $before = null;
        if (array_key_exists('before', $p)) {
            $b = Projections::object($p['before']);
            $before = new PriceBefore(self::sendType($b, 'resolved_type', false), self::optionalCount($b, 'unit_minor'));
        }
        return new MessagePrice(self::sendType($p, 'resolved_type', false), self::optionalCount($p, 'unit_minor'),
            self::optionalCount($p, 'cost_minor'), $before);
    }

    /** The night deferral members come together or not at all. */
    public static function deferral(array $m): ?Deferral
    {
        if (!array_key_exists('status', $m) && !array_key_exists('scheduled_at', $m) && !array_key_exists('deferred_from', $m)) {
            return null;
        }
        $status = Projections::string($m, 'status');
        $at = Projections::string($m, 'scheduled_at');
        $from = Projections::string($m, 'deferred_from');
        Projections::check($status === 'SCHEDULED' && self::instant($at) && self::instant($from));
        return new Deferral($status, $at, $from);
    }

    private static function instant(string $value): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?(Z|[+-]\d{2}:\d{2})$/D', $value) === 1;
    }

    private static function optional(array $m, string $key): ?string
    {
        return array_key_exists($key, $m) ? Projections::string($m, $key) : null;
    }

    private static function optionalCount(array $m, string $key): ?int
    {
        return array_key_exists($key, $m) ? Projections::count($m, $key) : null;
    }

    private static function flag(array $m, string $key): bool
    {
        Projections::check(is_bool($m[$key] ?? null));
        return $m[$key];
    }

    private static function sendType(array $m, string $key, bool $optional): ?string
    {
        if ($optional && !array_key_exists($key, $m)) {
            return null;
        }
        $value = Projections::string($m, $key);
        Projections::check(in_array($value, self::SEND_TYPES, true));
        return $value;
    }

    private static function chars(string $value): int
    {
        return (int) preg_match_all('/./su', $value);
    }
}
