<?php

namespace App\Services\Imaging;

use App\Models\Device;
use App\Models\DeviceProtectionState;
use App\Models\Imaging\BootEnvironment;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImagingFile;
use App\Services\Protection\MaintenanceTaskBuilder;
use Illuminate\Support\Facades\Cache;

/**
 * The setup checklist on the Images page: what an admin must do, in order, before the first re-image, plus the server checks that
 * otherwise only show up when something fails (scheduler, disk space, HTTPS, image inspection). Each step says what is missing and
 * links to the page that fixes it.
 */
class ImagingSetupGuide
{
    public const TICK_CACHE_KEY = 'imaging.tick_at';

    public function __construct(private readonly WimInspector $inspector, private readonly DomainRejoinService $rejoin)
    {
    }

    /**
     * @return list<array{key:string,title:string,done:bool,optional:bool,detail:string,url:?string,action:?string}>
     */
    public function steps(): array
    {
        $boot = BootEnvironment::query()->where('status', BootEnvironment::STATUS_ACTIVE)->count();
        $versions = GoldenImageVersion::query()->count();
        $approved = GoldenImageVersion::query()->where('status', GoldenImageVersion::STATUS_APPROVED)->get();
        $pilotPassed = $approved->filter(fn (GoldenImageVersion $v) => $v->pilotPassed())->count();
        $ready = $this->readyPcs();
        $domain = $this->rejoin->unavailableReason();
        $tickAt = Cache::get(self::TICK_CACHE_KEY);
        $tickFresh = is_string($tickAt) && now()->diffInMinutes(\Illuminate\Support\Carbon::parse($tickAt)) <= 15;
        $space = $this->space();
        $https = str_starts_with(strtolower(app(MaintenanceTaskBuilder::class)->artifactBaseUrl()), 'https://');

        return [
            [
                'key' => 'boot', 'title' => 'Activate a boot environment (WinPE)', 'done' => $boot > 0, 'optional' => false,
                'detail' => $boot > 0 ? $boot.' active.' : 'On an admin PC with the free Microsoft ADK and WinPE add-on run "dmsfreeze recovery build-winpe", then upload boot.wim and boot.sdi and activate them.',
                'url' => route('admin.imaging.boot'), 'action' => 'Boot environments',
            ],
            [
                'key' => 'image', 'title' => 'Add an image version', 'done' => $versions > 0, 'optional' => false,
                'detail' => $versions > 0 ? $versions.' version(s) in the library.' : 'Create an image below and upload a WIM (sources\\install.wim of a Windows ISO), or capture a reference PC.',
                'url' => route('admin.imaging.index').'#create-image', 'action' => 'Create an image',
            ],
            [
                'key' => 'approve', 'title' => 'Approve a version', 'done' => $approved->isNotEmpty(), 'optional' => false,
                'detail' => $approved->isNotEmpty() ? $approved->count().' approved.' : 'Open the image and approve its version (it must be generalized and have no enrolled DMS agent inside).',
                'url' => null, 'action' => null,
            ],
            [
                'key' => 'pcs', 'title' => 'Prepare the PCs (agent '.ImageDeploymentService::MIN_AGENT_VERSION.', engine '.ImageDeploymentService::MIN_ENGINE_VERSION.')', 'done' => $ready['ready'] > 0, 'optional' => false,
                'detail' => $ready['ready'].' of '.$ready['total'].' PCs can be re-imaged now'.($ready['ready'] < $ready['total'] ? ' (the others need a newer agent or the protection engine).' : '.'),
                'url' => route('admin.protection.releases'), 'action' => 'Engine releases',
            ],
            [
                'key' => 'pilot', 'title' => 'Pass a pilot', 'done' => $pilotPassed > 0, 'optional' => false,
                'detail' => $pilotPassed > 0 ? $pilotPassed.' version(s) passed their pilot.' : 'Deploy the approved version as a pilot to a test PC first (take a snapshot of a virtual machine). Then it may go to every PC.',
                'url' => route('admin.imaging.deployments'), 'action' => 'Deployments',
            ],
            [
                'key' => 'domain', 'title' => 'Domain join for re-imaged PCs', 'done' => $domain === null, 'optional' => true,
                'detail' => $domain === null ? 'Ready: re-imaged PCs rejoin the domain by themselves.' : 'Only needed for domain-joined PCs: '.$domain,
                'url' => route('admin.integrations.index'), 'action' => 'Integrations',
            ],
            [
                'key' => 'scheduler', 'title' => 'Scheduler running', 'done' => $tickFresh, 'optional' => false,
                'detail' => $tickFresh ? 'Last run '.\Illuminate\Support\Carbon::parse($tickAt)->diffForHumans().'.' : 'dms:imaging:tick has not run in the last 15 minutes: scheduled re-images do not start and stalled ones are not noticed. Run the Laravel scheduler (schedule:run every minute).',
                'url' => null, 'action' => null,
            ],
            [
                'key' => 'space', 'title' => 'Disk space for images', 'done' => $space['ok'], 'optional' => false,
                'detail' => $space['detail'], 'url' => null, 'action' => null,
            ],
            [
                'key' => 'https', 'title' => 'HTTPS downloads', 'done' => $https, 'optional' => true,
                'detail' => $https ? 'PCs download images over HTTPS.' : 'The server address is plain HTTP: fine in a lab, use HTTPS in production (APP_URL).',
                'url' => null, 'action' => null,
            ],
            [
                'key' => 'wimlib', 'title' => 'Image inspection (wimlib)', 'done' => $this->inspector->available(), 'optional' => true,
                'detail' => $this->inspector->available() ? 'DMS reads whether images are generalized and whether an agent is inside.' : 'wimlib-imagex is not installed: you confirm what each image is by hand (the Docker image includes it).',
                'url' => null, 'action' => null,
            ],
        ];
    }

    /** @return array{done:int,total:int,next:?array} required steps done, and the first one that is not */
    public function summary(array $steps): array
    {
        $required = array_values(array_filter($steps, fn (array $s) => ! $s['optional']));

        return [
            'done' => count(array_filter($required, fn (array $s) => $s['done'])),
            'total' => count($required),
            'next' => collect($required)->first(fn (array $s) => ! $s['done']),
        ];
    }

    /** @return array{ready:int,total:int} */
    private function readyPcs(): array
    {
        $engines = DeviceProtectionState::query()->where('engine_installed', true)->pluck('engine_version', 'device_id');
        $numeric = fn (?string $v) => preg_replace('/[^0-9.].*$/', '', (string) $v) ?: '0';
        $total = 0;
        $ready = 0;
        foreach (Device::query()->get(['id', 'agent_version']) as $device) {
            $total++;
            if (version_compare($numeric($device->agent_version), ImageDeploymentService::MIN_AGENT_VERSION, '>=')
                && $engines->has($device->id) && version_compare($numeric($engines[$device->id]), ImageDeploymentService::MIN_ENGINE_VERSION, '>=')) {
                $ready++;
            }
        }

        return ['ready' => $ready, 'total' => $total];
    }

    /** @return array{ok:bool,detail:string} free space must hold twice the largest image (an upload in progress plus the file) */
    private function space(): array
    {
        $dir = storage_path('app/'.trim((string) config('imaging.storage_dir', 'imaging'), '/'));
        $free = @disk_free_space(is_dir($dir) ? $dir : storage_path('app'));
        $largest = (int) ImagingFile::query()->max('expected_bytes');
        $needed = max(2 * $largest, 20 * 1024 ** 3);
        if ($free === false) {
            return ['ok' => true, 'detail' => 'The free space of the image folder cannot be read.'];
        }
        $gb = fn (float|int $b) => number_format($b / 1024 ** 3, 1).' GB';

        return $free >= $needed
            ? ['ok' => true, 'detail' => $gb($free).' free for images.']
            : ['ok' => false, 'detail' => 'Only '.$gb($free).' free where images are stored; keep at least '.$gb($needed).' (twice the largest image, at least 20 GB).'];
    }
}
