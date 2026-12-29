<?php

namespace App\Support\Protection;

use App\Services\Protection\ProtectionActionCatalog;

/**
 * One thing an operator can ask for in the Workstation Protection pages ("Thaw now", "Restart", "Deploy engine").
 * An operation maps to exactly one service action; the permission, the reason requirement and the approval rule come
 * from ProtectionActionCatalog, never from this class.
 */
final class UiOperation
{
    /**
     * @param  string  $key  stable identifier used in forms (`thaw_now`)
     * @param  string|null  $group  picker group (see UiOperations::GROUPS); null = launched from its own page only
     * @param  bool  $review  true = needs the review/confirmation step before anything is created
     * @param  string  $tone  neutral | caution | danger (drives the button colour)
     * @param  string|null  $unsupported  reason the current engine build cannot do this; the operation is shown disabled and never submitted
     * @param  string|null  $fields  review-page partial that renders the operation's own inputs
     * @param  list<string>  $restartChoices  allowed `restart_when` values when the operation can restart the device
     * @param  string|null  $provider  the protection provider the operation is for (`uwf`): PCs that provider cannot serve are skipped
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $action,
        public readonly ?string $group,
        public readonly bool $review,
        public readonly string $summary,
        public readonly ?string $warning = null,
        public readonly string $tone = 'neutral',
        public readonly ?string $unsupported = null,
        public readonly ?string $fields = null,
        public readonly array $restartChoices = [],
        public readonly ?string $provider = null,
    ) {
    }

    public function supported(): bool
    {
        return $this->unsupported === null;
    }

    public function permission(): string
    {
        return ProtectionActionCatalog::permission($this->action);
    }

    /**
     * "Reason required" comes from the catalog, so the UI can never be laxer than the service.
     */
    public function reasonRequired(): bool
    {
        return (bool) ProtectionActionCatalog::definition($this->action)['reason_required'];
    }

    public function alwaysNeedsApproval(): bool
    {
        return (bool) ProtectionActionCatalog::definition($this->action)['always_approval'];
    }

    public function canRestart(): bool
    {
        return $this->restartChoices !== [];
    }
}
