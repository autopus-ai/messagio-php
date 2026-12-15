<?php

declare(strict_types=1);

namespace Msgmcp;

/**
 * The step-up gate requires 발신번호 추가인증 before this send. reason names why (new_sender,
 * expired, ip_changed, device_changed, bulk, invalid_sender, ...); senderId names the sender
 * when the gate stated one. Nothing was sent.
 */
final class SendAuthRequiredException extends MsgmcpException
{
    public function __construct(
        int $status,
        ?string $requestId,
        string $reason,
        public readonly ?string $senderId,
        public readonly bool $bulk,
    ) {
        parent::__construct(ErrorKind::Http, $status, 'send_auth_required', $requestId, $reason);
    }
}
