<?php

namespace App\Support\Protection;

use App\Models\User;
use App\Services\Protection\ProtectionActionCatalog;
use Illuminate\Http\Request;

/**
 * Request-scoped permission checks for the Workstation Protection pages.
 *
 * It answers exactly what the `permission:` route middleware answers (inactive users never pass, the
 * super-admin role holds everything), so the buttons a page shows always match what the routes allow.
 * Results are memoised per request: a page asks for the same handful of slugs many times.
 */
final class ProtectionAccess
{
    /** @var array<string,bool> */
    private array $memo = [];

    public function __construct(private readonly ?User $user)
    {
    }

    public static function for(Request $request): self
    {
        $existing = $request->attributes->get('protection.access');
        if ($existing instanceof self) {
            return $existing;
        }

        $access = new self($request->user() instanceof User ? $request->user() : null);
        $request->attributes->set('protection.access', $access);

        return $access;
    }

    public function user(): ?User
    {
        return $this->user;
    }

    public function can(string $permission): bool
    {
        if ($this->user === null) {
            return false;
        }

        return $this->memo[$permission] ??= (bool) $this->user->is_active && $this->user->hasPermission($permission);
    }

    public function canAction(string $action): bool
    {
        return ProtectionActionCatalog::exists($action) && $this->can(ProtectionActionCatalog::permission($action));
    }

    public function view(): bool
    {
        return $this->can(ProtectionActionCatalog::PERM_VIEW);
    }

    public function operate(): bool
    {
        return $this->can(ProtectionActionCatalog::PERM_OPERATE);
    }

    public function manage(): bool
    {
        return $this->can(ProtectionActionCatalog::PERM_MANAGE);
    }

    public function recovery(): bool
    {
        return $this->can(ProtectionActionCatalog::PERM_RECOVERY);
    }

    public function releases(): bool
    {
        return $this->can(ProtectionActionCatalog::PERM_RELEASES);
    }

    /**
     * Flags for the views (`$can['manage']`, ...), plus the existing admin pages the protection pages link to.
     *
     * @return array<string,bool>
     */
    public function flags(): array
    {
        return [
            'view' => $this->view(),
            'operate' => $this->operate(),
            'manage' => $this->manage(),
            'recovery' => $this->recovery(),
            'releases' => $this->releases(),
            'policies_read' => $this->can('policies.read'),
            'groups_read' => $this->can('groups.read'),
            'devices_read' => $this->can('devices.read'),
            'jobs_read' => $this->can('jobs.read'),
        ];
    }
}
