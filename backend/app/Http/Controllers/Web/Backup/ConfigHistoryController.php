<?php

namespace App\Http\Controllers\Web\Backup;

use App\Http\Controllers\Controller;
use App\Models\Backup\ConfigVersion;
use App\Models\User;
use App\Services\Backup\ConfigVersionService;
use App\Services\Security\ActionConfirmation;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use Throwable;

/** Configuration history: versions of policies, protection policies, application control, agent policies and integrations, a diff view and rollback. */
class ConfigHistoryController extends Controller
{
    public function __construct(private readonly ConfigVersionService $versions)
    {
    }

    public function index(Request $request): View
    {
        $user = $this->viewer($request);
        $type = (string) $request->query('type', '');
        $entity = (string) $request->query('entity', '');

        $entities = ConfigVersion::query()
            ->when(array_key_exists($type, ConfigVersionService::TYPES), fn ($q) => $q->where('entity_type', $type))
            ->orderByDesc('created_at')->orderByDesc('version')->limit(600)->get()
            ->groupBy(fn ($v) => $v->entity_id)
            ->map(fn ($g) => $g->first())->take(80);

        $selected = null;
        $history = collect();
        $diff = [];
        $from = null;
        $to = null;
        if ($entity !== '' && str_contains($entity, '|')) {
            [$t, $id] = explode('|', $entity, 2);
            $history = ConfigVersion::query()->where('entity_id', $id)->orderByDesc('version')->limit(100)->get();
            $selected = $history->first();
            $to = $history->firstWhere('version', (int) $request->query('to', $selected?->version)) ?? $selected;
            $from = $history->firstWhere('version', (int) $request->query('from', ($to?->version ?? 1) - 1));
            $diff = $from && $to ? $this->versions->diff((array) $from->snapshot, (array) $to->snapshot) : [];
        }

        return view('admin.backups.config-history', [
            'types' => ConfigVersionService::TYPES, 'type' => $type, 'entities' => $entities, 'entity' => $entity, 'history' => $history, 'selected' => $selected,
            'from' => $from, 'to' => $to, 'diff' => $diff, 'canRollback' => $user->hasPermission('config.history.rollback'),
        ]);
    }

    public function rollback(Request $request, string $id): RedirectResponse
    {
        $user = $this->viewer($request);
        abort_unless($user->hasPermission('config.history.rollback'), 403, 'Forbidden');
        $target = ConfigVersion::query()->findOrFail($id);
        if ($this->versions->isLockdownRestore($target)) {
            $request->validate(ActionConfirmation::rule());
            app(ActionConfirmation::class)->require($user, $request->input('confirm_password'), 'config.rollback.lockdown', $target->entity_type, (string) $target->entity_id);
        }
        try {
            $r = $this->versions->rollback($target, $user, $request->input('confirm_password'));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return back()->withErrors($e->errors());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['rollback' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);

            return back()->withErrors(['rollback' => 'The rollback could not be applied: '.$e->getMessage()]);
        }

        return redirect()->route('admin.config-history.index', ['entity' => $target->entity_type.'|'.$target->entity_id])->with('status', $r['message']);
    }

    private function viewer(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && (bool) $user->is_active && ($user->hasPermission('config.history.view') || $user->hasPermission('config.history.rollback')), 403, 'Forbidden');

        return $user;
    }
}
