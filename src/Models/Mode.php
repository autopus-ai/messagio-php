<?php

declare(strict_types=1);

namespace Msgmcp\Models;

enum Mode: string
{
    case Normal = 'NORMAL';
    case Test = 'TEST';
}
