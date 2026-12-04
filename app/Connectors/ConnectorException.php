<?php

namespace App\Connectors;

use RuntimeException;

/**
 * Raised by connectors. getMessage() is written to be shown to the visitor,
 * so it must never contain credentials or raw server stack traces.
 */
class ConnectorException extends RuntimeException
{
}
