<?php

namespace App\Services\Packages;

use Illuminate\Support\Facades\Http;

class WindowsStoreIconResolver
{
    public function resolveWindowsStoreIcon(string $name, ?string $slug = null): ?array
    {
        $queries = collect([$name, $slug])
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')
            ->map(function (string $v) {
                $normalized = preg_replace('/[^a-z0-9\s.+-]/i', ' ', $v) ?? $v;
                $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
                return trim((string) $normalized);
            })
            ->filter(fn ($v) => $v !== '')
            ->unique()
            ->values();

        if ($queries->isEmpty()) {
            return null;
        }

        $best = null;
        foreach ($queries as $query) {
            $searchUrl = 'https://apps.microsoft.com/search?query='.urlencode($query);
            // Without internet (or with a TLS-inspecting proxy) the icon is simply missing: one warning line instead of an
            // ERROR with a stack trace for every package (GUI test).
            try {
                $searchResponse = Http::timeout(12)->retry(1, 200, throw: false)->get($searchUrl);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Package icon lookup skipped: the Microsoft Store could not be reached.', ['reason' => mb_substr($e->getMessage(), 0, 200)]);

                return null;
            }
            if (! $searchResponse->successful()) {
                continue;
            }

            $html = (string) $searchResponse->body();
            preg_match_all('/detail\/([A-Z0-9]{12})/i', $html, $matches);
            $productIds = collect($matches[1] ?? [])->map(fn ($id) => strtoupper((string) $id))->unique()->take(6)->values();
            if ($productIds->isEmpty()) {
                continue;
            }

            foreach ($productIds as $productId) {
                $detailsUrl = 'https://storeedgefd.dsx.mp.microsoft.com/v9.0/products/'.$productId.'?market=US&locale=en-US&deviceFamily=Windows.Desktop';
                try {
                    $detailsResponse = Http::timeout(12)->retry(1, 200, throw: false)->get($detailsUrl);
                } catch (\Throwable) {
                    continue;
                }
                if (! $detailsResponse->successful()) {
                    continue;
                }

                $payload = $detailsResponse->json('Payload');
                if (! is_array($payload)) {
                    continue;
                }

                $title = trim((string) ($payload['Title'] ?? ''));
                $images = is_array($payload['Images'] ?? null) ? $payload['Images'] : [];
                $iconUrl = $this->pickWindowsStoreIconFromImages($images);
                if ($iconUrl === null) {
                    continue;
                }

                $score = $this->scoreWindowsStoreTitleMatch($title, $name, $slug);
                if ($best === null || $score > (int) ($best['score'] ?? 0)) {
                    $best = [
                        'score' => $score,
                        'icon_url' => $iconUrl,
                        'product_id' => $productId,
                        'title' => $title,
                    ];
                }
            }
        }

        if (! is_array($best)) {
            return null;
        }

        return [
            'icon_url' => (string) ($best['icon_url'] ?? ''),
            'product_id' => (string) ($best['product_id'] ?? ''),
            'title' => (string) ($best['title'] ?? ''),
        ];
    }

    private function pickWindowsStoreIconFromImages(array $images): ?string
    {
        $candidates = collect($images)
            ->filter(fn ($item) => is_array($item))
            ->map(function (array $item) {
                $url = trim((string) ($item['Url'] ?? ''));
                $type = strtolower(trim((string) ($item['ImageType'] ?? '')));
                $w = (int) ($item['Width'] ?? 0);
                $h = (int) ($item['Height'] ?? 0);
                $area = $w > 0 && $h > 0 ? $w * $h : 0;
                $priority = $type === 'logo' ? 3 : ($type === 'tile' ? 2 : ($type === 'icon' ? 1 : 0));
                return [
                    'url' => $url,
                    'priority' => $priority,
                    'area' => $area,
                ];
            })
            ->filter(fn ($item) => is_string($item['url']) && $item['url'] !== '' && str_starts_with($item['url'], 'http'));

        if ($candidates->isEmpty()) {
            return null;
        }

        $best = $candidates
            ->sortByDesc(fn ($item) => ($item['priority'] * 100000000) + (int) ($item['area'] ?? 0))
            ->first();

        return is_array($best) ? (string) ($best['url'] ?? '') : null;
    }

    private function scoreWindowsStoreTitleMatch(string $storeTitle, string $name, ?string $slug): int
    {
        $normalize = function (?string $value): string {
            $v = strtolower((string) ($value ?? ''));
            $v = preg_replace('/[^a-z0-9]+/', ' ', $v) ?? $v;
            $v = preg_replace('/\s+/', ' ', $v) ?? $v;
            return trim((string) $v);
        };

        $title = $normalize($storeTitle);
        $nameNorm = $normalize($name);
        $slugNorm = $normalize((string) ($slug ?? ''));
        $score = 0;

        if ($title !== '' && $nameNorm !== '') {
            if ($title === $nameNorm) {
                $score += 100;
            }
            if (str_contains($title, $nameNorm) || str_contains($nameNorm, $title)) {
                $score += 60;
            }
        }
        if ($title !== '' && $slugNorm !== '') {
            if (str_contains($title, $slugNorm) || str_contains($slugNorm, $title)) {
                $score += 35;
            }
        }

        $nameTokens = collect(explode(' ', $nameNorm))->filter(fn ($t) => $t !== '');
        foreach ($nameTokens as $token) {
            if (str_contains($title, (string) $token)) {
                $score += 8;
            }
        }

        return $score;
    }
}
