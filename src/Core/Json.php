<?php

declare(strict_types=1);

namespace Msgmcp\Core;

use Msgmcp\MsgmcpException;

/**
 * Strict bounded JSON decoding for answers: valid UTF-8 only, no duplicate members, bounded
 * container depth and value count. decode() (the hand-written operations) also refuses
 * fractions; decodeBounded() (generated operations) reads them as floats. Any violation is a
 * protocol failure naming the rule (duplicate_key, depth_exceeded, token_limit, invalid_json).
 * PHP's json_decode keeps the last duplicate silently, so it is not used for answers.
 *
 * @internal
 */
final class Json
{
    private const DEPTH = 65;
    private int $pos = 0;
    private int $tokens = 0;

    private function __construct(
        private readonly string $text,
        private readonly int $maxDepth,
        private readonly int $maxTokens,
        private readonly bool $fractions,
    ) {
    }

    public static function decode(string $text): mixed
    {
        return self::parse($text, self::DEPTH, PHP_INT_MAX, false);
    }

    /** Objects and arrays count one level each; every value counts one token. */
    public static function decodeBounded(string $text, int $maxDepth, int $maxTokens): mixed
    {
        return self::parse($text, $maxDepth, $maxTokens, true);
    }

    private static function parse(string $text, int $maxDepth, int $maxTokens, bool $fractions): mixed
    {
        if (preg_match('//u', $text) !== 1) {
            throw MsgmcpException::protocol('invalid_json');
        }
        $parser = new self($text, $maxDepth, $maxTokens, $fractions);
        $value = $parser->value(0);
        $parser->space();
        if ($parser->pos !== strlen($text)) {
            throw MsgmcpException::protocol('invalid_json');
        }
        return $value;
    }

    /** Compact encoding of request bodies; slashes and Unicode are written as-is. */
    public static function encode(mixed $value): string
    {
        try {
            return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_LINE_TERMINATORS | JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            throw MsgmcpException::validation();
        }
    }

    private function space(): void
    {
        $this->pos += strspn($this->text, " \t\r\n", $this->pos);
    }

    private function value(int $depth): mixed
    {
        if (++$this->tokens > $this->maxTokens) {
            throw MsgmcpException::protocol('token_limit');
        }
        $this->space();
        $c = $this->text[$this->pos] ?? '';
        if (($c === '{' || $c === '[') && $depth + 1 > $this->maxDepth) {
            throw MsgmcpException::protocol('depth_exceeded');
        }
        if ($c === '{') {
            return $this->object($depth);
        }
        if ($c === '[') {
            return $this->list($depth);
        }
        if ($c === '"') {
            return $this->string();
        }
        foreach (['true' => true, 'false' => false, 'null' => null] as $word => $result) {
            if (substr_compare($this->text, $word, $this->pos, strlen($word)) === 0) {
                $this->pos += strlen($word);
                return $result;
            }
        }
        return $this->number();
    }

    private function object(int $depth): array
    {
        $this->pos++;
        $out = [];
        $this->space();
        if (($this->text[$this->pos] ?? '') === '}') {
            $this->pos++;
            return $out;
        }
        while (true) {
            $this->space();
            if (($this->text[$this->pos] ?? '') !== '"') {
                throw MsgmcpException::protocol('invalid_json');
            }
            $key = $this->string();
            if (array_key_exists($key, $out)) {
                throw MsgmcpException::protocol('duplicate_key');
            }
            $this->space();
            $this->expect(':');
            $out[$key] = $this->value($depth + 1);
            $this->space();
            if ($this->next() === '}') {
                return $out;
            }
            $this->pos--;
            $this->expect(',');
        }
    }

    private function list(int $depth): array
    {
        $this->pos++;
        $out = [];
        $this->space();
        if (($this->text[$this->pos] ?? '') === ']') {
            $this->pos++;
            return $out;
        }
        while (true) {
            $out[] = $this->value($depth + 1);
            $this->space();
            if ($this->next() === ']') {
                return $out;
            }
            $this->pos--;
            $this->expect(',');
        }
    }

    private function string(): string
    {
        $this->pos++;
        $out = '';
        while (true) {
            $run = strcspn($this->text, "\"\\" . implode('', array_map('chr', range(0, 31))), $this->pos);
            $out .= substr($this->text, $this->pos, $run);
            $this->pos += $run;
            $c = $this->next();
            if ($c === '"') {
                return $out;
            }
            if ($c !== '\\') {
                throw MsgmcpException::protocol('invalid_json');
            }
            $e = $this->next();
            $simple = ['"' => '"', '\\' => '\\', '/' => '/', 'b' => "\x08", 'f' => "\f", 'n' => "\n", 'r' => "\r", 't' => "\t"];
            if (isset($simple[$e])) {
                $out .= $simple[$e];
                continue;
            }
            if ($e !== 'u') {
                throw MsgmcpException::protocol('invalid_json');
            }
            $out .= $this->unicode();
        }
    }

    private function unicode(): string
    {
        $unit = $this->hex();
        if ($unit >= 0xDC00 && $unit <= 0xDFFF) {
            throw MsgmcpException::protocol('invalid_json');
        }
        if ($unit >= 0xD800 && $unit <= 0xDBFF) {
            if (substr($this->text, $this->pos, 2) !== '\\u') {
                throw MsgmcpException::protocol('invalid_json');
            }
            $this->pos += 2;
            $low = $this->hex();
            if ($low < 0xDC00 || $low > 0xDFFF) {
                throw MsgmcpException::protocol('invalid_json');
            }
            $unit = 0x10000 + (($unit - 0xD800) << 10) + ($low - 0xDC00);
        }
        return self::utf8($unit);
    }

    // Encodes one code point without depending on the mbstring extension.
    private static function utf8(int $cp): string
    {
        if ($cp < 0x80) {
            return chr($cp);
        }
        if ($cp < 0x800) {
            return chr(0xC0 | ($cp >> 6)) . chr(0x80 | ($cp & 0x3F));
        }
        if ($cp < 0x10000) {
            return chr(0xE0 | ($cp >> 12)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
        }
        return chr(0xF0 | ($cp >> 18)) . chr(0x80 | (($cp >> 12) & 0x3F))
            . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
    }

    private function hex(): int
    {
        $digits = substr($this->text, $this->pos, 4);
        if (strlen($digits) !== 4 || !ctype_xdigit($digits)) {
            throw MsgmcpException::protocol('invalid_json');
        }
        $this->pos += 4;
        return (int) hexdec($digits);
    }

    private function number(): int|float
    {
        if (preg_match('/-?(?:0|[1-9][0-9]*)((?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)/A', $this->text, $m, 0, $this->pos) !== 1) {
            throw MsgmcpException::protocol('invalid_json');
        }
        $this->pos += strlen($m[0]);
        if ($m[1] !== '') {
            $value = (float) $m[0];
            if (!$this->fractions || !is_finite($value)) {
                throw MsgmcpException::protocol('invalid_json');
            }
            return $value;
        }
        $value = strlen(ltrim($m[0], '-')) > 19 ? false : filter_var($m[0], FILTER_VALIDATE_INT);
        if ($value === false) {
            throw MsgmcpException::protocol('invalid_json');
        }
        return $value;
    }

    private function next(): string
    {
        $c = $this->text[$this->pos] ?? '';
        if ($c === '') {
            throw MsgmcpException::protocol('invalid_json');
        }
        $this->pos++;
        return $c;
    }

    private function expect(string $c): void
    {
        if ($this->next() !== $c) {
            throw MsgmcpException::protocol('invalid_json');
        }
    }
}
