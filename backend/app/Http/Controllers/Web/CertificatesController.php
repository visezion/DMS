<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Models\PkiCertificate;
use App\Services\AuditLogger;
use App\Services\Pki\PkiService;
use App\Services\Pki\SanList;
use App\Services\Settings\SettingsService;
use App\Services\Trust\TrustRootService;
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
        private readonly TrustRootService $trust,
        private readonly \App\Services\Trust\CodeSigningService $codeSigning,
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
            'trustRoot' => $this->trust->status(),
            'codeSigning' => $this->codeSigning->status(),
            'trustOfferDefault' => $this->trustOfferDefault(),
            'recentDevices' => PkiCertificate::query()->where('kind', 'device')->latest('created_at')->limit(10)->get(),
        ]);
    }

    /**
     * Creates the agent trust root (Ed25519 key that signs the command keyset). Platform administrators only, password
     * confirmed, audited with the key id and fingerprint (never key material). Refuses when a root already exists:
     * rotating is a separate, deliberate command-line action.
     */
    public function createTrustRoot(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'confirm_password' => ['required', 'string', 'max:255'],
            'offer_days' => ['nullable', 'integer', 'min:0', 'max:365'],
        ]);
        $user = $request->user();
        if (! Hash::check((string) $data['confirm_password'], (string) $user->password)) {
            $this->audit->log('trust.root.init.web.denied', 'key_material', 'trust_root', null, ['reason' => 'password_confirmation_failed'], $user->id);

            return back()->withErrors(['confirm_password' => 'Password confirmation failed.']);
        }
        try {
            if (trim((string) config('app.key', '')) === '') {
                throw new RuntimeException('APP_KEY is empty, so the trust root private key cannot be encrypted.');
            }
            $offerDays = isset($data['offer_days']) ? (int) $data['offer_days'] : $this->trustOfferDefault();
            $key = $this->trust->init(null, $offerDays);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return back()->withErrors(['trust_root' => $e->getMessage()]);
        }
        $this->audit->log('trust.root.init.web', 'key_material', $key->kid, null, [
            'kid' => $key->kid, 'fingerprint_sha256' => $key->public_fingerprint_sha256, 'offer_days' => $offerDays,
        ], $user->id);

        return redirect()->to(route('admin.settings.certificates.index').'#trust-root')
            ->with('status', 'Agent trust root created. Download a new agent installer from Agent delivery; PCs installed before this need to be reinstalled with it.');
    }

    /** Always 0: opening the one-time migration window for enrolled agents must be a number the operator types. */
    /**
     * Replaces the agent code-signing certificate. Platform administrators only, password confirmed, audited with the old and new
     * thumbprint (public values). The old private key is deleted; PCs drop the old trust after they run a build signed with the new one.
     */
    public function rotateCodeSigning(Request $request): RedirectResponse
    {
        $request->validate(['confirm_password' => ['required', 'string', 'max:255']]);
        $user = $request->user();
        if (! Hash::check((string) $request->input('confirm_password'), (string) $user->password)) {
            $this->audit->log('code_signing.rotate.web.denied', 'key_material', 'code_signing', null, ['reason' => 'password_confirmation_failed'], $user->id);

            return back()->withErrors(['confirm_password' => 'Password confirmation failed.']);
        }
        try {
            $before = $this->codeSigning->thumbprint();
            $key = $this->codeSigning->active() === null ? $this->codeSigning->ensure()['key'] : $this->codeSigning->rotate();
        } catch (RuntimeException $e) {
            return back()->withErrors(['code_signing' => $e->getMessage()]);
        }
        $this->audit->log('code_signing.rotate.web', 'key_material', $key->kid, ['thumbprint' => $before], ['thumbprint' => $this->codeSigning->thumbprint($key), 'subject' => $key->metadata['subject'] ?? null], $user->id);

        return redirect()->to(route('admin.settings.certificates.index').'#code-signing')
            ->with('status', 'Agent code-signing certificate replaced. Build a new agent (Agent delivery) and push it: PCs trust the new certificate at their next check-in.');
    }

    /** Optional RFC 3161 timestamp server used when agents are signed (empty = none). Not a secret; audited. */
    public function saveCodeSigningTimestamp(Request $request): RedirectResponse
    {
        $data = $request->validate(['timestamp_url' => ['nullable', 'string', 'max:255', 'url:https']]);
        $url = trim((string) ($data['timestamp_url'] ?? ''));
        if ($url !== '') {
            // The server contacts this address while it builds: https only, never a private, loopback or link-local target (SSRF guard).
            try {
                \App\Integrations\Support\SafeUrl::vet($url);
            } catch (\InvalidArgumentException) {
                return back()->withErrors(['timestamp_url' => 'The timestamp server must be an https:// address on a public host (not an IP address or host on a private network, loopback or link-local).'])->withInput();
            }
        }
        $before = $this->codeSigning->timestampUrl();
        if ($url === '') {
            $this->settings->forget('code_signing.timestamp_url');
        } else {
            $this->settings->set('code_signing.timestamp_url', $url);
        }
        $this->audit->log('code_signing.timestamp.web', 'platform_setting', 'code_signing.timestamp_url', ['url' => $before], ['url' => $url !== '' ? $url : null], $request->user()?->id);

        return redirect()->to(route('admin.settings.certificates.index').'#code-signing')->with('status', 'Timestamp server saved.');
    }

    private function trustOfferDefault(): int
    {
        return 0;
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
