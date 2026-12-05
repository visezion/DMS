<?php

namespace App\Services\Helpdesk;

use App\Models\Device;
use App\Models\DeviceSecurityEvent;
use App\Models\Helpdesk\Ticket;
use App\Models\Patch\PatchRunDevice;
use App\Models\ProtectionEvent;
use App\Services\Assets\Settings;

/**
 * Opens incident tickets from DMS events (critical protection events, critical agent security events, patch failures).
 * Dedupe: one ACTIVE ticket per source key (kind + device); a repeat adds to its occurrence count and history instead
 * of opening another. Once the ticket is resolved or closed, the next occurrence opens a fresh one.
 */
class EventTicketCreator
{
    public function __construct(private readonly TicketService $tickets)
    {
    }

    /** @return array{enabled:bool,protection:bool,security:bool,patch:bool,priority:string} */
    public function settings(): array
    {
        $s = Settings::get('helpdesk.auto_tickets', ['enabled' => true, 'protection' => true, 'security' => true, 'patch' => true, 'priority' => 'high']);

        return ['enabled' => (bool) $s['enabled'], 'protection' => (bool) $s['protection'], 'security' => (bool) $s['security'], 'patch' => (bool) $s['patch'], 'priority' => isset(Ticket::PRIORITIES[$s['priority']]) ? $s['priority'] : 'high'];
    }

    public function fromProtectionEvent(ProtectionEvent $event): ?Ticket
    {
        $s = $this->settings();
        if (! $s['enabled'] || ! $s['protection'] || $event->severity !== 'critical') {
            return null;
        }
        $host = $this->host($event->device_id);

        return $this->open('protection:'.$event->device_id.':'.$event->type, 'Protection: '.$event->type.($host ? " on {$host}" : ''), (string) ($event->message ?? $event->type), $event->device_id, $event->tenant_id, $s['priority']);
    }

    public function fromSecurityEvent(DeviceSecurityEvent $event): ?Ticket
    {
        $s = $this->settings();
        if (! $s['enabled'] || ! $s['security'] || $event->severity !== 'critical') {
            return null;
        }
        $host = $this->host($event->device_id);

        return $this->open('security:'.$event->device_id.':'.$event->kind, 'Security: '.$event->kind.($host ? " on {$host}" : ''), (string) ($event->detail ?? $event->kind), $event->device_id, $event->tenant_id, $s['priority']);
    }

    public function fromPatchFailure(PatchRunDevice $rd): ?Ticket
    {
        $s = $this->settings();
        if (! $s['enabled'] || ! $s['patch']) {
            return null;
        }
        $host = $this->host($rd->device_id);

        return $this->open('patch:'.$rd->device_id, 'Patch failure'.($host ? " on {$host}" : ''), 'A patch run could not update or verify this device (run '.$rd->run_id.'). See Updates for the details.', $rd->device_id, $rd->tenant_id ?? null, $s['priority']);
    }

    private function open(string $key, string $subject, string $description, ?string $deviceId, ?string $tenantId, string $priority): Ticket
    {
        $existing = Ticket::query()->withoutGlobalScopes()
            ->where('source', 'event')->where('source_key', $key)->whereIn('status', Ticket::ACTIVE)
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))->orderByDesc('created_at')->first();
        if ($existing !== null) {
            $existing->increment('occurrences');
            $this->tickets->event($existing, 'occurrence', 'The same event happened again ('.($existing->occurrences).' times in total).', ['detail' => mb_substr($description, 0, 300)]);

            return $existing;
        }

        return $this->tickets->create([
            'subject' => $subject, 'description' => $description, 'type' => 'incident', 'priority' => $priority,
            'category' => 'Automatic', 'device_id' => $deviceId,
        ], null, 'event', $key, $tenantId);
    }

    private function host(?string $deviceId): ?string
    {
        return $deviceId ? Device::query()->withoutGlobalScopes()->whereKey($deviceId)->value('hostname') : null;
    }
}
