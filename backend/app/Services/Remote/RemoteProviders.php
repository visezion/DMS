<?php

namespace App\Services\Remote;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\RemoteProvider;
use App\Models\ConnectorInstance;
use App\Services\Integrations\ConnectorManager;

/** Finds the configured remote-support connectors (the enabled instance of meshcentral / guacamole / rustdesk). */
class RemoteProviders
{
    public const PROVIDERS = ['meshcentral' => 'MeshCentral', 'guacamole' => 'Guacamole', 'rustdesk' => 'RustDesk'];

    public function __construct(private readonly ConnectorRegistry $registry, private readonly ConnectorManager $manager)
    {
    }

    public function instance(string $provider): ?ConnectorInstance
    {
        if (! isset(self::PROVIDERS[$provider])) {
            return null;
        }

        return ConnectorInstance::query()->where('connector', $provider)->where('enabled', true)->orderBy('created_at')->first();
    }

    public function instanceById(string $id): ?ConnectorInstance
    {
        $instance = ConnectorInstance::query()->find($id);

        return $instance !== null && isset(self::PROVIDERS[$instance->connector]) ? $instance : null;
    }

    /** @return array<string,array{instance:ConnectorInstance,methods:array<string,string>}> provider id => enabled instance and its methods */
    public function available(): array
    {
        $out = [];
        foreach (array_keys(self::PROVIDERS) as $id) {
            if (($instance = $this->instance($id)) !== null) {
                $out[$id] = ['instance' => $instance, 'methods' => $this->provider($instance)->methods()];
            }
        }

        return $out;
    }

    public function provider(ConnectorInstance $instance): RemoteProvider
    {
        $connector = $this->registry->make($instance->connector);
        if (! $connector instanceof RemoteProvider) {
            throw new RemoteException('not_remote', 'This integration cannot provide remote support.');
        }

        return $connector;
    }

    public function context(ConnectorInstance $instance): ConnectorContext
    {
        return $this->manager->context($instance);
    }

    /** The scrubbed text of a connector failure (error messages can echo credentials). */
    public function scrub(ConnectorInstance $instance, string $message): string
    {
        return $this->manager->scrub($instance, $message);
    }
}
