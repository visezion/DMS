<?php

namespace Tests\Feature\Printing;

use App\Models\ConnectorInstance;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

require_once __DIR__.'/PrintingSyncFixtures.php';

/** A connector that printers use cannot be deleted (docs/strategy/PRINTING.md). */
class ConnectorDeleteGuardTest extends TestCase
{
    use PrintingSyncFixtures;
    use RefreshDatabase;

    public function test_deleting_a_connector_used_by_a_printer_is_refused_and_unused_ones_delete(): void
    {
        $used = $this->connector('cups', ['host' => 'cups.example.org']);
        $this->ippPrinter('Share', 'q', ['kind' => 'smb', 'ipp_url' => null, 'connector_instance_id' => $used->id, 'queue_name' => 'q']);
        $free = $this->connector('cups', ['host' => 'other.example.org']);

        try {
            app(ConnectorManager::class)->delete($used);
            $this->fail('Expected a ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('delete', $e->errors());
        }
        $this->assertNotNull(ConnectorInstance::query()->find($used->id));

        app(ConnectorManager::class)->delete($free);
        $this->assertNull(ConnectorInstance::query()->find($free->id));
    }
}
