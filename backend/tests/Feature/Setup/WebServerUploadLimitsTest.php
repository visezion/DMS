<?php

namespace Tests\Feature\Setup;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Package files may be up to dms.max_package_artifact_kb (1 GB), but the web server stopped them at 100 MB with "413 Request Entity
 * Too Large" (field report: a 948 MB package version on the Ubuntu server). Only the two package upload addresses take bodies
 * that large; everything else keeps 100 MB. Their own PHP block must overwrite the mutual-TLS headers exactly like the main one.
 */
class WebServerUploadLimitsTest extends TestCase
{
    private const UPLOAD_LOCATION = 'location ~ ^/admin/(packages/[0-9A-Fa-f-]+/versions|printing/papercut-client/upload)$ {';

    /** @return array<string, array{0: string}> */
    public static function nginxConfigs(): array
    {
        return [
            'docker http' => ['deploy/docker/nginx/default.conf'],
            'docker https' => ['deploy/docker/nginx/tls.conf'],
            'plain nginx' => ['deploy/nginx/dms.conf'],
        ];
    }

    private static function read(string $relative): string
    {
        $text = file_get_contents(base_path('../'.$relative));
        self::assertIsString($text, $relative);

        return str_replace("\r\n", "\n", $text);
    }

    /** The text of the first `location` block that starts with $opening. */
    private static function block(string $config, string $opening): string
    {
        $start = strpos($config, $opening);
        self::assertNotFalse($start, 'missing: '.$opening);
        $end = strpos($config, "\n    }\n", $start);
        self::assertNotFalse($end);

        return substr($config, $start, $end - $start);
    }

    /** @return list<string> the fastcgi_param lines that carry the mutual-TLS and HTTPS facts */
    private static function trustLines(string $block): array
    {
        preg_match_all('/^\s*fastcgi_param (HTTPS|HTTP_X_SSL_CLIENT_\w+) .*;$/m', $block, $m);
        $lines = array_map('trim', $m[0]);
        sort($lines);

        return array_values(array_unique($lines));
    }

    #[DataProvider('nginxConfigs')]
    public function test_nginx_lets_only_package_uploads_send_large_bodies(string $file): void
    {
        $config = self::read($file);
        $this->assertMatchesRegularExpression('/^    client_max_body_size 100M;$/m', $config, 'the server-wide limit stays 100 MB');

        $upload = self::block($config, self::UPLOAD_LOCATION);
        $this->assertStringContainsString('client_max_body_size 1100M;', $upload);
        $this->assertSame(1, substr_count($config, 'client_max_body_size 1100M;'), 'no other address gets the large limit');

        $php = self::block($config, 'location ~ \.php$ {');
        $this->assertNotSame([], self::trustLines($php));
        $this->assertSame(self::trustLines($php), self::trustLines($upload), 'the upload block overwrites the mutual-TLS headers like the PHP block');
    }

    public function test_the_upload_pattern_matches_exactly_the_two_upload_routes(): void
    {
        preg_match('/location ~ (\S+) \{$/', self::UPLOAD_LOCATION, $m);
        $pattern = '#'.$m[1].'#';
        $path = fn (string $url): string => (string) parse_url($url, PHP_URL_PATH);

        $this->assertMatchesRegularExpression($pattern, $path(route('admin.packages.versions.create', '8b096d8a-cb9c-46a0-a692-080fc994c637')));
        $this->assertMatchesRegularExpression($pattern, $path(route('admin.printing.papercut-client.upload')));
        $this->assertDoesNotMatchRegularExpression($pattern, $path(route('admin.packages.create')));
        $this->assertDoesNotMatchRegularExpression($pattern, '/admin/packages/8b096d8a-cb9c-46a0-a692-080fc994c637/versions/x');
        $this->assertDoesNotMatchRegularExpression($pattern, '/api/v1/admin/packages/8b096d8a-cb9c-46a0-a692-080fc994c637/versions');

        $windows = self::read('deploy/windows/install.ps1');
        $this->assertSame(2, substr_count($windows, 'path_regexp dms_package_upload '.$m[1]) + substr_count($windows, 'path_regexp dms_other_request '.$m[1]), 'Caddy uses the same pattern');
    }

    public function test_php_accepts_what_the_app_accepts(): void
    {
        $maxBytes = (int) config('dms.max_package_artifact_kb', 1048576) * 1024;
        $ini = parse_ini_string(self::read('deploy/docker/php/conf.d/dms.ini'));
        $bytes = fn (string $v): int => \App\Services\Imaging\ChunkedUploadService::iniBytes($v);

        $this->assertGreaterThanOrEqual($maxBytes, $bytes((string) $ini['upload_max_filesize']));
        $this->assertGreaterThan($bytes((string) $ini['upload_max_filesize']), $bytes((string) $ini['post_max_size']), 'room for the other form fields');

        $windows = self::read('deploy/windows/install.ps1');
        $this->assertStringContainsString("'upload_max_filesize=1024M'", $windows);
        $this->assertStringContainsString("'post_max_size=1100M'", $windows);
    }
}
