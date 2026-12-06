<?php

namespace App\Integrations;

use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\Manifest;
use InvalidArgumentException;

/**
 * Finds the connectors that ship with DMS (every *Connector.php in app/Integrations/Connectors) plus any registered
 * by a module or a test. Connectors are built through the container so they can take their transports as dependencies.
 */
final class ConnectorRegistry
{
    /** @var array<string,class-string<Connector>>|null */
    private ?array $classes = null;

    /** @var array<int,class-string<Connector>> */
    private array $extra = [];

    /**
     * @param  class-string<Connector>  $class
     */
    public function register(string $class): void
    {
        $this->extra[] = $class;
        $this->classes = null;
    }

    /**
     * @return array<string,class-string<Connector>> id => class
     */
    public function classes(): array
    {
        if ($this->classes !== null) {
            return $this->classes;
        }
        $candidates = [];
        foreach (glob(__DIR__.'/Connectors/*Connector.php') ?: [] as $file) {
            $candidates[] = 'App\\Integrations\\Connectors\\'.basename($file, '.php');
        }
        $classes = [];
        foreach (array_merge($candidates, $this->extra) as $class) {
            if (class_exists($class) && is_subclass_of($class, Connector::class)) {
                $classes[$class::manifest()->id] = $class;
            }
        }
        ksort($classes);

        return $this->classes = $classes;
    }

    /**
     * @return array<string,Manifest>
     */
    public function manifests(): array
    {
        return array_map(fn (string $class): Manifest => $class::manifest(), $this->classes());
    }

    public function has(string $id): bool
    {
        return isset($this->classes()[$id]);
    }

    public function manifest(string $id): Manifest
    {
        return $this->class($id)::manifest();
    }

    public function make(string $id): Connector
    {
        return app($this->class($id));
    }

    /**
     * @return class-string<Connector>
     */
    private function class(string $id): string
    {
        return $this->classes()[$id] ?? throw new InvalidArgumentException("Unknown connector [{$id}].");
    }
}
