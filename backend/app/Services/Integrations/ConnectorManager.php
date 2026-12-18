<?php

namespace App\Services\Integrations;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Integrations\Support\SchemaValidator;
use App\Models\ConnectorInstance;
use App\Models\Printing\Printer;
use App\Services\AuditLogger;
use App\Support\Tenancy;
use App\Support\UiTextLocalizer;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Create / configure / enable / test connector instances. All changes are audited (without secret values).
 *
 * Secrets are write-only: after save they are only ever decrypted into a ConnectorContext for a connector call. A blank
 * secret field on update keeps the stored value; a secret is removed only with an explicit clear request.
 */
class ConnectorManager
{
    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly SchemaValidator $validator,
        private readonly HealthMonitor $health,
        private readonly AuditLogger $audit,
    ) {
    }

    /**
     * @param  array<string,mixed>  $input  raw form input keyed by schema property
     */
    public function create(string $connectorId, string $name, array $input, ?int $userId = null): ConnectorInstance
    {
        if ($connectorId !== 'papercut') {
            return $this->createInstance($connectorId, $name, $input, $userId);
        }
        // One PaperCut connection per organisation: the check and the insert run under one lock so two requests cannot both pass.
        $lock = Cache::lock('connector-create:papercut:'.(Tenancy::currentId() ?? 'platform'), 15);
        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['connector' => 'Another PaperCut connection is being saved. Try again in a moment.']);
        }
        try {
            return $this->createInstance($connectorId, $name, $input, $userId);
        } finally {
            $lock->release();
        }
    }

    /**
     * Stores one secret field (for example a generated SSH key) without touching anything else, and audits that it was set
     * (never the value). The caller shows the value only if it is public.
     */
    public function storeSecret(ConnectorInstance $instance, string $field, string $value, ?int $userId = null): ConnectorInstance
    {
        $manifest = $this->registry->manifest($instance->connector);
        if (! in_array($field, $manifest->secretFields(), true)) {
            throw ValidationException::withMessages(['secret' => 'This setting is not a secret field of the integration.']);
        }
        $before = $this->auditShape($manifest, $instance);
        $secrets = ($this->readSecrets($instance) ?? []);
        $secrets[$field] = $value;
        $instance->secrets = $secrets;
        $instance->save();
        $this->audit->log('integration.secret_set', 'connector_instance', $instance->id, $before, $this->auditShape($manifest, $instance) + ['secret_field' => $field], $userId);

        return $instance;
    }

    /**
     * @param  array<string,mixed>  $input
     */
    private function createInstance(string $connectorId, string $name, array $input, ?int $userId): ConnectorInstance
    {
        $manifest = $this->registry->manifest($connectorId);
        $nameErrors = $this->nameErrors($name);
        $name = trim(mb_substr($name, 0, 120));
        // The create form pre-fills the translated default name; when it is unchanged the English manifest name is stored, so the
        // name is translated for each reader instead of being saved in one language.
        if ($name === app(UiTextLocalizer::class)->translatePlain($manifest->name, 'tr')['text']) {
            $name = $manifest->name;
        }
        if ($connectorId === 'papercut' && ConnectorInstance::query()->where('connector', 'papercut')->exists()) {
            throw ValidationException::withMessages(['connector' => 'This organization already has a PaperCut connection. Edit that one instead.']);
        }
        [$config, $secrets] = $this->split($manifest, $input, []);
        $errors = $this->validator->validate($manifest->schema, $config + $secrets);
        // The name and the settings are checked together, so one save shows every problem instead of the name first and the rest on a second try.
        $this->throwIfInvalid($nameErrors + $errors);

        $instance = new ConnectorInstance([
            'connector' => $connectorId,
            'name' => $name,
            'config' => $config,
            'secrets' => $secrets,
            'enabled' => false,
            'scope' => 'platform',
            'created_by' => $userId,
        ]);
        $instance->state = ConnectorInstance::STATE_DISABLED;
        $instance->save();

        $this->audit->log('integration.created', 'connector_instance', $instance->id, null, $this->auditShape($manifest, $instance), $userId);

        return $instance;
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array<int,string>  $clearSecrets  secret fields to remove
     */
    public function update(ConnectorInstance $instance, string $name, array $input, ?int $userId = null, array $clearSecrets = []): ConnectorInstance
    {
        $manifest = $this->registry->manifest($instance->connector);
        $before = $this->auditShape($manifest, $instance);
        $existingSecrets = ($this->readSecrets($instance) ?? []);
        foreach ($clearSecrets as $field) {
            unset($existingSecrets[$field]);
        }
        [$config, $secrets] = $this->split($manifest, $input, $existingSecrets);
        $errors = $this->validator->validate($manifest->schema, $config + $secrets);
        $this->throwIfInvalid($this->nameErrors($name) + $errors);

        $instance->name = trim(mb_substr($name, 0, 120));
        $instance->config = $config;
        $instance->secrets = $secrets;
        $instance->consecutive_failures = 0;
        $instance->last_error = null;
        $instance->circuit_open_until = null;
        $instance->next_check_at = null;
        $this->health->refreshState($instance, true);

        $this->audit->log('integration.updated', 'connector_instance', $instance->id, $before, $this->auditShape($manifest, $instance), $userId);

        return $instance;
    }

    public function setEnabled(ConnectorInstance $instance, bool $enabled, ?int $userId = null): ConnectorInstance
    {
        $manifest = $this->registry->manifest($instance->connector);
        $before = $this->auditShape($manifest, $instance);
        if ($enabled && ! $this->isConfigured($instance)) {
            throw ValidationException::withMessages(['enabled' => 'Finish the configuration before enabling this integration.']);
        }
        $instance->enabled = $enabled;
        $instance->next_check_at = null; // probe soon after enabling
        $this->health->refreshState($instance, $this->isConfigured($instance));

        $this->audit->log($enabled ? 'integration.enabled' : 'integration.disabled', 'connector_instance', $instance->id, $before, $this->auditShape($manifest, $instance), $userId);

        return $instance;
    }

    public function delete(ConnectorInstance $instance, ?int $userId = null): void
    {
        if (Printer::query()->where('connector_instance_id', $instance->id)->exists()) {
            throw ValidationException::withMessages(['delete' => 'Printers use this integration. Remove or move them before deleting it.']);
        }
        $manifest = $this->registry->manifest($instance->connector);
        $before = $this->auditShape($manifest, $instance);
        $id = $instance->id;
        $instance->delete();
        $this->audit->log('integration.deleted', 'connector_instance', $id, $before, null, $userId);
    }

    /**
     * Scheduled/on-demand probe. Never throws.
     */
    public function checkHealth(ConnectorInstance $instance): Health
    {
        if (! $this->isConfigured($instance)) {
            $this->health->refreshState($instance, false);

            return Health::failed('Not configured.');
        }
        try {
            $result = $this->registry->make($instance->connector)->health($this->context($instance));
        } catch (Throwable $e) {
            $result = Health::failed($this->scrub($instance, $e->getMessage()));
        }
        $result = $result->ok ? $result : Health::failed($this->scrub($instance, (string) $result->message));
        $this->health->recordHealth($instance, $result);

        return $result;
    }

    /**
     * The "Test" button: a real harmless message through the connector, and the result is recorded as health.
     */
    public function test(ConnectorInstance $instance, ?int $userId = null): Outcome
    {
        $manifest = $this->registry->manifest($instance->connector);
        if (! $this->isConfigured($instance)) {
            return Outcome::failed('Not configured.', false);
        }
        try {
            $outcome = $this->registry->make($instance->connector)->test($this->context($instance));
        } catch (Throwable $e) {
            $outcome = Outcome::failed($e->getMessage());
        }
        if (! $outcome->ok) {
            $outcome = Outcome::failed($this->scrub($instance, (string) $outcome->message), $outcome->retryable);
        }
        if ($instance->enabled) {
            $this->health->recordHealth($instance, $outcome->ok ? Health::ok($outcome->message) : Health::failed((string) $outcome->message));
        } else {
            $instance->forceFill(['last_checked_at' => now(), 'last_error' => $outcome->ok ? null : $outcome->message])->save();
        }
        $this->audit->log('integration.tested', 'connector_instance', $instance->id, null, [
            'connector' => $manifest->id,
            'ok' => $outcome->ok,
            'message' => $outcome->message,
        ], $userId);

        return $outcome;
    }

    public function isConfigured(ConnectorInstance $instance): bool
    {
        $manifest = $this->registry->manifest($instance->connector);
        $merged = (array) ($instance->config ?? []) + ($this->readSecrets($instance) ?? []);

        return $this->validator->validate($manifest->schema, $merged) === [];
    }

    public function context(ConnectorInstance $instance): ConnectorContext
    {
        return new ConnectorContext($instance->id, $instance->tenant_id, (array) ($instance->config ?? []), $this->readSecrets($instance) ?? throw new \RuntimeException('The saved secrets of this integration cannot be read because the server key changed. Open the integration and enter them again.'));
    }

    /**
     * What the browser may see: plain config plus, per secret field, only whether a value is stored.
     *
     * @return array{config:array<string,mixed>,secrets_set:array<string,bool>,secrets_unreadable:bool}
     */
    public function viewModel(ConnectorInstance $instance): array
    {
        $manifest = $this->registry->manifest($instance->connector);
        $readable = $this->readSecrets($instance);
        $secrets = $readable ?? [];
        $set = [];
        foreach ($manifest->secretFields() as $field) {
            $set[$field] = isset($secrets[$field]) && $secrets[$field] !== '';
        }

        return ['config' => (array) ($instance->config ?? []), 'secrets_set' => $set, 'secrets_unreadable' => $readable === null];
    }

    /**
     * The stored secrets, or null when they cannot be decrypted (the server key changed since they were saved, for example
     * after the database was restored on another server). Pages then still open and the admin can enter the secrets again;
     * nothing is deleted.
     *
     * @return ?array<string,mixed>
     */
    public function readSecrets(ConnectorInstance $instance): ?array
    {
        try {
            return (array) ($instance->secrets ?? []);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return null;
        }
    }

    /**
     * Remove every secret value of the instance from a message (connector errors can echo credentials).
     */
    public function scrub(ConnectorInstance $instance, string $message): string
    {
        foreach (($this->readSecrets($instance) ?? []) as $value) {
            if (is_string($value) && strlen($value) >= 4) {
                $message = str_replace($value, '***', $message);
            }
        }

        return $message;
    }

    /**
     * @param  array<string,mixed>  $input
     * @param  array<string,mixed>  $existingSecrets
     * @return array{0:array<string,mixed>,1:array<string,mixed>}
     */
    private function split(Manifest $manifest, array $input, array $existingSecrets): array
    {
        $coerced = $this->validator->coerce($manifest->schema, $input);
        $secretFields = $manifest->secretFields();
        $config = [];
        $secrets = [];
        foreach ($coerced as $field => $value) {
            if (in_array($field, $secretFields, true)) {
                continue;
            }
            $config[$field] = $value;
        }
        foreach ($secretFields as $field) {
            if (isset($coerced[$field]) && $coerced[$field] !== '') {
                $secrets[$field] = $coerced[$field];
            } elseif (isset($existingSecrets[$field])) {
                $secrets[$field] = $existingSecrets[$field];
            }
        }

        return [$config, $secrets];
    }

    /**
     * Audit payload: config values are recorded, secrets only as "set" flags.
     *
     * @return array<string,mixed>
     */
    private function auditShape(Manifest $manifest, ConnectorInstance $instance): array
    {
        $view = $this->viewModel($instance);

        return [
            'connector' => $manifest->id,
            'name' => $instance->name,
            'enabled' => (bool) $instance->enabled,
            'state' => $instance->state,
            'config' => $view['config'],
            'secrets_set' => $view['secrets_set'],
        ];
    }

    /** @return array<string,string> the name field error, or none */
    private function nameErrors(string $name): array
    {
        return trim(mb_substr($name, 0, 120)) === '' ? ['name' => 'Give this integration a name.'] : [];
    }

    /**
     * @param  array<string,string>  $errors
     */
    private function throwIfInvalid(array $errors): void
    {
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }
}
