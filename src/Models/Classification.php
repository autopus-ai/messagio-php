<?php

declare(strict_types=1);

namespace Msgmcp\Models;

enum Classification: string
{
    case Transactional = 'TRANSACTIONAL';
    case Advertisement = 'ADVERTISEMENT';
}
