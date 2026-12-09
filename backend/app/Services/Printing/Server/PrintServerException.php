<?php

namespace App\Services\Printing\Server;

use RuntimeException;

/** A print server action failed or was refused. The message is already scrubbed of secrets and URI credentials. */
final class PrintServerException extends RuntimeException
{
}
