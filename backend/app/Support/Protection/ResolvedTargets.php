<?php

namespace App\Support\Protection;

/**
 * The devices an operator selected, resolved to ids at review time. What the operator confirms is exactly this list.
 */
final class ResolvedTargets
{
    /**
     * @param  list<string>  $ids  device ids (unique, at most ProtectionCommandService::MAX_TARGETS)
     * @param  string  $description  one line for the review page ("Group: Lab 1", "3 selected devices", ...)
     * @param  list<array{id:string,hostname:?string}>  $sample  the first few devices, for the review page
     * @param  string  $kind  devices | filter | all
     * @param  array<string,mixed>  $filters  the sanitised device filters (kind filter / all)
     * @param  string|null  $groupId  set when the selection is exactly "every member of this group": such requests are submitted
     *                                with the group as target (`groupIds`), after checking the membership did not change since the review
     */
    public function __construct(
        public readonly array $ids,
        public readonly string $description,
        public readonly array $sample,
        public readonly string $kind,
        public readonly array $filters = [],
        public readonly ?string $groupId = null,
    ) {
    }

    public function count(): int
    {
        return count($this->ids);
    }
}
