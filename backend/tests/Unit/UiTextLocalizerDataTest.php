<?php

namespace Tests\Unit;

use App\Support\UiTextLocalizer;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** GUI test round 2: admin-entered names are not rewritten, confirm texts have no backslash, validation names are readable. */
class UiTextLocalizerDataTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        UiTextLocalizer::fake([
            'Group' => 'Grup',
            'Target' => 'Hedef',
            'Team' => 'Ekip',
            'Delete the group' => 'Grubu sil',
            'Stop sending this printer to these PCs?' => "Bu yazıcı bu PC'lere gönderilmesin mi?",
            'The user name "#" is already in use.' => 'Kullanıcı adı "#" zaten kullanılıyor.',
            'The unit name is required, at most # characters, and cannot contain "#".' => 'Birim adı zorunludur, en çok # karakter olabilir ve "#" içeremez.',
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

    public function test_a_name_that_only_contains_a_known_word_is_left_alone(): void
    {
        $this->assertSame('<td>QA Group</td>', $this->tr('<td>QA Group</td>'));
        $this->assertSame('<td>Notepad++ Team</td>', $this->tr('<td>Notepad++ Team</td>'));
        // Labels in front of a name are still translated, the name is not.
        $this->assertSame('<p>Hedef: QA Group</p>', $this->tr('<p>Target: QA Group</p>'));
        $this->assertSame('<span>Grup</span>', $this->tr('<span>Group</span>'));
        $this->assertSame('<p>Grubu sil</p>', $this->tr('<p>Delete the group</p>'));
    }

    public function test_translated_confirm_text_has_no_backslash_before_an_apostrophe(): void
    {
        $out = $this->tr('<form onsubmit="return confirm(\'Stop sending this printer to these PCs?\');"></form>');
        $this->assertStringNotContainsString(chr(92), $out);
        $this->assertStringContainsString("PC\u{2019}lere", $out);
    }

    public function test_messages_that_quote_a_name_keep_the_name_unchanged(): void
    {
        $this->assertSame('<p>Kullanıcı adı &quot;jdoe&quot; zaten kullanılıyor.</p>', $this->tr('<p>The user name "jdoe" is already in use.</p>'));
        $this->assertSame('<p>Kullanıcı adı &quot;Team 5&quot; zaten kullanılıyor.</p>', $this->tr('<p>The user name "Team 5" is already in use.</p>'));
        $this->assertSame('<p>Birim adı zorunludur, en çok 190 karakter olabilir ve &quot;/&quot; içeremez.</p>', $this->tr('<p>The unit name is required, at most 190 characters, and cannot contain "/".</p>'));
    }

    public function test_validation_names_are_readable_in_both_languages(): void
    {
        app()->setLocale('tr');
        $v = Validator::make(['offline_after_minutes' => 0, 'sla' => ['low' => ['response_minutes' => -5]], 'x' => ['some_field' => 'a']], [
            'device_id' => 'required', 'offline_after_minutes' => 'integer|min:1', 'sla.*.response_minutes' => 'integer|min:1', 'x.some_field' => 'integer',
        ]);
        $errors = $v->errors()->all();
        $this->assertContains('cihaz alanı zorunludur.', $errors);
        $this->assertContains('çevrimdışı sayılma süresi (dakika) alanı en az 1 olmalıdır.', $errors);
        $this->assertContains('düşük öncelik yanıt süresi (dakika) alanı en az 1 olmalıdır.', $errors);
        $this->assertContains('some field alanı bir tam sayı olmalıdır.', $errors);

        app()->setLocale('en');
        $en = Validator::make([], ['device_id' => 'required', 'golden_image_id' => 'required'])->errors()->all();
        $this->assertContains('The device field is required.', $en);
        $this->assertContains('The image field is required.', $en);
    }
}
