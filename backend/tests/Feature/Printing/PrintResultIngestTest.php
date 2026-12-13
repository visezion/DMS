<?php

namespace Tests\Feature\Printing;

use App\Models\Printing\PrintDeviceState;
use App\Models\Printing\PrintDeviceSync;
use App\Services\Printing\PrintResultIngestor;
use App\Services\Printing\PrintSyncService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What the agent reports is stored per printer, only for the addressed PC and the awaited job, and never trusted as free text. */
class PrintResultIngestTest extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    private function ingest($device, $job, array $result, string $status = 'success'): void
    {
        app(PrintResultIngestor::class)->ingestJobResult($device, $job, $result, $status);
    }

    private function queued(): array
    {
        $this->printingOn();
        $device = $this->makeDevice();
        $a = $this->ippPrinter('Lab A', 'a');
        $b = $this->ippPrinter('Lab B', 'b');
        $this->assign($a, 'device', $device->id);
        $this->assign($b, 'device', $device->id);

        return [$device, app(PrintSyncService::class)->queueFor($device), $a, $b];
    }

    public function test_statuses_are_stored_and_the_applied_hash_is_set(): void
    {
        [$device, $job, $a, $b] = $this->queued();

        $this->ingest($device, $job, [
            'desired_hash' => $job->payload['desired_hash'],
            'printers' => [
                ['key' => $a->id, 'name' => 'Lab A', 'status' => 'installed', 'message' => '', 'future_field' => 1],
                ['key' => $b->id, 'name' => 'Lab B', 'status' => 'pending_logon', 'message' => "needs\nlogon"],
            ],
            'removed' => [], 'papercut' => ['status' => 'not_managed', 'message' => ''], 'wpp' => false, 'extra' => ['x'],
        ]);

        $sync = PrintDeviceSync::query()->where('device_id', $device->id)->first();
        $this->assertSame('applied', $sync->status);
        $this->assertSame($job->payload['desired_hash'], $sync->applied_hash);
        $this->assertSame(0, (int) $sync->attempts);
        $states = PrintDeviceState::query()->where('device_id', $device->id)->orderBy('local_name')->get();
        $this->assertSame(['installed', 'pending_logon'], $states->pluck('status')->all());
        $this->assertSame([$a->id, $b->id], $states->pluck('printer_id')->all());
        $this->assertSame('needs logon', $states[1]->message);
    }

    public function test_the_papercut_result_is_stored_per_pc_and_unchanged_becomes_what_is_in_place(): void
    {
        [$device, $job] = $this->queued();
        $installed = [['name' => 'Lab A', 'status' => 'installed'], ['name' => 'Lab B', 'status' => 'installed']];
        $read = fn () => PrintDeviceSync::query()->where('device_id', $device->id)->first();

        $this->ingest($device, $job, ['printers' => $installed, 'papercut' => ['status' => 'failed', 'message' => "access\ndenied"]]);
        $this->assertSame('failed', $read()->papercut_status);
        $this->assertSame('access denied', $read()->papercut_message);
        $this->assertNotNull($read()->papercut_at);

        // "unchanged" for a job that sent a server: the settings are in place.
        $job->forceFill(['payload' => array_merge($job->payload, ['papercut' => ['present' => true, 'config' => ['server_name' => 'papercut.example.org']]])])->save();
        $this->ingest($device, $job, ['printers' => $installed, 'papercut' => ['status' => 'unchanged', 'message' => '']]);
        $this->assertSame('configured', $read()->papercut_status);
        $this->assertNull($read()->papercut_message);

        // "unchanged" for a job that turned PaperCut off: removed. Unknown words are failures. No PaperCut block: nothing stored.
        $job->forceFill(['payload' => array_merge($job->payload, ['papercut' => ['present' => false]])])->save();
        $this->ingest($device, $job, ['printers' => $installed, 'papercut' => ['status' => 'unchanged']]);
        $this->assertSame('removed', $read()->papercut_status);
        $this->ingest($device, $job, ['printers' => $installed, 'papercut' => ['status' => 'exploded']]);
        $this->assertSame('failed', $read()->papercut_status);
        $this->ingest($device, $job, ['printers' => $installed]);
        $this->assertNull($read()->papercut_status);
    }

    public function test_a_mixed_result_is_partial(): void
    {
        [$device, $job] = $this->queued();
        $this->ingest($device, $job, ['printers' => [['name' => 'Lab A', 'status' => 'installed'], ['name' => 'Lab B', 'status' => 'refused_wpp']]]);
        $sync = PrintDeviceSync::query()->where('device_id', $device->id)->first();
        $this->assertSame('partial', $sync->status);
        $this->assertSame($job->payload['desired_hash'], $sync->applied_hash);

    }

    public function test_an_all_failed_result_is_failed_and_sets_no_applied_hash(): void
    {
        [$device, $job] = $this->queued();
        $this->ingest($device, $job, ['printers' => [['name' => 'Lab A', 'status' => 'failed'], ['name' => 'Lab B', 'status' => 'conflict_existing']]]);
        $sync = PrintDeviceSync::query()->where('device_id', $device->id)->first();
        $this->assertSame('failed', $sync->status);
        $this->assertNull($sync->applied_hash);
    }

    public function test_a_failed_run_marks_the_row_failed_without_touching_the_states(): void
    {
        [$device, $job] = $this->queued();
        PrintDeviceState::query()->create(['device_id' => $device->id, 'local_name' => 'Old', 'status' => 'installed', 'observed_at' => now()]);

        $this->ingest($device, $job, ['error_code' => 'invalid_payload'], 'failed');

        $this->assertSame('failed', PrintDeviceSync::query()->first()->status);
        $this->assertSame(1, PrintDeviceState::query()->count());
    }

    public function test_a_result_from_another_device_is_ignored(): void
    {
        [$device, $job] = $this->queued();
        $other = $this->makeDevice();

        $this->ingest($other, $job, ['printers' => [['name' => 'Lab A', 'status' => 'installed']]]);

        $this->assertSame(0, PrintDeviceState::query()->count());
        $this->assertSame('queued', PrintDeviceSync::query()->where('device_id', $device->id)->first()->status);
        $this->assertNull(PrintDeviceSync::query()->where('device_id', $other->id)->first());
    }

    public function test_rows_the_pc_no_longer_reports_are_removed_and_removed_printers_are_pruned(): void
    {
        [$device, $job] = $this->queued();
        foreach (['Lab A', 'Gone', 'Stuck'] as $name) {
            PrintDeviceState::query()->create(['device_id' => $device->id, 'local_name' => $name, 'status' => 'installed', 'observed_at' => now()]);
        }

        $this->ingest($device, $job, [
            'printers' => [['name' => 'Lab A', 'status' => 'installed']],
            'removed' => [['name' => 'Gone', 'status' => 'removed'], ['name' => 'Stuck', 'status' => 'pending_removal_logon', 'message' => 'at next logon']],
        ]);

        $this->assertSame(['Lab A', 'Stuck'], PrintDeviceState::query()->orderBy('local_name')->pluck('local_name')->all());
        $this->assertSame('pending_removal_logon', PrintDeviceState::query()->where('local_name', 'Stuck')->first()->status);
    }

    public function test_bad_names_unknown_statuses_and_long_messages_are_cleaned(): void
    {
        [$device, $job] = $this->queued();

        $this->ingest($device, $job, ['printers' => [
            ['name' => "evil\nname", 'status' => 'installed'],
            ['name' => 'Lab A', 'status' => 'weird', 'message' => str_repeat('x', 900)],
            'not an array',
        ]]);

        $states = PrintDeviceState::query()->get();
        $this->assertCount(1, $states);
        $this->assertSame('failed', $states[0]->status);
        $this->assertSame(500, strlen((string) $states[0]->message));
    }
}
