<?php

namespace Tests\Feature\Web;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class PageHeaderHelpTest extends TestCase
{
    public function test_a_long_description_stays_on_one_line_and_its_full_text_is_behind_a_help_button(): void
    {
        $html = Blade::render('<x-ui.page-header title="Branch relays" description="A relay on a branch network keeps devices working while the link to the server is down, queues their results and serves cached downloads. Register a relay here, give it the one-time token, and watch its status." icon="router" />');

        // The visible line is forced onto one line by CSS (ellipsis); the full text is also in the help panel.
        $this->assertStringContainsString('class="ds-page-header__desc"', $html);
        $this->assertStringContainsString('<p class="ds-help__title">About Branch relays</p>', $html);
        $this->assertStringContainsString('data-page-help', $html);
        $this->assertStringContainsString('aria-label="What is this page about?"', $html);
        $this->assertStringContainsString('Register a relay here, give it the one-time token, and watch its status.', $html); // inside the help panel
    }

    public function test_a_short_description_has_no_help_button_and_explicit_help_adds_one(): void
    {
        $short = Blade::render('<x-ui.page-header title="Devices" description="Every enrolled PC." />');
        $this->assertStringNotContainsString('data-page-help', $short);

        $explicit = Blade::render('<x-ui.page-header title="Devices" description="Every enrolled PC." help="Longer explanation of devices." />');
        $this->assertStringContainsString('data-page-help', $explicit);
        $this->assertStringContainsString('Longer explanation of devices.', $explicit);
    }
}
