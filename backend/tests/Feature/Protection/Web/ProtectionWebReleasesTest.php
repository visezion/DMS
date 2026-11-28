<?php

namespace Tests\Feature\Protection\Web;

use App\Models\AuditLog;
use App\Models\ProtectionCommand;
use App\Models\ProtectionEngineRelease;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

class ProtectionWebReleasesTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    private User $releaser;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->releaser = $this->makeUser(['protection.view', 'protection.releases']);
        $this->actingAs($this->releaser);
    }

    /**
     * @param  array<string,mixed>  $overrides
     * @return array<string,mixed>
     */
    private function upload(array $overrides = []): array
    {
        return array_merge([
            'version' => '1.2.3',
            'channel' => 'stable',
            'platform' => 'windows-x64',
            'notes' => 'First pilot build',
            'artifact' => UploadedFile::fake()->createWithContent('dms-freeze-1.2.3.zip', 'engine-bytes'),
        ], $overrides);
    }

    private function release(array $overrides = []): ProtectionEngineRelease
    {
        $path = 'protection-engine-releases/'.Str::random(8).'.zip';
        Storage::disk('local')->put($path, 'engine-package');

        return ProtectionEngineRelease::query()->create(array_merge([
            'id' => (string) Str::uuid(), 'version' => '0.2.0', 'channel' => 'stable', 'platform' => 'windows-x64', 'file_name' => 'engine.zip',
            'artifact_path' => $path, 'size_bytes' => 14, 'sha256' => hash('sha256', 'engine-package'), 'status' => ProtectionEngineRelease::STATUS_DRAFT,
        ], $overrides));
    }

    public function test_the_page_says_plainly_that_there_is_no_driver_and_offers_nothing_driver_like(): void
    {
        $this->release();

        $html = $this->get(route('admin.protection.releases'))->assertOk()
            ->assertSee('data-driver-notice', false)
            ->assertSee('There is no kernel driver.')
            ->assertSee('blocked')
            ->assertSee('Windows Driver Kit')
            ->assertSee('signing certificate')
            ->assertSee('has not been built, signed, loaded or tested', false)
            ->assertSee('manages protection')
            ->getContent();

        $this->assertStringNotContainsString('Register a driver', $html);
        $this->assertStringNotContainsString('Upload a driver', $html);
        $this->assertStringNotContainsString('driver.sys', $html);
        $this->assertDatabaseCount('protection_engine_releases', 1);
    }

    public function test_releases_are_listed_with_their_hash_status_and_the_number_of_devices_on_them(): void
    {
        $release = $this->release(['status' => ProtectionEngineRelease::STATUS_ACTIVE, 'activated_at' => now()]);
        $this->deviceWithState('LAB-PC-001', ['engine_version' => '0.2.0']);
        $this->deviceWithState('LAB-PC-002', ['engine_version' => '0.2.0']);
        $this->deviceWithState('LAB-PC-003', ['engine_version' => '0.1.0']);

        $this->get(route('admin.protection.releases'))->assertOk()
            ->assertSee('data-release-row="'.$release->id.'"', false)
            ->assertSee('data-active-release="'.$release->id.'"', false)
            ->assertSee(substr($release->sha256, 0, 16))
            ->assertSee('2 devices report this version')
            ->assertSee('14 B');
    }

    public function test_the_filters_narrow_the_list_and_an_empty_result_has_its_own_message(): void
    {
        $this->release(['version' => '0.2.0', 'channel' => 'stable']);
        $this->release(['version' => '0.3.0-beta1', 'channel' => 'beta']);

        $html = $this->get(route('admin.protection.releases', ['channel' => 'beta']))->assertOk()->getContent();
        $this->assertSame(1, substr_count($html, 'data-release-row='));
        $this->assertStringContainsString('0.3.0-beta1', $html);

        $this->get(route('admin.protection.releases', ['status' => 'retired']))->assertOk()->assertSee('No release matches these filters');
        // Unknown filter values are ignored, not trusted.
        $this->get(route('admin.protection.releases', ['channel' => 'nightly']))->assertOk();
    }

    public function test_an_empty_page_asks_for_the_first_release(): void
    {
        $this->get(route('admin.protection.releases'))->assertOk()
            ->assertSee('No engine release is registered')
            ->assertSee('No release is active');
    }

    public function test_uploading_a_package_registers_a_draft_and_the_server_computes_the_hash_and_size(): void
    {
        $response = $this->post(route('admin.protection.releases.store'), $this->upload(['sha256' => 'deadbeef', 'size_bytes' => 999999]));

        $response->assertRedirect(route('admin.protection.releases'))->assertSessionHasNoErrors();
        $release = ProtectionEngineRelease::query()->firstOrFail();
        $this->assertSame('1.2.3', $release->version);
        $this->assertSame('draft', $release->status);
        $this->assertSame(hash('sha256', 'engine-bytes'), $release->sha256, 'the hash is computed, never taken from the request');
        $this->assertSame(12, (int) $release->size_bytes);
        $this->assertSame('First pilot build', $release->notes);
        $this->assertSame($this->releaser->id, (int) $release->uploaded_by);
        Storage::disk('local')->assertExists($release->artifact_path);
        $this->assertStringStartsWith('protection-engine-releases/', $release->artifact_path);
        $this->assertTrue(AuditLog::query()->where('action', 'protection.release.create')->exists());
        $this->assertStringContainsString(hash('sha256', 'engine-bytes'), (string) session('status'));
    }

    public function test_bad_registrations_are_refused_and_leave_nothing_behind(): void
    {
        $cases = [
            'version' => $this->upload(['version' => 'latest']),
            'channel' => $this->upload(['channel' => 'nightly']),
            'platform' => $this->upload(['platform' => 'linux-x64']),
            'artifact' => ['version' => '1.2.3'],
        ];
        foreach ($cases as $field => $input) {
            $response = $this->from(route('admin.protection.releases'))->post(route('admin.protection.releases.store'), $input);
            $response->assertRedirect(route('admin.protection.releases'));
            $this->assertArrayHasKey($field, session('protection_error')['errors'], $field);
        }
        $this->assertSame(0, ProtectionEngineRelease::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles('protection-engine-releases'));
    }

    public function test_a_duplicate_version_for_the_same_channel_and_platform_is_refused(): void
    {
        $this->post(route('admin.protection.releases.store'), $this->upload())->assertSessionHasNoErrors();

        $this->from(route('admin.protection.releases'))->post(route('admin.protection.releases.store'), $this->upload());

        $this->assertSame('release_exists', session('protection_error')['code']);
        $this->assertSame(1, ProtectionEngineRelease::query()->count());
        $this->assertCount(1, Storage::disk('local')->allFiles('protection-engine-releases'), 'the duplicate upload was removed again');

        // The same version on another channel is a different release.
        $this->post(route('admin.protection.releases.store'), $this->upload(['channel' => 'beta']))->assertSessionHasNoErrors();
        $this->assertSame(2, ProtectionEngineRelease::query()->count());
    }

    public function test_a_file_already_on_the_server_can_be_registered_but_only_from_the_release_directory(): void
    {
        Storage::disk('local')->put('protection-engine-releases/copied-by-pipeline.zip', 'pipeline-build');
        Storage::disk('local')->put('elsewhere/secret.txt', 'not a release');

        $this->post(route('admin.protection.releases.store'), ['version' => '2.0.0', 'artifact_path' => 'protection-engine-releases/copied-by-pipeline.zip'])->assertSessionHasNoErrors();
        $release = ProtectionEngineRelease::query()->firstOrFail();
        $this->assertSame(hash('sha256', 'pipeline-build'), $release->sha256);
        $this->assertSame('copied-by-pipeline.zip', $release->file_name);

        foreach (['elsewhere/secret.txt', 'protection-engine-releases/../elsewhere/secret.txt', '../.env', 'protection-engine-releases/missing.zip'] as $path) {
            $this->from(route('admin.protection.releases'))->post(route('admin.protection.releases.store'), ['version' => '2.0.1', 'artifact_path' => $path]);
            $this->assertArrayHasKey('artifact_path', session('protection_error')['errors'], $path);
        }
        $this->assertSame(1, ProtectionEngineRelease::query()->count());
    }

    public function test_activating_a_release_retires_the_previous_one_for_the_same_channel_and_platform(): void
    {
        $old = $this->release(['version' => '0.1.0', 'status' => ProtectionEngineRelease::STATUS_ACTIVE, 'activated_at' => now()->subDay()]);
        $other = $this->release(['version' => '0.1.0', 'channel' => 'beta', 'status' => ProtectionEngineRelease::STATUS_ACTIVE, 'activated_at' => now()->subDay()]);
        $new = $this->release(['version' => '0.2.0']);

        $this->post(route('admin.protection.releases.activate', $new->id))->assertSessionHasNoErrors();

        $this->assertSame('active', $new->refresh()->status);
        $this->assertNotNull($new->activated_at);
        $this->assertSame('retired', $old->refresh()->status);
        $this->assertSame('active', $other->refresh()->status, 'another channel is untouched');
        $this->assertTrue(AuditLog::query()->where('action', 'protection.release.activate')->where('entity_id', $new->id)->exists());
    }

    public function test_a_release_whose_file_is_gone_cannot_be_activated(): void
    {
        $release = $this->release();
        Storage::disk('local')->delete($release->artifact_path);

        $this->from(route('admin.protection.releases'))->post(route('admin.protection.releases.activate', $release->id));

        $this->assertSame('artifact_missing', session('protection_error')['code']);
        $this->assertSame('draft', $release->refresh()->status);
    }

    public function test_retiring_and_deleting_follow_the_lifecycle_rules(): void
    {
        $active = $this->release(['status' => ProtectionEngineRelease::STATUS_ACTIVE, 'activated_at' => now()]);
        $draft = $this->release(['version' => '0.3.0']);

        $this->from(route('admin.protection.releases'))->delete(route('admin.protection.releases.destroy', $active->id));
        $this->assertSame('release_active', session('protection_error')['code']);
        $this->assertSame(1, ProtectionEngineRelease::query()->whereKey($active->id)->count());

        $this->delete(route('admin.protection.releases.destroy', $draft->id))->assertSessionHasNoErrors();
        $this->assertNull(ProtectionEngineRelease::query()->find($draft->id));
        Storage::disk('local')->assertMissing($draft->artifact_path);

        $this->post(route('admin.protection.releases.retire', $active->id))->assertSessionHasNoErrors();
        $this->assertSame('retired', $active->refresh()->status);
        $this->assertTrue(AuditLog::query()->where('action', 'protection.release.retire')->exists());
        $this->assertTrue(AuditLog::query()->where('action', 'protection.release.delete')->exists());
    }

    public function test_a_release_that_a_pending_install_command_refers_to_cannot_be_deleted(): void
    {
        $release = $this->release();
        $device = $this->deviceWithState('LAB-PC-001', ['engine_version' => '0.1.0']);
        ProtectionCommand::query()->create([
            'id' => (string) Str::uuid(), 'batch_id' => (string) Str::uuid(), 'device_id' => $device->id, 'action' => 'engine_install', 'job_type' => 'protection_engine_install',
            'params' => ['release_id' => $release->id, 'force' => false], 'origin' => 'human', 'status' => 'queued', 'request_hash' => hash('sha256', 'x'),
        ]);

        $this->from(route('admin.protection.releases'))->delete(route('admin.protection.releases.destroy', $release->id));

        $this->assertSame('release_in_use', session('protection_error')['code']);
        $this->assertNotNull(ProtectionEngineRelease::query()->find($release->id));
    }

    public function test_notes_and_channel_can_be_edited_but_an_active_release_cannot_change_channel(): void
    {
        $draft = $this->release();
        $active = $this->release(['version' => '0.4.0', 'status' => ProtectionEngineRelease::STATUS_ACTIVE, 'activated_at' => now()]);

        $this->patch(route('admin.protection.releases.update', $draft->id), ['notes' => 'Needs testing', 'channel' => 'canary'])->assertSessionHasNoErrors();
        $this->assertSame('Needs testing', $draft->refresh()->notes);
        $this->assertSame('canary', $draft->channel);

        $this->from(route('admin.protection.releases'))->patch(route('admin.protection.releases.update', $active->id), ['notes' => 'x', 'channel' => 'beta']);
        $this->assertSame('release_active', session('protection_error')['code']);
        $this->assertSame('stable', $active->refresh()->channel);
    }

    public function test_each_release_has_a_deploy_form_that_starts_the_review_and_retired_ones_do_not(): void
    {
        $draft = $this->release();
        $retired = $this->release(['version' => '0.0.9', 'status' => ProtectionEngineRelease::STATUS_RETIRED]);

        $html = $this->get(route('admin.protection.releases'))->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'name="release_id" value="'.$draft->id.'"'));
        $this->assertSame(0, substr_count($html, 'name="release_id" value="'.$retired->id.'"'));
        $this->assertStringContainsString('name="op" value="engine_install"', $html);
    }

    public function test_viewers_see_the_releases_without_any_control_and_cannot_change_them(): void
    {
        $release = $this->release();
        $this->actingAs($this->makeUser(['protection.view', 'protection.operate', 'protection.manage', 'protection.recovery']));

        $html = $this->get(route('admin.protection.releases'))->assertOk()->assertSee('data-release-row', false)->getContent();
        foreach (['Register an engine release', '>Activate<', '>Delete<', '>Retire<', 'Deploy this release'] as $control) {
            $this->assertStringNotContainsString($control, $html, $control.' must be hidden without protection.releases');
        }

        $this->post(route('admin.protection.releases.store'), $this->upload())->assertForbidden();
        $this->patch(route('admin.protection.releases.update', $release->id), ['notes' => 'x'])->assertForbidden();
        $this->post(route('admin.protection.releases.activate', $release->id))->assertForbidden();
        $this->post(route('admin.protection.releases.retire', $release->id))->assertForbidden();
        $this->delete(route('admin.protection.releases.destroy', $release->id))->assertForbidden();
        $this->assertSame('draft', $release->refresh()->status);
        $this->assertSame(1, ProtectionEngineRelease::query()->count());
    }
}
