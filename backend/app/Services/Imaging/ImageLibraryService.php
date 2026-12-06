<?php

namespace App\Services\Imaging;

use App\Models\Imaging\BootEnvironment;
use App\Models\Imaging\DriverPack;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImagingFile;
use App\Services\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The image library: named images with numbered versions, the WinPE boot environments the organisation built, and driver packs.
 * Every change is audited. Rules: a version is approved only when it is generalized and has no enrolled DMS agent inside (a sealed one is allowed); only one boot
 * environment is active per architecture; files in use are never deleted.
 */
class ImageLibraryService
{
    public function __construct(private readonly AuditLogger $audit, private readonly ChunkedUploadService $uploads)
    {
    }

    public function createImage(string $name, ?string $description, string $architecture, ?int $userId): GoldenImage
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new ImagingException('Give the image a name of 1 to 120 characters.');
        }
        if (! in_array($architecture, ['amd64', 'arm64'], true)) {
            throw new ImagingException('Unknown architecture.');
        }
        if (GoldenImage::query()->where('name', $name)->exists()) {
            throw new ImagingException('An image named "'.$name.'" already exists.');
        }
        $image = GoldenImage::query()->create([
            'id' => (string) Str::orderedUuid(), 'name' => $name, 'description' => $this->text($description, 1000),
            'architecture' => $architecture, 'status' => 'active', 'created_by' => $userId,
        ]);
        $this->audit->log('imaging.image.created', 'golden_image', $image->id, null, $image->only(['name', 'architecture']), $userId);

        return $image;
    }

    public function updateImage(GoldenImage $image, string $name, ?string $description, ?int $userId): GoldenImage
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new ImagingException('Give the image a name of 1 to 120 characters.');
        }
        if (GoldenImage::query()->where('name', $name)->where('id', '!=', $image->id)->exists()) {
            throw new ImagingException('An image named "'.$name.'" already exists.');
        }
        $before = $image->only(['name', 'description']);
        $image->forceFill(['name' => $name, 'description' => $this->text($description, 1000)])->save();
        $this->audit->log('imaging.image.updated', 'golden_image', $image->id, $before, $image->only(['name', 'description']), $userId);

        return $image;
    }

    public function deleteImage(GoldenImage $image, ?int $userId): void
    {
        if ($image->versions()->exists()) {
            throw new ImagingException('Delete or retire the versions first. An image with versions cannot be deleted.');
        }
        $this->audit->log('imaging.image.deleted', 'golden_image', $image->id, $image->only(['name']), null, $userId);
        $image->delete();
    }

    /** Adds a version from a processed WIM: the chosen image index must exist in it and match the image's architecture. */
    public function addVersion(GoldenImage $image, ImagingFile $file, int $wimIndex, ?string $notes, ?int $userId): GoldenImageVersion
    {
        if ($file->kind !== ImagingFile::KIND_IMAGE) {
            throw new ImagingException('That file is not a Windows image.');
        }
        if (! $file->isReady()) {
            throw new ImagingException($file->status === ImagingFile::STATUS_FAILED ? 'The file failed its checks: '.$file->error : 'The file is still being checked. Try again in a minute.');
        }
        if (GoldenImageVersion::query()->where('file_id', $file->id)->exists()) {
            throw new ImagingException('That file is already a version of an image.');
        }
        $entry = collect($file->metadata['images'] ?? [])->firstWhere('index', $wimIndex);
        if (! is_array($entry)) {
            throw new ImagingException('The WIM file has no image with index '.$wimIndex.'.');
        }
        if (! empty($entry['not_installable'])) {
            throw new ImagingException('Image '.$wimIndex.' is not a Windows installation (it is a boot environment).');
        }
        if ($entry['architecture'] !== null && $entry['architecture'] !== $image->architecture) {
            throw new ImagingException('Image '.$wimIndex.' is '.$entry['architecture'].', but "'.$image->name.'" is for '.$image->architecture.'.');
        }
        $inspection = is_array($entry['inspection'] ?? null) ? $entry['inspection'] : [];
        $generalized = match ($inspection['generalized'] ?? null) {
            true => 'yes',
            false => 'no',
            default => 'unknown',
        };
        if ($file->origin === 'capture' && $generalized === 'unknown') {
            // DMS ran sysprep /generalize itself before capturing this file.
            $generalized = 'yes';
        }

        return DB::transaction(function () use ($image, $file, $wimIndex, $entry, $inspection, $generalized, $notes, $userId) {
            $next = (int) GoldenImageVersion::query()->where('golden_image_id', $image->id)->lockForUpdate()->max('version') + 1;
            $version = GoldenImageVersion::query()->create([
                'id' => (string) Str::orderedUuid(),
                'golden_image_id' => $image->id,
                'version' => $next,
                'file_id' => $file->id,
                'wim_index' => $wimIndex,
                'wim_image_name' => $entry['name'] ?? null,
                'edition_id' => $entry['edition_id'] ?? null,
                'os_build' => $entry['build'] ?? null,
                'expanded_bytes' => (int) ($entry['expanded_bytes'] ?? 0) ?: null,
                'generalized' => $generalized,
                'generalized_source' => $generalized === 'unknown' ? null : ($file->origin === 'capture' && ($inspection['generalized'] ?? null) === null ? 'capture' : 'inspected'),
                'contains_agent' => $inspection['contains_agent'] ?? null,
                'agent_sealed' => $inspection['agent_sealed'] ?? null,
                'boot_signer' => $inspection['boot_signer'] ?? 'unknown',
                'status' => GoldenImageVersion::STATUS_DRAFT,
                'notes' => $this->text($notes, 2000),
                'created_by' => $userId,
            ]);
            $this->audit->log('imaging.version.created', 'golden_image_version', $version->id, null, $this->snapshot($version) + ['image' => $image->name], $userId);

            return $version;
        });
    }

    /**
     * The admin confirms (or denies) that an image of unknown state is generalized, for example a Microsoft install.wim or an image
     * built with their own tools. A state the server read from the image itself is never overridden.
     */
    public function attestGeneralized(GoldenImageVersion $version, bool $generalized, bool $containsAgent, ?int $userId, bool $agentSealed = false): GoldenImageVersion
    {
        if ($version->generalized_source === 'inspected' || $version->generalized_source === 'capture') {
            throw new ImagingException('The generalized state was read from the image itself and cannot be changed by hand.');
        }
        if ($version->status === GoldenImageVersion::STATUS_APPROVED) {
            throw new ImagingException('Retire the version before changing what it is.');
        }
        $before = $this->snapshot($version);
        $version->forceFill([
            'generalized' => $generalized ? 'yes' : 'no',
            'generalized_source' => 'attested',
            'contains_agent' => $version->contains_agent ?? $containsAgent,
            'agent_sealed' => $version->contains_agent === null ? ($containsAgent && $agentSealed ? true : null) : $version->agent_sealed,
        ])->save();
        $this->audit->log('imaging.version.attested', 'golden_image_version', $version->id, $before, $this->snapshot($version), $userId);

        return $version;
    }

    public function updateVersion(GoldenImageVersion $version, ?string $notes, int $pilotRequired, ?string $bootSigner, ?int $userId): GoldenImageVersion
    {
        if ($pilotRequired < 0 || $pilotRequired > 50) {
            throw new ImagingException('Pilot computers must be between 0 and 50.');
        }
        $before = $this->snapshot($version);
        $changes = ['notes' => $this->text($notes, 2000), 'pilot_required' => $pilotRequired];
        if ($bootSigner !== null && $version->boot_signer === 'unknown' && in_array($bootSigner, ['pca2011', 'uefi2023', 'both'], true)) {
            $changes['boot_signer'] = $bootSigner;
        }
        $version->forceFill($changes)->save();
        $this->audit->log('imaging.version.updated', 'golden_image_version', $version->id, $before, $this->snapshot($version), $userId);

        return $version;
    }

    public function approve(GoldenImageVersion $version, ?int $userId): GoldenImageVersion
    {
        if ($version->status === GoldenImageVersion::STATUS_APPROVED) {
            return $version;
        }
        $blocker = $version->fleetBlocker();
        if ($blocker !== null) {
            throw new ImagingException('It cannot be approved: '.$blocker);
        }
        $file = $version->file;
        if ($file === null || ! $file->isReady()) {
            throw new ImagingException('Its file is missing or not checked.');
        }
        $before = $this->snapshot($version);
        $version->forceFill(['status' => GoldenImageVersion::STATUS_APPROVED, 'approved_by' => $userId, 'approved_at' => now()])->save();
        $this->audit->log('imaging.version.approved', 'golden_image_version', $version->id, $before, $this->snapshot($version), $userId);

        return $version;
    }

    public function retire(GoldenImageVersion $version, ?int $userId): GoldenImageVersion
    {
        $before = $this->snapshot($version);
        $version->forceFill(['status' => GoldenImageVersion::STATUS_RETIRED])->save();
        $this->audit->log('imaging.version.retired', 'golden_image_version', $version->id, $before, $this->snapshot($version), $userId);

        return $version;
    }

    /** Why a version is still needed (running deployments, usable kits, group images pinned to it), or null. */
    public function versionInUse(GoldenImageVersion $version): ?string
    {
        $open = \App\Models\Imaging\ImageDeployment::query()->where('golden_image_version_id', $version->id)
            ->whereIn('status', array_merge(\App\Models\Imaging\ImageDeployment::ACTIVE, [\App\Models\Imaging\ImageDeployment::STALLED]))->count();
        if ($open > 0) {
            return "{$open} re-image(s) of this version are not finished.";
        }
        $kits = \App\Models\Imaging\ImagingKit::query()->where('golden_image_version_id', $version->id)->whereNull('revoked_at')->where('expires_at', '>', now())->count();
        if ($kits > 0) {
            return "{$kits} USB kit(s) use it; revoke them first.";
        }
        if (\App\Models\Imaging\ImageAssignment::query()->where('pinned_version_id', $version->id)->exists()) {
            return 'a group image is pinned to it; change or remove that assignment first.';
        }

        return null;
    }

    /** Deletes a draft or retired version and its file. */
    public function deleteVersion(GoldenImageVersion $version, ?int $userId): void
    {
        if ($version->status === GoldenImageVersion::STATUS_APPROVED) {
            throw new ImagingException('Retire the version first. An approved version cannot be deleted.');
        }
        if (($use = $this->versionInUse($version)) !== null) {
            throw new ImagingException('It cannot be deleted yet: '.$use);
        }
        $file = $version->file;
        $this->audit->log('imaging.version.deleted', 'golden_image_version', $version->id, $this->snapshot($version), null, $userId);
        $version->delete();
        if ($file !== null) {
            $this->deleteFileIfUnused($file);
        }
    }

    /**
     * @param  list<string>  $drivers
     */
    public function createBootEnvironment(string $label, ImagingFile $wim, ImagingFile $sdi, ?string $adkVersion, string $bootSigner, array $drivers, ?string $notes, ?int $userId): BootEnvironment
    {
        $label = trim($label);
        if ($label === '' || mb_strlen($label) > 120) {
            throw new ImagingException('Give the boot environment a name of 1 to 120 characters.');
        }
        foreach ([[$wim, ImagingFile::KIND_BOOT_WIM, 'boot.wim'], [$sdi, ImagingFile::KIND_BOOT_SDI, 'boot.sdi']] as [$file, $kind, $what]) {
            if ($file->kind !== $kind) {
                throw new ImagingException('Choose a '.$what.' file for '.$what.'.');
            }
            if (! $file->isReady()) {
                throw new ImagingException('The '.$what.' file is not checked yet'.($file->error ? ': '.$file->error : '.'));
            }
        }
        if (! in_array($bootSigner, ['pca2011', 'uefi2023', 'both', 'unknown'], true)) {
            throw new ImagingException('Unknown boot signer.');
        }
        $arch = collect($wim->metadata['images'] ?? [])->first()['architecture'] ?? 'amd64';
        $environment = BootEnvironment::query()->create([
            'id' => (string) Str::orderedUuid(), 'label' => $label, 'architecture' => $arch === 'arm64' ? 'arm64' : 'amd64',
            'wim_file_id' => $wim->id, 'sdi_file_id' => $sdi->id, 'adk_version' => $this->text($adkVersion, 40),
            'boot_signer' => $bootSigner, 'drivers' => array_values(array_slice(array_filter(array_map(fn ($d) => mb_substr(trim((string) $d), 0, 120), $drivers)), 0, 100)),
            'status' => BootEnvironment::STATUS_DRAFT, 'notes' => $this->text($notes, 2000), 'created_by' => $userId,
        ]);
        $this->audit->log('imaging.boot.created', 'boot_environment', $environment->id, null, $environment->only(['label', 'architecture', 'adk_version', 'boot_signer']), $userId);

        return $environment;
    }

    /** Makes this boot environment the one PCs of its architecture use; the previously active one is retired. */
    public function activateBootEnvironment(BootEnvironment $environment, ?int $userId): BootEnvironment
    {
        if ($environment->status === BootEnvironment::STATUS_ACTIVE) {
            return $environment;
        }
        DB::transaction(function () use ($environment) {
            BootEnvironment::query()->where('architecture', $environment->architecture)->where('status', BootEnvironment::STATUS_ACTIVE)
                ->update(['status' => BootEnvironment::STATUS_RETIRED, 'updated_at' => now()]);
            $environment->forceFill(['status' => BootEnvironment::STATUS_ACTIVE])->save();
        });
        $this->audit->log('imaging.boot.activated', 'boot_environment', $environment->id, null, $environment->only(['label', 'architecture']), $userId);

        return $environment;
    }

    public function retireBootEnvironment(BootEnvironment $environment, ?int $userId): BootEnvironment
    {
        $environment->forceFill(['status' => BootEnvironment::STATUS_RETIRED])->save();
        $this->audit->log('imaging.boot.retired', 'boot_environment', $environment->id, null, $environment->only(['label']), $userId);

        return $environment;
    }

    public function deleteBootEnvironment(BootEnvironment $environment, ?int $userId): void
    {
        if ($environment->status === BootEnvironment::STATUS_ACTIVE) {
            throw new ImagingException('Activate another boot environment or retire this one before deleting it.');
        }
        $open = \App\Models\Imaging\ImageDeployment::query()->where('boot_environment_id', $environment->id)
            ->whereIn('status', array_merge(\App\Models\Imaging\ImageDeployment::ACTIVE, [\App\Models\Imaging\ImageDeployment::STALLED]))->count();
        if ($open > 0) {
            throw new ImagingException("It cannot be deleted yet: {$open} re-image(s) or capture(s) that use it are not finished.");
        }
        $files = [$environment->wimFile, $environment->sdiFile];
        $this->audit->log('imaging.boot.deleted', 'boot_environment', $environment->id, $environment->only(['label']), null, $userId);
        $environment->delete();
        foreach ($files as $file) {
            if ($file !== null) {
                $this->deleteFileIfUnused($file);
            }
        }
    }

    public function createDriverPack(string $label, string $manufacturer, string $model, ?string $sku, string $architecture, ImagingFile $file, ?string $notes, ?int $userId): DriverPack
    {
        foreach (['label' => $label, 'manufacturer' => $manufacturer, 'model' => $model] as $field => $value) {
            if (trim($value) === '' || mb_strlen($value) > 160) {
                throw new ImagingException('Give the driver pack a '.$field.' of 1 to 160 characters.');
            }
        }
        if ($file->kind !== ImagingFile::KIND_DRIVER_PACK || ! $file->isReady()) {
            throw new ImagingException('Choose a checked driver pack zip'.($file->error ? ' ('.$file->error.')' : '').'.');
        }
        if (! in_array($architecture, ['amd64', 'arm64'], true)) {
            throw new ImagingException('Unknown architecture.');
        }
        $pack = DriverPack::query()->create([
            'id' => (string) Str::orderedUuid(), 'label' => trim($label), 'manufacturer' => trim($manufacturer), 'model' => trim($model),
            'sku' => $this->text($sku, 80), 'architecture' => $architecture, 'file_id' => $file->id, 'status' => 'active',
            'notes' => $this->text($notes, 2000), 'created_by' => $userId,
        ]);
        $this->audit->log('imaging.drivers.created', 'driver_pack', $pack->id, null, $pack->only(['label', 'manufacturer', 'model', 'sku']), $userId);

        return $pack;
    }

    public function setDriverPackStatus(DriverPack $pack, bool $active, ?int $userId): DriverPack
    {
        $pack->forceFill(['status' => $active ? 'active' : 'retired'])->save();
        $this->audit->log($active ? 'imaging.drivers.activated' : 'imaging.drivers.retired', 'driver_pack', $pack->id, null, $pack->only(['label']), $userId);

        return $pack;
    }

    public function deleteDriverPack(DriverPack $pack, ?int $userId): void
    {
        $file = $pack->file;
        $this->audit->log('imaging.drivers.deleted', 'driver_pack', $pack->id, $pack->only(['label', 'manufacturer', 'model']), null, $userId);
        $pack->delete();
        if ($file !== null) {
            $this->deleteFileIfUnused($file);
        }
    }

    /** Ready files nothing refers to any more (for example after a version was deleted). */
    public function deleteFileIfUnused(ImagingFile $file): bool
    {
        $used = GoldenImageVersion::query()->where('file_id', $file->id)->exists()
            || BootEnvironment::query()->where('wim_file_id', $file->id)->orWhere('sdi_file_id', $file->id)->exists()
            || DriverPack::query()->where('file_id', $file->id)->exists();
        if ($used) {
            return false;
        }
        $this->uploads->deleteStored($file);
        $file->delete();

        return true;
    }

    /** @return array<string,mixed> */
    private function snapshot(GoldenImageVersion $version): array
    {
        return $version->only(['version', 'status', 'wim_index', 'edition_id', 'os_build', 'generalized', 'generalized_source', 'contains_agent', 'agent_sealed', 'boot_signer', 'pilot_required']);
    }

    private function text(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
