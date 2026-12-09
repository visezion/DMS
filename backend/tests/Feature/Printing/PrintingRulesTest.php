<?php

namespace Tests\Feature\Printing;

use App\Models\ConnectorInstance;
use App\Services\Printing\PrintingRules;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Every validation rule of docs/strategy/PRINTING.md: valid values and injection attempts. */
class PrintingRulesTest extends TestCase
{
    public function test_constants_and_job_type(): void
    {
        $this->assertSame('print_sync', PrintingRules::JOB_SYNC);
        $this->assertSame('1.10.0', PrintingRules::MIN_AGENT_VERSION);
        $this->assertTrue(PrintingRules::isPrintJobType('print_sync'));
        $this->assertFalse(PrintingRules::isPrintJobType('install_package'));
        $this->assertFalse(PrintingRules::isPrintJobType(null));
        $this->assertTrue(PrintingRules::disablesAutoRetry('print_sync'));
        $this->assertFalse(PrintingRules::disablesAutoRetry('install_package'));
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function names(): array
    {
        return [
            'plain' => ['Lab 1 Printer', true], 'parens' => ['HP (2nd floor)-A.1', true], 'single char' => ['A', true], '64 chars' => [str_repeat('a', 64), true],
            '65 chars' => [str_repeat('a', 65), false], 'empty' => ['', false], 'leading space' => [' Lab', false], 'leading dash' => ['-Lab', false],
            'quote' => ['Lab"1', false], 'single quote' => ["Lab'1", false], 'backslash' => ['Lab\\1', false], 'slash' => ['Lab/1', false], 'semicolon' => ['a;b', false],
            'at' => ['a@b', false], 'dollar' => ['a$b', false], 'backtick' => ['a`b', false], 'newline' => ["Lab\n", false], 'tab' => ["a\tb", false], 'unicode' => ['Laboratuvar Yazıcı', false],
        ];
    }

    #[DataProvider('names')]
    public function test_name(string $value, bool $valid): void
    {
        $this->assertSame($valid, PrintingRules::name($value), json_encode($value));
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function hosts(): array
    {
        return [
            'fqdn' => ['print.example.org', true], 'short' => ['print', true], 'ipv4' => ['10.1.2.3', true], 'hyphen' => ['my-print-1.lab.example', true],
            'empty' => ['', false], 'ipv6' => ['[::1]', false], 'ipv6 bare' => ['::1', false], 'userinfo' => ['user@host', false], 'userinfo colon' => ['user:pw@host', false],
            'port' => ['host:631', false], 'slash' => ['host/path', false], 'backslash' => ['\\\\host', false], 'space' => ['host name', false], 'leading dot' => ['.host', false],
            'leading dash' => ['-host', false], 'double dot' => ['a..b', false], 'newline' => ["host\n", false], 'quote' => ['host"x', false], 'semicolon' => ['host;rm', false],
            'too long label' => [str_repeat('a', 64), false], 'underscore' => ['my_host', false],
        ];
    }

    #[DataProvider('hosts')]
    public function test_host(string $value, bool $valid): void
    {
        $this->assertSame($valid, PrintingRules::host($value), json_encode($value));
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function queues(): array
    {
        return [
            'plain' => ['lab1-laser', true], 'dots' => ['lab1.laser_2', true], '80 chars' => [str_repeat('q', 80), true], '81 chars' => [str_repeat('q', 81), false],
            'empty' => ['', false], 'space' => ['lab 1', false], 'quote' => ['lab"1', false], 'single quote' => ["lab'1", false], 'slash' => ['a/b', false], 'backslash' => ['a\\b', false],
            'at' => ['a@b', false], 'comma' => ['a,b', false], 'leading dash' => ['-lab', false], 'leading dot' => ['.lab', false], 'semicolon' => ['a;b', false], 'newline' => ["lab\n", false],
            'dollar' => ['a$b', false],
        ];
    }

    #[DataProvider('queues')]
    public function test_queue(string $value, bool $valid): void
    {
        $this->assertSame($valid, PrintingRules::queue($value), json_encode($value));
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function drivers(): array
    {
        return [
            'empty' => ['', true], 'hp' => ['HP Universal Printing PCL 6', true], 'slash is not allowed' => ['Generic / Text Only', false],
            'plus comma' => ['Canon iR-ADV C5535 (v1.2), x+y', true], 'parens' => ['Brother HL-L2350DW series (Class Driver)', true],
            'leading space' => [' HP', false], 'quote' => ['HP"x', false], 'backslash' => ['HP\\x', false],
            'semicolon' => ['HP;calc', false], 'pipe' => ['HP|x', false], 'newline' => ["HP\n", false], '200 chars' => [str_repeat('d', 200), true], '201 chars' => [str_repeat('d', 201), false],
            'ampersand' => ['A&B', false], 'dollar' => ['$(x)', false],
        ];
    }

    #[DataProvider('drivers')]
    public function test_driver(string $value, bool $valid): void
    {
        $this->assertSame($valid, PrintingRules::driver($value), json_encode($value));
    }

    public function test_port_and_protocol(): void
    {
        foreach ([1, 631, 9100, 65535, '9100'] as $ok) {
            $this->assertTrue(PrintingRules::port($ok), json_encode($ok));
        }
        foreach ([0, 65536, -1, '0', '65536', '', 'abc', '91 00', '9100 ', "9100\n", 9100.5, null, true, [], '1e3', '0x10'] as $bad) {
            $this->assertFalse(PrintingRules::port($bad), json_encode($bad));
        }
        $this->assertTrue(PrintingRules::protocol('raw'));
        $this->assertTrue(PrintingRules::protocol('lpr'));
        foreach (['RAW', 'lpr ', '', 'ipp', null, 1] as $bad) {
            $this->assertFalse(PrintingRules::protocol($bad), json_encode($bad));
        }
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function ippUrls(): array
    {
        return [
            'ipps cups' => ['ipps://print.example.org:631/printers/lab1', true], 'ipp no port' => ['ipp://10.0.0.9/printers/lab1', true], 'root path' => ['ipp://printer.lab/', true],
            'ipp print path' => ['ipp://printer.lab/ipp/print', true], 'port 1' => ['ipp://h:1/p', true], 'port 65535' => ['ipp://h:65535/p', true],
            'http' => ['http://h/p', false], 'https' => ['https://h/p', false], 'file' => ['file:///etc/passwd', false], 'no scheme' => ['h/p', false], 'uppercase scheme' => ['IPP://h/p', false],
            'userinfo' => ['ipp://user@h/p', false], 'userinfo pw' => ['ipps://user:pw@h:631/p', false], 'userinfo trick' => ['ipp://good.example@evil.example/p', false],
            'query' => ['ipp://h/p?x=1', false], 'fragment' => ['ipp://h/p#x', false], 'port 0' => ['ipp://h:0/p', false], 'port 65536' => ['ipp://h:65536/p', false],
            'port letters' => ['ipp://h:ab/p', false], 'empty port' => ['ipp://h:/p', false], 'ipv6' => ['ipp://[::1]:631/p', false], 'no path' => ['ipp://h', false], 'space' => ['ipp://h/p q', false],
            'quote' => ['ipp://h/p"x', false], 'backslash' => ['ipp://h/p\\x', false], 'percent' => ['ipp://h/p%20x', false], 'newline' => ["ipp://h/p\n", false], 'empty' => ['', false],
            'path too long' => ['ipp://h/'.str_repeat('a', 201), false], 'dotdot host' => ['ipp://a..b/p', false], 'semicolon' => ['ipp://h/p;x', false],
        ];
    }

    #[DataProvider('ippUrls')]
    public function test_ipp_url(string $value, bool $valid): void
    {
        $this->assertSame($valid, PrintingRules::ippUrl($value), json_encode($value));
    }

    public function test_ipp_url_parts(): void
    {
        $this->assertSame(['scheme' => 'ipps', 'host' => 'print.example.org', 'port' => 631, 'path' => '/printers/lab1'], PrintingRules::parseIppUrl('ipps://print.example.org:631/printers/lab1'));
        $this->assertNull(PrintingRules::parseIppUrl('ipp://h/p')['port']);
        $this->assertNull(PrintingRules::parseIppUrl(null));
        $this->assertNull(PrintingRules::parseIppUrl(['ipp://h/p']));
    }

    public function test_papercut_config(): void
    {
        $ok = ['server-name' => 'papercut.example.org', 'server-ip' => '', 'server-port' => '9191'];
        $this->assertTrue(PrintingRules::paperCutConfig($ok));
        $this->assertTrue(PrintingRules::paperCutConfig(['server-name' => '', 'server-ip' => '10.0.0.4', 'server-port' => '1']));
        $bad = [
            'extra key' => $ok + ['run' => 'calc'], 'missing key' => ['server-name' => 'a', 'server-port' => '9191'], 'int port' => [...$ok, 'server-port' => 9191],
            'port 0' => [...$ok, 'server-port' => '0'], 'port 70000' => [...$ok, 'server-port' => '70000'], 'port text' => [...$ok, 'server-port' => '91a'], 'port newline' => [...$ok, 'server-port' => "9191\n"],
            'name injection' => [...$ok, 'server-name' => 'a b;c'], 'ip userinfo' => [...$ok, 'server-ip' => 'u@10.0.0.1'], 'name null' => [...$ok, 'server-name' => null],
            'name newline' => [...$ok, 'server-name' => "host\nserver-port=1"],
        ];
        foreach ($bad as $label => $config) {
            $this->assertFalse(PrintingRules::paperCutConfig($config), $label);
        }
        $this->assertFalse(PrintingRules::paperCutConfig('x'));
    }

    public function test_build_cups_ipp_url(): void
    {
        $cups = new ConnectorInstance(['connector' => 'cups', 'config' => ['host' => 'print.example.org', 'ipp_port' => 631, 'use_tls' => true]]);
        $this->assertSame('ipps://print.example.org:631/printers/lab1', PrintingRules::buildCupsIppUrl($cups, 'lab1'));
        $plain = new ConnectorInstance(['connector' => 'cups', 'config' => ['host' => '10.0.0.2', 'ipp_port' => 8631, 'use_tls' => false]]);
        $this->assertSame('ipp://10.0.0.2:8631/printers/lab.1', PrintingRules::buildCupsIppUrl($plain, 'lab.1'));
        $defaults = new ConnectorInstance(['connector' => 'cups', 'config' => ['host' => 'print']]);
        $this->assertSame('ipps://print:631/printers/q', PrintingRules::buildCupsIppUrl($defaults, 'q'));
        $this->assertTrue(PrintingRules::ippUrl(PrintingRules::buildCupsIppUrl($cups, 'lab1')));

        foreach (['', 'a b', 'a/b', '-x', "q\n", 'a@b'] as $badQueue) {
            try {
                PrintingRules::buildCupsIppUrl($cups, $badQueue);
                $this->fail('queue '.json_encode($badQueue).' should be refused');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        foreach ([['connector' => 'smb_print_server', 'config' => ['host' => 'h']], ['connector' => 'cups', 'config' => ['host' => 'u@h']], ['connector' => 'cups', 'config' => []], ['connector' => 'cups', 'config' => ['host' => 'h', 'ipp_port' => 70000]]] as $attrs) {
            try {
                PrintingRules::buildCupsIppUrl(new ConnectorInstance($attrs), 'q');
                $this->fail('connector '.json_encode($attrs).' should be refused');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_printer_errors_per_kind(): void
    {
        $this->assertSame([], PrintingRules::printerErrors(['name' => 'Lab 1', 'kind' => 'ipp', 'ipp_url' => 'ipps://print.example.org:631/printers/lab1']));
        $this->assertSame([], PrintingRules::printerErrors(['name' => 'Lab 1', 'kind' => 'ipp', 'connector_instance_id' => 'x', 'queue_name' => 'lab1']));
        $this->assertSame([], PrintingRules::printerErrors(['name' => 'Lab 1', 'kind' => 'smb', 'connector_instance_id' => 'x', 'queue_name' => 'lab1', 'driver_name' => 'HP Universal Printing PCL 6']));
        $this->assertSame([], PrintingRules::printerErrors(['name' => 'Room 204', 'kind' => 'tcpip', 'host' => '10.1.2.3', 'port' => 9100, 'protocol' => 'raw', 'driver_name' => 'Generic Text Only']));

        $this->assertArrayHasKey('name', PrintingRules::printerErrors(['name' => 'a"b', 'kind' => 'ipp', 'ipp_url' => 'ipp://h/p']));
        $this->assertArrayHasKey('kind', PrintingRules::printerErrors(['name' => 'a', 'kind' => 'usb']));
        $this->assertArrayHasKey('ipp_url', PrintingRules::printerErrors(['name' => 'a', 'kind' => 'ipp', 'ipp_url' => 'http://h/p']));
        $this->assertArrayHasKey('ipp_url', PrintingRules::printerErrors(['name' => 'a', 'kind' => 'ipp']));
        $this->assertArrayHasKey('connector_instance_id', PrintingRules::printerErrors(['name' => 'a', 'kind' => 'smb', 'queue_name' => 'q']));
        $this->assertArrayHasKey('queue_name', PrintingRules::printerErrors(['name' => 'a', 'kind' => 'smb', 'connector_instance_id' => 'x', 'queue_name' => 'a b']));
        $this->assertArrayHasKey('host', PrintingRules::printerErrors(['name' => 'a', 'kind' => 'tcpip', 'host' => 'u@h', 'driver_name' => 'D']));
        $this->assertArrayHasKey('port', PrintingRules::printerErrors(['name' => 'a', 'kind' => 'tcpip', 'host' => 'h', 'port' => 0, 'driver_name' => 'D']));
        $this->assertArrayHasKey('protocol', PrintingRules::printerErrors(['name' => 'a', 'kind' => 'tcpip', 'host' => 'h', 'protocol' => 'ftp', 'driver_name' => 'D']));
        $this->assertArrayHasKey('lpr_queue', PrintingRules::printerErrors(['name' => 'a', 'kind' => 'tcpip', 'host' => 'h', 'lpr_queue' => 'a b', 'driver_name' => 'D']));
        $this->assertArrayHasKey('driver_name', PrintingRules::printerErrors(['name' => 'a', 'kind' => 'tcpip', 'host' => 'h']));
        $this->assertArrayHasKey('driver_name', PrintingRules::printerErrors(['name' => 'a', 'kind' => 'smb', 'connector_instance_id' => 'x', 'queue_name' => 'q', 'driver_name' => 'D;calc']));
    }
}
