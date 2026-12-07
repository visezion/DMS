<?php

namespace Tests\Feature\Remote;

use App\Domain\Remediation\ProtectionJobGuard;
use App\Integrations\Connectors\GuacamoleConnector;
use App\Integrations\Connectors\MeshCentralConnector;
use App\Integrations\Connectors\Remote\GuacHttp;
use App\Integrations\Connectors\Remote\MeshControl;
use App\Integrations\Connectors\RustDeskConnector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\EventCatalog;
use App\Models\AuditLog;
use App\Models\ConnectorInstance;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\IntegrationOutbox;
use App\Models\JobRun;
use App\Models\Remote\RemoteDeviceLink;
use App\Models\Remote\RemoteSession;
use App\Services\Integrations\ConnectorManager;
use App\Services\Remote\RemoteActor;
use App\Services\Remote\RemoteException;
use App\Services\Remote\RemoteMappingService;
use App\Services\Remote\RemotePolicyService;
use App\Services\Remote\RemoteSessionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class FakeMesh implements MeshControl
{
    /** @var array<int,array{url:string,headers:array,request:array}> */
    public array $calls = [];
    public ?\Closure $reply = null;

    public function request(string $wssUrl, array $headers, array $request, string $expectAction, bool $allowPrivate, int $timeoutSeconds = 15): array
    {
        $this->calls[] = ['url' => $wssUrl, 'headers' => $headers, 'request' => $request];
        if ($this->reply) {
            return ($this->reply)($request);
        }

        return match ($request['action']) {
            'nodes' => ['action' => 'nodes', 'nodes' => ['mesh//g1' => [
                ['_id' => 'node//AAA', 'name' => 'LAB-A', 'host' => 'lab-a.school.local', 'conn' => 1, 'mac' => 'AA-BB-CC-00-00-01'],
                ['_id' => 'node//BBB', 'name' => 'office-b', 'conn' => 0],
                ['_id' => 'node//CCC', 'name' => 'dup', 'conn' => 1],
                ['_id' => 'node//DDD', 'name' => 'unknown-pc', 'conn' => 1],
            ]]],
            'meshes' => ['action' => 'meshes', 'meshes' => [['_id' => 'mesh//g1', 'name' => 'Lab']]],
            'createDeviceShareLink' => ['action' => 'createDeviceShareLink', 'url' => 'https://mesh.example.org/share?c=abc'],
            'createInviteLink' => ['action' => 'createInviteLink', 'url' => '/agentinvite?c=zzz'],
            default => [],
        };
    }
}

class FakeGuac implements GuacHttp
{
    /** @var array<int,array{method:string,url:string,headers:array,json:?array,form:?array}> */
    public array $calls = [];
    public bool $tokenFails = false;
    private ?string $temp = null;

    public function send(string $method, string $url, array $headers, ?array $json, ?array $form, bool $allowPrivate): array
    {
        $this->calls[] = compact('method', 'url', 'headers', 'json', 'form');
        if (str_ends_with($url, '/users') && $method === 'POST') {
            $this->temp = $json['username'];
        }
        if (str_ends_with($url, '/api/tokens') && $method === 'POST') {
            if ($this->tokenFails) {
                return ['status' => 403, 'body' => null];
            }

            return ['status' => 200, 'body' => ['authToken' => ($form['username'] ?? '') === 'svc' ? 'ADMINTOKEN' : 'USERTOKEN', 'dataSource' => 'mysql']];
        }
        if (str_ends_with($url, '/connections') && $method === 'POST') {
            return ['status' => 200, 'body' => ['identifier' => '42']];
        }
        if (str_ends_with($url, '/activeConnections') && $method === 'GET') {
            return ['status' => 200, 'body' => ['ac1' => ['username' => $this->temp ?? 'x']]];
        }

        return ['status' => 204, 'body' => null];
    }

    public function tempUser(): ?string
    {
        foreach ($this->calls as $c) {
            if (str_ends_with($c['url'], '/users') && $c['method'] === 'POST') {
                return $c['json']['username'];
            }
        }

        return null;
    }
}

class RemoteSupportTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private FakeMesh $mesh;
    private FakeGuac $guac;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mesh = new FakeMesh();
        $this->guac = new FakeGuac();
        $this->app->instance(MeshControl::class, $this->mesh);
        $this->app->instance(GuacHttp::class, $this->guac);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    // ---- helpers -----------------------------------------------------------------------------------------------------

    private function makeInstance(string $connector, array $config, array $secrets = [], bool $enabled = true): ConnectorInstance
    {
        $i = new ConnectorInstance(['connector' => $connector, 'name' => ucfirst($connector), 'config' => $config, 'secrets' => $secrets, 'enabled' => $enabled, 'scope' => 'platform']);
        $i->state = $enabled ? 'enabled' : 'disabled';
        $i->save();

        return $i;
    }

    private function mesh(): ConnectorInstance
    {
        return $this->makeInstance('meshcentral', ['server_url' => 'https://mesh.example.org', 'auth_mode' => 'login_key', 'username' => 'dms', 'domain' => ''], ['login_key' => str_repeat('ab', 40)]);
    }

    private function guacInstance(): ConnectorInstance
    {
        return $this->makeInstance('guacamole', ['server_url' => 'https://guac.example.org/guacamole', 'username' => 'svc'], ['password' => 'svc-secret-pw']);
    }

    private function link(Device $d, string $provider, string $externalId = '', array $settings = [], string $status = 'confirmed'): RemoteDeviceLink
    {
        return RemoteDeviceLink::query()->create(['id' => (string) Str::uuid(), 'device_id' => $d->id, 'provider' => $provider, 'external_id' => $externalId, 'match_method' => 'manual', 'status' => $status, 'settings' => $settings ?: null]);
    }

    private function ctx(ConnectorInstance $i): ConnectorContext
    {
        return app(ConnectorManager::class)->context($i);
    }

    private function tech(array $extra = []): \App\Models\User
    {
        return $this->makeUser(array_merge(['remote.view', 'remote.start'], $extra));
    }

    private function auditCount(string $action): int
    {
        return AuditLog::query()->where('action', $action)->count();
    }

    private function answer(RemoteSession $s, string $consent, string $status = 'success'): void
    {
        $run = JobRun::query()->where('job_id', $s->consent_job_id)->firstOrFail();
        $run->update(['status' => $status, 'result_payload' => ['consent' => $consent, 'session_user' => 'LAB\\alice']]);
    }

    // ---- connectors --------------------------------------------------------------------------------------------------

    public function test_manifests_are_registered_and_secrets_are_write_only(): void
    {
        $registry = app(\App\Integrations\ConnectorRegistry::class);
        foreach (['meshcentral', 'guacamole', 'rustdesk'] as $id) {
            $this->assertTrue($registry->has($id));
            $this->assertSame('remote', $registry->manifest($id)->category);
        }
        $this->assertSame(['login_key', 'password'], $registry->manifest('meshcentral')->secretFields());
        $this->assertSame(['public_key'], $registry->manifest('rustdesk')->secretFields());

        $manager = app(ConnectorManager::class);
        $i = $manager->create('guacamole', 'Guac', ['server_url' => 'https://guac.example.org/guacamole', 'username' => 'svc', 'password' => 'hunter2-secret'], 1);
        $view = $manager->viewModel($i);
        $this->assertTrue($view['secrets_set']['password']);
        $this->assertStringNotContainsString('hunter2-secret', json_encode($i->toArray()).json_encode($view));
        $this->assertStringNotContainsString('hunter2-secret', json_encode(AuditLog::query()->get()->toArray()));
    }

    public function test_meshcentral_lists_devices_and_builds_a_time_limited_share_link(): void
    {
        $i = $this->mesh();
        $c = app(MeshCentralConnector::class);
        $devices = $c->listDevices($this->ctx($i));
        $this->assertCount(4, $devices);
        $this->assertSame('Lab', $devices[0]['group']);
        $this->assertTrue($devices[0]['online']);
        $this->assertSame('AA-BB-CC-00-00-01', $devices[0]['mac']);

        Carbon::setTestNow('2026-12-01 10:00:00');
        $issued = $c->issueSession($this->ctx($i), ['external_id' => 'node//AAA'], 'desktop', 30, 'DMS Sam');
        $this->assertSame('https://mesh.example.org/share?c=abc', $issued['url']);
        $req = collect($this->mesh->calls)->last()['request'];
        $this->assertSame('createDeviceShareLink', $req['action']);
        $this->assertSame(2, $req['p']);
        $this->assertSame($req['start'] + 1800, $req['end']);
        $this->assertSame('node//AAA', $req['nodeid']);
        // sign-in uses a cookie built from the key: the key itself never goes on the wire
        $url = collect($this->mesh->calls)->last()['url'];
        $this->assertStringStartsWith('wss://mesh.example.org/control.ashx?auth=', $url);
        $this->assertStringNotContainsString(str_repeat('ab', 40), $url);
        $this->assertSame(1, $c->issueSession($this->ctx($i), ['external_id' => 'node//AAA'], 'terminal', 5, 'x') ? 1 : 0);
        $this->assertSame(1, collect($this->mesh->calls)->last()['request']['p']);
        $this->assertSame(3, (function () use ($c, $i) { $c->issueSession($this->ctx($i), ['external_id' => 'node//AAA'], 'files', 5, 'x'); return collect($this->mesh->calls)->last()['request']['p']; })());
    }

    public function test_meshcentral_login_cookie_is_decryptable_with_the_key(): void
    {
        $key = str_repeat('cd', 40);
        $cookie = MeshCentralConnector::loginCookie($key, 'dms', 'dom', 1000);
        $raw = base64_decode(strtr($cookie, ['@' => '+', '$' => '/']));
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', substr(hex2bin($key), 0, 32), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        $this->assertSame(['userid' => 'user/dom/dms', 'domainid' => 'dom', 'time' => 1000], json_decode((string) $plain, true));
    }

    public function test_meshcentral_rejects_a_link_to_another_host_and_a_bad_node(): void
    {
        $i = $this->mesh();
        $c = app(MeshCentralConnector::class);
        $this->mesh->reply = fn () => ['action' => 'createDeviceShareLink', 'url' => 'https://evil.example.net/x'];
        try {
            $c->issueSession($this->ctx($i), ['external_id' => 'node//AAA'], 'desktop', 5, 'x');
            $this->fail('expected refusal');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('usable session link', $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        $c->issueSession($this->ctx($i), ['external_id' => 'not-a-node'], 'desktop', 5, 'x');
    }

    public function test_meshcentral_agent_install_link_and_password_mode_header(): void
    {
        $i = $this->makeInstance('meshcentral', ['server_url' => 'https://mesh.example.org', 'auth_mode' => 'password', 'username' => 'dms'], ['password' => 'p@ss']);
        $c = app(MeshCentralConnector::class);
        $this->assertSame('https://mesh.example.org/agentinvite?c=zzz', $c->agentInstallLink($this->ctx($i), 'mesh//g1'));
        $this->assertSame(['x-meshauth' => base64_encode('dms').','.base64_encode('p@ss')], collect($this->mesh->calls)->last()['headers']);
        $this->assertTrue($c->health($this->ctx($i))->ok);
    }

    public function test_health_reports_failures_in_plain_words(): void
    {
        $i = $this->makeInstance('meshcentral', ['server_url' => 'https://mesh.example.org', 'auth_mode' => 'login_key', 'username' => 'dms'], []);
        $h = app(MeshCentralConnector::class)->health($this->ctx($i));
        $this->assertFalse($h->ok);
        $this->assertStringContainsString('login key', (string) $h->message);

        $this->guac->tokenFails = true;
        $g = app(GuacamoleConnector::class)->health($this->ctx($this->guacInstance()));
        $this->assertFalse($g->ok);
        $this->assertStringNotContainsString('svc-secret-pw', (string) $g->message);
    }

    public function test_guacamole_creates_a_connection_and_a_one_connection_temporary_user_then_removes_it(): void
    {
        $i = $this->guacInstance();
        $c = app(GuacamoleConnector::class);
        $issued = $c->issueSession($this->ctx($i), ['external_id' => '', 'external_name' => 'LAB-A', 'settings' => ['host' => '10.0.0.5']], 'rdp', 20, 'x');
        $this->assertStringStartsWith('https://guac.example.org/guacamole/#/client/', $issued['url']);
        $this->assertStringContainsString('token=USERTOKEN', $issued['url']);
        $this->assertStringNotContainsString('ADMINTOKEN', $issued['url']);
        $this->assertSame(rtrim(base64_encode("42\0c\0mysql"), '='), GuacamoleConnector::clientId('42', 'mysql'));
        $post = collect($this->guac->calls)->first(fn ($c) => str_ends_with($c['url'], '/connections') && $c['method'] === 'POST');
        $this->assertSame('rdp', $post['json']['protocol']);
        $this->assertSame('10.0.0.5', $post['json']['parameters']['hostname']);
        $this->assertSame('3389', $post['json']['parameters']['port']);
        $perm = collect($this->guac->calls)->first(fn ($c) => $c['method'] === 'PATCH' && str_contains($c['url'], '/permissions'));
        $this->assertSame([['op' => 'add', 'path' => '/connectionPermissions/42', 'value' => 'READ']], $perm['json']);
        $this->assertSame('42', $issued['cleanup']['connection_id']);
        $temp = $issued['cleanup']['temp_user'];
        $this->assertStringStartsWith('dms-', $temp);

        $this->guac->calls = [];
        $c->endSession($this->ctx($i), $issued['cleanup']);
        $methods = collect($this->guac->calls)->map(fn ($x) => $x['method'].' '.parse_url($x['url'], PHP_URL_PATH))->implode(' | ');
        $this->assertStringContainsString('DELETE /guacamole/api/session/data/mysql/users/'.$temp, $methods);
        $this->assertStringContainsString('PATCH /guacamole/api/session/data/mysql/activeConnections', $methods);
    }

    public function test_guacamole_refuses_without_a_host_and_ssh_uses_port_22(): void
    {
        $i = $this->guacInstance();
        $c = app(GuacamoleConnector::class);
        try {
            $c->issueSession($this->ctx($i), ['settings' => []], 'ssh', 5, 'x');
            $this->fail('expected');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('address', $e->getMessage());
        }
        $c->issueSession($this->ctx($i), ['settings' => ['host' => 'pc1.local']], 'ssh', 5, 'x');
        $post = collect($this->guac->calls)->first(fn ($x) => str_ends_with($x['url'], '/connections') && $x['method'] === 'POST');
        $this->assertSame('22', $post['json']['parameters']['port']);
    }

    public function test_rustdesk_only_shows_instructions_and_makes_no_calls(): void
    {
        $i = $this->makeInstance('rustdesk', ['id_server' => 'rd.example.org'], ['public_key' => 'KEY123']);
        $c = app(RustDeskConnector::class);
        $this->assertTrue($c->health($this->ctx($i))->ok);
        $issued = $c->issueSession($this->ctx($i), ['external_id' => '123456789'], 'rustdesk', 30, 'x');
        $this->assertNull($issued['url']);
        $this->assertStringContainsString('123456789', $issued['instructions']);
        $this->assertStringContainsString('rd.example.org', $issued['instructions']);
        $this->assertSame([], $this->mesh->calls);
        $this->assertSame([], $this->guac->calls);
    }

    // ---- mapping -----------------------------------------------------------------------------------------------------

    public function test_matching_suggests_by_mac_and_hostname_and_skips_ambiguous_ones(): void
    {
        $i = $this->mesh();
        $a = $this->makeDevice(['hostname' => 'RENAMED-A', 'tags' => ['inventory' => ['network' => ['adapters' => [['mac' => 'aa:bb:cc:00:00:01', 'name' => 'Ethernet', 'ips' => ['10.0.0.9']]]]]]]);
        $b = $this->makeDevice(['hostname' => 'OFFICE-B.school.local']);
        $this->makeDevice(['hostname' => 'dup']);
        $this->makeDevice(['hostname' => 'DUP']);
        $stats = app(RemoteMappingService::class)->suggest($i, 1);
        $this->assertSame(['listed' => 4, 'suggested' => 2, 'already_linked' => 0, 'unmatched' => 1, 'ambiguous' => 1], $stats);
        $la = RemoteDeviceLink::query()->where('device_id', $a->id)->first();
        $this->assertSame(['mac', 'suggested', 'node//AAA'], [$la->match_method, $la->status, $la->external_id]);
        $this->assertSame('hostname', RemoteDeviceLink::query()->where('device_id', $b->id)->value('match_method'));
        $this->assertNull($a->fresh()->meshcentral_device_id, 'a suggestion must not touch the legacy column');

        // running again does not duplicate
        $this->assertSame(2, app(RemoteMappingService::class)->suggest($i)['already_linked']);
        $this->assertSame(2, RemoteDeviceLink::query()->count());

        app(RemoteMappingService::class)->confirm($la, 1);
        $this->assertSame('node//AAA', $a->fresh()->meshcentral_device_id);
        $this->assertSame(1, $this->auditCount('remote.link.confirmed'));
    }

    public function test_a_suggested_link_cannot_start_a_session_and_manual_links_are_validated(): void
    {
        $this->mesh();
        $d = $this->makeDevice();
        $u = $this->tech();
        $this->link($d, 'meshcentral', 'node//AAA', [], 'suggested');
        try {
            app(RemoteSessionService::class)->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', 'Fix printer');
            $this->fail('expected');
        } catch (RemoteException $e) {
            $this->assertSame('not_linked', $e->errorCode);
        }
        $this->expectException(RemoteException::class);
        app(RemoteMappingService::class)->setManual($d, 'meshcentral', 'bogus', null, [], 1);
    }

    // ---- sessions ----------------------------------------------------------------------------------------------------

    private function sessions(): RemoteSessionService
    {
        return app(RemoteSessionService::class);
    }

    public function test_consent_required_flow_queues_the_agent_job_and_opens_only_after_yes(): void
    {
        $this->mesh();
        $d = $this->makeDevice();
        $this->link($d, 'meshcentral', 'node//AAA');
        $u = $this->tech();
        $s = $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', '  Printer   will not install ');
        $this->assertSame('awaiting_consent', $s->status);
        $this->assertSame('Printer will not install', $s->reason);
        $job = DmsJob::query()->findOrFail($s->consent_job_id);
        $this->assertSame('remote_consent_request', $job->job_type);
        $this->assertSame('consent', $job->payload['mode']);
        $this->assertSame($d->id, $job->target_id);
        $this->assertSame(1, JobRun::query()->where('job_id', $job->id)->count());

        try {
            $this->sessions()->connect(RemoteActor::console($u), $s);
            $this->fail('must not open before the answer');
        } catch (RemoteException $e) {
            $this->assertSame('not_ready', $e->errorCode);
        }
        $this->assertSame([], collect($this->mesh->calls)->where('request.action', 'createDeviceShareLink')->all());

        $this->answer($s, 'granted'); // the JobRun hook records it
        $s->refresh();
        $this->assertSame(['ready', 'granted', 'LAB\\alice'], [$s->status, $s->consent_result, $s->consent_user]);

        $out = $this->sessions()->connect(RemoteActor::console($u), $s);
        $this->assertSame('https://mesh.example.org/share?c=abc', $out['url']);
        $s->refresh();
        $this->assertSame('active', $s->status);
        $this->assertNotNull($s->started_at);
        $this->assertStringNotContainsString('share?c=abc', json_encode($s->toArray()), 'the link is never stored');
        $this->assertStringNotContainsString('share?c=abc', json_encode(AuditLog::query()->get()->toArray()));
        foreach (['remote.session.requested', 'remote.consent.requested', 'remote.consent.recorded', 'remote.session.started'] as $a) {
            $this->assertSame(1, $this->auditCount($a), $a);
        }

        $this->sessions()->end($s, 'technician', RemoteActor::console($u));
        $this->assertSame(['ended', 'technician'], [$s->refresh()->status, $s->ended_by]);
        $this->assertSame(1, $this->auditCount('remote.session.ended'));
    }

    public function test_denied_timeout_and_nobody_signed_in_never_open(): void
    {
        $this->mesh();
        $u = $this->tech();
        foreach (['denied', 'timeout', 'no_user', 'failed'] as $answer) {
            $d = $this->makeDevice();
            $this->link($d, 'meshcentral', 'node//AAA');
            $s = $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', 'Check a thing');
            $this->answer($s, $answer);
            $this->assertSame('declined', $s->refresh()->status, $answer);
            $this->assertSame($answer, $s->consent_result);
        }
    }

    public function test_an_expired_consent_job_counts_as_no(): void
    {
        $this->mesh();
        $d = $this->makeDevice();
        $this->link($d, 'meshcentral', 'node//AAA');
        $u = $this->tech();
        Carbon::setTestNow('2026-12-01 09:00:00');
        $s = $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', 'Slow PC');
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->sessions()->syncConsent($s);
        $this->assertSame(['declined', 'timeout'], [$s->refresh()->status, $s->consent_result]);
    }

    public function test_notify_only_opens_straight_away_and_unattended_needs_its_permission(): void
    {
        $this->mesh();
        $policies = app(RemotePolicyService::class);
        $d = $this->makeDevice();
        $g = $this->makeGroup([$d->id]);
        $this->link($d, 'meshcentral', 'node//AAA');
        $policies->save($g->id, ['mode' => 'notify_only', 'max_minutes' => 15], 1);
        $u = $this->tech();
        $s = $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'terminal', 'Quick check');
        $this->assertSame('ready', $s->status);
        $this->assertSame('notify', DmsJob::query()->find($s->consent_job_id)->payload['mode']);
        $this->assertSame(15, $s->max_minutes);
        $this->sessions()->cancel(RemoteActor::console($u), $s);

        $policies->save($g->id, ['mode' => 'unattended_allowed'], 1);
        // without remote.unattended the person is still asked
        $s2 = $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', 'Lab check');
        $this->assertSame(['awaiting_consent', false], [$s2->status, $s2->unattended]);
        $this->sessions()->cancel(RemoteActor::console($u), $s2);

        $admin = $this->tech(['remote.unattended']);
        $s3 = $this->sessions()->request(RemoteActor::console($admin), $d, 'meshcentral', 'desktop', 'Lab check');
        $this->assertSame(['ready', true, 'not_required', null], [$s3->status, $s3->unattended, $s3->consent_result, $s3->consent_job_id]);
        $this->assertSame(0, DmsJob::query()->where('job_type', 'remote_consent_request')->where('created_by', $admin->id)->count());
        $this->sessions()->connect(RemoteActor::console($admin), $s3);
        $this->assertSame('active', $s3->refresh()->status);
    }

    public function test_strictest_group_rule_wins(): void
    {
        $d = $this->makeDevice();
        $g1 = $this->makeGroup([$d->id], 'A');
        $g2 = $this->makeGroup([$d->id], 'B');
        $p = app(RemotePolicyService::class);
        $p->save($g1->id, ['mode' => 'unattended_allowed', 'max_minutes' => 120], 1);
        $p->save($g2->id, ['mode' => 'notify_only', 'max_minutes' => 30, 'require_approval' => true], 1);
        $e = $p->effectiveFor($d);
        $this->assertSame(['notify_only', true, 30], [$e['mode'], $e['require_approval'], $e['max_minutes']]);
        $this->assertSame('consent_required', $p->effectiveFor($this->makeDevice())['mode'], 'no rule means ask');
    }

    public function test_approval_needs_the_unattended_permission_and_the_requester_may_approve_with_a_password(): void
    {
        $this->mesh();
        $d = $this->makeDevice();
        $g = $this->makeGroup([$d->id]);
        $this->link($d, 'meshcentral', 'node//AAA');
        app(RemotePolicyService::class)->save($g->id, ['mode' => 'consent_required', 'require_approval' => true], 1);

        // Without a confirmation (or without the permission) the request waits.
        $u = $this->tech(['remote.unattended']);
        $s = $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', 'Needs approval');
        $this->assertSame('awaiting_approval', $s->status);
        $this->assertNull($s->consent_job_id);

        $weak = $this->tech();
        try {
            $this->sessions()->approve(RemoteActor::console($weak), $s);
            $this->fail('permission');
        } catch (RemoteException $e) {
            $this->assertSame('forbidden', $e->errorCode);
        }
        // No second-person rule: the requester approves their own pending request.
        $this->sessions()->approve(RemoteActor::console($u), $s);
        $s->refresh();
        $this->assertSame(['awaiting_consent', $u->id], [$s->status, $s->approved_by]);
        $this->assertSame(1, $this->auditCount('remote.session.approved'));
    }

    public function test_requesting_with_a_required_approval_asks_for_your_password_and_approves_at_once(): void
    {
        $this->mesh();
        $d = $this->makeDevice();
        $g = $this->makeGroup([$d->id]);
        $this->link($d, 'meshcentral', 'node//AAA');
        app(RemotePolicyService::class)->save($g->id, ['mode' => 'consent_required', 'require_approval' => true], 1);
        $u = $this->tech(['remote.start', 'remote.unattended']);
        $this->actingAs($u);
        $url = route('admin.remote.sessions.store', ['deviceId' => $d->id]);
        $body = ['provider' => 'meshcentral', 'method' => 'desktop', 'reason' => 'Printer will not install'];

        $this->post($url, $body + ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, \App\Models\Remote\RemoteSession::query()->count());
        $this->assertSame(1, $this->auditCount('remote.session.request.denied'));

        $this->post($url, $body + ['confirm_password' => 'password'])->assertSessionHasNoErrors();
        $s = \App\Models\Remote\RemoteSession::query()->firstOrFail();
        $this->assertSame(['awaiting_consent', $u->id], [$s->status, $s->approved_by]);
        $this->assertSame(1, $this->auditCount('remote.session.request.confirmed'));
        $this->assertSame(1, $this->auditCount('remote.session.approved'));
    }

    public function test_the_approve_button_asks_for_a_password(): void
    {
        $this->mesh();
        $d = $this->makeDevice();
        $g = $this->makeGroup([$d->id]);
        $this->link($d, 'meshcentral', 'node//AAA');
        app(RemotePolicyService::class)->save($g->id, ['mode' => 'consent_required', 'require_approval' => true], 1);
        $u = $this->tech(['remote.start', 'remote.unattended']);
        $s = $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', 'Needs approval');
        $this->actingAs($u);
        $url = route('admin.remote.sessions.approve', ['id' => $s->id]);

        $this->post($url, ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame('awaiting_approval', $s->fresh()->status);
        $this->post($url, ['confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame('awaiting_consent', $s->fresh()->status);
        $this->assertSame(1, $this->auditCount('remote.session.approve.confirmed'));
    }

    public function test_reason_is_required_and_busy_devices_are_refused(): void
    {
        $this->mesh();
        $d = $this->makeDevice();
        $this->link($d, 'meshcentral', 'node//AAA');
        $u = $this->tech();
        try {
            $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', ' ab ');
            $this->fail('reason');
        } catch (RemoteException $e) {
            $this->assertSame('reason_required', $e->errorCode);
        }
        $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', 'A real reason');
        try {
            $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'files', 'Another reason');
            $this->fail('busy');
        } catch (RemoteException $e) {
            $this->assertSame('busy', $e->errorCode);
        }
        $this->expectException(RemoteException::class);
        $this->sessions()->request(RemoteActor::console($u), $this->makeDevice(), 'meshcentral', 'nonsense', 'A real reason');
    }

    public function test_ai_and_automation_can_never_start_approve_or_open_a_session(): void
    {
        $this->mesh();
        $d = $this->makeDevice();
        $this->link($d, 'meshcentral', 'node//AAA');
        $u = $this->tech(['remote.unattended']);
        $s = $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', 'Human started');
        foreach (['ai', 'api', 'automation'] as $source) {
            $actor = RemoteActor::automation($source);
            foreach ([fn () => $this->sessions()->request($actor, $d, 'meshcentral', 'desktop', 'AI says so'), fn () => $this->sessions()->connect($actor, $s), fn () => $this->sessions()->approve($actor, $s), fn () => $this->sessions()->cancel($actor, $s)] as $call) {
                try {
                    $call();
                    $this->fail('automation must be refused');
                } catch (RemoteException $e) {
                    $this->assertSame('person_required', $e->errorCode);
                }
            }
        }
        $this->assertSame(1, RemoteSession::query()->count());
        $this->assertGreaterThanOrEqual(4, $this->auditCount('remote.session.refused_automation'));

        // the agent job is also off limits for remediation / autonomy and for the generic job endpoint
        $violation = ProtectionJobGuard::violation('remote_consent_request', []);
        $this->assertSame('remote_support_person_only', $violation['code'] ?? null);
        $admin = $this->makeSuperAdmin();
        $this->withHeaders($this->bearer($admin))->postJson('/api/v1/admin/jobs', ['job_type' => 'remote_consent_request', 'payload' => ['technician' => 'x'], 'target_type' => 'device', 'target_id' => $d->id])->assertStatus(403);
    }

    public function test_only_the_requester_opens_the_session_and_expiry_ends_it(): void
    {
        $this->mesh();
        $d = $this->makeDevice();
        $g = $this->makeGroup([$d->id]);
        app(RemotePolicyService::class)->save($g->id, ['mode' => 'notify_only', 'max_minutes' => 10], 1);
        $this->link($d, 'meshcentral', 'node//AAA');
        $u = $this->tech();
        $s = $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', 'Look at it');
        try {
            $this->sessions()->connect(RemoteActor::console($this->tech()), $s);
            $this->fail('other person');
        } catch (RemoteException $e) {
            $this->assertSame('not_owner', $e->errorCode);
        }
        Carbon::setTestNow('2026-12-01 10:00:00');
        $this->sessions()->connect(RemoteActor::console($u), $s);
        $this->assertSame('2026-12-01 10:10:00', $s->refresh()->expires_at->format('Y-m-d H:i:s'));
        Carbon::setTestNow('2026-12-01 10:11:00');
        $this->assertSame(1, $this->sessions()->sweep());
        $this->assertSame(['ended', 'expiry'], [$s->refresh()->status, $s->ended_by]);
    }

    public function test_guacamole_session_cleans_up_the_temporary_user_and_remembers_the_connection(): void
    {
        $this->guacInstance();
        $d = $this->makeDevice();
        $g = $this->makeGroup([$d->id]);
        app(RemotePolicyService::class)->save($g->id, ['mode' => 'notify_only'], 1);
        $l = $this->link($d, 'guacamole', '', ['host' => '10.1.1.1']);
        $u = $this->tech();
        $s = $this->sessions()->request(RemoteActor::console($u), $d, 'guacamole', 'rdp', 'Remote repair');
        $out = $this->sessions()->connect(RemoteActor::console($u), $s);
        $this->assertStringContainsString('token=USERTOKEN', $out['url']);
        $this->assertSame('42', $l->refresh()->external_id);
        $this->assertNotEmpty($s->refresh()->cleanup);
        $this->guac->calls = [];
        $this->sessions()->end($s, 'technician', RemoteActor::console($u));
        $this->assertNull($s->refresh()->cleanup);
        $this->assertTrue(collect($this->guac->calls)->contains(fn ($c) => $c['method'] === 'DELETE' && str_contains($c['url'], '/users/dms-')));
    }

    public function test_session_started_event_reaches_the_integrations_outbox(): void
    {
        $this->mesh();
        $webhook = $this->makeInstance('webhook', ['url' => 'https://hooks.example.org/x'], ['secret' => 'shh']);
        app(\App\Services\Integrations\NotificationRouter::class)->setRoutes(EventCatalog::REMOTE_SESSION_STARTED, [$webhook->id]);
        $d = $this->makeDevice();
        $g = $this->makeGroup([$d->id]);
        app(RemotePolicyService::class)->save($g->id, ['mode' => 'notify_only'], 1);
        $this->link($d, 'meshcentral', 'node//AAA');
        $u = $this->tech();
        $s = $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', 'Event check');
        $this->sessions()->connect(RemoteActor::console($u), $s);
        $this->sessions()->connect(RemoteActor::console($u), $s); // second link for the same session: no second event
        $rows = IntegrationOutbox::query()->where('event_type', 'remote.session_started')->get();
        $this->assertCount(1, $rows);
        $this->assertStringNotContainsString('share?c=abc', json_encode($rows->first()->payload));
        $this->assertSame('Event check', $rows->first()->payload['data']['reason']);
    }

    // ---- pages and permissions ---------------------------------------------------------------------------------------

    public function test_pages_and_actions_are_permission_guarded(): void
    {
        $this->mesh();
        $d = $this->makeDevice();
        $this->link($d, 'meshcentral', 'node//AAA');

        $this->actingAs($this->makeUser([]));
        $this->get(route('admin.remote.sessions'))->assertForbidden();

        $viewer = $this->makeUser(['remote.view', 'devices.read']);
        $this->actingAs($viewer);
        $this->get(route('admin.remote.sessions'))->assertOk()->assertSee('data-remote-sessions', false);
        $this->get(route('admin.remote.links'))->assertOk();
        $this->get(route('admin.remote.rules'))->assertOk();
        $this->post(route('admin.remote.sessions.store', ['deviceId' => $d->id]), ['provider' => 'meshcentral', 'method' => 'desktop', 'reason' => 'Viewer tries'])->assertForbidden();
        $this->post(route('admin.remote.rules.save'), ['mode' => 'notify_only'])->assertForbidden();
        $this->get(route('admin.devices.show', ['deviceId' => $d->id]))->assertOk()->assertSee('data-remote-card', false)->assertDontSee('data-remote-start', false);

        $tech = $this->tech(['devices.read']);
        $this->actingAs($tech);
        $this->get(route('admin.devices.show', ['deviceId' => $d->id]))->assertOk()->assertSee('data-remote-start', false);
        $resp = $this->post(route('admin.remote.sessions.store', ['deviceId' => $d->id]), ['provider' => 'meshcentral', 'method' => 'desktop', 'reason' => 'x']);
        $resp->assertSessionHas('remote_error');
        $resp = $this->post(route('admin.remote.sessions.store', ['deviceId' => $d->id]), ['provider' => 'meshcentral', 'method' => 'desktop', 'reason' => 'Printer is broken']);
        $s = RemoteSession::query()->firstOrFail();
        $resp->assertRedirect(route('admin.remote.sessions.show', ['id' => $s->id]));
        $this->get(route('admin.remote.sessions.show', ['id' => $s->id]))->assertOk()->assertSee('Waiting for the person at the PC', false);
        $this->get(route('admin.remote.sessions'))->assertOk()->assertSee('Printer is broken');
    }

    public function test_connect_redirects_to_the_link_without_caching_or_referrer(): void
    {
        $this->mesh();
        $d = $this->makeDevice();
        $g = $this->makeGroup([$d->id]);
        app(RemotePolicyService::class)->save($g->id, ['mode' => 'notify_only'], 1);
        $this->link($d, 'meshcentral', 'node//AAA');
        $u = $this->tech();
        $this->actingAs($u);
        $s = $this->sessions()->request(RemoteActor::console($u), $d, 'meshcentral', 'desktop', 'Redirect check');
        $r = $this->post(route('admin.remote.sessions.connect', ['id' => $s->id]));
        $r->assertRedirect('https://mesh.example.org/share?c=abc');
        $this->assertSame('no-referrer', $r->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('no-store', (string) $r->headers->get('Cache-Control'));
    }

    public function test_legacy_column_still_searchable_and_permissions_exist(): void
    {
        $this->assertSame(3, \App\Models\Permission::query()->whereIn('slug', ['remote.view', 'remote.start', 'remote.unattended'])->count());
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('devices', 'meshcentral_device_id'));
    }
}
