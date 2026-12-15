<?php

declare(strict_types=1);

namespace Msgmcp\Core;

use Msgmcp\MsgmcpException;

/**
 * Request body encoding for generated operations: canonical compact JSON (models resolved
 * first; an object with two keys that differ only by case is refused) and multipart/form-data.
 *
 * @internal
 */
final class Body
{
    public static function json(mixed $value): string
    {
        return Json::encode(self::tree($value));
    }

    /**
     * @param list<Part> $parts
     * @return array{0:string,1:string} [content type, body]
     */
    public static function multipart(mixed $parts): array
    {
        MsgmcpException::require(is_array($parts) && $parts !== [] && array_is_list($parts));
        $joined = '';
        foreach ($parts as $part) {
            MsgmcpException::require($part instanceof Part && preg_match('/^[A-Za-z0-9_.-]{1,64}$/D', $part->name) === 1
                && preg_match('~^[a-z]+/[A-Za-z0-9.+-]{1,64}$~D', $part->contentType) === 1 && $part->data !== '');
            $joined .= $part->data;
        }
        do {
            $boundary = 'msgmcp-' . bin2hex(random_bytes(16));
        } while (str_contains($joined, $boundary));
        $body = '';
        foreach ($parts as $part) {
            $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"{$part->name}\"\r\n"
                . "Content-Type: {$part->contentType}\r\n\r\n{$part->data}\r\n";
        }
        return ['multipart/form-data; boundary=' . $boundary, $body . "--$boundary--\r\n"];
    }

    /**
     * The one part of a binary upload (an image) as the raw body with its own content type; its
     * name is not sent.
     *
     * @param list<Part> $parts
     * @return array{0:string,1:string} [content type, body]
     */
    public static function binary(mixed $parts): array
    {
        MsgmcpException::require(is_array($parts) && count($parts) === 1 && array_is_list($parts));
        $part = $parts[0];
        MsgmcpException::require($part instanceof Part
            && preg_match('~^[a-z]+/[A-Za-z0-9.+-]{1,64}(?:; ?[A-Za-z0-9_.-]{1,32}=[A-Za-z0-9_.-]{1,64}){0,4}$~D',
                $part->contentType) === 1 && $part->data !== '');
        return [$part->contentType, $part->data];
    }

    private static function tree(mixed $value): mixed
    {
        if ($value instanceof \JsonSerializable) {
            return self::tree($value->jsonSerialize());
        }
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \stdClass) {
            return (object) self::members(get_object_vars($value));
        }
        if (is_array($value)) {
            return array_is_list($value) ? array_map([self::class, 'tree'], $value) : (object) self::members($value);
        }
        MsgmcpException::require($value === null || is_scalar($value));
        MsgmcpException::require(!is_float($value) || is_finite($value));
        return $value;
    }

    /** @param array<array-key,mixed> $members */
    private static function members(array $members): array
    {
        $seen = [];
        $out = [];
        foreach ($members as $key => $item) {
            $key = (string) $key;
            $folded = strtolower($key);
            MsgmcpException::require(!isset($seen[$folded]));
            $seen[$folded] = true;
            $out[$key] = self::tree($item);
        }
        return $out;
    }
}
