<?php

namespace App\Services\Packages;

use App\Models\PackageModel;
use App\Models\PackageVersion;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The built-in app catalog (config/app_catalog.php, plus config/app_catalog_local.php of the organisation): one click turns an app
 * into a ready winget package (install for the whole machine, a detection file where one is known, uninstall through winget).
 * Any other winget package id can be added the same way. Deploying stays the normal package flow (devices or groups).
 */
class AppCatalogService
{
    public const LATEST = 'latest';

    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /** @return Collection<int,array<string,mixed>> catalog entries with 'package' (the existing DMS package or null) */
    public function apps(): Collection
    {
        $entries = array_merge((array) config('app_catalog.apps', []), (array) config('app_catalog_local.apps', []));
        $existing = $this->packagesByWingetId();

        return collect($entries)
            ->filter(fn ($app) => is_array($app) && is_string($app['winget_id'] ?? null) && self::validWingetId($app['winget_id']))
            ->map(fn (array $app) => $app + ['package' => $existing->get(strtolower($app['winget_id']))])
            ->sortBy(fn (array $app) => [$app['category'] ?? 'Other', $app['name']])
            ->values();
    }

    /** @return array<string,mixed>|null */
    public function find(string $key): ?array
    {
        return $this->apps()->first(fn (array $app) => ($app['key'] ?? null) === $key);
    }

    /** Adds a catalog app as a package (or returns the package that already installs this winget id). */
    public function addFromCatalog(string $key, ?int $actor): PackageModel
    {
        $app = $this->find($key) ?? throw new RuntimeException('That app is not in the catalog.');
        if ($app['package'] !== null) {
            return $app['package'];
        }

        return $this->create((string) $app['name'], (string) ($app['publisher'] ?? ''), (string) $app['winget_id'], (string) ($app['scope'] ?? 'machine'), $app['detection'] ?? null, $actor, 'catalog:'.$key, $app['installer_type'] ?? null, $app['uninstall_command'] ?? null);
    }

    /** Adds any winget package id (for example one found on winget.run or with "winget search" on a PC). */
    public function addWingetId(string $name, string $wingetId, string $scope, ?int $actor): PackageModel
    {
        $wingetId = trim($wingetId);
        if (! self::validWingetId($wingetId)) {
            throw new RuntimeException('That is not a winget package id. It looks like Publisher.App, for example Mozilla.Firefox.');
        }
        $existing = $this->packagesByWingetId()->get(strtolower($wingetId));
        if ($existing !== null) {
            return $existing;
        }
        $name = trim($name) !== '' ? trim($name) : $wingetId;

        return $this->create($name, Str::before($wingetId, '.'), $wingetId, in_array($scope, ['machine', 'user'], true) ? $scope : 'machine', null, $actor, 'winget_id');
    }

    public static function validWingetId(string $id): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._+-]{0,127}$/', $id) === 1;
    }

    private function create(string $name, string $publisher, string $wingetId, string $scope, ?string $detectionPath, ?int $actor, string $source, ?string $installerType = null, ?string $uninstallCommand = null): PackageModel
    {
        return DB::transaction(fn () => $this->createNow($name, $publisher, $wingetId, $scope, $detectionPath, $actor, $source, $installerType, $uninstallCommand));
    }

    private function createNow(string $name, string $publisher, string $wingetId, string $scope, ?string $detectionPath, ?int $actor, string $source, ?string $installerType, ?string $uninstallCommand): PackageModel
    {
        $package = PackageModel::query()->create([
            'id' => (string) Str::uuid(),
            'name' => mb_substr($name, 0, 255),
            'slug' => $this->uniqueSlug($name),
            'publisher' => $publisher !== '' ? mb_substr($publisher, 0, 255) : null,
            'package_type' => 'winget',
            'is_active' => true,
        ]);
        $version = PackageVersion::query()->create([
            'id' => (string) Str::uuid(),
            'package_id' => $package->id,
            'version' => self::LATEST,
            'channel' => 'stable',
            'install_args' => array_filter(['winget_id' => $wingetId, 'scope' => $scope, 'installer_type' => $installerType]),
            'uninstall_args' => array_filter(['winget_id' => $wingetId, 'uninstall_command' => $uninstallCommand]),
            // No known file: an empty rule (the column is required), so winget's exit code decides.
            'detection_rules' => $detectionPath ? ['type' => 'file', 'path' => $detectionPath] : [],
        ]);
        $this->audit->log('package.catalog.added', 'package', $package->id, null, ['name' => $package->name, 'winget_id' => $wingetId, 'scope' => $scope, 'source' => $source, 'version_id' => $version->id], $actor);

        return $package;
    }

    /**
     * The DMS packages that already install these winget ids (search results on the App catalog show "open" instead of "Add").
     *
     * @param  list<string>  $wingetIds
     * @return array<string,string> lower-case winget id => package id
     */
    public function packageIdsByWingetId(array $wingetIds): array
    {
        if ($wingetIds === []) {
            return [];
        }
        $wanted = array_flip(array_map('strtolower', $wingetIds));

        return $this->packagesByWingetId()
            ->filter(fn ($package, string $id) => isset($wanted[$id]) && $package !== null)
            ->map(fn (PackageModel $package) => (string) $package->id)
            ->all();
    }

    /** @return Collection<string,PackageModel> keyed by lower-case winget id */
    private function packagesByWingetId(): Collection
    {
        $packages = PackageModel::query()->where('package_type', 'winget')->get()->keyBy('id');
        if ($packages->isEmpty()) {
            return collect();
        }
        $byId = collect();
        foreach (PackageVersion::query()->whereIn('package_id', $packages->keys()->all())->get(['package_id', 'install_args']) as $version) {
            $id = is_array($version->install_args) ? (string) ($version->install_args['winget_id'] ?? '') : '';
            if ($id !== '' && ! $byId->has(strtolower($id))) {
                $byId->put(strtolower($id), $packages->get($version->package_id));
            }
        }

        return $byId;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'app';
        $slug = $base;
        for ($i = 2; PackageModel::query()->where('slug', $slug)->exists(); $i++) {
            $slug = $base.'-'.$i;
        }

        return $slug;
    }
}
