<?php

namespace App\Services\Imaging;

use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Imaging\GoldenImage;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImageAssignment;
use App\Models\Imaging\ImageDeployment;
use App\Services\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Group images: the image each group (lab) should run, which PCs comply (from the image marker the re-image writes into
 * HKLM\SOFTWARE\DMS\Image, reported by the agent), and scheduled replacement: in its window, a wave of the PCs that run something
 * else (or nothing DMS put on them) is re-imaged with the target version. Only a version that passed its pilot is used.
 */
class ImageAssignmentService
{
    public function __construct(private readonly AuditLogger $audit, private readonly ImageDeploymentService $deployments)
    {
    }

    public function assign(string $groupId, GoldenImage $image, ?GoldenImageVersion $pinned, bool $autoReplace, ?int $weekday, ?string $time, int $waveSize, ?int $actor): ImageAssignment
    {
        if (! DeviceGroup::query()->whereKey($groupId)->exists()) {
            throw new ImagingException('Choose a group.');
        }
        if ($pinned !== null && ($pinned->golden_image_id !== $image->id || $pinned->status !== GoldenImageVersion::STATUS_APPROVED)) {
            throw new ImagingException('A pinned version must be an approved version of the same image.');
        }
        if ($autoReplace && ($time === null || preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $time) !== 1)) {
            throw new ImagingException('Automatic replacement needs a start time (HH:MM).');
        }
        if ($weekday !== null && ($weekday < 0 || $weekday > 6)) {
            throw new ImagingException('Unknown weekday.');
        }
        if ($waveSize < 1 || $waveSize > 100) {
            throw new ImagingException('Re-image 1 to 100 PCs per window.');
        }
        $assignment = ImageAssignment::query()->updateOrCreate(['group_id' => $groupId], [
            'id' => ImageAssignment::query()->where('group_id', $groupId)->value('id') ?? (string) Str::orderedUuid(),
            'golden_image_id' => $image->id, 'pinned_version_id' => $pinned?->id, 'auto_replace' => $autoReplace,
            'replace_weekday' => $weekday, 'replace_time' => $time, 'wave_size' => $waveSize, 'created_by' => $actor,
        ]);
        $this->audit->log('imaging.assignment.saved', 'image_assignment', $assignment->id, null, $assignment->only(['group_id', 'golden_image_id', 'pinned_version_id', 'auto_replace', 'replace_weekday', 'replace_time', 'wave_size']), $actor);

        return $assignment;
    }

    public function remove(ImageAssignment $assignment, ?int $actor): void
    {
        $this->audit->log('imaging.assignment.removed', 'image_assignment', $assignment->id, $assignment->only(['group_id', 'golden_image_id']), null, $actor);
        $assignment->delete();
    }

    /** The version PCs of the group should run: the pinned one, or the newest approved version that passed its pilot. */
    public function targetVersion(ImageAssignment $assignment): ?GoldenImageVersion
    {
        if ($assignment->pinned_version_id) {
            $pinned = GoldenImageVersion::query()->find($assignment->pinned_version_id);

            return $pinned?->status === GoldenImageVersion::STATUS_APPROVED ? $pinned : null;
        }

        return GoldenImageVersion::query()->where('golden_image_id', $assignment->golden_image_id)->where('status', GoldenImageVersion::STATUS_APPROVED)
            ->orderByDesc('version')->get()->first(fn (GoldenImageVersion $v) => $v->pilotPassed());
    }

    /** What image version a PC runs, from the marker its agent reports (null when DMS never imaged it). */
    public static function currentVersionId(Device $device): ?string
    {
        $tags = is_array($device->tags) ? $device->tags : [];
        $marker = $tags['inventory']['imaging'] ?? null;

        return is_array($marker) && is_string($marker['version_id'] ?? null) ? $marker['version_id'] : null;
    }

    /**
     * @return list<array{device:Device,current:?GoldenImageVersion,compliant:bool,in_progress:bool,blocker:?string}>
     */
    public function compliance(ImageAssignment $assignment): array
    {
        $target = $this->targetVersion($assignment);
        $devices = $this->groupDevices($assignment->group_id);
        $versions = GoldenImageVersion::query()->whereIn('id', $devices->map(fn (Device $d) => self::currentVersionId($d))->filter()->unique()->values())->get()->keyBy('id');
        $busy = ImageDeployment::query()->whereIn('device_id', $devices->pluck('id'))->whereIn('status', ImageDeployment::ACTIVE)->pluck('device_id')->flip();
        $rows = [];
        foreach ($devices as $device) {
            $current = ($id = self::currentVersionId($device)) ? $versions->get($id) : null;
            $rows[] = [
                'device' => $device,
                'current' => $current,
                'compliant' => $target !== null && $current?->id === $target->id,
                'in_progress' => $busy->has($device->id),
                'blocker' => $target === null ? null : $this->deployments->deviceBlocker($device, $target),
            ];
        }

        return $rows;
    }

    /** Scheduled replacement: assignments whose window started in the last hour and that did not run today. Returns how many re-images were queued. */
    public function runDue(): int
    {
        $tz = (string) config('app.timezone', 'UTC');
        $now = now()->setTimezone($tz);
        $queued = 0;
        foreach (ImageAssignment::query()->where('auto_replace', true)->whereNotNull('replace_time')->get() as $assignment) {
            if ($assignment->replace_weekday !== null && $now->dayOfWeek !== $assignment->replace_weekday) {
                continue;
            }
            [$h, $m] = array_map('intval', explode(':', (string) $assignment->replace_time));
            $start = $now->copy()->setTime($h, $m);
            if ($now->lt($start) || $now->gte($start->copy()->addHour())) {
                continue;
            }
            if ($assignment->last_run_at !== null && $assignment->last_run_at->copy()->setTimezone($tz)->isSameDay($now)) {
                continue;
            }
            $assignment->forceFill(['last_run_at' => now()])->save();
            $target = $this->targetVersion($assignment);
            if ($target === null) {
                continue;
            }
            $candidates = collect($this->compliance($assignment))
                ->filter(fn (array $r) => ! $r['compliant'] && ! $r['in_progress'] && $r['blocker'] === null)
                ->take($assignment->wave_size)->map(fn (array $r) => $r['device'])->values();
            if ($candidates->isEmpty()) {
                continue;
            }
            try {
                $result = $this->deployments->create($target, $candidates, null, 'Scheduled replacement: group image of '.($assignment->group?->name ?? 'a group'), null, false);
                $queued += count($result['created']);
                $this->audit->log('imaging.assignment.replacement', 'image_assignment', $assignment->id, null, ['queued' => count($result['created']), 'skipped' => count($result['skipped'])], null);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $queued;
    }

    /** @return Collection<int,Device> */
    private function groupDevices(string $groupId): Collection
    {
        $ids = DB::table('device_group_memberships')->where('device_group_id', $groupId)->pluck('device_id');

        return Device::query()->whereIn('id', $ids)->orderBy('hostname')->get();
    }
}
