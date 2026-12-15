<?php

declare(strict_types=1);

namespace Msgmcp\Crm;

enum ConsentValue: string
{
    case Granted = 'GRANTED';
    case Denied = 'DENIED';
}
