<?php

namespace Tests\Feature\Web;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** The docs page is task-first: contents menu, search, one anchored section per topic, and the changelog last. */
class DocsPageStructureTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    public function test_getting_started_is_the_setup_checklist_in_the_menu_and_the_docs_link_to_it(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->get('/admin/getting-started')->assertOk()->assertSee('data-getting-started-status', false);
        $this->get(route('admin.dashboard'))->assertOk()->assertSee('href="'.route('admin.getting-started').'"', false);
        $this->get(route('admin.docs'))->assertOk()->assertSee('href="'.route('admin.getting-started').'"', false);
    }

    public function test_docs_page_has_contents_search_anchored_sections_and_the_changelog_last(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $html = $this->get(route('admin.docs'))->assertOk()
            ->assertSee('data-docs-nav', false)
            ->assertSee('data-docs-search', false)
            ->assertSee('data-docs-copy', false)
            ->assertSee('Getting started')
            ->assertSee('Reference')
            ->getContent();

        $ids = ['quick-start', 'install-server', 'enroll-pc', 'first-policy', 'guide-devices', 'workstation-protection', 'guide-windows-signin', 'guide-network', 'guide-policies', 'guide-patching', 'guide-remote', 'guide-classroom', 'guide-assets-helpdesk', 'guide-lockdown', 'guide-integrations', 'guide-backup', 'admin-functions', 'agent-lifecycle', 'api-reference', 'ui-updates'];
        foreach ($ids as $id) {
            $this->assertStringContainsString('id="'.$id.'"', $html, $id.' section is missing');
        }
        foreach (['quick-start', 'guide-network', 'workstation-protection', 'ui-updates'] as $id) {
            $this->assertStringContainsString('data-docs-link="'.$id.'"', $html, $id.' has no contents link');
        }

        $changelog = strpos($html, 'id="ui-updates"');
        foreach (['api-reference', 'agent-lifecycle', 'guide-devices', 'quick-start', 'sources'] as $id) {
            $this->assertLessThan($changelog, strpos($html, 'id="'.$id.'"'), $id.' must come before the changelog');
        }
        $this->assertGreaterThan($changelog, strpos($html, 'id="ui-update-native-install"'), 'log entries live inside the changelog');
    }

    public function test_docs_page_describes_current_protection_providers_and_domain_join(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.docs'))->assertOk()
            ->assertSee('DMS Native Protection')
            ->assertSee('Microsoft UWF')
            ->assertSee('Not production-ready.')
            ->assertSee('Join a computer to the domain')
            ->assertSee('deploy/scripts/install.sh', false)
            ->assertSee('deploy/windows/install.ps1', false);
    }

    public function test_docs_page_documents_group_policy_job_housekeeping_and_readiness(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.docs'))->assertOk()
            ->assertSee('id="guide-group-policy"', false)
            ->assertSee('data-docs-link="guide-group-policy"', false)
            ->assertSee('Trust this host key')
            ->assertSee('gpo.manage')
            ->assertSee('jobs.stale_running_hours')
            ->assertSee('/admin/protection/readiness')
            ->assertSee('id="ui-update-group-policy"', false);
    }

    public function test_docs_page_documents_imaging(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.docs'))->assertOk()
            ->assertSee('id="guide-imaging"', false)
            ->assertSee('data-docs-link="guide-imaging"', false)
            ->assertSee('dmsfreeze recovery build-winpe')
            ->assertSee('imaging.manage')
            ->assertSee('id="ui-update-imaging-library"', false);
    }

    public function test_embedded_runbooks_are_read_from_the_repository_docs_folder(): void
    {
        $this->actingAs($this->makeSuperAdmin());
        $this->get(route('admin.docs'))->assertOk()
            ->assertSee('<h1>Operations Runbook</h1>', false)
            ->assertSee('<h1>DMS Function Guide</h1>', false)
            ->assertDontSee('# Operations Runbook')
            ->assertSee('dms:jobs:housekeeping')
            ->assertDontSee('Document file not found');
    }
}
