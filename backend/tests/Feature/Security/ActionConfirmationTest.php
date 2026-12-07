<?php

namespace Tests\Feature\Security;

use App\Models\AuditLog;
use App\Models\User;
use App\Services\Security\ActionConfirmation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ActionConfirmationTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_right_password_confirms_and_is_audited(): void
    {
        $user = User::factory()->create(['password' => Hash::make('Correct-Horse-Battery-9')]);

        app(ActionConfirmation::class)->require($user, 'Correct-Horse-Battery-9', 'protection.engine_uninstall', 'device', 'dev-1');

        $this->assertTrue(AuditLog::query()->where('action', 'protection.engine_uninstall.confirmed')->where('actor_user_id', $user->id)->exists());
    }

    public function test_a_wrong_or_missing_password_is_refused_and_audited(): void
    {
        $user = User::factory()->create(['password' => Hash::make('Correct-Horse-Battery-9')]);

        foreach (['wrong', '', null] as $password) {
            try {
                app(ActionConfirmation::class)->require($user, $password, 'protection.engine_uninstall', 'device', 'dev-1');
                $this->fail('accepted '.var_export($password, true));
            } catch (ValidationException $e) {
                $this->assertArrayHasKey('confirm_password', $e->errors());
            }
        }
        $this->assertSame(3, AuditLog::query()->where('action', 'protection.engine_uninstall.denied')->count());
    }

    public function test_the_password_field_renders(): void
    {
        $html = (string) $this->withViewErrors([])->blade('<form><x-ui.confirm-password /></form>');

        $this->assertStringContainsString('name="confirm_password"', $html);
        $this->assertStringContainsString('autocomplete="current-password"', $html);
        $this->assertStringContainsString('Confirm with your password', $html);
    }
}
