<?php
declare(strict_types=1);

namespace Crustum\Mcp\Enums;

/**
 * Client capabilities relevant to server-initiated input requests.
 */
enum ClientCapability: string
{
    case Elicitation = 'elicitation';
    case ElicitationForm = 'elicitation.form';
    case ElicitationUrl = 'elicitation.url';
    case Roots = 'roots';
    case Sampling = 'sampling';
    case SamplingTools = 'sampling.tools';
}
