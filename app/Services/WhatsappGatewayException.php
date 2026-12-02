<?php

namespace App\Services;

use RuntimeException;

/**
 * Gateway returned a usable answer; the message is written for a person, so a
 * controller can show it verbatim.
 */
class WhatsappGatewayException extends RuntimeException
{
}
