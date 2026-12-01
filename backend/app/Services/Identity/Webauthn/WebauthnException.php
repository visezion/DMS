<?php

namespace App\Services\Identity\Webauthn;

use RuntimeException;

/** A passkey / security key problem whose message is safe to show to the person. */
class WebauthnException extends RuntimeException
{
}
