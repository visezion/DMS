<?php

namespace App\Services\Helpdesk;

use Illuminate\Support\Str;

/** Renders knowledge base markdown safely: raw HTML is stripped and unsafe link schemes (javascript:, data:) are dropped. */
class KbRenderer
{
    public function render(string $markdown): string
    {
        return (string) Str::markdown($markdown, ['html_input' => 'strip', 'allow_unsafe_links' => false]);
    }

    public function slug(string $title, ?string $ignoreId = null): string
    {
        $base = Str::slug(mb_substr($title, 0, 120)) ?: 'article';
        $slug = $base;
        $i = 2;
        while (\App\Models\Helpdesk\KbArticle::query()->withoutGlobalScopes()->where('slug', $slug)->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))->exists()) {
            $slug = $base.'-'.$i++;
        }

        return $slug;
    }
}
