<?php

namespace Tests\Feature\Printing;

use App\Services\Printing\Server\LpadminCommands;
use App\Services\Printing\Server\PrintServerException;
use App\Services\Printing\Server\PrintServerValidation;
use App\Services\Printing\Server\SshPrintServerRunner;
use App\Support\Ssh\PinnedSshTarget;
use PHPUnit\Framework\TestCase;

class LpadminCommandsTest extends TestCase
{
    public function test_only_the_allowlisted_argv_shapes_are_built(): void
    {
        $this->assertSame(['lpstat', '-v'], LpadminCommands::listDevices()->argv);
        $this->assertSame(['lpstat', '-p'], LpadminCommands::listPrinters()->argv);
        $this->assertSame(['lpadmin', '-p', 'lab1', '-E', '-v', 'ipps://print.example.org:631/printers/lab1', '-m', 'everywhere'], LpadminCommands::createQueue('lab1', 'ipps://print.example.org:631/printers/lab1')->argv);
        $this->assertSame(['lpadmin', '-p', 'lab1', '-D', 'Lab 1 laser', '-L', 'Room 204 (B)'], LpadminCommands::describeQueue('lab1', 'Lab 1 laser', 'Room 204 (B)')->argv);
        $this->assertSame(['lpadmin', '-x', 'lab1'], LpadminCommands::removeQueue('lab1')->argv);
        $this->assertTrue(LpadminCommands::isAllowed(LpadminCommands::createQueue('a.b_c-1', 'socket://10.1.2.3:9100')->argv));
        foreach ([['lpadmin', '-x', 'a', '-E'], ['lpadmin', '-p', 'a', '-o', 'x=y'], ['rm', '-rf', '/'], ['lpstat', '-a'], ['lpadmin', '-x', 'a;id'], ['lpadmin', '-p', 'a', '-E', '-v', 'file:///etc/passwd', '-m', 'everywhere'], ['lpadmin', '-x', '-p']] as $argv) {
            $this->assertFalse(LpadminCommands::isAllowed($argv), implode(' ', $argv));
        }
    }

    public function test_injection_in_queue_uri_description_or_location_is_rejected(): void
    {
        foreach (['a b', 'a;id', 'a$(id)', '-x', 'a/b', "a\nb", 'a@b', 'a"b', '', str_repeat('a', 81)] as $queue) {
            try {
                LpadminCommands::removeQueue($queue);
                $this->fail('queue accepted: '.$queue);
            } catch (PrintServerException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['ipp://user:pw@h.example/printers/a', 'ipp://h.example/printers/a?x=1', 'ipp://h.example/a#f', 'http://h.example/a', 'file:///etc/passwd', 'ipp://h.example/a b', 'ipp://h;id/a', 'socket://h.example', 'socket://h.example:99999', 'ipp://h.example:0/a', "ipp://h.example/a\n-m", 'ipp://[::1]/a', 'ipp://h.example/a/$(id)', 'ipp://h.example:631@evil/a'] as $uri) {
            $this->assertFalse(PrintServerValidation::deviceUri($uri), $uri);
            try {
                LpadminCommands::createQueue('lab1', $uri);
                $this->fail('uri accepted: '.$uri);
            } catch (PrintServerException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach (['a;id', 'a`id`', 'a$(id)', "a'b", 'a"b', 'a\\b', "a\nb", ' lead', '-D', 'a|b', 'a&b', 'a>b', str_repeat('x', 121)] as $text) {
            $this->assertFalse(PrintServerValidation::text($text), $text);
        }
        $this->expectException(PrintServerException::class);
        LpadminCommands::describeQueue('lab1', 'ok', 'bad;loc');
    }

    public function test_describe_queue_accepts_description_only_location_only_or_both(): void
    {
        $d = LpadminCommands::describeQueue('lab1', 'Lab 1 laser', '');
        $this->assertSame(['lpadmin', '-p', 'lab1', '-D', 'Lab 1 laser'], $d->argv);
        $this->assertTrue(LpadminCommands::isAllowed($d->argv));
        $l = LpadminCommands::describeQueue('lab1', '', 'Room 204');
        $this->assertSame(['lpadmin', '-p', 'lab1', '-L', 'Room 204'], $l->argv);
        $this->assertTrue(LpadminCommands::isAllowed($l->argv));
        $this->assertTrue(LpadminCommands::isAllowed(LpadminCommands::describeQueue('lab1', 'a', 'b')->argv));
        $this->assertFalse(LpadminCommands::isAllowed(['lpadmin', '-p', 'lab1', '-D', 'bad;x']));
        $this->assertFalse(LpadminCommands::isAllowed(['lpadmin', '-p', 'lab1', '-o', 'x']));
        $this->expectException(PrintServerException::class);
        LpadminCommands::describeQueue('lab1', '', '');
    }

    public function test_valid_uris_and_turkish_text_pass(): void
    {
        foreach (['ipp://h.example/printers/a', 'ipps://10.0.0.5:631/printers/lab-1', 'ipp://h.example', 'socket://10.1.2.3:9100'] as $uri) {
            $this->assertTrue(PrintServerValidation::deviceUri($uri), $uri);
        }
        $this->assertTrue(PrintServerValidation::text('Öğrenci laboratuvarı, kat 2'));
    }

    public function test_lpstat_output_is_parsed_and_credentials_are_redacted(): void
    {
        $out = "device for lab1: ipps://alice:s3cret@print.example.org:631/printers/lab1\ndevice for lab2: socket://10.1.2.3:9100\ndevice for bad name: ipp://x/y\ngarbage\ndevice for -x: ipp://h/a\n";
        $parsed = SshPrintServerRunner::parseDevices($out);
        $this->assertSame(['lab1' => 'ipps://***@print.example.org:631/printers/lab1', 'lab2' => 'socket://10.1.2.3:9100'], $parsed);
        $this->assertStringNotContainsString('s3cret', json_encode($parsed));
    }

    public function test_scrub_removes_secrets_uri_credentials_and_control_bytes(): void
    {
        $target = new PinnedSshTarget('h', 22, 'u', 'ab', 'PRIVATE-KEY-BODY', '', 'pass-phrase-1');
        $text = SshPrintServerRunner::scrub("err PRIVATE-KEY-BODY pass-phrase-1 ipp://bob:pw@h/x \x07bell", $target);
        $this->assertSame('err *** *** ipp://***@h/x bell', $text);
    }

    public function test_the_target_cannot_be_serialised_or_dumped_with_secrets(): void
    {
        $target = new PinnedSshTarget('h', 22, 'u', 'ab', 'PRIVATE-KEY-BODY');
        $this->assertStringNotContainsString('PRIVATE-KEY-BODY', print_r($target, true));
        $this->expectException(\LogicException::class);
        serialize($target);
    }
}
