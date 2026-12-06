<?php

namespace App\Services\Relay;

use Illuminate\Support\Facades\DB;

/**
 * Durable replay store for signed requests. Unique (scope, sha256(nonce)); the scope is a device id (device requests, direct and
 * relayed share it) or "relay:<relay id>" (relay heartbeats). insertOrIgnore makes "first use" atomic on SQLite, MySQL and PostgreSQL
 * without relying on exceptions (which would abort a PostgreSQL transaction).
 */
class RequestNonceStore
{
    /** @return bool true when the nonce was new (and is now remembered until $expiresAt), false for a replay */
    public function remember(string $scope, string $nonce, \DateTimeInterface $expiresAt): bool
    {
        $hash = hash('sha256', $nonce);
        $this->purgeExpiredSometimes();

        // An expired entry for the same key must not block a (legitimately) new use after its retention ended.
        DB::table('request_nonces')->where('scope', $scope)->where('nonce_hash', $hash)->where('expires_at', '<=', now())->delete();

        return DB::table('request_nonces')->insertOrIgnore([
            'scope' => $scope,
            'nonce_hash' => $hash,
            'expires_at' => $expiresAt,
            'created_at' => now(),
        ]) === 1;
    }

    public function seen(string $scope, string $nonce): bool
    {
        return DB::table('request_nonces')
            ->where('scope', $scope)->where('nonce_hash', hash('sha256', $nonce))->where('expires_at', '>', now())->exists();
    }

    public function purgeExpired(): int
    {
        return DB::table('request_nonces')->where('expires_at', '<=', now())->delete();
    }

    private function purgeExpiredSometimes(): void
    {
        if (random_int(1, 200) === 1) {
            $this->purgeExpired();
        }
    }
}
