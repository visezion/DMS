<?php

namespace Tests\Unit;

use App\Services\Policies\PolicyCommandRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class PolicyCommandRedactorTest extends TestCase
{
    /** @return array<string,array{0:string,1:string}> */
    public static function secretCases(): array
    {
        $m = PolicyCommandRedactor::MASK;

        return [
            'powershell -Password' => ['net-join.ps1 -User svc -Password Hunter2! -Domain x', "net-join.ps1 -User svc -Password $m -Domain x"],
            'quoted -Password' => ['tool.exe -Password "my secret pass" -x', "tool.exe -Password $m -x"],
            '-Password:value' => ['tool.exe -Password:abc123', "tool.exe -Password:$m"],
            'password= assignment' => ['setx DB password=abc123 /m', "setx DB password=$m /m"],
            'password : quoted' => ['$cfg = @{ password = \'abc 123\'; user = "x" }', "\$cfg = @{ password = $m; user = \"x\" }"],
            'msbuild /p:' => ['msbuild app.sln /p:Configuration=Release /p:secret123', "msbuild app.sln /p:Configuration=Release /p:$m"],
            '/pwd:' => ['sqlcmd /pwd:Sup3rS3cret /u sa', "sqlcmd /pwd:$m /u sa"],
            'ConvertTo-SecureString' => ["\$p = ConvertTo-SecureString 'P@ssw0rd!' -AsPlainText -Force", "\$p = ConvertTo-SecureString '$m' -AsPlainText -Force"],
            'ConvertTo-SecureString -String' => ['ConvertTo-SecureString -String "abc" -AsPlainText', "ConvertTo-SecureString -String '$m' -AsPlainText"],
            'net user' => ['net user localadmin Zx9!qLmn /add', "net user localadmin $m /add"],
            'token long option' => ['curl --token abcdef0123 https://x', "curl --token $m https://x"],
            'api_key' => ['set api_key=AKIA0123456789', "set api_key=$m"],
            'bearer' => ['curl -H "Authorization: Bearer eyJhbGci.abc.def" https://x', "curl -H \"Authorization: Bearer $m\" https://x"],
            'url credentials' => ['git clone https://deploy:tok3n@git.example.com/r.git', "git clone https://deploy:$m@git.example.com/r.git"],
        ];
    }

    #[DataProvider('secretCases')]
    public function test_obvious_secrets_are_masked(string $input, string $expected): void
    {
        $this->assertSame($expected, PolicyCommandRedactor::redact($input));
        $this->assertTrue(PolicyCommandRedactor::containsSecret($input));
    }

    public function test_ordinary_commands_are_left_alone(): void
    {
        foreach ([
            'shutdown.exe /r /t 60 /f /c "Daily reset"',
            'powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Get-LocalUser Guest | Disable-LocalUser"',
            'schtasks /Create /TN "DMS-Cleanup" /SC DAILY /ST 01:30',
            'dism.exe /online /Disable-Feature /FeatureName:MicrosoftWindowsPowerShellV2Root /NoRestart',
            'msbuild app.sln /p:Configuration=Release',
        ] as $text) {
            $this->assertSame($text, PolicyCommandRedactor::redact($text), $text);
        }
    }

    public function test_redaction_is_idempotent_and_handles_empty(): void
    {
        $once = PolicyCommandRedactor::redact('x -Password abc');
        $this->assertSame($once, PolicyCommandRedactor::redact($once));
        $this->assertSame('', PolicyCommandRedactor::redact(null));
        $this->assertSame('', PolicyCommandRedactor::redact(''));
    }

    public function test_redact_deep_masks_strings_and_secret_named_keys(): void
    {
        $out = PolicyCommandRedactor::redactDeep([
            'rules' => [['type' => 'command', 'config' => ['command' => 'a.exe -Password abc', 'password' => 'plain', 'run_as' => 'system']]],
            'exit' => 3,
        ]);
        $this->assertSame('a.exe -Password '.PolicyCommandRedactor::MASK, $out['rules'][0]['config']['command']);
        $this->assertSame(PolicyCommandRedactor::MASK, $out['rules'][0]['config']['password']);
        $this->assertSame('system', $out['rules'][0]['config']['run_as']);
        $this->assertSame(3, $out['exit']);
    }

    public function test_restore_masked_keeps_the_stored_secret_only_for_an_unchanged_mask(): void
    {
        $stored = ['command' => 'a.exe -Password abc', 'run_as' => 'system'];
        $shown = PolicyCommandRedactor::redactDeep($stored);

        $this->assertSame($stored, PolicyCommandRedactor::restoreMasked($shown, $stored));

        $edited = $shown;
        $edited['command'] = 'b.exe -Password '.PolicyCommandRedactor::MASK;
        $this->assertSame($edited, PolicyCommandRedactor::restoreMasked($edited, $stored), 'a changed command is not restored');
    }
}
