<?php

namespace Tests\Feature\Protection\Web;

use App\Models\ApprovalRequest;
use App\Models\AuditLog;
use App\Models\Device;
use App\Models\ProtectionRecoveryOperation;
use App\Services\Protection\ProtectionSettings;
use App\Services\Protection\RecoveryCodeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Tests\Support\CreatesProtectionFixtures;
use Tests\Support\CreatesProtectionWebFixtures;
use Tests\TestCase;

class ProtectionWebRecoveryTest extends TestCase
{
    use CreatesProtectionFixtures;
    use CreatesProtectionWebFixtures;
    use RefreshDatabase;

    /** Contract section 7 test vector: secret 0x00..0x1F, challenge 123456789, thaw_next_restart. */
    private const VECTOR_CODE = '2687275063';

    private function secret(): string
    {
        return implode('', array_map('chr', range(0, 31)));
    }

    private function deviceWithKey(string $hostname = 'LAB-PC-001'): Device
    {
        return $this->deviceWithState($hostname, [
            'recovery_key_id' => 'key-1',
            'recovery_secret_encrypted' => Crypt::encryptString(base64_encode($this->secret())),
            'recovery_key_received_at' => now(),
        ]);
    }

    /**
     * @param  array<string,mixed>  $overrides
     */
    private function ask(array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->from(route('admin.protection.recovery'))->post(route('admin.protection.recovery.respond'), array_merge([
            'device' => 'LAB-PC-001',
            'challenge' => '123-456-789',
            'purpose' => 'thaw_next_restart',
            'reason' => 'Technician locked out of the console',
        ], $overrides));
    }

    public function test_the_response_is_shown_once_and_is_never_stored_logged_or_put_in_a_url(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.recovery']));
        $device = $this->deviceWithKey();

        $response = $this->ask();

        $response->assertOk();
        $this->assertNull($response->headers->get('Location'), 'the code must be in the response body, not in a redirect target');
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $response->assertSee(self::VECTOR_CODE)->assertSee('This response is shown once.')->assertSee('data-recovery-code', false);
        $this->assertSame(1, substr_count($response->getContent(), self::VECTOR_CODE), 'the code appears exactly once in the page');

        // Not kept in the session (so not in any flash), whatever store the session uses.
        $this->assertStringNotContainsString(self::VECTOR_CODE, json_encode(session()->all()));
        // Not on any later page.
        foreach ([route('admin.protection.recovery'), route('admin.protection.devices.show', $device->id), route('admin.protection.events'), route('admin.protection.devices')] as $url) {
            $this->get($url)->assertOk()->assertDontSee(self::VECTOR_CODE);
        }
        // Not in the audit trail, and the full challenge is not either.
        $audit = json_encode(AuditLog::query()->get()->toArray());
        $this->assertStringNotContainsString(self::VECTOR_CODE, $audit);
        $this->assertStringNotContainsString('123456789', $audit);
        $this->assertStringNotContainsString('123-456-789', $audit);
        $this->assertTrue(AuditLog::query()->where('action', 'protection.recovery.issued')->exists());
        // The operation record keeps only the last three digits.
        $operation = ProtectionRecoveryOperation::query()->firstOrFail();
        $this->assertSame('789', $operation->challenge_last3);
        $this->assertSame('issued', $operation->status);
        $this->assertStringNotContainsString(self::VECTOR_CODE, json_encode($operation->getAttributes()));
    }

    public function test_the_audit_list_shows_the_last_three_digits_only(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.recovery']));
        $this->deviceWithKey();
        $this->ask(['challenge' => '482-913-756'])->assertOk();

        $this->get(route('admin.protection.recovery'))->assertOk()
            ->assertSee('ends in 756')
            ->assertSee('Technician locked out of the console')
            ->assertDontSee('482913756')
            ->assertDontSee('482-913-756');
    }

    public function test_responding_needs_the_recovery_permission_and_the_form_is_hidden_without_it(): void
    {
        $this->deviceWithKey();

        $this->actingAs($this->makeUser(['protection.view', 'protection.operate', 'protection.manage']));
        $this->ask()->assertForbidden();
        $this->get(route('admin.protection.recovery'))->assertOk()
            ->assertDontSee('Give someone a recovery code')
            ->assertDontSee('Issued and requested codes')
            ->assertSee('need the protection.recovery permission');
        $this->assertSame(0, ProtectionRecoveryOperation::query()->count());

        $this->actingAs($this->makeUser(['protection.view', 'protection.recovery']));
        $this->get(route('admin.protection.recovery'))->assertOk()->assertSee('Give someone a recovery code')->assertSee('Issued and requested codes');
    }

    public function test_bad_requests_are_refused_without_a_code_and_without_echoing_the_challenge(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.recovery']));
        $this->deviceWithKey();

        $response = $this->ask(['challenge' => '12345']);
        $response->assertRedirect(route('admin.protection.recovery'));
        $this->assertSame('validation_failed', session('protection_error')['code']);
        $this->assertArrayNotHasKey('challenge', (array) session()->getOldInput());

        $this->ask(['reason' => 'no'])->assertSessionHasErrors('reason');
        $this->ask(['purpose' => 'whatever'])->assertSessionHasErrors('purpose');
        $this->ask(['device' => 'NO-SUCH-PC'])->assertRedirect();
        $this->assertSame('validation_failed', session('protection_error')['code']);
        $this->assertSame(0, ProtectionRecoveryOperation::query()->count());
    }

    public function test_a_device_without_a_stored_key_cannot_produce_a_code(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.recovery']));
        $device = $this->deviceWithState('LAB-PC-001');

        $this->ask()->assertRedirect(route('admin.protection.recovery'));
        $this->assertSame('recovery_key_unavailable', session('protection_error')['code']);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertSee('No recovery key is stored for this device');
    }

    public function test_the_device_page_offers_the_form_with_its_device_and_never_renders_key_material(): void
    {
        $this->actingAs($this->makeUser(['protection.view', 'protection.recovery']));
        $device = $this->deviceWithKey();

        $html = $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->getContent();
        $this->assertStringContainsString('name="device_id" value="'.$device->id.'"', $html);
        $this->assertStringContainsString('autocomplete="off"', $html);
        $this->assertStringContainsString('key-1', $html, 'the key id is shown');
        $this->assertStringNotContainsString(base64_encode($this->secret()), $html);
        $stored = \App\Models\DeviceProtectionState::query()->where('device_id', $device->id)->value('recovery_secret_encrypted');
        $this->assertNotEmpty($stored);
        $this->assertStringNotContainsString((string) $stored, $html);

        // Also not on the recovery page or the device list.
        foreach ([route('admin.protection.recovery'), route('admin.protection.devices')] as $url) {
            $this->assertStringNotContainsString((string) $stored, $this->get($url)->getContent());
        }
    }

    public function test_the_stored_key_can_be_forgotten_from_the_device_page_with_a_reason(): void
    {
        $device = $this->deviceWithKey();

        $this->actingAs($this->makeUser(['protection.view']));
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertDontSee('data-forget-recovery-key', false);
        $this->post(route('admin.protection.devices.recovery-key.forget', $device->id), ['reason' => 'Engine reinstalled'])->assertForbidden();

        // Nothing refused yet: the panel is hidden and the server refuses, so the device is never left without a key.
        $this->actingAs($this->makeUser(['protection.view', 'protection.recovery']));
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertDontSee('data-forget-recovery-key', false);
        $this->post(route('admin.protection.devices.recovery-key.forget', $device->id), ['reason' => 'Engine reinstalled, ticket 76'])
            ->assertSessionHas('protection_error', fn (array $error) => $error['code'] === 'no_refused_recovery_key');
        $this->assertTrue(\App\Models\DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail()->hasRecoveryKey());

        // The reinstalled engine offers its new key in an unsigned check-in and the server refuses it.
        $this->postCheckin($device, $this->protectionReport(['recovery_key' => ['key_id' => 'key-2', 'secret_b64' => base64_encode(random_bytes(32))]]))
            ->assertOk()->assertJsonPath('protection_ack.recovery_key_id', null);

        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()
            ->assertSee('data-forget-recovery-key', false)->assertSee('Forget stored key')->assertSee('key-2');
        $this->post(route('admin.protection.devices.recovery-key.forget', $device->id), ['reason' => 'no'])->assertSessionHasErrors('reason', null, 'forgetKey');
        $this->assertTrue(\App\Models\DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail()->hasRecoveryKey());

        $this->post(route('admin.protection.devices.recovery-key.forget', $device->id), ['reason' => 'Engine reinstalled, ticket 77'])
            ->assertRedirect(route('admin.protection.devices.show', $device->id))
            ->assertSessionHas('status', 'Recovery key key-1 forgotten. The next key the device delivers is stored; it last offered key-2.');
        $this->assertFalse(\App\Models\DeviceProtectionState::query()->where('device_id', $device->id)->firstOrFail()->hasRecoveryKey());
        $this->assertSame(1, AuditLog::query()->where('action', 'protection.recovery_key.forgotten')->count());
        $this->get(route('admin.protection.devices.show', $device->id))->assertOk()->assertSee('No recovery key is stored for this device');
    }

    public function test_emergency_recovery_needs_an_approval_and_releases_the_code_only_afterwards(): void
    {
        $requester = $this->makeUser(['protection.view', 'protection.recovery']);
        $approver = $this->makeUser(['protection.view', 'protection.recovery']);
        $this->actingAs($requester);
        $this->deviceWithKey();

        $first = $this->ask(['purpose' => 'emergency_recovery']);
        $first->assertOk()->assertSee('This needs an approval before you get a code.')->assertSee('data-recovery-approval-panel', false)
            ->assertSee('The protection settings let you approve your own request.');
        $expected = RecoveryCodeService::compute($this->secret(), '123456789', 'emergency_recovery');
        $first->assertDontSee($expected);
        $this->assertSame('pending_approval', ProtectionRecoveryOperation::query()->firstOrFail()->status);

        // The approver sees the request in the inbox and approves it.
        $this->actingAs($approver);
        $this->get(route('admin.protection.recovery'))->assertOk()->assertSee('Emergency recovery code for LAB-PC-001')->assertSee('challenge ending 789');
        $approval = ApprovalRequest::query()->where('request_type', 'protection_recovery')->firstOrFail();
        $this->post(route('admin.protection.approvals.approve', $approval->id), ['note' => 'verified by phone'])->assertSessionHasNoErrors();
        $this->assertSame('approved', ProtectionRecoveryOperation::query()->firstOrFail()->status);

        // The requester repeats the request and gets the code, once.
        $this->actingAs($requester);
        $second = $this->ask(['purpose' => 'emergency_recovery']);
        $second->assertOk()->assertSee($expected)->assertSee('This response is shown once.');
        $this->assertSame('issued', ProtectionRecoveryOperation::query()->firstOrFail()->status);
        $this->assertStringNotContainsString($expected, json_encode(AuditLog::query()->get()->toArray()));
    }

    public function test_a_requester_cannot_approve_their_own_emergency_request_when_the_setting_is_on(): void
    {
        $user = $this->makeUser(['protection.view', 'protection.recovery']);
        $this->actingAs($user);
        $this->deviceWithKey();
        app(ProtectionSettings::class)->update(['require_distinct_approver' => true], $user->id);

        $this->ask(['purpose' => 'emergency_recovery'])->assertOk();
        $approval = ApprovalRequest::query()->where('request_type', 'protection_recovery')->firstOrFail();

        $this->from(route('admin.protection.recovery'))->post(route('admin.protection.approvals.approve', $approval->id))->assertRedirect(route('admin.protection.recovery'));
        $this->assertSame('self_approval_not_allowed', session('protection_error')['code']);
        $this->assertSame('pending_approval', ProtectionRecoveryOperation::query()->firstOrFail()->status);
    }

    public function test_a_rejected_emergency_request_never_releases_a_code(): void
    {
        $requester = $this->makeUser(['protection.view', 'protection.recovery']);
        $approver = $this->makeUser(['protection.view', 'protection.recovery']);
        $this->actingAs($requester);
        $this->deviceWithKey();
        $this->ask(['purpose' => 'emergency_recovery'])->assertOk();
        $approval = ApprovalRequest::query()->where('request_type', 'protection_recovery')->firstOrFail();

        $this->actingAs($approver);
        $this->post(route('admin.protection.approvals.reject', $approval->id), ['note' => 'not authorised'])->assertSessionHasNoErrors();

        $this->actingAs($requester);
        $this->assertSame('rejected', ProtectionRecoveryOperation::query()->firstOrFail()->status);
        $again = $this->ask(['purpose' => 'emergency_recovery']);
        $again->assertOk()->assertDontSee(RecoveryCodeService::compute($this->secret(), '123456789', 'emergency_recovery'));
    }

    public function test_viewers_see_the_waiting_approvals_but_not_the_buttons(): void
    {
        $requester = $this->makeUser(['protection.view', 'protection.recovery']);
        $this->actingAs($requester);
        $this->deviceWithKey();
        $this->ask(['purpose' => 'emergency_recovery'])->assertOk();

        $this->actingAs($this->makeUser(['protection.view']));
        $html = $this->get(route('admin.protection.recovery'))->assertOk()->assertSee('Emergency recovery code for LAB-PC-001')->getContent();
        $this->assertStringContainsString('You need the', $html);
        $this->assertStringNotContainsString('approvals/', $html);

        $this->actingAs($this->makeUser(['protection.view', 'protection.operate']));
        $approval = ApprovalRequest::query()->firstOrFail();
        $this->post(route('admin.protection.approvals.approve', $approval->id))->assertForbidden();
    }

    public function test_the_recovery_response_route_is_rate_limited(): void
    {
        $user = $this->makeUser(['protection.view', 'protection.recovery']);
        $this->actingAs($user);
        $this->deviceWithKey();

        $status = null;
        for ($i = 0; $i < 11; $i++) {
            $status = $this->ask(['reason' => 'attempt '.$i.' by the technician'])->getStatusCode();
        }

        $this->assertSame(429, $status, 'the eleventh request within a minute must be throttled');
    }
}
