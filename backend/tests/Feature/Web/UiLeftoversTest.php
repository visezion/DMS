<?php

namespace Tests\Feature\Web;

use App\Models\AdminNote;
use App\Models\Identity\DirectoryGroup;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\GrantsAdminRole;
use Tests\TestCase;

/** Small UI leftovers: rule errors under the dynamic group rule, note title messages, labels of the autonomous policy form. */
class UiLeftoversTest extends TestCase
{
    use GrantsAdminRole;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(VerifyCsrfToken::class);
        $this->actingAs($this->grantSuperAdmin(User::factory()->create()));
    }

    public function test_an_invalid_dynamic_group_rule_is_shown_under_the_rule_field_on_the_groups_page(): void
    {
        $page = route('admin.directory.groups.index');
        $html = $this->from($page)->followingRedirects()->post(route('admin.directory.groups.store'), [
            'name' => 'Science', 'kind' => 'dynamic', 'rule_match' => 'all',
            'rule_attribute' => ['department', ''], 'rule_op' => ['equals', 'equals'], 'rule_value' => ['', ''],
        ])->assertOk()->getContent();

        $this->assertStringContainsString('Every rule needs a value to compare with.', $html);
        $this->assertMatchesRegularExpression('/<p[^>]*data-field-error[^>]*>\s*Every rule needs a value to compare with\./', $html);
        $this->assertStringContainsString('is-invalid', substr($html, (int) strpos($html, 'name="rule_value[]"'), 400));
    }

    public function test_an_invalid_dynamic_group_rule_is_shown_under_the_rule_field_on_the_group_page(): void
    {
        $group = DirectoryGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'Rule group', 'kind' => 'dynamic', 'rule' => ['match' => 'all', 'conditions' => [['attribute' => 'department', 'op' => 'equals', 'value' => 'Science']]]]);
        $page = route('admin.directory.groups.show', $group->id);
        $html = $this->from($page)->followingRedirects()->post(route('admin.directory.groups.update', $group->id), [
            'name' => 'Rule group', 'rule_match' => 'all',
            'rule_attribute' => ['department', ''], 'rule_op' => ['equals', 'equals'], 'rule_value' => ['', ''],
        ])->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<p[^>]*data-field-error[^>]*>\s*Every rule needs a value to compare with\./', $html);
    }

    public function test_note_title_messages_start_with_a_capital_and_use_the_field_names(): void
    {
        $page = route('admin.notes');
        $this->from($page)->post(route('admin.notes.create'), ['title' => '', 'body' => 'x'])
            ->assertSessionHasErrors(['title' => 'The note title field is required.']);
        $this->from($page)->post(route('admin.notes.create'), ['title' => 'x', 'body' => ''])
            ->assertSessionHasErrors(['body' => 'The note body field is required.']);

        $note = AdminNote::query()->create(['id' => (string) Str::uuid(), 'tenant_id' => null, 'user_id' => null, 'title' => 'T', 'body' => 'B', 'is_pinned' => false]);
        $this->from($page)->patch(route('admin.notes.update', $note->id), ['title' => '', 'body' => 'x'])
            ->assertSessionHasErrors(['title' => 'The note title field is required.']);

        app()->setLocale('tr');
        $this->withSession(['locale' => 'tr'])->from($page)->post(route('admin.notes.create'), ['title' => '', 'body' => 'x']);
        $message = session('errors')->first('title');
        $this->assertSame('Not başlığı alanı zorunludur.', $message);
    }

    public function test_the_autonomous_policy_create_form_binds_every_label_to_its_field(): void
    {
        foreach ([route('admin.intelligence.autonomous.policies'), route('admin.intelligence.autonomy')] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $at = (int) strpos($html, 'name="scope_type"');
            $start = (int) strrpos(substr($html, 0, $at), '<form');
            $form = substr($html, $start, (int) strpos($html, '</form>', $at) - $start);
            preg_match_all('/<label for="([^"]+)"/', $form, $labels);
            // A choice card (<label class="ds-choice"><input ...>) wraps its own field, so it is bound without "for".
            $wrapped = preg_match_all('/<label class="ds-choice">\s*<input\b/', $form);
            $this->assertGreaterThanOrEqual(4, count($labels[1]) + min(1, $wrapped), $url);
            foreach ($labels[1] as $id) {
                $this->assertMatchesRegularExpression('/<(input|select|textarea)\b[^>]*\bid="'.preg_quote($id, '/').'"/', $form, "label for=$id has no field on $url");
            }
            $this->assertDoesNotMatchRegularExpression('/<div[^>]*uppercase[^>]*>\s*(Name|Scope)/', $form);
        }
        $html = $this->get(route('admin.intelligence.autonomous.policies'))->getContent();
        $this->assertStringContainsString('name="trigger_type"', $html);
        $this->assertStringContainsString('name="allowed_actions[]"', $html);
    }

    public function test_the_agent_backend_status_keeps_its_translated_label_when_the_poll_updates_it(): void
    {
        $this->post(route('admin.locale.update'), ['locale' => 'tr']);
        $html = $this->get(route('admin.agent'))->assertOk()->getContent();

        $line = substr($html, (int) strpos($html, 'id="agent-backend-status-line"'), 2500);
        $this->assertStringContainsString('<span>Durum:</span>', $line);
        foreach (['not_configured', 'running', 'not_running'] as $state) {
            $this->assertStringContainsString('data-backend-state="'.$state.'"', $line);
        }
        // The poll only toggles which badge shows; it no longer writes English markup into the line.
        $this->assertStringNotContainsString("'Status: <span", $html);
        $this->assertStringContainsString('function showBackendState(state)', $html);
    }

    public function test_the_shared_styles_keep_pages_inside_a_phone_screen_and_weekday_chips_readable(): void
    {
        $html = $this->get(route('admin.power.create'))->assertOk()->getContent();

        $this->assertStringContainsString(':where(.grid, .ds-card__body) > * { min-width: 0; }', $html);
        $this->assertStringContainsString(':where(.overflow-auto, .overflow-x-auto, .ds-table-wrap, .ds-tabs) { position: relative; }', $html);
        $this->assertStringContainsString('input:checked + .ds-day-chip', $html);
        $this->assertMatchesRegularExpression('/<input type="checkbox" name="days\[\]"[^>]*>\s*<span class="ds-day-chip">/', $html);
    }
}
