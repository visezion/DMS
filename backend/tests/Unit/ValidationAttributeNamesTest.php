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

    public function test_english_messages_use_the_form_labels(): void
    {
        app()->setLocale('en');
        $v = Validator::make(['max_age_years' => -1], ['oui_file' => 'required', 'max_age_years' => 'integer|min:0', 'confirm' => 'required', 'match_pattern' => 'required']);
        $this->assertSame('The OUI file field is required.', $v->errors()->first('oui_file'));
        $this->assertSame('The maximum age (years) field must be at least 0.', $v->errors()->first('max_age_years'));
        $this->assertSame('The confirmation field is required.', $v->errors()->first('confirm'));
        $this->assertSame('The installed title field is required.', $v->errors()->first('match_pattern'));
    }

    public function test_no_turkish_text_has_a_letter_glued_to_zeka(): void
    {
        // A spelling sweep once dropped the space after "zekâ" ("zekâyardımcıları"); only the suffixes -sı and -nın are real words.
        $bad = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('lang/tr')));
        foreach ($files as $file) {
            if (! str_ends_with((string) $file, '.php')) {
                continue;
            }
            if (preg_match_all('/zekâ[[:alpha:]]+/u', (string) file_get_contents((string) $file), $m)) {
                $bad[basename((string) $file)] = array_values(array_diff($m[0], ['zekâsı', 'zekânın']));
                if ($bad[basename((string) $file)] === []) {
                    unset($bad[basename((string) $file)]);
                }
            }
        }
        $this->assertSame([], $bad);
    }

    public function test_service_messages_are_translated(): void
    {
        $localizer = app(UiTextLocalizer::class);

        $this->assertSame('0 ile 30 arasında bir sayı olmalıdır.', $localizer->translatePlain('Must be a number from 0 to 30.', 'tr')['text']);
        $domain = $localizer->translatePlain('"bad domain!!" is not a valid domain name. Use names such as example.com (no http://, paths, ports or IP addresses).', 'tr');
        $this->assertStringStartsWith('"bad domain!!" geçerli bir alan adı değil.', $domain['text']);
        $this->assertSame('Başlangıç saati SS:DD biçiminde olmalıdır (00:00 - 23:59).', $localizer->translatePlain('The start time must be HH:MM (00:00 - 23:59).', 'tr')['text']);
    }

    public function test_every_validated_field_of_the_admin_forms_has_a_turkish_name(): void
    {
        $this->assertSame([], $this->fieldsWithoutName('tr'), 'Fields without a Turkish name in lang/tr/validation.php');
    }

    public function test_every_validated_field_of_the_admin_forms_has_an_english_name(): void
    {
        $this->assertSame([], $this->fieldsWithoutName('en'), 'Fields without an English name in lang/en/validation.php');
    }

    /** @return array<string, string> */
    private function fieldsWithoutName(string $locale): array
    {
        $names = require base_path('lang/'.$locale.'/validation.php');
        $names = $names['attributes'];
        $missing = [];
        $files = [];
        foreach (['Http', 'Services', 'Livewire'] as $dir) {
            if (is_dir(app_path($dir))) {
                foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(app_path($dir))) as $file) {
                    $files[] = $file;
                }
            }
        }
        foreach ($files as $file) {
            $path = (string) $file;
            if (! str_ends_with($path, '.php') || str_contains($path, DIRECTORY_SEPARATOR.'Api'.DIRECTORY_SEPARATOR)) {
                continue;
            }
            $source = (string) file_get_contents($path);
            if (preg_match_all('/(?:->validate(?:WithBag)?\(|Validator::make\(|function rules\(\)[^{]*\{)/', $source, $starts, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }
            foreach ($starts[0] as [$token, $offset]) {
                $region = $this->region($source, $offset + strlen($token));
                preg_match_all('/[\'"]([a-zA-Z0-9_.*]+)[\'"]\s*=>\s*(\[|[\'"][a-z_]+[|:\'"]|\$)/', $region, $found);
                foreach ($found[1] as $key) {
                    $last = ltrim((string) strrchr('.'.$key, '.'), '.');
                    if ($last !== '*' && ! ctype_digit($last) && ! isset($names[$key]) && ! isset($names[$last])) {
                        $missing[$last] = basename($path);
                    }
                }
            }
        }

        return $missing;
    }

    public function test_turkish_messages_use_turkish_field_names_and_words(): void
    {
        app()->setLocale('tr');
        $v = Validator::make(['max_parallel_actions' => 0, 'scope_type' => 'device'], ['max_parallel_actions' => 'integer|min:1', 'scope_id' => 'required_unless:scope_type,global', 'oui_file' => 'required', 'from' => 'date']);
        $this->assertSame('En fazla paralel eylem alanı en az 1 olmalıdır.', $v->errors()->first('max_parallel_actions'));
        $this->assertSame('OUI dosyası alanı zorunludur.', $v->errors()->first('oui_file'));
        $this->assertSame('Kapsam türü genel olmadıkça kapsam alanı zorunludur.', $v->errors()->first('scope_id'));
        $this->assertSame('Başlangıç tarihi alanı geçerli bir tarih olmalıdır.', Validator::make(['from' => 'x'], ['from' => 'date'])->errors()->first('from'));
    }

    private function region(string $source, int $from): string
    {
        $depth = 0;
        $length = strlen($source);
        for ($i = $from; $i < $length; $i++) {
            $c = $source[$i];
            if ($c === "'" || $c === '"') {
                $quote = $c;
                for ($i++; $i < $length && $source[$i] !== $quote; $i++) {
                    if ($source[$i] === '\\') {
                        $i++;
                    }
                }

                continue;
            }
            if ($c === '(' || $c === '[' || $c === '{') {
                $depth++;
            } elseif ($c === ')' || $c === ']' || $c === '}') {
                if ($depth === 0) {
                    break;
                }
                $depth--;
            }
        }

        return substr($source, $from, $i - $from);
    }
}
