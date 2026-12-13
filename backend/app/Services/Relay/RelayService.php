<?php

namespace App\Services\Relay;

use App\Models\Device;
use App\Models\Relay;
use App\Models\RelayEnrolmentToken;
use App\Services\AuditLogger;
use App\Support\Tenancy;
use App\Support\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/** Relay registry: records, one-time enrolment tokens, enrolment, status from heartbeats, revocation. Everything is audited. */
class RelayService
{
    public function __construct(private readonly AuditLogger $audit)
    {
    }

    /** @param array{relay_id:string,name:string,site?:?string,url?:?string,notes?:?string,client_cert_serial?:?string,client_cert_fingerprint?:?string} $data */
    public function create(array $data, ?int $actorId): Relay
    {
        $relay = Relay::query()->create([
            'id' => (string) Str::orderedUuid(),
            'relay_id' => trim($data['relay_id']),
            'name' => trim($data['name']),
            'site' => $this->nullable($data['site'] ?? null),
            'url' => $this->nullable($data['url'] ?? null),
            'notes' => $this->nullable($data['notes'] ?? null),
            'client_cert_serial' => $this->normaliseSerial($data['client_cert_serial'] ?? null),
            'client_cert_fingerprint' => $this->normaliseFingerprint($data['client_cert_fingerprint'] ?? null),
            'status' => Relay::STATUS_PENDING,
            'created_by' => $actorId,
        ]);
        $this->audit->log('relay.create', 'relay', $relay->id, null, ['relay_id' => $relay->relay_id, 'name' => $relay->name, 'site' => $relay->site], $actorId);
        $this->forgetActiveFlag((string) $relay->tenant_id);

        return $relay;
    }

    /** @return array{token:string,expires_at:\Illuminate\Support\Carbon} the plain token is returned once and never stored */
    public function createToken(Relay $relay, ?int $actorId): array
    {
        if ($relay->status === Relay::STATUS_REVOKED) {
            throw new \DomainException('A revoked relay cannot be enrolled again. Register a new relay.');
        }

        // A new token replaces any open one.
        RelayEnrolmentToken::query()->where('relay_uuid', $relay->id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);

        $plain = 'dmsr_'.Str::random(40);
        $expires = now()->addHours((int) config('relay.enrolment_token_ttl_hours', 24));
        RelayEnrolmentToken::query()->create([
            'id' => (string) Str::orderedUuid(),
            'relay_uuid' => $relay->id,
            'token_hash' => hash('sha256', $plain),
            'expires_at' => $expires,
            'created_by' => $actorId,
        ]);
        $this->audit->log('relay.token.create', 'relay', $relay->id, null, ['relay_id' => $relay->relay_id, 'expires_at' => $expires->toIso8601String()], $actorId);

        return ['token' => $plain, 'expires_at' => $expires];
    }

    /**
     * POST /relay/enroll. Every refusal looks the same to the caller (no oracle for token or relay-id guessing); the reason is audited
     * once the organisation is known.
     *
     * @return array{ok:bool,reason:string,relay:?Relay}
     */
    public function enroll(string $relayId, string $publicKeyBase64, string $token, ?string $version, ?string $ip): array
    {
        $key = base64_decode($publicKeyBase64, true);
        if (! is_string($key) || strlen($key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return ['ok' => false, 'reason' => 'invalid_public_key', 'relay' => null];
        }

        /** @var RelayEnrolmentToken|null $row */
        $row = Tenancy::runAsPlatform(fn () => RelayEnrolmentToken::query()->where('token_hash', hash('sha256', $token))->first());
        if (! $row) {
            Tenancy::runAsPlatform(fn () => $this->audit->log('relay.enrol.refused', 'relay', $relayId, null, ['reason' => 'unknown_token', 'ip' => $ip]));

            return ['ok' => false, 'reason' => 'unknown_token', 'relay' => null];
        }

        return Tenancy::runForTenant((string) $row->tenant_id, function () use ($row, $relayId, $publicKeyBase64, $version, $ip): array {
            $relay = Relay::query()->find($row->relay_uuid);
            $reason = match (true) {
                $relay === null => 'relay_missing',
                $relay->status === Relay::STATUS_REVOKED => 'relay_revoked',
                ! hash_equals((string) $relay->relay_id, $relayId) => 'relay_id_mismatch',
                $row->used_at !== null => 'token_used',
                $row->revoked_at !== null => 'token_revoked',
                ! $row->expires_at->isFuture() => 'token_expired',
                default => null,
            };
            // The single-use guarantee is the conditional update: of two concurrent enrolments only one changes a row.
            if ($reason === null && RelayEnrolmentToken::query()->whereKey($row->id)->whereNull('used_at')->whereNull('revoked_at')->where('expires_at', '>', now())->update(['used_at' => now()]) !== 1) {
                $reason = 'token_used';
            }
            if ($reason !== null) {
                $this->audit->log('relay.enrol.refused', 'relay', $relay?->id ?? $relayId, null, ['reason' => $reason, 'relay_id' => $relayId, 'ip' => $ip]);

                return ['ok' => false, 'reason' => $reason, 'relay' => null];
            }

            $rekey = $relay->public_key_base64 !== null && $relay->public_key_base64 !== $publicKeyBase64;
            $relay->forceFill([
                'public_key_base64' => $publicKeyBase64,
                'status' => Relay::STATUS_ACTIVE,
                'enrolled_at' => now(),
                'disabled_at' => null,
                'version' => $version !== null ? Str::limit($version, 60, '') : $relay->version,
                'last_ip' => $ip,
            ])->save();
            $this->audit->log('relay.enrol', 'relay', $relay->id, null, ['relay_id' => $relay->relay_id, 'rekey' => $rekey, 'version' => $version, 'ip' => $ip]);
            $this->forgetActiveFlag((string) $relay->tenant_id);

            return ['ok' => true, 'reason' => 'enrolled', 'relay' => $relay];
        });
    }

    public function revokeToken(Relay $relay, ?int $actorId): void
    {
        $n = RelayEnrolmentToken::query()->where('relay_uuid', $relay->id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $this->audit->log('relay.token.revoke', 'relay', $relay->id, null, ['relay_id' => $relay->relay_id, 'tokens' => $n], $actorId);
    }

    public function disable(Relay $relay, ?int $actorId): void
    {
        if ($relay->status === Relay::STATUS_ACTIVE) {
            $relay->forceFill(['status' => Relay::STATUS_DISABLED, 'disabled_at' => now()])->save();
            $this->audit->log('relay.disable', 'relay', $relay->id, ['status' => 'active'], ['status' => 'disabled', 'relay_id' => $relay->relay_id], $actorId);
            $this->forgetActiveFlag((string) $relay->tenant_id);
        }
    }

    public function enable(Relay $relay, ?int $actorId): void
    {
        if ($relay->status === Relay::STATUS_DISABLED && $relay->public_key_base64) {
            $relay->forceFill(['status' => Relay::STATUS_ACTIVE, 'disabled_at' => null])->save();
            $this->audit->log('relay.enable', 'relay', $relay->id, ['status' => 'disabled'], ['status' => 'active', 'relay_id' => $relay->relay_id], $actorId);
            $this->forgetActiveFlag((string) $relay->tenant_id);
        }
    }

    /** Permanent. Its attestations and heartbeats stop being accepted immediately; open tokens die with it. */
    public function revoke(Relay $relay, ?int $actorId, ?string $reason = null): void
    {
        if ($relay->status === Relay::STATUS_REVOKED) {
            return;
        }
        $before = $relay->status;
        $relay->forceFill(['status' => Relay::STATUS_REVOKED, 'revoked_at' => now(), 'revoked_reason' => $reason ? Str::limit($reason, 250, '') : null])->save();
        RelayEnrolmentToken::query()->where('relay_uuid', $relay->id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $this->audit->log('relay.revoke', 'relay', $relay->id, ['status' => $before], ['status' => 'revoked', 'relay_id' => $relay->relay_id, 'reason' => $reason], $actorId);
        $this->forgetActiveFlag((string) $relay->tenant_id);
    }

    /** Deletes a REVOKED relay and its enrolment tokens; the audit entry keeps who, when and which relay id. */
    public function remove(Relay $relay, ?int $actorId): void
    {
        if ($relay->status !== Relay::STATUS_REVOKED) {
            throw new \DomainException('Only a revoked relay can be removed.');
        }
        RelayEnrolmentToken::query()->where('relay_uuid', $relay->id)->delete();
        $this->audit->log('relay.remove', 'relay', $relay->id, ['status' => 'revoked', 'relay_id' => $relay->relay_id, 'name' => $relay->name], null, $actorId);
        $relay->delete();
        $this->forgetActiveFlag((string) $relay->tenant_id);
    }

    /** @param array<string,mixed> $status the body of a (verified) relay heartbeat */
    public function recordHeartbeat(Relay $relay, array $status, ?string $ip): void
    {
        $queue = is_array($status['queue'] ?? null) ? $status['queue'] : [];
        $content = is_array($status['content_cache'] ?? null) ? $status['content_cache'] : [];
        $envelopes = is_array($status['envelope_cache'] ?? null) ? $status['envelope_cache'] : [];
        $int = fn (mixed $v): ?int => is_numeric($v) ? max(0, (int) $v) : null;
        $previousRejected = (int) ($relay->queue_rejected ?? 0);

        $relay->forceFill([
            'last_seen_at' => now(),
            'last_ip' => $ip,
            'version' => isset($status['version']) ? Str::limit((string) $status['version'], 60, '') : $relay->version,
            'mode' => isset($status['mode']) ? Str::limit((string) $status['mode'], 30, '') : $relay->mode,
            'uptime_seconds' => $int($status['uptime_seconds'] ?? null),
            'upstream_online' => isset($status['upstream_online']) ? (bool) $status['upstream_online'] : null,
            'queue_pending' => $int($queue['pending'] ?? null),
            'queue_pending_bytes' => $int($queue['pending_bytes'] ?? null),
            'queue_rejected' => $int($queue['rejected'] ?? null),
            'queue_dropped' => $int($queue['dropped'] ?? null),
            'oldest_pending_received_at' => $int($queue['oldest_pending_received_at'] ?? null),
            'cache_bytes' => $int($content['bytes'] ?? null),
            'cache_max_bytes' => $int($content['max_bytes'] ?? null),
            'envelope_count' => $int($envelopes['count'] ?? null),
            'last_status' => array_intersect_key($status, array_flip(['relay_id', 'version', 'mode', 'uptime_seconds', 'upstream_online', 'queue', 'envelope_cache', 'content_cache'])),
        ])->save();

        // Rejected items mean the server refused something the relay holds (clock skew, forged item, revoked key): one audit line per increase.
        $rejected = (int) ($relay->queue_rejected ?? 0);
        if ($rejected > $previousRejected) {
            $this->audit->log('relay.queue.rejected', 'relay', $relay->id, ['rejected' => $previousRejected], ['rejected' => $rejected, 'relay_id' => $relay->relay_id]);
        }
    }

    /** True when a device request in the current organisation may be relayed (cached; used to decide whether direct nonces are made durable too). */
    public function organisationUsesRelays(): bool
    {
        $tenant = app(TenantContext::class)->tenantId() ?? 'none';

        return (bool) Cache::remember(self::activeFlagKey($tenant), 60, fn (): bool => Relay::query()->whereIn('status', [Relay::STATUS_ACTIVE, Relay::STATUS_DISABLED])->exists());
    }

    /** @return list<array{id:string,url:?string,site:?string}> active relays of the device's organisation (its site first); cached per organisation for a minute */
    public function bootstrapList(Device $device): array
    {
        $tenant = app(TenantContext::class)->tenantId() ?? 'none';
        $all = Cache::remember(self::listKey($tenant), 60, fn (): array => Relay::query()->where('status', Relay::STATUS_ACTIVE)->whereNotNull('url')->orderBy('name')->limit(50)
            ->get()->map(fn (Relay $r): array => ['id' => $r->relay_id, 'url' => $r->url, 'site' => $r->site])->values()->all());

        $site = $this->deviceSite($device);
        if ($site !== null) {
            $same = array_values(array_filter($all, fn (array $r): bool => $r['site'] !== null && strcasecmp($r['site'], $site) === 0));
            $all = array_merge($same, array_values(array_filter($all, fn (array $r): bool => ! in_array($r, $same, true))));
        }

        return array_slice($all, 0, 10);
    }

    private function deviceSite(Device $device): ?string
    {
        $tags = is_array($device->tags) ? $device->tags : [];
        $site = $tags['site'] ?? null;

        return is_string($site) && trim($site) !== '' ? trim($site) : null;
    }

    public function forgetActiveFlag(string $tenantId): void
    {
        Cache::forget(self::activeFlagKey($tenantId));
        Cache::forget(self::listKey($tenantId));
    }

    private static function listKey(string $tenantId): string
    {
        return 'relay:bootstrap-list:'.$tenantId;
    }

    private static function activeFlagKey(string $tenantId): string
    {
        return 'relay:org-uses-relays:'.$tenantId;
    }

    private function nullable(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }

    public function normaliseSerial(?string $value): ?string
    {
        $value = $value === null ? '' : ltrim(strtolower(str_replace(':', '', trim($value))), '0');

        return $value === '' ? null : $value;
    }

    public function normaliseFingerprint(?string $value): ?string
    {
        $value = $value === null ? '' : strtolower(str_replace(':', '', trim($value)));

        return $value === '' ? null : $value;
    }
}
