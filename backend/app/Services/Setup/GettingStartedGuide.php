<?php

declare(strict_types=1);

namespace App\Services\Setup;

use App\Models\AgentRelease;
use App\Models\Backup\BackupRun;
use App\Models\ConnectorInstance;
use App\Models\ControlPlaneSetting;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\Health\HealthCheckRun;
use App\Models\PackageModel;
use App\Models\ProtectionEngineRelease;
use App\Models\User;
use App\Services\Backup\BackupSettings;
use App\Services\Health\HealthCheckSettings;
use App\Services\MfaService;
use App\Services\Printing\PrintingSettings;
use App\Services\Settings\SettingsService;
use App\Support\Navigation\NavContext;
use App\Support\ServerMode;
use App\Support\Tenancy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The "Getting started" checklist: every step an administrator does before DMS is used for real, in the order that works, with
 * whether it is done. "Done" is always read from the real state (a certificate, an enrolled PC, a recent backup), never ticked by
 * hand. Read only, except the three small preferences below.
 *
 * Preferences (ControlPlaneSetting, tenant scoped like every other setting):
 *   - onboarding.skipped          step keys the organization chose to skip (it can undo that at any time)
 *   - onboarding.production_ready who confirmed "ready for production" and when; only accepted while every required step is done
 *   - users.onboarding.<user id>  {"banner_hidden": true} when that admin hid the Overview banner
 *
 * Required steps decide production readiness. A skipped required step still counts as not done there: skipping only hides it from
 * "next step". Steps for the whole server (HTTPS, backups, background services) are not shown as the organization's job to a
 * tenant user in multi-tenant mode: the server operator does them.
 */
final class GettingStartedGuide
{
    public const SKIPPED_KEY = 'onboarding.skipped';

    public const READY_KEY = 'onboarding.production_ready';

    public const PHASES = [
        'server' => ['title' => 'Secure the server', 'icon' => 'shield-check'],
        'organization' => ['title' => 'Connect your organization', 'icon' => 'building-2'],
        'pcs' => ['title' => 'Prepare the PCs', 'icon' => 'monitor'],
        'deliver' => ['title' => 'Deliver software and settings', 'icon' => 'package'],
    ];

    /** A heartbeat file older than this means the scheduler or queue worker is not running. */
    public const HEARTBEAT_MAX_AGE_SECONDS = 180;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly MfaService $mfa,
        private readonly BackupSettings $backups,
        private readonly PrintingSettings $printing,
    ) {
    }

    /** How long the sidebar trusts the last "every required step is done" answer before checking again. */
    public const COMPLETE_CACHE_SECONDS = 300;

    /**
     * True when every required step is done (the guide shows 100%). The sidebar hides "Getting started" then; the page itself, the
     * Overview banner and quick search still reach it. Cached per tenant and user because the checks look at certificates,
     * backups and services, which is too much for every page load; opening the guide refreshes the answer at once.
     */
    public function setupComplete(User $user, NavContext $nav): bool
    {
        try {
            return (bool) Cache::remember(self::completeCacheKey($user), self::COMPLETE_CACHE_SECONDS, fn (): bool => $this->build($user, $nav)['readiness']['missing'] === []);
        } catch (Throwable) {
            // Keep the menu entry when the answer is unknown, and do not retry the expensive checks on every page for a minute.
            Cache::put(self::completeCacheKey($user), false, 60);

            return false;
        }
    }

    private static function completeCacheKey(User $user): string
    {
        return 'getting-started.complete.'.(Tenancy::currentId() ?? 'platform').'.'.$user->id;
    }

    public static function stepKeys(): array
    {
        return ['https', 'mfa', 'second_admin', 'backups', 'background', 'health_check', 'organization', 'directory', 'domain', 'email', 'agent', 'enroll', 'groups', 'packages', 'policies', 'protection', 'printing'];
    }

    /**
     * @return array{phases:list<array{key:string,title:string,icon:string,steps:list<array<string,mixed>>}>,steps:list<array<string,mixed>>,summary:array<string,mixed>,readiness:array<string,mixed>}
     */
    public function build(User $user, NavContext $nav): array
    {
        $skipped = $this->skipped();
        $steps = [];
        foreach ($this->definitions($user) as $definition) {
            $state = $this->safely($definition['check']);
            $route = $definition['route'];
            $managed = $definition['platform'] && ! $this->isPlatformViewer($user);
            $canOpen = ! $managed && $nav->allows(['route' => $route] + ($definition['platform'] ? ['platform_scope' => true] : []));
            $steps[] = [
                'key' => $definition['key'],
                'phase' => $definition['phase'],
                'title' => $definition['title'],
                'why' => $definition['why'],
                'how' => $definition['how'],
                'optional' => $definition['optional'],
                'platform' => $definition['platform'],
                'managed' => $managed,
                'done' => $state['done'],
                'detail' => $state['detail'],
                'value' => $state['value'] ?? null,
                'when' => $state['when'] ?? null,
                'skipped' => ! $state['done'] && in_array($definition['key'], $skipped, true),
                'can_open' => $canOpen,
                'url' => $canOpen ? route('admin.getting-started.go', ['step' => $definition['key']]) : null,
                'target' => $canOpen ? route($route, $definition['route_params'] ?? []).($definition['anchor'] ?? '') : null,
                'action' => $definition['action'],
                'page' => $definition['page'],
            ];
        }

        $counted = array_values(array_filter($steps, fn (array $s): bool => ! $s['managed']));
        $required = array_values(array_filter($counted, fn (array $s): bool => ! $s['optional']));
        $requiredDone = count(array_filter($required, fn (array $s): bool => $s['done']));
        $optional = array_values(array_filter($counted, fn (array $s): bool => $s['optional']));
        $open = fn (array $s): bool => ! $s['done'] && ! $s['skipped'];
        $next = collect($required)->first($open) ?? collect($optional)->first($open);

        $phases = [];
        foreach (self::PHASES as $key => $phase) {
            $phases[] = ['key' => $key, 'title' => $phase['title'], 'icon' => $phase['icon'],
                'steps' => array_values(array_filter($steps, fn (array $s): bool => $s['phase'] === $key))];
        }
        $numbers = [];
        foreach ($steps as $i => $s) {
            $numbers[$s['key']] = $i + 1;
        }

        $missing = array_values(array_filter($required, fn (array $s): bool => ! $s['done']));
        // Every build refreshes what the sidebar uses to hide "Getting started" (see setupComplete()).
        Cache::put(self::completeCacheKey($user), $missing === [], self::COMPLETE_CACHE_SECONDS);

        return [
            'phases' => $phases,
            'steps' => $steps,
            'numbers' => $numbers,
            'summary' => [
                'required_done' => $requiredDone,
                'required_total' => count($required),
                'optional_done' => count(array_filter($optional, fn (array $s): bool => $s['done'])),
                'optional_total' => count($optional),
                'next' => $next,
                'percent' => count($required) === 0 ? 100 : (int) floor($requiredDone * 100 / count($required)),
            ],
            'readiness' => $this->readiness($missing),
        ];
    }

    /** The one step with this key, or null. */
    public function step(User $user, NavContext $nav, string $key): ?array
    {
        return collect($this->build($user, $nav)['steps'])->firstWhere('key', $key);
    }

    /**
     * ready: every required step is done and an admin confirmed it. complete: done but not confirmed yet. not_ready: something
     * required is missing. regressed: confirmed earlier, but a required step is no longer done (a certificate expired, backups stopped).
     *
     * @param  list<array<string,mixed>>  $missing
     * @return array{status:string,missing:list<array<string,mixed>>,confirmed:?array{by:string,at:string}}
     */
    private function readiness(array $missing): array
    {
        $confirmed = $this->confirmation();
        $status = $missing === []
            ? ($confirmed !== null ? 'ready' : 'complete')
            : ($confirmed !== null ? 'regressed' : 'not_ready');

        return ['status' => $status, 'missing' => $missing, 'confirmed' => $confirmed];
    }

    /** @return ?array{by:string,at:string} */
    public function confirmation(): ?array
    {
        $value = ControlPlaneSetting::query()->find(self::READY_KEY)?->value['value'] ?? null;
        if (! is_array($value) || empty($value['at'])) {
            return null;
        }

        return ['by' => (string) ($value['by'] ?? ''), 'at' => (string) $value['at']];
    }

    public function confirm(User $user): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => self::READY_KEY], [
            'value' => ['value' => ['by' => (string) $user->name, 'user_id' => $user->id, 'at' => now()->toIso8601String()]],
            'updated_by' => $user->id,
        ]);
    }

    public function withdraw(User $user): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => self::READY_KEY], ['value' => ['value' => null], 'updated_by' => $user->id]);
    }

    /** @return list<string> */
    public function skipped(): array
    {
        $value = ControlPlaneSetting::query()->find(self::SKIPPED_KEY)?->value['value'] ?? [];

        return is_array($value) ? array_values(array_intersect(self::stepKeys(), array_map('strval', $value))) : [];
    }

    public function setSkipped(string $key, bool $skip, ?int $userId): void
    {
        $skipped = array_values(array_diff($this->skipped(), [$key]));
        if ($skip) {
            $skipped[] = $key;
        }
        ControlPlaneSetting::query()->updateOrCreate(['key' => self::SKIPPED_KEY], ['value' => ['value' => $skipped], 'updated_by' => $userId]);
    }

    public function bannerHidden(User $user): bool
    {
        $value = ControlPlaneSetting::query()->find('users.onboarding.'.$user->id)?->value['value'] ?? [];

        return is_array($value) && ! empty($value['banner_hidden']);
    }

    public function setBannerHidden(User $user, bool $hidden): void
    {
        ControlPlaneSetting::query()->updateOrCreate(['key' => 'users.onboarding.'.$user->id], [
            'value' => ['value' => ['banner_hidden' => $hidden]], 'updated_by' => $user->id,
        ]);
    }

    /** Admins who set the organization up: they see the Overview banner and may skip steps and confirm production readiness. */
    public static function canManage(NavContext $nav): bool
    {
        return $nav->can('settings.manage');
    }

    /** A platform user (or anybody in a single-organization install) also looks after the server itself. */
    private function isPlatformViewer(User $user): bool
    {
        return (bool) config('dms.standalone_mode', true) || empty($user->tenant_id);
    }

    /**
     * @param  callable(): array{done:bool,detail:string,value?:string,when?:string}  $check
     * @return array{done:bool,detail:string,value?:string,when?:string}
     */
    private function safely(callable $check): array
    {
        try {
            return $check();
        } catch (Throwable $e) {
            report($e);

            return ['done' => false, 'detail' => 'DMS could not check this step. The server log has the cause.'];
        }
    }

    /** @return list<array<string,mixed>> */
    private function definitions(User $user): array
    {
        return [
            // 1. Secure the server
            [
                'key' => 'https', 'phase' => 'server', 'optional' => false, 'platform' => true,
                'title' => 'The server uses HTTPS',
                'why' => 'Passwords and commands to PCs must travel encrypted. Plain HTTP is only for a first look on a test server.',
                'how' => 'Make the server certificate under Certificates and trust, then switch the server to production mode with sudo dmsctl mode production on the server.',
                'route' => 'admin.settings.certificates.index', 'page' => 'Certificates and trust', 'action' => 'Open Certificates and trust',
                'check' => function (): array {
                    if (ServerMode::isProduction()) {
                        return ['done' => true, 'detail' => 'The server is in production mode: HTTPS only.'];
                    }
                    if (ServerMode::current() === '' && str_starts_with(strtolower((string) config('app.url')), 'https://')) {
                        return ['done' => true, 'detail' => 'The dashboard address uses HTTPS.'];
                    }

                    return ['done' => false, 'detail' => ServerMode::isTesting() ? 'The server is in testing mode (plain HTTP).' : 'The dashboard address does not use HTTPS.'];
                },
            ],
            [
                'key' => 'mfa', 'phase' => 'server', 'optional' => false, 'platform' => false,
                'title' => 'Your account uses two-step sign-in',
                'why' => 'A stolen password alone must not open the dashboard: it controls every PC.',
                'how' => 'Open your profile and add an authenticator app or a security key.',
                'route' => 'admin.profile', 'page' => 'Your profile', 'action' => 'Open your profile',
                'check' => fn (): array => $this->mfa->userHasAnyMfa($user)
                    ? ['done' => true, 'detail' => 'Two-step sign-in is on for your account.']
                    : ['done' => false, 'detail' => 'Your account signs in with a password only.'],
            ],
            [
                'key' => 'second_admin', 'phase' => 'server', 'optional' => false, 'platform' => false,
                'title' => 'A second administrator exists',
                'why' => 'If one administrator loses their authenticator or leaves, another one can still sign in.',
                'how' => 'Add a second person under Users and give them the administrator role.',
                'route' => 'admin.access.users', 'page' => 'Users', 'action' => 'Open users',
                'check' => function () use ($user): array {
                    $count = $this->administratorCount($user);

                    return $count >= 2
                        ? ['done' => true, 'detail' => $count.' administrators can sign in.']
                        : ['done' => false, 'detail' => 'Only one administrator can sign in.'];
                },
            ],
            [
                'key' => 'backups', 'phase' => 'server', 'optional' => false, 'platform' => true,
                'title' => 'Backups run and are recent',
                'why' => 'The database, keys and certificates are needed to recover the server. Without them every PC must be enrolled again.',
                'how' => 'Turn on scheduled backups, choose where they go, then run one backup now.',
                'route' => 'admin.backups.index', 'page' => 'Backups', 'action' => 'Open Backups',
                'check' => function (): array {
                    if (! $this->backups->get('enabled')) {
                        return ['done' => false, 'detail' => 'Scheduled backups are off.'];
                    }
                    $last = BackupRun::query()->where('status', 'success')->max('finished_at');
                    if ($last === null) {
                        return ['done' => false, 'detail' => 'Backups are on, but none has finished yet.'];
                    }
                    $hours = (int) config('backup.stale_after_hours', 36);

                    return Carbon::parse($last)->lt(now()->subHours($hours))
                        ? ['done' => false, 'detail' => 'The last good backup is older than '.$hours.' hours.']
                        : ['done' => true, 'detail' => 'The last good backup finished:', 'when' => Carbon::parse($last)->diffForHumans()];
                },
            ],
            [
                'key' => 'background', 'phase' => 'server', 'optional' => false, 'platform' => true,
                'title' => 'Background services are running',
                'why' => 'The scheduler and the queue worker send jobs, run backups and build the engine. Without them nothing happens on time.',
                'how' => 'On the server, sudo dmsctl status shows them and sudo dmsctl restart starts them again. Troubleshooting in the docs has more.',
                'route' => 'admin.docs', 'anchor' => '#troubleshooting', 'page' => 'Docs', 'action' => 'Open Troubleshooting',
                'check' => function (): array {
                    $down = [];
                    foreach (['scheduler-heartbeat' => 'the scheduler', 'queue-heartbeat' => 'the queue worker'] as $file => $label) {
                        if (! $this->heartbeatFresh($file)) {
                            $down[] = $label;
                        }
                    }

                    return $down === []
                        ? ['done' => true, 'detail' => 'The scheduler and the queue worker are running.']
                        : ['done' => false, 'detail' => 'Not running: '.implode(' and ', $down).'.'];
                },
            ],

            [
                'key' => 'health_check', 'phase' => 'server', 'optional' => true, 'platform' => false,
                'title' => 'A test PC for the health check',
                'why' => 'After every upgrade DMS checks itself. With a test PC it also checks that a real PC still answers, so you find a broken upgrade before your users do.',
                'how' => 'Choose a PC that is always on (a test PC) under Health check and run the check once.',
                'route' => 'admin.health-check', 'page' => 'Health check', 'action' => 'Open Health check',
                'check' => function (): array {
                    if (app(HealthCheckSettings::class)->testDeviceId() === null) {
                        return ['done' => false, 'detail' => 'No test PC is chosen yet.'];
                    }
                    $run = HealthCheckRun::query()->where('status', '!=', HealthCheckRun::RUNNING)->latest('started_at')->first();
                    if ($run === null) {
                        return ['done' => false, 'detail' => 'A test PC is chosen, but the health check has not finished a run yet.'];
                    }

                    return \App\Services\Health\HealthCheckVisibility::visibleStatus($run, auth()->user()) === HealthCheckRun::PASSED
                        ? ['done' => true, 'detail' => 'The last health check passed:', 'when' => $run->started_at?->diffForHumans()]
                        : ['done' => false, 'detail' => 'The last health check did not pass. Open it to see why.'];
                },
            ],

            // 2. Connect your organization
            [
                'key' => 'organization', 'phase' => 'organization', 'optional' => false, 'platform' => false,
                'title' => 'Organization name and time zone',
                'why' => 'Reports, emails, certificates and schedules use them.',
                'how' => 'Enter the name and choose the time zone and language.',
                'route' => 'admin.settings.organization', 'page' => 'Organization', 'action' => 'Open Organization',
                'check' => function (): array {
                    $name = trim((string) $this->settings->get('org.name', ''));

                    return $name !== ''
                        ? ['done' => true, 'detail' => 'Organization name:', 'value' => $name]
                        : ['done' => false, 'detail' => 'No organization name yet.'];
                },
            ],
            [
                'key' => 'directory', 'phase' => 'organization', 'optional' => true, 'platform' => false,
                'title' => 'Your user directory is connected',
                'why' => 'People sign in to PCs with the accounts and passwords they already have (LDAP, OpenLDAP or single sign-on). Nobody has to change a password.',
                'how' => 'Add the directory, test the connection and run a first sync.',
                'route' => 'admin.directory.sources.index', 'page' => 'Directory sources', 'action' => 'Open Directory sources',
                'check' => function (): array {
                    $count = ConnectorInstance::query()->whereIn('connector', ['ldap', 'oidc'])->where('enabled', true)->count();

                    return $count > 0
                        ? ['done' => true, 'detail' => $count.' directory connection(s) turned on.']
                        : ['done' => false, 'detail' => 'No directory is connected.'];
                },
            ],
            [
                'key' => 'domain', 'phase' => 'organization', 'optional' => true, 'platform' => false,
                'title' => 'The Windows domain is connected',
                'why' => 'Needed for domain sign-in on PCs and for Group Policy.',
                'how' => 'Add a Samba AD connection under Integrations and test it.',
                'route' => 'admin.integrations.index', 'page' => 'Integrations', 'action' => 'Open Integrations',
                'check' => fn (): array => ConnectorInstance::firstEnabled('samba_ad') !== null
                    ? ['done' => true, 'detail' => 'A domain connection is turned on.']
                    : ['done' => false, 'detail' => 'No domain connection.'],
            ],
            [
                'key' => 'email', 'phase' => 'organization', 'optional' => true, 'platform' => false,
                'title' => 'Email for alerts',
                'why' => 'DMS emails failed backups, security events and helpdesk updates.',
                'how' => 'Add an SMTP connection under Integrations and send a test message.',
                'route' => 'admin.integrations.index', 'page' => 'Integrations', 'action' => 'Open Integrations',
                'check' => fn (): array => ConnectorInstance::firstEnabled('smtp') !== null
                    ? ['done' => true, 'detail' => 'An email (SMTP) connection is turned on.']
                    : ['done' => false, 'detail' => 'No email connection.'],
            ],

            // 3. Prepare the PCs
            [
                'key' => 'agent', 'phase' => 'pcs', 'optional' => false, 'platform' => false,
                'title' => 'The agent installer is ready',
                'why' => 'The agent is the small DMS service on every PC. PCs are enrolled with it.',
                'how' => 'Under Agent delivery, build or upload the agent and make it active.',
                'route' => 'admin.agent', 'page' => 'Agent delivery', 'action' => 'Open Agent delivery',
                'check' => function (): array {
                    $release = AgentRelease::query()->where('is_active', true)->latest('created_at')->first();

                    return $release !== null
                        ? ['done' => true, 'detail' => 'Active agent:', 'value' => (string) $release->version]
                        : ['done' => false, 'detail' => 'No agent is active yet.'];
                },
            ],
            [
                'key' => 'enroll', 'phase' => 'pcs', 'optional' => false, 'platform' => false,
                'title' => 'The first PC is enrolled',
                'why' => 'One test PC shows that PCs reach the server before you roll out to many.',
                'how' => 'Download the installer or copy the one-line command and run it on a PC as an administrator.',
                'route' => 'admin.enroll-devices', 'page' => 'Enroll devices', 'action' => 'Open Enroll devices',
                'check' => function (): array {
                    $count = Device::query()->where('status', '!=', 'pending')->count();

                    return $count > 0
                        ? ['done' => true, 'detail' => $count.' PC(s) enrolled.']
                        : ['done' => false, 'detail' => 'No PC is enrolled yet.'];
                },
            ],
            [
                'key' => 'groups', 'phase' => 'pcs', 'optional' => false, 'platform' => false,
                'title' => 'PCs are in groups',
                'why' => 'Software, policies, printers and protection are given to groups, so a new PC in a group gets everything by itself.',
                'how' => 'Make a group per lab, room or department and add PCs, or let a rule add them.',
                'route' => 'admin.groups', 'page' => 'Groups', 'action' => 'Open Groups',
                'check' => function (): array {
                    $count = DeviceGroup::query()->count();

                    return $count > 0
                        ? ['done' => true, 'detail' => $count.' group(s).']
                        : ['done' => false, 'detail' => 'No group yet.'];
                },
            ],

            // 4. Deliver software and settings
            [
                'key' => 'packages', 'phase' => 'deliver', 'optional' => true, 'platform' => false,
                'title' => 'Software to install',
                'why' => 'Packages install the same software on every PC of a group.',
                'how' => 'Add a package from the catalog, from winget or by uploading an installer, then install it on a group.',
                'route' => 'admin.packages', 'page' => 'Software packages', 'action' => 'Open Software packages',
                'check' => function (): array {
                    $count = PackageModel::query()->count();

                    return $count > 0
                        ? ['done' => true, 'detail' => $count.' package(s).']
                        : ['done' => false, 'detail' => 'No package yet.'];
                },
            ],
            [
                'key' => 'policies', 'phase' => 'deliver', 'optional' => true, 'platform' => false,
                'title' => 'A policy is assigned',
                'why' => 'Policies keep Windows settings the same on every PC and report PCs that drift.',
                'how' => 'Create a policy from the catalog and assign it to a group.',
                'route' => 'admin.policies', 'page' => 'Policies', 'action' => 'Open Policies',
                'check' => function (): array {
                    $assigned = DB::table('policy_assignments as a')
                        ->join('policy_versions as pv', 'pv.id', '=', 'a.policy_version_id')
                        ->join('policies as p', 'p.id', '=', 'pv.policy_id')
                        ->when(Tenancy::currentId() !== null, fn ($q) => $q->where('p.tenant_id', Tenancy::currentId()))
                        ->exists();

                    return $assigned
                        ? ['done' => true, 'detail' => 'At least one policy is assigned.']
                        : ['done' => false, 'detail' => 'No policy is assigned.'];
                },
            ],
            [
                'key' => 'protection', 'phase' => 'deliver', 'optional' => true, 'platform' => false,
                'title' => 'The protection engine is ready',
                'why' => 'Workstation Protection resets lab PCs to a clean state. DMS builds the engine by itself.',
                'how' => 'Normally nothing to do: the engine appears within minutes after an install or upgrade. Then use Install on PCs.',
                'route' => 'admin.protection.releases', 'page' => 'Engine updates', 'action' => 'Open Engine updates',
                'check' => function (): array {
                    $release = ProtectionEngineRelease::query()->where('status', ProtectionEngineRelease::STATUS_ACTIVE)->latest('activated_at')->first();

                    return $release !== null
                        ? ['done' => true, 'detail' => 'Active engine:', 'value' => (string) $release->version]
                        : ['done' => false, 'detail' => 'No engine is active yet.'];
                },
            ],
            [
                'key' => 'printing', 'phase' => 'deliver', 'optional' => true, 'platform' => false,
                'title' => 'Printers reach the PCs',
                'why' => 'DMS adds the right printers, with their settings, to every PC of a group.',
                'how' => 'Turn printing on, add the print server or printers and give them to groups.',
                'route' => 'admin.printing.index', 'page' => 'Printing', 'action' => 'Open Printing',
                'check' => fn (): array => $this->printing->enabled()
                    ? ['done' => true, 'detail' => 'Printing is turned on.']
                    : ['done' => false, 'detail' => 'Printing is off.'],
            ],
        ];
    }

    /** Active administrators of this organization (the super-admin role), the current user included. */
    private function administratorCount(User $user): int
    {
        return (int) DB::table('users')
            ->join('role_user', 'role_user.user_id', '=', 'users.id')
            ->join('roles', 'roles.id', '=', 'role_user.role_id')
            ->where('roles.slug', 'super-admin')
            ->where('users.is_active', true)
            ->when($user->tenant_id !== null, fn ($q) => $q->where('users.tenant_id', $user->tenant_id), fn ($q) => $q->whereNull('users.tenant_id'))
            ->distinct()
            ->count('users.id');
    }

    private function heartbeatFresh(string $name): bool
    {
        $dir = (string) config('dms.runtime_heartbeat_dir', '') ?: storage_path('runtime');
        $path = $dir.DIRECTORY_SEPARATOR.$name;
        $raw = is_file($path) ? trim((string) @file_get_contents($path)) : '';
        if ($raw === '') {
            return false;
        }
        $time = is_numeric($raw) ? (int) $raw : (int) (strtotime($raw) ?: 0);

        return $time > 0 && abs(time() - $time) <= self::HEARTBEAT_MAX_AGE_SECONDS;
    }
}
