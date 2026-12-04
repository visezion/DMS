<?php

namespace Tests\Unit\Identity;

use App\Services\Identity\Logon\DomainJoinCommand;
use PHPUnit\Framework\TestCase;

class DomainJoinCommandTest extends TestCase
{
    public function test_the_lab_domain_gives_the_dns_and_join_one_liner_without_a_password(): void
    {
        $j = DomainJoinCommand::build('DMSLAB.CIU.LOCAL', 'DMSLAB', ['172.16.43.124']);

        $this->assertSame('dmslab.ciu.local', $j['domain']);
        $this->assertSame('DMSLAB\\Administrator', $j['account']);
        $this->assertSame(['172.16.43.124'], $j['dns']);
        $this->assertSame("Get-NetAdapter | Where-Object Status -eq 'Up' | Set-DnsClientServerAddress -ServerAddresses 172.16.43.124; Add-Computer -DomainName dmslab.ciu.local -Credential DMSLAB\\Administrator -Restart", $j['command']);
        $this->assertSame('Resolve-DnsName dmslab.ciu.local', $j['check']);
    }

    public function test_domain_controllers_given_by_name_are_resolved_and_duplicates_dropped(): void
    {
        $resolve = fn (string $name): array => ['dc1.school.example' => ['10.0.0.5'], 'dc2.school.example' => ['10.0.0.6', '10.0.0.5']][$name] ?? [];
        $j = DomainJoinCommand::build('school.example', 'school', ['dc1.school.example', 'dc2.school.example', 'gone.school.example'], $resolve);

        $this->assertSame(['10.0.0.5', '10.0.0.6'], $j['dns']);
        $this->assertStringContainsString('-ServerAddresses 10.0.0.5,10.0.0.6;', $j['command']);
        $this->assertSame('SCHOOL\\Administrator', $j['account']);
    }

    public function test_without_a_usable_dc_address_only_the_join_is_generated(): void
    {
        $j = DomainJoinCommand::build('school.example', '', ['unknown.example'], fn () => []);

        $this->assertSame([], $j['dns']);
        $this->assertSame('Add-Computer -DomainName school.example -Credential SCHOOL\\Administrator -Restart', $j['command']);
    }

    public function test_settings_cannot_inject_powershell(): void
    {
        $this->assertNull(DomainJoinCommand::build('evil.example; Remove-Item C:\\ -Recurse', 'X', []));
        $this->assertNull(DomainJoinCommand::build('nodots', 'X', []));
        $this->assertNull(DomainJoinCommand::build('', '', []));

        $j = DomainJoinCommand::build('school.example', 'A$(calc)', ['10.0.0.1; calc', '$(calc)', '10.0.0.2'], fn () => ['1.2.3.4; calc']);
        $this->assertSame('SCHOOL\\Administrator', $j['account']); // a bad NetBIOS name falls back to the first DNS label
        $this->assertSame(['10.0.0.2'], $j['dns']);
        $this->assertStringNotContainsString('calc', $j['command']);
    }
}
