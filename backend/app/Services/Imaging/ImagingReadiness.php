<?php

namespace App\Services\Imaging;

use App\Models\Device;
use App\Models\EnrollmentToken;
use App\Models\Imaging\BootEnvironment;
use App\Models\Imaging\GoldenImageVersion;
use App\Models\Imaging\ImageDeployment;
use App\Services\Protection\MaintenanceTaskBuilder;
use App\Services\Protection\NativeReadiness;

/**
 * What still keeps Imaging a pilot, from what this installation has actually done: a re-image on a virtual and on a physical PC,
 * a domain rejoin, a capture round trip, a USB kit enrolment, the failure rate, nothing stalled and HTTPS downloads. It only reports
 * evidence; a person decides when Imaging is used outside the pilot.
 */
class ImagingReadiness
{
    /** @return list<array{key:string,label:string,ok:bool,evidence:string}> */
    public function criteria(): array
    {
        $done = ImageDeployment::query()->where('kind', 'deploy')->where('status', ImageDeployment::DONE)->get();
        $devices = Device::query()->whereIn('id', $done->pluck('device_id')->unique())->get()->keyBy('id');
        $virtual = $done->filter(fn ($d) => ($dev = $devices->get($d->device_id)) && NativeReadiness::isVirtual($dev))->count();
        $physical = $done->count() - $virtual;
        $rejoined = $done->where('domain_join', true)->count();
        $captures = ImageDeployment::query()->where('kind', 'capture')->where('status', ImageDeployment::DONE)->count();
        $kitPcs = (int) EnrollmentToken::query()->where('purpose', 'kit')->sum('use_count');
        $recent = ImageDeployment::query()->where('created_at', '>=', now()->subDays(30))->whereIn('status', [ImageDeployment::DONE, ImageDeployment::FAILED, ImageDeployment::STALLED])->get();
        $failed = $recent->whereIn('status', [ImageDeployment::FAILED, ImageDeployment::STALLED])->count();
        $stalled = ImageDeployment::query()->where('status', ImageDeployment::STALLED)->count();
        $boot = BootEnvironment::query()->where('status', BootEnvironment::STATUS_ACTIVE)->count();
        $approved = GoldenImageVersion::query()->where('status', GoldenImageVersion::STATUS_APPROVED)->get()->filter(fn ($v) => $v->pilotPassed())->count();
        $https = str_starts_with(strtolower(app(MaintenanceTaskBuilder::class)->artifactBaseUrl()), 'https://');

        return [
            ['key' => 'boot', 'label' => 'A boot environment (WinPE) is active', 'ok' => $boot > 0, 'evidence' => $boot.' active.'],
            ['key' => 'approved', 'label' => 'An approved version passed its pilot', 'ok' => $approved > 0, 'evidence' => $approved.' version(s).'],
            ['key' => 'virtual', 'label' => 'A virtual machine was re-imaged successfully', 'ok' => $virtual > 0, 'evidence' => $virtual.' successful re-image(s) of virtual machines.'],
            ['key' => 'physical', 'label' => 'A physical PC was re-imaged successfully', 'ok' => $physical > 0, 'evidence' => $physical.' successful re-image(s) of physical PCs.'],
            ['key' => 'rejoin', 'label' => 'A re-imaged PC rejoined the domain by itself', 'ok' => $rejoined > 0, 'evidence' => $rejoined.' re-image(s) with offline domain join.'],
            ['key' => 'capture', 'label' => 'A reference PC was captured into the library', 'ok' => $captures > 0, 'evidence' => $captures.' capture(s).'],
            ['key' => 'kit', 'label' => 'A PC was imaged from a USB kit and enrolled', 'ok' => $kitPcs > 0, 'evidence' => $kitPcs.' PC(s) enrolled with a kit.'],
            ['key' => 'failures', 'label' => 'Fewer than 1 in 10 re-images failed in the last 30 days (at least 5)', 'ok' => $recent->count() >= 5 && $failed * 10 < $recent->count(), 'evidence' => $failed.' failed or stalled of '.$recent->count().' finished.'],
            ['key' => 'stalled', 'label' => 'No re-image is stalled now', 'ok' => $stalled === 0, 'evidence' => $stalled.' stalled.'],
            ['key' => 'https', 'label' => 'PCs download images over HTTPS', 'ok' => $https, 'evidence' => $https ? 'The download address is HTTPS.' : 'The download address is plain HTTP (lab).'],
        ];
    }
}
