<?php

declare(strict_types=1);

namespace Msgmcp;

/**
 * A send held for a workspace administrator's approval (전송자격인증 사후승인). Nothing was sent;
 * it goes out after an OWNER or ADMIN approves it in the console. It reports kind http, status 202
 * and code post_approval_pending, so a caller can never mistake waiting for acceptance.
 */
final class PostApprovalPendingException extends MsgmcpException
{
    public function __construct(
        public readonly string $approvalId,
        public readonly string $expiresAt,
        public readonly bool $replayed,
    ) {
        parent::__construct(ErrorKind::Http, 202, 'post_approval_pending');
    }
}
