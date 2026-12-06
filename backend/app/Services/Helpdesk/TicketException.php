<?php

namespace App\Services\Helpdesk;

/** A ticket rule was broken (bad status move, change without approval, AI trying to close). The message is safe to show. */
class TicketException extends \RuntimeException
{
}
