<?php
declare(strict_types=1);

namespace Crustum\Mcp\Enums;

/**
 * Client actions answering an elicitation request.
 */
enum ElicitationAction: string
{
    case Accept = 'accept';
    case Decline = 'decline';
    case Cancel = 'cancel';
}
