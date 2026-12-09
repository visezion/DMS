<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\Pki\PkiService;
use App\Services\Setup\SetupWizardService;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Contracts\View\View;
use InvalidArgumentException;
use RuntimeException;

/**
 * First-run setup wizard. Never an open installer: it answers 404 unless setup is incomplete and no foreign user exists,
 * and every step needs the one-time token printed by `php artisan dms:setup --web` (kept in the session after it was entered).
 */
class SetupWizardController extends Controller
{
    private const SESSION_KEY = 'setup_proof';

    public function __construct(private readonly SetupWizardService $wizard)
    {
    }

    public function entry(Request $request): View|RedirectResponse
    {
        $this->assertAvailable();
        if (! $this->unlocked($request)) {
            return view('setup.unlock');
        }

        return redirect()->route('setup.step', ['step' => $this->wizard->nextStep()]);
    }

    public function unlock(Request $request): RedirectResponse
    {
        $this->assertAvailable();
        $data = $request->validate(['token' => ['required', 'string', 'max:100']]);
        if (! $this->wizard->verifyToken($data['token'])) {
            return back()->withErrors(['token' => 'That setup token is not valid or has expired. Run "php artisan dms:setup --web" on the server for a new one.']);
        }
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, $this->wizard->sessionProof());

        return redirect()->route('setup.step', ['step' => $this->wizard->nextStep()]);
    }

    public function step(Request $request, string $step): View|RedirectResponse
    {
        if ($redirect = $this->guard($request)) {
            return $redirect;
        }
        if (! in_array($step, SetupWizardService::STEPS, true)) {
            abort(404);
        }
        if (! $this->wizard->canOpen($step)) {
            return redirect()->route('setup.step', ['step' => $this->wizard->nextStep()]);
        }

        $data = ['step' => $step, 'steps' => SetupWizardService::STEPS, 'progress' => $this->wizard->progress()];
        switch ($step) {
            case 'organization':
                $data['timezones'] = DateTimeZone::listIdentifiers();
                $data['guessTimezone'] = config('app.timezone', 'UTC');
                break;
            case 'admin':
                $data['admin'] = $this->wizard->wizardAdmin();
                $data['mfa'] = $this->wizard->pendingMfa();
                $data['recoveryCodes'] = $request->session()->pull('setup_recovery_codes');
                break;
            case 'urls':
                $data['urls'] = $this->wizard->urls();
                $data['suggested'] = $request->getSchemeAndHttpHost();
                break;
            case 'pki':
                $data['pkiMode'] = app(\App\Services\Settings\SettingsService::class)->get('pki.mode');
                break;
            case 'summary':
                $data['summary'] = $this->wizard->summary();
                break;
        }

        return view('setup.'.$step, $data);
    }

    public function saveOrganization(Request $request): RedirectResponse
    {
        if ($redirect = $this->guard($request)) {
            return $redirect;
        }
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'timezone' => ['required', 'string', 'max:64', 'timezone:all']]);

        return $this->attempt(fn () => $this->wizard->saveOrganization($data['name'], $data['timezone']), 'admin');
    }

    public function saveAdmin(Request $request): RedirectResponse
    {
        if ($redirect = $this->guard($request)) {
            return $redirect;
        }
        if (! $this->wizard->canOpen('admin')) {
            return redirect()->route('setup.step', ['step' => $this->wizard->nextStep()]);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:190'],
            'password' => ['required', 'string', 'max:200'],
            'password_confirmation' => ['required', 'string', 'max:200'],
        ]);

        return $this->attempt(fn () => $this->wizard->createAdmin($data['name'], $data['email'], $data['password'], $data['password_confirmation']), 'admin');
    }

    public function confirmMfa(Request $request): RedirectResponse
    {
        if ($redirect = $this->guard($request)) {
            return $redirect;
        }
        $data = $request->validate(['code' => ['required', 'string', 'regex:/^\s*\d{6}\s*$/']]);
        try {
            $codes = $this->wizard->confirmMfa($data['code']);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['code' => $e->getMessage()]);
        }
        $request->session()->put('setup_recovery_codes', $codes);

        return redirect()->route('setup.step', ['step' => 'admin']);
    }

    public function resetMfa(Request $request): RedirectResponse
    {
        if ($redirect = $this->guard($request)) {
            return $redirect;
        }

        return $this->attempt(function () {
            $admin = $this->wizard->wizardAdmin();
            if (! $admin) {
                throw new InvalidArgumentException('Create the administrator first.');
            }
            $this->wizard->beginMfa($admin);
        }, 'admin');
    }

    public function saveUrls(Request $request): RedirectResponse
    {
        if ($redirect = $this->guard($request)) {
            return $redirect;
        }
        if (! $this->wizard->canOpen('urls')) {
            return redirect()->route('setup.step', ['step' => $this->wizard->nextStep()]);
        }
        $data = $request->validate(['urls' => ['required', 'string', 'max:1500']]);

        return $this->attempt(fn () => $this->wizard->saveUrls($data['urls']), 'pki');
    }

    public function savePki(Request $request): RedirectResponse
    {
        if ($redirect = $this->guard($request)) {
            return $redirect;
        }
        if (! $this->wizard->canOpen('pki')) {
            return redirect()->route('setup.step', ['step' => $this->wizard->nextStep()]);
        }
        $data = $request->validate([
            'choice' => ['required', 'in:internal,imported,acme'],
            'ca_cert' => ['nullable', 'string', 'max:20000'],
            'ca_key' => ['nullable', 'string', 'max:20000'],
            'ca_passphrase' => ['nullable', 'string', 'max:200'],
            'ca_root' => ['nullable', 'string', 'max:20000'],
        ]);

        return $this->attempt(fn () => $this->wizard->savePki($data['choice'], $data), 'summary');
    }

    public function complete(Request $request): RedirectResponse
    {
        if ($redirect = $this->guard($request)) {
            return $redirect;
        }
        try {
            $this->wizard->complete();
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['setup' => $e->getMessage()]);
        }
        $request->session()->forget(self::SESSION_KEY);

        return redirect()->route('admin.login')->with('status', 'Setup is complete. Sign in with the administrator account you created.');
    }

    /** The public root certificate (no secret): for browsers, other tools and the agent installer. */
    public function rootCertificate(PkiService $pki): Response
    {
        $pem = $pki->rootPem();
        abort_if($pem === null, 404);

        return response($pem, 200, [
            'Content-Type' => 'application/x-pem-file',
            'Content-Disposition' => 'attachment; filename="dms-root-ca.pem"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    // ---------------------------------------------------------------- helpers

    private function assertAvailable(): void
    {
        abort_unless($this->wizard->isAvailable(), 404);
    }

    private function unlocked(Request $request): bool
    {
        return $this->wizard->sessionProofValid($request->session()->get(self::SESSION_KEY));
    }

    /** Null when the request may proceed, otherwise the redirect to the token form. */
    private function guard(Request $request): ?RedirectResponse
    {
        $this->assertAvailable();
        if (! $this->unlocked($request)) {
            $request->session()->forget(self::SESSION_KEY);

            return redirect()->route('setup.entry')->withErrors(['token' => 'Enter the setup token to continue.']);
        }

        return null;
    }

    private function attempt(callable $action, string $next): RedirectResponse
    {
        try {
            $action();
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withInput(request()->except(['password', 'password_confirmation', 'ca_key', 'ca_passphrase']))->withErrors(['setup' => $e->getMessage()]);
        }

        return redirect()->route('setup.step', ['step' => $this->wizard->nextStep()]);
    }
}
