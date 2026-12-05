<?php

namespace App\Services\GroupPolicy;

use RuntimeException;

/** A Group Policy change was refused because this server cannot make changes right now (the message says why). */
final class GpoUnavailableException extends RuntimeException
{
}
