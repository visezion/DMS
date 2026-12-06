<?php

namespace App\Services\Identity\Roles;

use RuntimeException;

/** A role rule that cannot be saved, approved or applied; the message is for the administrator. */
final class RoleRuleException extends RuntimeException
{
}
