<?php

namespace App\Services\Agent;

/** This server has no way to sign (no osslsigncode, no PowerShell). The build may go on unsigned, unless signed builds are required. */
class SignerUnavailableException extends \RuntimeException
{
}
