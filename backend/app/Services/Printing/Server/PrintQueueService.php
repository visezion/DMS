<?php

namespace App\Services\Printing\Server;

use App\Models\ConnectorInstance;
use App\Services\AuditLogger;
use App\Services\Integrations\ConnectorManager;
use App\Support\Ssh\PinnedSshTarget;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Lists, creates and removes CUPS queues on a print server (connector `cups` or `smb_print_server` with a CUPS backend)
 * over SSH. Secrets are read from the connector only inside a call and never reach a result, an audit record or the
 * print_server_changes table. Callers authorise and confirm the password; this service only does the work.
 */
final class PrintQueueService
{
    public function __construct(
        private readonly ConnectorManager $connectors,
        private readonly PrintServerRunner $runner,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * Read-only: the queues the server has, [queue => device-uri] (credentials in URIs redacted).
     *
     * @return array<string,string>
     */
    public function import(ConnectorInstance $instance, ?int $actor = null): array
    {
        $target = $this->target($instance);
        $started = hrtime(true);
        try {
            $result = $this->runner->run($target, LpadminCommands::listDevices());
            $devices = SshPrintServerRunner::parseDevices($result->stdout);
            // lpstat exits non-zero with "No destinations added." when the server has no queue yet.
            if ($result->exitCode !== 0 && ! ($devices === [] && stripos($result->stderr.$result->stdout, 'No destinations') !== false)) {
                throw new PrintServerException($this->failure('lpstat', $result, $target));
            }
        } catch (PrintServerException $e) {
            $this->record($instance, 'import', null, null, null, 'failed', $e->getMessage(), $started, $actor);
            throw $e;
        }
        $this->record($instance, 'import', null, null, ['queues' => count($devices)], 'ok', null, $started, $actor);

        return $devices;
    }

    public function createQueue(ConnectorInstance $instance, string $queue, string $deviceUri, string $description, string $location, ?int $actor = null): void
    {
        $commands = [LpadminCommands::createQueue($queue, $deviceUri)];
        if ($description !== '' || $location !== '') {
            $commands[] = LpadminCommands::describeQueue($queue, $description, $location);
        }
        $target = $this->target($instance);
        $after = ['device_uri' => $deviceUri, 'description' => $description, 'location' => $location];
        $started = hrtime(true);
        try {
            foreach ($commands as $command) {
                $result = $this->runner->run($target, $command);
                if ($result->exitCode !== 0) {
                    throw new PrintServerException($this->failure('lpadmin', $result, $target));
                }
            }
        } catch (PrintServerException $e) {
            $this->record($instance, 'create_queue', $queue, null, $after, 'failed', $e->getMessage(), $started, $actor);
            throw $e;
        }
        $this->record($instance, 'create_queue', $queue, null, $after, 'ok', null, $started, $actor);
        $this->audit->log('printing.queue.created', 'connector_instance', (string) $instance->id, null, ['queue' => $queue, 'device_uri' => $deviceUri], $actor);
    }

    public function removeQueue(ConnectorInstance $instance, string $queue, ?int $actor = null): void
    {
        $command = LpadminCommands::removeQueue($queue);
        $target = $this->target($instance);
        $started = hrtime(true);
        try {
            $result = $this->runner->run($target, $command);
            if ($result->exitCode !== 0) {
                throw new PrintServerException($this->failure('lpadmin', $result, $target));
            }
        } catch (PrintServerException $e) {
            $this->record($instance, 'remove_queue', $queue, null, null, 'failed', $e->getMessage(), $started, $actor);
            throw $e;
        }
        $this->record($instance, 'remove_queue', $queue, ['queue' => $queue], null, 'ok', null, $started, $actor);
        $this->audit->log('printing.queue.removed', 'connector_instance', (string) $instance->id, ['queue' => $queue], null, $actor);
    }

    /** Whether queues of this connector can be managed over SSH (for the UI to show or hide the actions). */
    public function manageable(ConnectorInstance $instance): bool
    {
        try {
            $this->target($instance);

            return true;
        } catch (PrintServerException) {
            return false;
        }
    }

    private function target(ConnectorInstance $instance): PinnedSshTarget
    {
        if (! in_array($instance->connector, ['cups', 'smb_print_server'], true)) {
            throw new PrintServerException('This connector is not a print server.');
        }
        $context = $this->connectors->context($instance);
        if ($instance->connector === 'smb_print_server' && ! filter_var($context->config('cups_backend', true), FILTER_VALIDATE_BOOLEAN)) {
            throw new PrintServerException('A Windows print server is not managed by DMS; manage its queues on the server itself.');
        }
        if (! filter_var($context->config('ssh_enabled', false), FILTER_VALIDATE_BOOLEAN)) {
            throw new PrintServerException('Queue management over SSH is switched off for this print server.');
        }
        $host = trim((string) $context->config('ssh_host', '')) ?: trim((string) $context->config('host', ''));
        $port = (int) ($context->config('ssh_port', 22) ?: 22);
        if (! PrintServerValidation::host($host) || $port < 1 || $port > 65535) {
            throw new PrintServerException('Set the SSH host and port of the print server.');
        }

        return new PinnedSshTarget(
            $host,
            $port,
            trim((string) $context->config('ssh_user', '')),
            trim((string) $context->config('ssh_host_key_sha256', '')),
            (string) $context->secret('ssh_private_key', ''),
            '',
            (string) $context->secret('ssh_private_key_passphrase', ''),
            'the print server connection',
        );
    }

    private function failure(string $tool, PrintServerResult $result, PinnedSshTarget $target): string
    {
        $detail = trim(SshPrintServerRunner::scrub($result->stderr !== '' ? $result->stderr : $result->stdout, $target));

        return $tool.' failed (exit '.$result->exitCode.')'.($detail !== '' ? ': '.mb_substr($detail, 0, 300) : '.');
    }

    /** Append a print_server_changes row (the table comes with the printing tables; skipped until it exists). */
    private function record(ConnectorInstance $instance, string $action, ?string $queue, ?array $before, ?array $after, string $status, ?string $error, int|float $started, ?int $actor): void
    {
        if (! Schema::hasTable('print_server_changes')) {
            return;
        }
        try {
            DB::table('print_server_changes')->insert([
                'id' => (string) Str::uuid(),
                'tenant_id' => $instance->tenant_id,
                'connector_instance_id' => $instance->id,
                'action' => $action,
                'queue_name' => $queue,
                'before' => $before === null ? null : json_encode($before),
                'after' => $after === null ? null : json_encode($after),
                'status' => $status,
                'error' => $error === null ? null : mb_substr(SshPrintServerRunner::redactUri($error), 0, 1000),
                'duration_ms' => (int) round((hrtime(true) - $started) / 1e6),
                'actor_user_id' => $actor,
                'created_at' => now(),
            ]);
        } catch (Throwable) {
            // The change record must never hide the outcome of the action itself.
        }
    }
}
