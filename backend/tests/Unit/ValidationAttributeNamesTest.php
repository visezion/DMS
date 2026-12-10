<?php

namespace Tests\Unit;

use App\Support\UiTextLocalizer;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/** Form fields are named in words in validation messages (GUI test round 3), and service messages have Turkish text. */
class ValidationAttributeNamesTest extends TestCase
{
    private const FIELDS = ['start_date', 'local_start_time', 'bridge_timeout_ms', 'package', 'asset_tag', 'match_pattern', 'restic_sha256', 'min_ram_gb', 'enforce_interval_seconds', 'queue', 'device_uri', 'tasks'];

    public function test_fields_have_readable_names_in_both_languages(): void
    {
        foreach (['en', 'tr'] as $locale) {
            app()->setLocale($locale);
            foreach (self::FIELDS as $field) {
                $message = Validator::make([], [$field => 'required'])->errors()->first($field);
                $this->assertStringNotContainsString('_', $message, $locale.': '.$message);            }
        }

        app()->setLocale('en');
        $this->assertSame('The queue name field is required.', Validator::make([], ['queue' => 'required'])->errors()->first('queue'));
        $this->assertSame('The printer address field is required.', Validator::make([], ['device_uri' => 'required'])->errors()->first('device_uri'));
        app()->setLocale('tr');
        $this->assertSame('Kuyruk adı alanı zorunludur.', Validator::make([], ['queue' => 'required'])->errors()->first('queue'));
        $this->assertSame('Yazıcı adresi alanı zorunludur.', Validator::make([], ['device_uri' => 'required'])->errors()->first('device_uri'));
        $this->assertSame('Paket dosyası alanı zorunludur.', Validator::make([], ['package' => 'required'])->errors()->first('package'));
        $this->assertSame('Hizmet zaman aşımı (ms) alanı zorunludur.', Validator::make([], ['bridge_timeout_ms' => 'required'])->errors()->first('bridge_timeout_ms'));
        $this->assertSame('Bu varlık etiketi zaten kullanılıyor.', 'Bu '.trans('validation.attributes.asset_tag').' zaten kullanılıyor.');
        app()->setLocale('en');
        $this->assertSame('The service timeout (ms) field is required.', Validator::make([], ['bridge_timeout_ms' => 'required'])->errors()->first('bridge_timeout_ms'));
    }

    public function test_service_messages_are_translated(): void
    {
        $localizer = app(UiTextLocalizer::class);

        $this->assertSame('0 ile 30 arasında bir sayı olmalıdır.', $localizer->translatePlain('Must be a number from 0 to 30.', 'tr')['text']);
        $domain = $localizer->translatePlain('"bad domain!!" is not a valid domain name. Use names such as example.com (no http://, paths, ports or IP addresses).', 'tr');
        $this->assertStringStartsWith('"bad domain!!" geçerli bir alan adı değil.', $domain['text']);
        $this->assertSame('Başlangıç saati SS:DD biçiminde olmalıdır (00:00 - 23:59).', $localizer->translatePlain('The start time must be HH:MM (00:00 - 23:59).', 'tr')['text']);
    }
}
