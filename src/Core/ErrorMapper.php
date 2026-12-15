<?php

declare(strict_types=1);

namespace Msgmcp\Core;

use Msgmcp\MsgmcpException;
use Msgmcp\PostApprovalPendingException;

/**
 * The gate and route refusal vocabularies (mirroring packages/sdk/src/errors.ts) and the typed
 * 202 hold. Refusal reads the envelopes; these lists extend the contract's declared codes.
 *
 * @internal
 */
final class ErrorMapper
{
    /** The step-up gate's codes (전송자격인증 3.4/3.5). */
    public const GATE = [
        'send_auth_required', 'mfa_required', 'step_up_required', 'identity_verification_required',
        'credential_binding_mismatch', 'unbound_credential_blocked', 'connector_approval_pending',
        'connector_send_blocked', 'post_approval_conflict', 'post_approval_rate_limited',
        'send_body_unreadable', 'send_body_too_large', 'send_sender_required', 'send_body_noncanonical',
        'step_up_unavailable',
    ];

    /** The API-key routes' own refusal codes. */
    public const ROUTE = [
        'message_export_limit', 'body_search_not_enabled', 'validation_failed', 'invalid_utf8',
        'body_required', 'sms_body_too_large', 'message_body_too_large', 'title_too_large',
        'type_content_mismatch', 'variable_invalid', 'variable_missing', 'variable_unused',
        'media_invalid', 'unsupported_scope', 'unauthorized', 'authentication_busy',
        'insufficient_scope', 'not_found', 'method_not_allowed', 'idempotency_conflict',
        'sender_version_conflict', 'suppression_version_conflict', 'suppression_release_forbidden',
        'sender_not_approved', 'sender_review_not_approved', 'sender_blocked', 'recipient_suppressed',
        'product_not_found', 'rate_not_found', 'money_overflow', 'quote_expired', 'insufficient_funds',
        'not_ready', 'media_contract_unavailable', 'policy_unavailable', 'billing_busy',
        'internal_error', 'rate_limited', 'compliance_overloaded', 'content_blocked', 'content_held',
        'content_hold_failed',
    ];

    private const VISIBLE = '/^[!-~]{1,128}$/D';

    /** Throws the held-send error when a 202 answer is a hold rather than an acceptance. */
    public static function raiseIfHeld(int $status, mixed $body): void
    {
        if ($status !== 202 || !is_array($body) || ($body['status'] ?? null) !== 'post_approval_pending') {
            return;
        }
        $id = $body['approval_id'] ?? null;
        $expires = $body['expires_at'] ?? null;
        if (!is_string($id) || preg_match(self::VISIBLE, $id) !== 1 || !is_string($expires)
            || $expires === '' || strlen($expires) > 64) {
            throw MsgmcpException::protocol();
        }
        throw new PostApprovalPendingException($id, $expires, ($body['replayed'] ?? false) === true);
    }
}
