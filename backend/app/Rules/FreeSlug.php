<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Model;

/**
 * A slug that is well formed and not used yet by another row of the model in this organisation (the model's tenant scope
 * applies). Without it a duplicate slug reached the database's unique index and the page showed the SQL error (GUI test,
 * 2026-12-08). An existing slug that is left unchanged is accepted as it is.
 */
final class FreeSlug implements ValidationRule
{
    public const PATTERN = '/^[a-z0-9]+(?:[._-][a-z0-9]+)*$/';

    /** @param  class-string<Model>  $model */
    public function __construct(private readonly string $model, private readonly ?string $ignoreId = null)
    {
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $slug = (string) $value;
        $current = $this->ignoreId !== null ? $this->model::query()->whereKey($this->ignoreId)->value('slug') : null;
        if ($current === $slug) {
            return;
        }
        if (preg_match(self::PATTERN, $slug) !== 1) {
            $fail('The slug may only contain lower-case letters, digits and - _ . between them, for example lab-browser-2.');

            return;
        }
        $taken = $this->model::query()->where('slug', $slug)
            ->when($this->ignoreId !== null, fn ($q) => $q->whereKeyNot($this->ignoreId))
            ->exists();
        if ($taken) {
            $fail('The slug "'.$slug.'" is already used. Choose another one.');
        }
    }
}
