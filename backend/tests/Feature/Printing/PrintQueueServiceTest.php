<?php

namespace Tests\Feature\Printing;

use App\Models\AuditLog;
use App\Models\ConnectorInstance;
use App\Services\Printing\Server\PrintQueueService;
use App\Services\Printing\Server\PrintServerException;
use App\Services\Printing\Server\PrintServerRunner;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\FakePrintServerRunner;
use Tests\TestCase;

class PrintQueueServiceTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'PRIVATE-KEY-BODY-0042';

    protected function setUp(): void
    {
        parent::setUp();
        FakePrintServerRunner::reset();
        $this->app->bind(PrintServerRunner::class, FakePrintServerRunner::class);
        if (! Schema::hasTable('print_server_changes')) {
            // Stand-in for the table the printing tables migration creates (same columns as the contract).
            Schema::create('print_server_changes', function (Blueprint $t) {
                $t->uuid('id')->primary();
                $t->uuid('tenant_id')->nullable();
                $t->uuid('connector_instance_id');
                $t->string('action', 20);
                $t->string('queue_name')->nullable();
                $t->json('before')->nullable();
                $t->json('after')->nullable();
                $t->string('status', 10);
                $t->text('error')->nullable();
                $t->unsignedInteger('duration_ms')->default(0);
                $t->unsignedBigInteger('actor_user_id')->nullable();
                $t->timestamp('created_at')->nullable();
            });
        }
    }

    private function server(array $config = [], string $connector = 'cups'): ConnectorInstance
    {
        return ConnectorInstance::query()->create([
            'connector' => $connector, 'name' => 'CUPS', 'scope' => 'tenant', 'enabled' => true, 'state' => 'enabled',
            'config' => array_merge(['host' => 'print.example.org', 'ssh_enabled' => true, 'ssh_user' => 'dms', 'ssh_host_key_sha256' => str_repeat('ab', 32)], $config),
            'secrets' => ['ssh_private_key' => self::KEY],
        ]);
    }

    public function test_import_lists_queues_read_only_with_credentials_redacted(): void
    {
        FakePrintServerRunner::$stdout['list_devices'] = "device for lab1: ipps://u:pw@print.example.org/printers/lab1\ndevice for lab2: socket://10.0.0.9:9100\n";
        $queues = app(PrintQueueService::class)->import($this->server(), 1);
        $this->assertSame(['lab1' => 'ipps://***@print.example.org/printers/lab1', 'lab2' => 'socket://10.0.0.9:9100'], $queues);
        $this->assertSame([['lpstat', '-v']], array_column(FakePrintServerRunner::$calls, 'argv'));
        $this->assertSame('import', DB::table('print_server_changes')->value('action'));
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_create_queue_runs_only_lpadmin_and_records_change_and_audit_without_secrets(): void
    {
        $instance = $this->server();
        app(PrintQueueService::class)->createQueue($instance, 'lab1', 'ipps://print2.example.org:631/printers/lab1', 'Lab 1 laser', 'Room 204', 7);
        $this->assertSame([
            ['lpadmin', '-p', 'lab1', '-E', '-v', 'ipps://print2.example.org:631/printers/lab1', '-m', 'everywhere'],
            ['lpadmin', '-p', 'lab1', '-D', 'Lab 1 laser', '-L', 'Room 204'],
        ], array_column(FakePrintServerRunner::$calls, 'argv'));
        $this->assertSame('print.example.org', FakePrintServerRunner::$calls[0]['host']);
        $row = DB::table('print_server_changes')->first();
        $this->assertSame(['create_queue', 'lab1', 'ok', 7, $instance->tenant_id], [$row->action, $row->queue_name, $row->status, (int) $row->actor_user_id, $row->tenant_id]);
        $audit = AuditLog::query()->where('action', 'printing.queue.created')->sole();
        $this->assertSame($instance->id, $audit->entity_id);
        $this->assertStringNotContainsString(self::KEY, json_encode([$row, $audit->toArray()]));
    }

    public function test_create_queue_with_only_a_description_or_only_a_location(): void
    {
        $instance = $this->server();
        $svc = app(PrintQueueService::class);
        $svc->createQueue($instance, 'lab1', 'ipp://h.example/p', 'Lab 1 laser', '');
        $svc->createQueue($instance, 'lab2', 'ipp://h.example/p', '', 'Room 204');
        $calls = array_column(FakePrintServerRunner::$calls, 'argv');
        $this->assertSame(['lpadmin', '-p', 'lab1', '-D', 'Lab 1 laser'], $calls[1]);
        $this->assertSame(['lpadmin', '-p', 'lab2', '-L', 'Room 204'], $calls[3]);
    }

    public function test_remove_queue_is_recorded_and_audited(): void
    {
        app(PrintQueueService::class)->removeQueue($this->server(), 'lab1', 3);
        $this->assertSame([['lpadmin', '-x', 'lab1']], array_column(FakePrintServerRunner::$calls, 'argv'));
        $this->assertSame('remove_queue', DB::table('print_server_changes')->value('action'));
        $this->assertSame(1, AuditLog::query()->where('action', 'printing.queue.removed')->count());
    }

    public function test_invalid_input_is_rejected_before_any_connection(): void
    {
        $service = app(PrintQueueService::class);
        $instance = $this->server();
        foreach ([['a;id', 'ipp://h/p', 'd', 'l'], ['lab1', 'ipp://user:pw@h/p', 'd', 'l'], ['lab1', 'ipp://h/p', 'd;rm', 'l'], ['lab1', 'ipp://h/p', 'd', "l\nx"]] as [$q, $u, $d, $l]) {
            try {
                $service->createQueue($instance, $q, $u, $d, $l);
                $this->fail('accepted');
            } catch (PrintServerException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame([], FakePrintServerRunner::$calls);
        $this->assertSame(0, DB::table('print_server_changes')->count());
    }

    public function test_refused_when_ssh_is_disabled_or_the_server_is_a_windows_print_server(): void
    {
        $service = app(PrintQueueService::class);
        foreach ([$this->server(['ssh_enabled' => false]), $this->server(['cups_backend' => false], 'smb_print_server'), $this->server([], 'papercut')] as $instance) {
            try {
                $service->removeQueue($instance, 'lab1');
                $this->fail('accepted');
            } catch (PrintServerException) {
                $this->assertFalse($service->manageable($instance));
            }
        }
        $this->assertSame([], FakePrintServerRunner::$calls);
        $this->assertTrue($service->manageable($this->server([], 'smb_print_server')));
    }

    public function test_a_failed_command_is_recorded_as_failed_with_a_scrubbed_error_and_no_audit(): void
    {
        FakePrintServerRunner::$stderrFail['create_queue'] = 'lpadmin: bad ipp://bob:hunter2@h/p';
        try {
            app(PrintQueueService::class)->createQueue($this->server(), 'lab1', 'ipp://h.example/p', '', '');
            $this->fail('no failure');
        } catch (PrintServerException $e) {
            $this->assertStringNotContainsString('hunter2', $e->getMessage());
        }
        $row = DB::table('print_server_changes')->first();
        $this->assertSame('failed', $row->status);
        $this->assertStringNotContainsString('hunter2', (string) $row->error);
        $this->assertSame(0, AuditLog::query()->count());
    }

    public function test_import_of_an_empty_server_is_not_an_error(): void
    {
        FakePrintServerRunner::$stderrFail['list_devices'] = 'lpstat: No destinations added.';
        $this->assertSame([], app(PrintQueueService::class)->import($this->server()));
    }
}
