<?php

namespace Tests\Unit;

use App\Support\UiTextLocalizer;
use Tests\TestCase;

/** The runtime translation of rendered pages: whole phrases, numbers, word boundaries, code and attributes. */
class UiTextLocalizerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        UiTextLocalizer::fake([
            'Devices' => 'Cihazlar',
            'Admin' => 'Yönetim',
            'of' => '/',
            'Save' => 'Kaydet',
            'Delete this image?' => 'Bu imaj silinsin mi?',
            '# of # steps done.' => '#2 adımın #1 tanesi tamamlandı.',
            'An image is a Windows installation captured once and put on many computers.' => 'İmaj, bir kez alınıp birçok bilgisayara kurulan bir Windows kurulumudur.',
            "The PC's name" => "PC'nin adı",
            'will seal its agent at its next check-in.' => 'ajanını bir sonraki bağlantısında mühürleyecek.',
        ]);
    }

    protected function tearDown(): void
    {
        UiTextLocalizer::fake(null);
        parent::tearDown();
    }

    private function tr(string $html): string
    {
        return app(UiTextLocalizer::class)->translateHtml($html, 'tr');
    }

    public function test_names_marked_translate_no_are_never_translated_or_reported(): void
    {
        // An OU called "Devices" stays "Devices"; the label next to it is translated.
        $html = '<p><span>Devices</span> <span class="ou-name" translate="no">Devices</span> <option value="x" translate=\'no\'>Admin</option></p>';
        $this->assertSame('<p><span>Cihazlar</span> <span class="ou-name" translate="no">Devices</span> <option value="x" translate=\'no\'>Admin</option></p>', $this->tr($html));
        $this->assertSame([], app(UiTextLocalizer::class)->untranslated('<p translate="no">Students lockdown</p>', 'tr'));
    }

    public function test_whole_phrases_across_line_breaks_and_entities_are_translated(): void
    {
        $this->assertSame("<p>\n    İmaj, bir kez alınıp birçok bilgisayara kurulan bir Windows kurulumudur.\n</p>", $this->tr("<p>\n    An image is a Windows installation captured once\n    and put on many computers.\n</p>"));
        $this->assertSame('<span>PC&#039;nin adı</span>', $this->tr('<span>The PC&#039;s name</span>'));
    }

    public function test_a_phrase_never_matches_inside_a_longer_word(): void
    {
        $this->assertSame('<a>Administrator profile</a>', $this->tr('<a>Administrator profile</a>'));
        $this->assertSame('<a>Yönetim</a>', $this->tr('<a>Admin</a>'));
        $this->assertSame('<b>Profile offline</b>', $this->tr('<b>Profile offline</b>'));
    }

    public function test_numbers_are_put_back_in_the_translated_order(): void
    {
        $this->assertSame('<strong>7 adımın 3 tanesi tamamlandı.</strong>', $this->tr('<strong>3 of 7 steps done.</strong>'));
    }

    public function test_fragments_around_names_are_translated(): void
    {
        $this->assertSame('<p>REF-PC ajanını bir sonraki bağlantısında mühürleyecek.</p>', $this->tr('<p>REF-PC will seal its agent at its next check-in.</p>'));
    }

    public function test_a_text_is_translated_whole_or_not_at_all(): void
    {
        // Seen in the GUI test: a known word inside an English sentence or a person's name gave "Taşı to Open", "Sandbox Yönetim".
        $this->assertSame('<span>Sandbox Admin</span>', $this->tr('<span>Sandbox Admin</span>'));
        $this->assertSame('<p>Save the devices list</p>', $this->tr('<p>Save the devices list</p>'));
        // Still reported by the coverage check.
        $this->assertSame(['Save the devices list'], app(UiTextLocalizer::class)->untranslated('<p>Save the devices list</p>', 'tr'));
        // Fully covered fragments, acronyms and product names still translate.
        $this->assertSame('<p>DMS Cihazlar</p>', $this->tr('<p>DMS Devices</p>'));
        $this->assertSame('<p>Windows Cihazlar</p>', $this->tr('<p>Windows Devices</p>'));
    }

    public function test_parts_joined_by_a_separator_are_translated_each_on_their_own(): void
    {
        // A page title with the organisation name, a label with a value: the known part is translated, the data stays.
        $this->assertSame('<title>Cihazlar · Sandbox Univ</title>', $this->tr('<title>Devices · Sandbox Univ</title>'));
        $this->assertSame('<p>Kaydet: Unknown error text</p>', $this->tr('<p>Save: Unknown error text</p>'));
        // A part that is a sentence with unknown words stays whole.
        $this->assertSame('<p>Cihazlar · Save the list now</p>', $this->tr('<p>Devices · Save the list now</p>'));
    }

    public function test_code_and_inputs_are_never_translated_but_attributes_and_confirmations_are(): void
    {
        $this->assertSame('<code>Devices</code><textarea>Save</textarea>', $this->tr('<code>Devices</code><textarea>Save</textarea>'));
        $this->assertSame('<input placeholder="Cihazlar" title="Kaydet">', $this->tr('<input placeholder="Devices" title="Save">'));
        $this->assertSame("<form onsubmit=\"return confirm('Bu imaj silinsin mi?')\">", $this->tr("<form onsubmit=\"return confirm('Delete this image?')\">"));
    }

    public function test_script_messages_are_translated_only_when_the_whole_string_is_a_known_phrase(): void
    {
        $html = "<script>btn.textContent = 'Delete this image?'; el.dataset.key = 'Devices'; msg(\"3 of 7 steps done.\"); log('Save it now');</script>";

        $this->assertSame(
            "<script>btn.textContent = 'Bu imaj silinsin mi?'; el.dataset.key = 'Devices'; msg(\"7 adımın 3 tanesi tamamlandı.\"); log('Save it now');</script>",
            $this->tr($html),
        );
    }

    public function test_untranslated_reports_only_real_english_left_over(): void
    {
        $missing = app(UiTextLocalizer::class)->untranslated('<p>Devices</p><p>Unknown words here</p><p>DMS WinPE LAB2-PC07</p><code>not checked</code>', 'tr');

        $this->assertSame(['Unknown words here'], $missing);
    }
}
