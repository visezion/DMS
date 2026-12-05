<?php

namespace App\Services\GroupPolicy\SambaTool;

use RuntimeException;

/** samba-tool failed, timed out or was given input DMS refuses. The message is already scrubbed of secrets and paths. */
final class SambaToolException extends RuntimeException
{
}
