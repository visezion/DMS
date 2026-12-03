<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\PkiCertificate;
use App\Services\AuditLogger;
use App\Services\Pki\PkiService;
use App\Services\Pki\SanList;
use App\Services\Settings\SettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use InvalidArgumentException;
use RuntimeException;

/**
 * Settings > Certificates & trust. Routes (routes/setup.php) are behind auth + platform.admin; every change asks for the
 * operator's password again and is audited.
 */
class CertificatesController extends Controller
{
    public function __construct(
        private readonly PkiService $pki,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
    ) {
    }

    public function index(): View
    {
        return view('admin.certificates', [
            'status' => $this->pki->status(),
            'mtls' => (string) $this->settings->get('agent_transport.mtls', 'off'),
            'hosts' => (string) $this->settings->get('server.cert_hosts', ''),
            'publicUrls' => (string) $this->settings->get('server.public_urls', ''),
            'deployDir' => $this->pki->deployDirectory(),
            'recentDevices' => PkiCertificate::query()->where('kind', 'device')->latest('created_at')->limit(10)->get(),
        ]);
    }

    public function downloadRoot(): Response|RedirectResponse
    {
        $pem = $this->pki->rootPem();
        if ($pem === null) {
            // A bare 404 here looked like a broken page; explain what is missing instead.
            return redirect()->route('admin.settings.certificates.index')
                ->withErrors(['pki' => 'No certificate authority exists yet, so there is no root certificate to download. Create it first (setup wizard, or php artisan dms:pki init).']);
        }
        $this->audit->log('pki.root.downloaded', 'pki', 'root', null, null, auth()->id());

        return response($pem, 200, [
            'Content-Type' => 'application/x-pem-file',
            'Content-Disposition' => 'attachment; filename="dms-root-ca.pem"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function renew(Request $request): RedirectResponse
    {
        return $this->confirmed($request, 'pki.server.renewed', function () use ($request) {
            if ($this->pki->serverCertificate() === null) {
                $hosts = $request->validate(['hosts' => ['required', 'string', 'max:1500']])['hosts'];
                $cert = $this->pki->issueServerCertificate($hosts);
            } else {
                $hosts = trim((string) $request->input('hosts', ''));
                $cert = $this->pki->issueServerCertificate($hosts !== '' ? $hosts : (array) $this->pki->serverCertificate()->sans);
            }

            return ['message' => 'Server certificate issued (valid until '.$cert->not_after->toDateString().'). Reload the reverse proxy to use it.', 'after' => ['serial' => $cert->serial, 'hosts' => $cert->sans]];
        });
    }

    public function rotateIssuing(Request $request): RedirectResponse
    {
        return $this->confirmed($request, 'pki.issuing.rotated', function () {
            $new = $this->pki->rotateIssuingCa();
            $server = $this->pki->serverCertificate();
            if ($server) {
                $this->pki->issueServerCertificate((array) $server->sans); // re-issue under the new issuing CA
            }

            return ['message' => 'New issuing CA created and the server certificate re-issued. Agents need no change (they trust the root).', 'after' => ['serial' => $new->serial]];
        });
    }

    public function updateMtls(Request $request): RedirectResponse
    {
        $request->validate(['mtls' => ['required', 'in:off,optional,required']]);

        return $this->confirmed($request, 'pki.mtls.changed', function () use ($request) {
            $before = (string) $this->settings->get('agent_transport.mtls', 'off');
            $mode = (string) $request->input('mtls');
            if ($mode !== 'off' && ! $this->pki->isInitialised()) {
                throw new InvalidArgumentException('Mutual TLS needs the internal certificate authority.');
            }
            if ($mode === 'required' && $this->pki->status()['device_certificates'] === 0) {
                throw new InvalidArgumentException('No device has a client certificate yet; "required" would lock every agent out. Use "optional" first.');
            }
            $this->settings->set('agent_transport.mtls', $mode, auth()->id());

            return ['message' => 'Mutual TLS mode is now "'.$mode.'".', 'before' => ['mtls' => $before], 'after' => ['mtls' => $mode]];
        });
    }

    /**
     * @param  callable():array<string,mixed>  $action returns message + audit payload
     */
    private function confirmed(Request $request, string $auditAction, callable $action): RedirectResponse
    {
        $request->validate(['confirm_password' => ['required', 'string', 'max:255']]);
        $user = $request->user();
        if (! Hash::check((string) $request->input('confirm_password'), (string) $user->password)) {
            $this->audit->log($auditAction.'.denied', 'pki', 'ca', null, ['reason' => 'password_confirmation_failed'], $user->id);

            return back()->withErrors(['confirm_password' => 'Password confirmation failed.']);
        }
        try {
            $result = $action();
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withErrors(['pki' => $e->getMessage()]);
        }
        $this->audit->log($auditAction, 'pki', 'ca', $result['before'] ?? null, $result['after'] ?? null, $user->id);

        return back()->with('status', $result['message']);
    }
}
