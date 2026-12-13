<?php

namespace Tests\Unit;

use App\Integrations\EventCatalog;
use App\Support\AutomationLabels;
use PHPUnit\Framework\TestCase;

/** The GUI test found every event-triggered workflow page failing: AutomationLabels imported a class that does not exist. */
class AutomationLabelsTest extends TestCase
{
    public function test_an_event_trigger_is_named_from_the_event_catalog(): void
    {
        $this->assertSame('New tickets', AutomationLabels::event(EventCatalog::TICKET_CREATED));
    }

    public function test_an_unknown_event_is_made_readable(): void
    {
        $this->assertNotSame('', AutomationLabels::event('some.unknown_event'));
    }
}
