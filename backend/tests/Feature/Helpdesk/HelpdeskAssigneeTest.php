<?php

namespace Tests\Feature\Helpdesk;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** GUI test (sandbox, 2026-12-08): the first administrator could create tickets but was never offered as assignee. */
class HelpdeskAssigneeTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_setup_administrator_can_be_chosen_as_assignee(): void
    {
        $this->artisan('dms:setup', ['--name' => 'First Admin', '--email' => 'first@example.test', '--generate-password' => true, '--no-interaction' => true])->assertExitCode(0);
        $admin = User::query()->where('email', 'first@example.test')->firstOrFail();

        $this->actingAs($admin)->get(route('admin.helpdesk.create'))->assertOk()->assertSee('<option value="'.$admin->id.'"', false);
    }
}
