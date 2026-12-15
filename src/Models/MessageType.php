<?php

declare(strict_types=1);

namespace Msgmcp\Models;

/**
 * Compositions use SMS, LMS, MMS or AUTO; the reporting axes also accept every stored channel
 * the contract declares.
 */
enum MessageType: string
{
    case Sms = 'SMS';
    case Lms = 'LMS';
    case Mms = 'MMS';
    case Auto = 'AUTO';
    case Alimtalk = 'ALIMTALK';
    case Friendtalk = 'FRIENDTALK';
    case Rcs = 'RCS';
    case Navertalk = 'NAVERTALK';

    /** The reporting channel set, in contract order (contracts/v1/message-list.schema.json). */
    public const CHANNELS = ['SMS', 'LMS', 'MMS', 'ALIMTALK', 'FRIENDTALK', 'RCS', 'NAVERTALK'];
}
