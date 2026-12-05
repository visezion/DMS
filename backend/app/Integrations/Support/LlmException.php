<?php

namespace App\Integrations\Support;

/** A model call that failed. The message never contains the API key. */
class LlmException extends \RuntimeException
{
}
