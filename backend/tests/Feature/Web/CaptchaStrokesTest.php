<?php

namespace Tests\Feature\Web;

use App\Support\CaptchaGlyphs;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The sign-in captcha draws its characters as strokes: the answer must not be in the image source as plain text,
 * and every character of the alphabet must have a drawing.
 */
class CaptchaStrokesTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_captcha_image_does_not_contain_the_answer_as_text(): void
    {
        $response = $this->get('/admin/login')->assertOk();
        $code = (string) session('admin_login_captcha_code');
        $this->assertSame(6, strlen($code));

        preg_match('#data:image/svg\+xml;base64,([A-Za-z0-9+/=]+)#', (string) $response->getContent(), $m);
        $svg = base64_decode($m[1] ?? '', true);
        $this->assertIsString($svg);
        $this->assertStringNotContainsString('<text', $svg);
        $this->assertSame(6, substr_count($svg, '<path '));
        $this->assertStringNotContainsStringIgnoringCase($code, $svg);
    }

    public function test_every_alphabet_character_has_strokes(): void
    {
        foreach (str_split(CaptchaGlyphs::ALPHABET) as $char) {
            $this->assertNotEmpty(CaptchaGlyphs::strokes($char), $char);
            $this->assertStringStartsWith('M', CaptchaGlyphs::path($char, 0, 0, 2.1), $char);
        }
    }
}
