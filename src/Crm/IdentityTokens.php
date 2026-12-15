<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

use Msgmcp\MsgmcpException;

/**
 * Signs the identity token a browser or app presents with a publishable ingest key to attach a
 * user id. The backend holds the workspace identity secret; the device holds only the token.
 * The format is the contract's identity_token: a compact HS256 JWS whose header is exactly
 * {"alg","kid"} and whose claims are exactly {"wid","sub","iat","exp"}, in that order, so
 * every SDK emits byte-identical tokens for the same input.
 */
final class IdentityTokens
{
    /** The longest lifetime the server accepts, in seconds (seven days). */
    public const MAX_TTL = 604800;

    private function __construct()
    {
    }

    /**
     * @param int $ttlSeconds 1 to seven days
     * @param int|null $issuedAt unix seconds; now when null
     */
    public static function sign(
        string $externalId,
        string $workspaceId,
        int $ttlSeconds,
        #[\SensitiveParameter] string $secret,
        string $kid,
        ?int $issuedAt = null,
    ): string {
        MsgmcpException::require(preg_match('/^msk_id_[A-Za-z0-9_-]{43}$/D', $secret) === 1);
        MsgmcpException::require(preg_match('/^ik_[0-9a-f]{16}$/D', $kid) === 1);
        MsgmcpException::require(preg_match(CrmValidation::USER_ID, $externalId) === 1);
        MsgmcpException::require(preg_match('/^[!-~]{1,128}$/D', $workspaceId) === 1);
        MsgmcpException::require($ttlSeconds >= 1 && $ttlSeconds <= self::MAX_TTL);
        $iat = $issuedAt ?? time();
        MsgmcpException::require($iat >= 0);
        $header = self::segment(CrmJson::write(['alg' => 'HS256', 'kid' => $kid]));
        $claims = self::segment(CrmJson::write(['wid' => $workspaceId, 'sub' => $externalId, 'iat' => $iat, 'exp' => $iat + $ttlSeconds]));
        $signing = $header . '.' . $claims;
        return $signing . '.' . self::segment(hash_hmac('sha256', $signing, $secret, true));
    }

    private static function segment(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
