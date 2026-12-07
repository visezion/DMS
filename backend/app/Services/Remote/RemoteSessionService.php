<?php

namespace App\Services\Remote;

use App\Integrations\EventCatalog;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Remote\RemoteDeviceLink;
use App\Models\Remote\RemoteSession;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Integrations\NotificationRouter;
use Illuminate\Support\Str;
use Throwable;

/**
 * The remote support flow. Every step is a person's decision and is audited:
 *
 *   request (reason required) -> [approval, if the group policy says so: the technician confirms with their password]
 *   -> [consent question or notice on the PC, by the agent job remote_consent_request, if the policy says so]
 *   -> connect (the technician clicks "Open session"; the link is created at that moment, never stored, and is time-limited)
 *   -> end (technician, expiry, or the sweep), with the connector's clean-up.
 *
 * Reserved guardrail: only a signed-in person using the console can request, approve or open a session. Any other source (AI,
 * automation, API token) is refused here, whatever permissions it claims.
 */
class RemoteSessionService
{
    public const OPEN = ['awaiting_approval', 'awaiting_consent', 'ready', 'active'];
    private const AWAITING_MINUTES = 30;

    public function __construct(
        private readonly RemoteProviders $providers,
        private readonly RemotePolicyService $policies,
        private readonly AuditLogger $audit,
        private readonly NotificationRouter $events,
    ) {
    }

    /**
     * @param  (callable():void)|null  $confirm  checks the technician's own password (throws when wrong). When the rule requires approval and the
     *                                           technician holds remote.unattended it runs before anything is created, and the session is then
     *                                           approved at once in their name. Without it (or without the permission) the request waits for approve().
     */
    public function request(RemoteActor $actor, Device $device, string $provider, string $method, string $reason, ?callable $confirm = null): RemoteSession
    {
        $user = $this->human($actor, 'start', $device);
        $this->need($user, 'remote.start');
        $reason = trim(preg_replace('/\s+/', ' ', $reason) ?? '');
        if (mb_strlen($reason) < 5) {
            throw new RemoteException('reason_required', 'Write a short reason (at least 5 characters). It is shown to the person at the PC and kept in the audit log.');
        }
        $reason = mb_substr($reason, 0, 500);
        $instance = $this->providers->instance($provider) ?? throw new RemoteException('provider_off', 'That remote tool is not set up or is switched off in Settings > Integrations.');
        $methods = $this->providers->provider($instance)->methods();
        if (! isset($methods[$method])) {
            throw new RemoteException('method', 'That connection method is not offered by this tool.');
        }
        $link = RemoteDeviceLink::query()->where('device_id', $device->id)->where('provider', $provider)->first();
        if (! $link || $link->status !== 'confirmed') {
            throw new RemoteException('not_linked', 'This computer is not linked to '.RemoteProviders::PROVIDERS[$provider].' yet. Link and confirm it first.');
        }
        if (RemoteSession::query()->where('device_id', $device->id)->whereIn('status', self::OPEN)->exists()) {
            throw new RemoteException('busy', 'There is already an open remote session for this computer. End or cancel it first.', 409);
        }

        $policy = $this->policies->effectiveFor($device);
        // "Unattended" needs the extra permission; without it the person at the PC is asked, as for any attended session.
        $mode = $policy['mode'] === 'unattended_allowed' && ! $user->hasPermission('remote.unattended') ? 'consent_required' : $policy['mode'];
        $approveNow = $policy['require_approval'] && $confirm !== null && $user->hasPermission('remote.unattended');
        if ($approveNow) {
            $confirm();
        }
        $session = RemoteSession::query()->create([
            'id' => (string) Str::uuid(), 'device_id' => $device->id, 'requested_by' => $user->id, 'provider' => $provider,
            'connector_instance_id' => $instance->id, 'method' => $method, 'reason' => $reason, 'policy_mode' => $mode,
            'unattended' => $mode === 'unattended_allowed', 'consent_result' => 'not_required',
            'status' => 'awaiting_approval', 'max_minutes' => $policy['max_minutes'], 'expires_at' => now()->addMinutes(self::AWAITING_MINUTES),
            'initiated_via' => 'console',
        ]);
        $this->audit->log('remote.session.requested', 'remote_session', (string) $session->id, null, [
            'device_id' => $device->id, 'hostname' => $device->hostname, 'provider' => $provider, 'method' => $method, 'reason' => $reason,
            'policy_mode' => $mode, 'policy_source' => $policy['source'], 'approval_required' => $policy['require_approval'],
        ], $user->id);

        if ($approveNow) {
            $session->update(['approved_by' => $user->id, 'approved_at' => now()]);
            $this->audit->log('remote.session.approved', 'remote_session', (string) $session->id, null, ['device_id' => $device->id, 'requested_by' => $user->id, 'confirmed_with_password' => true], $user->id);

            return $this->proceed($session, $device, $user, $policy['consent_timeout_seconds']);
        }
        if ($policy['require_approval']) {
            $this->events->publish('approval.requested', 'info', 'Remote support approval needed', $user->name.' asks to open a remote session on '.$device->hostname.': '.$reason, ['kind' => 'remote_session', 'session_id' => $session->id], 'remote.approval:'.$session->id);

            return $session;
        }

        return $this->proceed($session, $device, $user, $policy['consent_timeout_seconds']);
    }

    public function approve(RemoteActor $actor, RemoteSession $session): RemoteSession
    {
        $device = Device::query()->findOrFail($session->device_id);
        $user = $this->human($actor, 'approve', $device);
        $this->need($user, 'remote.unattended');
        if ($session->status !== 'awaiting_approval') {
            throw new RemoteException('state', 'This request is not waiting for approval.', 409);
        }
        $session->update(['approved_by' => $user->id, 'approved_at' => now()]);
        $this->audit->log('remote.session.approved', 'remote_session', (string) $session->id, null, ['device_id' => $session->device_id, 'requested_by' => $session->requested_by], $user->id);
        $requester = User::query()->find($session->requested_by);

        return $this->proceed($session, $device, $requester ?? $user, $this->policies->effectiveFor($device)['consent_timeout_seconds']);
    }

    public function decline(RemoteActor $actor, RemoteSession $session, string $note = ''): RemoteSession
    {
        $device = Device::query()->findOrFail($session->device_id);
        $user = $this->human($actor, 'decline', $device);
        $this->need($user, 'remote.unattended');
        if ($session->status !== 'awaiting_approval') {
            throw new RemoteException('state', 'This request is not waiting for approval.', 409);
        }
        $session->update(['status' => 'declined', 'approved_by' => $user->id, 'approved_at' => now(), 'ended_at' => now(), 'ended_by' => 'technician', 'note' => mb_substr($note !== '' ? $note : 'Declined by the approver.', 0, 500)]);
        $this->audit->log('remote.session.declined', 'remote_session', (string) $session->id, null, ['device_id' => $session->device_id, 'note' => $session->note], $user->id);

        return $session;
    }

    public function cancel(RemoteActor $actor, RemoteSession $session): RemoteSession
    {
        $device = Device::query()->findOrFail($session->device_id);
        $user = $this->human($actor, 'cancel', $device);
        $this->need($user, 'remote.start');
        if (! in_array($session->status, ['awaiting_approval', 'awaiting_consent', 'ready'], true)) {
            throw new RemoteException('state', 'Only a session that has not been opened can be cancelled. End it instead.', 409);
        }
        $session->update(['status' => 'cancelled', 'ended_at' => now(), 'ended_by' => 'technician']);
        $this->audit->log('remote.session.cancelled', 'remote_session', (string) $session->id, null, ['device_id' => $session->device_id], $user->id);

        return $session;
    }

    /**
     * Create the time-limited link and mark the session active. The link is returned, never stored.
     *
     * @return array{url:?string,instructions:?string,expires_at:?string}
     */
    public function connect(RemoteActor $actor, RemoteSession $session): array
    {
        $device = Device::query()->findOrFail($session->device_id);
        $user = $this->human($actor, 'connect', $device);
        $this->need($user, 'remote.start');
        $this->syncConsent($session);
        $session->refresh();
        if ((int) $session->requested_by !== (int) $user->id) {
            throw new RemoteException('not_owner', 'Only the person who requested the session can open it.', 403);
        }
        if ($session->unattended) {
            $this->need($user, 'remote.unattended');
        }
        if (! in_array($session->status, ['ready', 'active'], true)) {
            throw new RemoteException('not_ready', match ($session->status) {
                'awaiting_approval' => 'Waiting for this request to be approved.',
                'awaiting_consent' => 'Waiting for the person at the PC to answer.',
                default => 'This session cannot be opened ('.str_replace('_', ' ', $session->status).').',
            }, 409);
        }
        if ($session->expires_at !== null && $session->expires_at->isPast() && $session->status === 'ready') {
            $session->update(['status' => 'expired', 'ended_at' => now(), 'ended_by' => 'expiry']);
            throw new RemoteException('expired', 'This request has expired. Start a new one.', 410);
        }
        $link = RemoteDeviceLink::query()->where('device_id', $device->id)->where('provider', $session->provider)->first();
        $instance = $this->providers->instance($session->provider);
        if (! $link || $link->status !== 'confirmed' || ! $instance) {
            throw new RemoteException('not_linked', 'The device link or the remote tool is no longer available.');
        }
        $minutes = max(1, (int) $session->max_minutes);
        try {
            $issued = $this->providers->provider($instance)->issueSession(
                $this->providers->context($instance),
                ['external_id' => $link->external_id, 'external_name' => $link->external_name, 'settings' => (array) ($link->settings ?? [])],
                $session->method, $minutes, 'DMS '.$user->name,
            );
        } catch (Throwable $e) {
            $message = $this->providers->scrub($instance, $e->getMessage());
            $this->audit->log('remote.session.failed', 'remote_session', (string) $session->id, null, ['device_id' => $device->id, 'error' => $message], $user->id);
            throw new RemoteException('connector_failed', $message, 502);
        }
        $cleanup = (array) ($session->cleanup ?? []);
        if ($issued['cleanup'] !== []) {
            $cleanup[] = $issued['cleanup'];
        }
        if (isset($issued['cleanup']['connection_id']) && $link->provider === 'guacamole' && $link->external_id !== $issued['cleanup']['connection_id']) {
            $link->update(['external_id' => $issued['cleanup']['connection_id']]);
        }
        $first = $session->started_at === null;
        $session->update([
            'status' => 'active', 'link_issued_at' => now(), 'started_at' => $session->started_at ?? now(),
            'expires_at' => now()->addMinutes($minutes), 'cleanup' => $cleanup ?: null,
        ]);
        $this->audit->log('remote.session.started', 'remote_session', (string) $session->id, null, [
            'device_id' => $device->id, 'hostname' => $device->hostname, 'provider' => $session->provider, 'method' => $session->method, 'reason' => $session->reason,
            'consent_result' => $session->consent_result, 'unattended' => $session->unattended, 'link_valid_minutes' => $minutes, 'link_issued_again' => ! $first,
        ], $user->id);
        if ($first) {
            $this->events->publish(
                EventCatalog::REMOTE_SESSION_STARTED, 'info', 'Remote support session started',
                $user->name.' opened a '.$session->method.' session on '.$device->hostname.' ('.RemoteProviders::PROVIDERS[$session->provider].').',
                ['session_id' => $session->id, 'device_id' => $device->id, 'hostname' => $device->hostname, 'provider' => $session->provider, 'method' => $session->method, 'technician' => $user->name, 'reason' => $session->reason, 'consent' => $session->consent_result, 'unattended' => $session->unattended],
                'remote.session_started:'.$session->id, $session->tenant_id,
            );
        }

        return ['url' => $issued['url'], 'instructions' => $issued['instructions'], 'expires_at' => $issued['expires_at']];
    }

    /**
     * End a session: remove what the tool created for it and record when. Safe to call twice.
     */
    public function end(RemoteSession $session, string $endedBy, ?RemoteActor $actor = null): RemoteSession
    {
        if (! in_array($session->status, self::OPEN, true)) {
            return $session;
        }
        $userId = null;
        if ($actor !== null) {
            $device = Device::query()->find($session->device_id);
            $user = $this->human($actor, 'end', $device);
            $this->need($user, 'remote.start');
            $userId = $user->id;
        }
        $cleanupFailed = false;
        $instance = $session->connector_instance_id ? $this->providers->instanceById((string) $session->connector_instance_id) : null;
        if ($instance !== null && $session->cleanup) {
            foreach ((array) $session->cleanup as $entry) {
                try {
                    $this->providers->provider($instance)->endSession($this->providers->context($instance), (array) $entry);
                } catch (Throwable) {
                    $cleanupFailed = true;
                }
            }
        }
        $wasActive = $session->status === 'active';
        $session->update([
            'status' => $wasActive || $session->started_at !== null ? 'ended' : 'expired', 'ended_at' => now(), 'ended_by' => $endedBy,
            'cleanup' => $cleanupFailed ? $session->cleanup : null,
            'note' => $cleanupFailed ? 'The remote tool could not be reached to remove the temporary access; DMS will retry.' : $session->note,
        ]);
        $this->audit->log('remote.session.ended', 'remote_session', (string) $session->id, null, [
            'device_id' => $session->device_id, 'ended_by' => $endedBy, 'cleanup_pending' => $cleanupFailed,
            'duration_seconds' => $session->started_at ? (int) $session->started_at->diffInSeconds(now()) : null,
        ], $userId);

        return $session;
    }

    /** Ends sessions whose time is over and retries pending clean-ups. Run every few minutes. @return int sessions changed */
    public function sweep(): int
    {
        $n = 0;
        foreach (RemoteSession::query()->whereIn('status', self::OPEN)->where('expires_at', '<', now())->get() as $session) {
            $this->end($session, 'expiry');
            $n++;
        }
        foreach (RemoteSession::query()->whereIn('status', ['ended', 'expired'])->whereNotNull('cleanup')->where('ended_at', '>', now()->subDay())->get() as $session) {
            $instance = $session->connector_instance_id ? $this->providers->instanceById((string) $session->connector_instance_id) : null;
            if ($instance === null) {
                continue;
            }
            $left = [];
            foreach ((array) $session->cleanup as $entry) {
                try {
                    $this->providers->provider($instance)->endSession($this->providers->context($instance), (array) $entry);
                } catch (Throwable) {
                    $left[] = $entry;
                }
            }
            $session->update(['cleanup' => $left ?: null]);
        }

        return $n;
    }

    /**
     * Records the answer of the consent job (called by the job-result hook and whenever a session is shown or opened).
     */
    public function syncConsent(RemoteSession $session): RemoteSession
    {
        if ($session->consent_result !== 'pending' || ! $session->consent_job_id) {
            return $session;
        }
        $run = JobRun::query()->where('job_id', $session->consent_job_id)->where('device_id', $session->device_id)->latest('created_at')->first();
        if ($run === null || ! in_array($run->status, ['success', 'failed'], true)) {
            $job = DmsJob::query()->withoutGlobalScopes()->find($session->consent_job_id);
            if ($job && $job->expires_at !== null && $job->expires_at->isPast() && $session->policy_mode === 'consent_required') {
                return $this->recordConsent($session, 'timeout', null);
            }

            return $session;
        }
        $payload = (array) ($run->result_payload ?? []);
        $answer = $run->status === 'success' ? (string) ($payload['consent'] ?? 'failed') : 'failed';
        if (! in_array($answer, ['granted', 'denied', 'timeout', 'no_user', 'notified', 'failed'], true)) {
            $answer = 'failed';
        }

        return $this->recordConsent($session, $answer, isset($payload['session_user']) ? mb_substr((string) $payload['session_user'], 0, 190) : null);
    }

    private function recordConsent(RemoteSession $session, string $answer, ?string $user): RemoteSession
    {
        if ($session->consent_result !== 'pending') {
            return $session;
        }
        $update = ['consent_result' => $answer, 'consent_user' => $user];
        if ($session->policy_mode === 'consent_required' && $session->status === 'awaiting_consent') {
            if ($answer === 'granted') {
                $update['status'] = 'ready';
            } else {
                $update += ['status' => 'declined', 'ended_at' => now(), 'ended_by' => 'technician', 'note' => match ($answer) {
                    'denied' => 'The person at the PC said no.',
                    'timeout' => 'Nobody answered in time. Silence is not consent.',
                    'no_user' => 'Nobody is signed in at the PC. Use a group rule that allows unattended access if this is a lab PC.',
                    default => 'The PC could not show the question.',
                }];
            }
        }
        $session->update($update);
        $this->audit->log('remote.consent.recorded', 'remote_session', (string) $session->id, null, ['device_id' => $session->device_id, 'result' => $answer, 'user' => $user, 'policy_mode' => $session->policy_mode]);

        return $session;
    }

    private function proceed(RemoteSession $session, Device $device, User $requester, int $timeoutSeconds): RemoteSession
    {
        $mode = $session->policy_mode;
        if ($mode === 'unattended_allowed') {
            $session->update(['status' => 'ready', 'consent_result' => 'not_required', 'expires_at' => now()->addMinutes(self::AWAITING_MINUTES)]);

            return $session;
        }
        $label = $this->providers->provider($this->providers->instance($session->provider))->methods()[$session->method] ?? $session->method;
        $job = DmsJob::query()->create([
            'id' => (string) Str::uuid(), 'job_type' => RemoteRules::CONSENT_JOB, 'status' => 'queued', 'priority' => 95,
            'payload' => ['session_id' => $session->id, 'technician' => $requester->name, 'reason' => $session->reason, 'method' => $label, 'mode' => $mode === 'consent_required' ? 'consent' : 'notify', 'timeout_seconds' => $timeoutSeconds],
            'target_type' => 'device', 'target_id' => $device->id, 'created_by' => $requester->id,
            'expires_at' => now()->addSeconds($timeoutSeconds + 15 * 60),
        ]);
        JobRun::query()->create(['id' => (string) Str::uuid(), 'job_id' => $job->id, 'device_id' => $device->id, 'status' => 'pending']);
        $session->update([
            'consent_job_id' => $job->id, 'consent_result' => 'pending',
            'status' => $mode === 'consent_required' ? 'awaiting_consent' : 'ready', 'expires_at' => now()->addMinutes(self::AWAITING_MINUTES),
        ]);
        $this->audit->log('remote.consent.requested', 'remote_session', (string) $session->id, null, ['device_id' => $device->id, 'mode' => $mode, 'job_id' => $job->id, 'timeout_seconds' => $timeoutSeconds], $requester->id);

        return $session;
    }

    private function human(RemoteActor $actor, string $action, ?Device $device): User
    {
        if (! $actor->isHuman()) {
            $this->audit->log('remote.session.refused_automation', 'remote_session', (string) ($device?->id ?? 'none'), null, ['action' => $action, 'source' => $actor->source]);
            throw new RemoteException('person_required', 'Remote sessions can only be started, approved or opened by a person in the console. AI and automation never do.', 403);
        }

        return $actor->user;
    }

    private function need(User $user, string $permission): void
    {
        if (! $user->hasPermission($permission)) {
            throw new RemoteException('forbidden', 'You do not have the permission "'.$permission.'" for this.', 403);
        }
    }
}
