<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\Setup\GettingStartedGuide;
use App\Support\Navigation\NavContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Getting started: the setup checklist (GettingStartedGuide) as a page, the "go to this step" hop that remembers where the admin
 * came from, skipping steps, hiding the Overview banner and confirming production readiness. Every change is audited.
 */
class GettingStartedController extends Controller
{
    /** Session key: the step the admin went to from this page; the layout shows a "Back to Getting started" bar while it is set. */
    public const RETURN_KEY = 'getting_started.step';

    public function __construct(private readonly GettingStartedGuide $guide)
    {
    }

    public function index(Request $request): View
    {
        $request->session()->forget(self::RETURN_KEY);
        $nav = NavContext::forRequest();
        $user = $request->user();

        return view('admin.getting-started', $this->guide->build($user, $nav) + [
            'canManage' => GettingStartedGuide::canManage($nav),
            'bannerHidden' => $this->guide->bannerHidden($user),
        ]);
    }

    /** Opens the page of a step and remembers the step, so every page can offer the way back. */
    public function go(Request $request, string $step): RedirectResponse
    {
        $found = $this->guide->step($request->user(), NavContext::forRequest(), $step);
        if ($found === null || $found['target'] === null) {
            return redirect()->route('admin.getting-started');
        }
        $request->session()->put(self::RETURN_KEY, [
            'key' => $found['key'],
            'title' => $found['title'],
            'path' => trim((string) parse_url((string) $found['target'], PHP_URL_PATH), '/'),
        ]);

        return redirect()->to($found['target']);
    }

    public function skip(Request $request, AuditLogger $audit, string $step): RedirectResponse
    {
        return $this->setSkipped($request, $audit, $step, true);
    }

    public function unskip(Request $request, AuditLogger $audit, string $step): RedirectResponse
    {
        return $this->setSkipped($request, $audit, $step, false);
    }

    public function banner(Request $request): RedirectResponse
    {
        $data = $request->validate(['hidden' => ['required', 'boolean']]);
        $hidden = (bool) $data['hidden'];
        $this->guide->setBannerHidden($request->user(), $hidden);

        $back = $request->input('from') === 'dashboard' ? redirect()->route('admin.dashboard') : redirect()->route('admin.getting-started');

        return $back->with('status', $hidden
            ? 'The setup banner is hidden. Getting started stays in the menu under Overview.'
            : 'The setup banner shows on the Overview page again.');
    }

    public function production(Request $request, AuditLogger $audit): RedirectResponse
    {
        $data = $request->validate(['ready' => ['required', 'boolean']]);
        $user = $request->user();
        $before = $this->guide->confirmation();

        if ((bool) $data['ready']) {
            $state = $this->guide->build($user, NavContext::forRequest());
            if ($state['readiness']['missing'] !== []) {
                return redirect()->route('admin.getting-started')->withErrors([
                    'ready' => 'Finish every required step first. This page lists what is still missing.',
                ]);
            }
            $this->guide->confirm($user);
            $audit->log('setup.production_ready.confirmed', 'setup', 'getting-started', $before, $this->guide->confirmation(), $user->id);

            return redirect()->route('admin.getting-started')->with('status', 'Marked as ready for production.');
        }

        $this->guide->withdraw($user);
        $audit->log('setup.production_ready.withdrawn', 'setup', 'getting-started', $before, null, $user->id);

        return redirect()->route('admin.getting-started')->with('status', 'No longer marked as ready for production.');
    }

    /** Closes the "Back to Getting started" bar without going back. */
    public function leave(Request $request): RedirectResponse
    {
        $request->session()->forget(self::RETURN_KEY);

        return redirect()->back();
    }

    private function setSkipped(Request $request, AuditLogger $audit, string $step, bool $skip): RedirectResponse
    {
        if (! in_array($step, GettingStartedGuide::stepKeys(), true)) {
            abort(404);
        }
        $before = $this->guide->skipped();
        $this->guide->setSkipped($step, $skip, $request->user()?->id);
        $audit->log($skip ? 'setup.step.skipped' : 'setup.step.unskipped', 'setup', $step, ['skipped' => $before], ['skipped' => $this->guide->skipped()], $request->user()?->id);

        return redirect()->route('admin.getting-started')->with('status', $skip
            ? 'Step skipped. It stays in the list, and you can undo this at any time.'
            : 'The step is back in the list.');
    }
}
