<?php

declare(strict_types=1);

namespace Msgmcp;

/**
 * The closed failure kinds. body_search_not_enabled is its own kind, as in the TypeScript SDK:
 * the query was well formed and the workspace simply has not opted in to message body search.
 */
enum ErrorKind: string
{
    case Validation = 'validation';
    case Http = 'http';
    case Network = 'network';
    case Aborted = 'aborted';
    case Protocol = 'protocol';
    case BodySearchNotEnabled = 'body_search_not_enabled';
}
