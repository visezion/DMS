<?php

namespace App\Support\Ssh;

use RuntimeException;

/** An SSH connection could not be made or is not trusted. The message never contains a secret. */
final class SshSessionException extends RuntimeException
{
}
