<?php

namespace App\Http\Controllers\Web\Identity;

use App\Http\Controllers\Controller;
use App\Models\Identity\DirectoryAdAccount;
use App\Services\AuditLogger;
use App\Services\Identity\Lifecycle\AdAccountLifecycleService;
use App\Services\Identity\Lifecycle\LifecycleSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Windows sign-in > Account lifecycle: what DMS does in Samba AD when a person changes in OpenLDAP, the last run and the accounts. */
class AccountLifecycleController extends Controller
{
    public function __construct(
        private readonly LifecycleSettings $settings,
        private readonly AdAccountLifecycleService $lifecycle,
        private readonly AuditLogger $audit,
    ) {
    }

    public function index(Request $request): View
    {
        $state = in_array($request->query('state'), DirectoryAdAccount::STATES, true) ? \App\Support\QueryText::get($request, 'state') : null;
        $filter = $request->query('filter') === 'problems' ? 'problems' : null;
        $accounts = DirectoryAdAccount::query()->with('user:id,username,display_name,state')
            ->when($state, fn ($q) => $q->where('state', $state))
            ->when($filter === 'problems', fn ($q) => $q->where(fn ($w) => $w->whereNotNull('last_error')->orWhereNotNull('orphan_since')))
            ->orderBy('sam_account_name')->paginate(50)->withQueryString();

        return view('admin.identity.logon.lifecycle', [
            's' => $this->settings->all(),
            'last' => $this->lifecycle->lastReport(),
            'preview' => $this->lifecycle->lastReport(true),
            'accounts' => $accounts,
            'counts' => DirectoryAdAccount::query()->selectRaw('state, count(*) as n')->groupBy('state')->pluck('n', 'state')->all(),
            'state' => $state,
            'filter' => $filter,
            'canManage' => $request->user()->hasPermission('identity.logon.manage'),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $values = $this->settings->validate($request->except(['_token']));
        $diff = $this->settings->set($values);
        if ($diff['after'] !== []) {
            $this->audit->log('identity.lifecycle.settings.updated', 'identity_lifecycle', 'identity.lifecycle', $diff['before'], $diff['after'], $request->user()->id);
        }

        return back()->with('status', $diff['after'] === [] ? 'Nothing changed.' : 'Account lifecycle settings saved.');
    }

    public function preview(Request $request): RedirectResponse
    {
        $report = $this->lifecycle->run(preview: true, actor: $request->user()->id);

        return back()->with('status', $report['aborted'] === null ? 'Preview ready: nothing was changed in AD.' : 'The preview stopped: '.$report['aborted']);
    }

    public function run(Request $request): RedirectResponse
    {
        $force = $request->boolean('force');
        if ($force && trim((string) $request->input('confirm')) !== 'DISABLE') {
            return back()->withErrors(['confirm' => 'Type DISABLE to run past the safety limit.']);
        }
        if ($this->settings->all()['mode'] !== 'enforce') {
            return back()->withErrors(['mode' => 'Turn on "Make the changes" first. In the current mode a run only previews.']);
        }
        $report = $this->lifecycle->run(force: $force, actor: $request->user()->id);
        if ($report['aborted'] !== null) {
            return back()->withErrors(['run' => $report['aborted']]);
        }
        $done = $report['done'];

        $roles = $done['placed'] + $done['group_added'] + $done['group_removed'] > 0
            ? ' Role rules: '.$done['placed'].' moved, '.$done['group_added'].' added to groups, '.$done['group_removed'].' removed from groups.'
            : '';

        return back()->with('status', 'Done: '.$done['disabled'].' disabled, '.$done['enabled'].' enabled, '.$done['deleted'].' deleted, '.$done['failed'].' failed.'.$roles
            .($report['placement_aborted'] !== null ? ' '.$report['placement_aborted'] : ''));
    }
}
