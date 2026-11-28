<?php

namespace App\Support\Protection;

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Str;

/**
 * Server-side memory of a pending review ("you are about to thaw 24 devices").
 *
 * The review page is a normal GET page addressed by a one-time token. The token points at what was resolved when the
 * operator pressed the action button (operation, exact device ids, initial parameters); the confirm POST carries only
 * the token plus the edited parameters. So the confirmed device list cannot be altered between review and confirm, a
 * second submit of the same page finds the token gone, and a thousand device ids never travel through hidden fields.
 */
final class ReviewStore
{
    private const KEY = 'protection.reviews';
    private const TTL_SECONDS = 1800;
    private const MAX_ENTRIES = 8;

    /**
     * @param  array<string,mixed>  $payload  op, device_ids, description, sample, kind, return_to, values
     */
    public static function put(Session $session, int $userId, array $payload): string
    {
        $reviews = self::fresh((array) $session->get(self::KEY, []));
        $token = Str::random(40);
        $reviews[$token] = ['user_id' => $userId, 'created' => time(), 'payload' => $payload];

        if (count($reviews) > self::MAX_ENTRIES) {
            $reviews = array_slice($reviews, -self::MAX_ENTRIES, null, true);
        }
        $session->put(self::KEY, $reviews);

        return $token;
    }

    /**
     * @return array<string,mixed>|null null when the token is unknown, expired or belongs to someone else
     */
    public static function get(Session $session, int $userId, string $token): ?array
    {
        $reviews = self::fresh((array) $session->get(self::KEY, []));
        $entry = $reviews[$token] ?? null;

        if (! is_array($entry) || (int) ($entry['user_id'] ?? 0) !== $userId || ! is_array($entry['payload'] ?? null)) {
            return null;
        }

        return $entry['payload'];
    }

    public static function forget(Session $session, string $token): void
    {
        $reviews = (array) $session->get(self::KEY, []);
        unset($reviews[$token]);
        $session->put(self::KEY, $reviews);
    }

    /**
     * @param  array<string,mixed>  $reviews
     * @return array<string,mixed>
     */
    private static function fresh(array $reviews): array
    {
        $cutoff = time() - self::TTL_SECONDS;

        return array_filter($reviews, fn ($entry) => is_array($entry) && (int) ($entry['created'] ?? 0) >= $cutoff);
    }
}
