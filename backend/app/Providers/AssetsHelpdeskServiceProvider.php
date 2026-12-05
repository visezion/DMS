<?php

namespace App\Providers;

use App\Models\Assets\Asset;
use App\Models\Device;
use App\Models\DeviceSecurityEvent;
use App\Models\Helpdesk\Ticket;
use App\Models\Patch\PatchRunDevice;
use App\Models\ProtectionEvent;
use App\Services\Assets\AssetInventorySync;
use App\Services\Assets\AssetRegistry;
use App\Services\Assets\AssetReports;
use App\Services\Helpdesk\EventTicketCreator;
use App\Services\Helpdesk\SlaService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Throwable;

/**
 * Wires Assets & Lifecycle and the helpdesk (docs/strategy/ASSETS_AND_HELPDESK.md): the inventory auto-feed, the
 * event-to-ticket listeners, the self-service rate limit, the SLA sweep and small view additions on existing pages.
 * Every hook swallows its own failures: an asset or ticket problem must never break a device check-in or the raising event.
 */
class AssetsHelpdeskServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(AssetRegistry::class);
    }

    public function boot(): void
    {
        RateLimiter::for('helpdesk-request', fn (Request $request) => [
            Limit::perMinute(10)->by('helpdesk-request:'.$request->ip()),
            Limit::perHour(60)->by('helpdesk-request-hour:'.$request->ip()),
        ]);

        Device::saved(function (Device $device): void {
            // Cheap guard: only an inventory refresh (or a new device) can change what the asset record shows.
            if (! $device->wasRecentlyCreated && ! $device->wasChanged(['tags', 'hostname', 'serial_number', 'os_name'])) {
                return;
            }
            $this->safely(fn () => app(AssetInventorySync::class)->syncDevice($device));
        });

        Device::deleting(function (Device $device): void {
            $this->safely(function () use ($device): void {
                $asset = Asset::query()->withoutGlobalScopes()->where('device_id', $device->id)->first();
                if ($asset !== null) {
                    $asset->forceFill(['device_id' => null])->save();
                    app(AssetRegistry::class)->log($asset, 'linked', 'The managed device record was removed; the asset stays in the register.', ['device_id' => $device->id]);
                }
            });
        });

        ProtectionEvent::created(fn (ProtectionEvent $e) => $this->safely(fn () => app(EventTicketCreator::class)->fromProtectionEvent($e)));
        DeviceSecurityEvent::created(fn (DeviceSecurityEvent $e) => $this->safely(fn () => app(EventTicketCreator::class)->fromSecurityEvent($e)));
        PatchRunDevice::saved(function (PatchRunDevice $rd): void {
            if ($rd->alerted && $rd->wasChanged('alerted')) {
                $this->safely(fn () => app(EventTicketCreator::class)->fromPatchFailure($rd));
            }
        });

        $this->app->booted(function (): void {
            $this->safely(function (): void {
                app(Schedule::class)->call(fn () => app(SlaService::class)->sweep())->name('helpdesk-sla-sweep')->everyMinute()->withoutOverlapping();
            });
        });

        // Existing pages get small additions without touching the shared controller.
        View::composer('admin.assets.overview', function ($view): void {
            $this->safely(fn () => $view->with('assetRegisterSummary', app(AssetReports::class)->summary()));
        });
        View::composer('admin.device-detail', function ($view): void {
            $this->safely(function () use ($view): void {
                $device = $view->getData()['device'] ?? null;
                if (! $device instanceof Device) {
                    return;
                }
                $view->with('dmsAsset', Asset::query()->where('device_id', $device->id)->first());
                $view->with('dmsTickets', Ticket::query()->where('device_id', $device->id)->whereIn('status', Ticket::ACTIVE)->orderByDesc('created_at')->limit(10)->get());
            });
        });
    }

    private function safely(callable $fn): void
    {
        try {
            $fn();
        } catch (Throwable $e) {
            report($e);
        }
    }
}
