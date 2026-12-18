<?php

namespace App\Support\Navigation;

use App\Models\Automation\AutomationWorkflow;
use App\Models\Classroom\ClassroomRoom;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Helpdesk\Ticket;
use App\Models\JobRun;
use App\Models\PackageModel;
use App\Models\Policy;
use App\Models\Power\PowerSchedule;
use App\Models\Printing\Printer;
use App\Models\User;
use Closure;
use Throwable;

/**
 * Modern view: the dock opens each menu group at its home screen, and the window shows the group's pages in a menu card
 * (partials/modern-ui/group-menu). Groups come from AdminNavigation::visible(), so only pages the person may open appear.
 */
final class ModernMenu
{
    /** The page a dock icon opens: the group's home screen (the page with the modern desk), else its first page. */
    private const HOMES = [
        'devices' => 'admin.devices',
        'protection' => 'admin.protection.overview',
        'software' => 'admin.packages',
        'security' => 'admin.security-hardening',
        'automation' => 'admin.automation.index',
        'people' => 'admin.helpdesk.index',
        'rooms' => 'admin.classroom.index',
        'records' => 'admin.audit',
        'settings' => 'admin.settings.all',
    ];

    /** @param  array<string,mixed>  $group  one entry of AdminNavigation::visible() */
    public static function home(array $group): ?string
    {
        $items = collect($group['items'] ?? []);
        $wanted = self::HOMES[(string) ($group['key'] ?? '')] ?? null;
        $item = ($wanted !== null ? $items->firstWhere('route', $wanted) : null)
            ?? $items->first(fn ($i) => empty($i['more']))
            ?? $items->first();

        return $item === null ? null : route($item['route']).(empty($item['fragment']) ? '' : '#'.$item['fragment']);
    }

    /**
     * Small counts beside the pages of the open group, like the Areas card of Command Center. Only the routes listed here
     * get a number; every query goes through the models' tenant scope, and a table that is not there yet just shows none.
     *
     * @param  list<array<string,mixed>>  $items
     * @return array<string,int> route name => count
     */
    public static function counts(array $items): array
    {
        $sources = self::sources();
        $counts = [];
        foreach ($items as $item) {
            $route = (string) ($item['route'] ?? '');
            if (! isset($sources[$route]) || isset($counts[$route])) {
                continue;
            }
            try {
                $counts[$route] = (int) $sources[$route]();
            } catch (Throwable) {
                // A module whose tables are missing shows the page without a number.
            }
        }

        return $counts;
    }

    /** @return array<string,Closure():int> */
    private static function sources(): array
    {
        return [
            'admin.devices' => fn () => Device::query()->count(),
            'admin.groups' => fn () => DeviceGroup::query()->count(),
            'admin.power.index' => fn () => PowerSchedule::query()->count(),
            'admin.packages' => fn () => PackageModel::query()->count(),
            'admin.policies' => fn () => Policy::query()->count(),
            'admin.jobs' => fn () => JobRun::query()->whereIn('status', ['pending', 'acked', 'running'])->distinct()->count('job_id'),
            'admin.automation.index' => fn () => AutomationWorkflow::query()->count(),
            'admin.helpdesk.index' => fn () => Ticket::query()->whereIn('status', Ticket::ACTIVE)->count(),
            'admin.classroom.index' => fn () => ClassroomRoom::query()->count(),
            'admin.printing.index' => fn () => Printer::query()->count(),
            'admin.access.users' => fn () => User::query()->count(),
        ];
    }
}
