<?php

namespace App\Http\Controllers\Web\Printing;

use App\Http\Controllers\Controller;
use App\Models\ConnectorInstance;
use App\Services\AuditLogger;
use App\Services\Integrations\ConnectorManager;
use App\Services\Printing\PrintingSettings;
use App\Services\Printing\Server\PrintServerSetupScript;
use App\Support\UiTextLocalizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * The "Prepare a new print server" helper: generate the SSH key DMS uses (private part stored encrypted, never shown), build the
 * bash script for the server, pin the host key fingerprint, and the "I only use direct network printers" switch.
 */
class PrintServerSetupController extends Controller
{
    public function generateKey(string $serverId, Request $request, ConnectorManager $connectors): RedirectResponse
    {
        $server = $this->server($serverId);
        $data = $request->validate([
            'ssh_user' => ['required', 'string', 'max:32'],
            'replace' => ['nullable', 'boolean'],
            'admin_password' => ['required', 'string', 'max:255'],
        ], [], $this->labels());
        if (! $this->passwordOk($request, (string) $data['admin_password'])) {
            return back()->withErrors(['setup_key' => 'Admin password is incorrect.'])->withInput($request->except('admin_password'));
        }
        if (! PrintServerSetupScript::validUser((string) $data['ssh_user'])) {
            return back()->withErrors(['setup_key' => 'The user name must be 1-32 lowercase letters, digits, - or _, start with a letter or _, and not be a system account.'])->withInput($request->except('admin_password'));
        }
        $already = (bool) ($connectors->viewModel($server)['secrets_set']['ssh_private_key'] ?? false);
        if ($already && ! $request->boolean('replace')) {
            return back()->withErrors(['setup_key' => 'This print server already has a DMS key. Tick "Replace the existing key" to make a new one (the old key stops working once you run the new script).'])->withInput($request->except('admin_password'));
        }
        $pair = PrintServerSetupScript::newKeyPair();
        try {
            $connectors->storeSecret($server, 'ssh_private_key', $pair['private'], $request->user()?->id);
            // The old passphrase belonged to the old key: a new key has none.
            $config = (array) ($server->config ?? []);
            $connectors->update($server, $server->name, array_merge($config, ['ssh_enabled' => true, 'ssh_user' => $data['ssh_user']]), $request->user()?->id, ['ssh_private_key_passphrase']);
        } catch (ValidationException $e) {
            return back()->withErrors(['setup_key' => implode(' ', collect($e->errors())->flatten()->all())]);
        }
        unset($pair['private']);

        return back()->with('status', 'A new DMS key was made and stored encrypted. Copy the public key below into the script (or let the script step do it).')
            ->with('setup_public_key', ['server' => (string) $server->id, 'key' => $pair['public']]);
    }

    public function script(string $serverId, Request $request): RedirectResponse
    {
        $server = $this->server($serverId);
        $data = $request->validate([
            'ssh_user' => ['required', 'string', 'max:32'],
            'subnet' => ['required', 'string', 'max:20'],
            'dms_host' => ['nullable', 'string', 'max:15'],
            'samba' => ['nullable', 'boolean'],
        ], [], $this->labels());
        $public = PrintServerSetupScript::publicKeyOf((string) ($server->secrets['ssh_private_key'] ?? ''));
        if ($public === null) {
            return back()->withErrors(['setup_script' => 'Make the DMS key for this print server first (step 1).'])->withInput();
        }
        try {
            $script = PrintServerSetupScript::build(['user' => (string) $data['ssh_user'], 'subnet' => (string) $data['subnet'], 'dms_host' => (string) ($data['dms_host'] ?? ''), 'public_key' => $public, 'samba' => $request->boolean('samba')]);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['setup_script' => $e->getMessage()])->withInput();
        }

        return back()->with('setup_script', ['server' => (string) $server->id, 'script' => $script, 'public_key' => $public]);
    }

    public function fingerprint(string $serverId, Request $request, ConnectorManager $connectors): RedirectResponse
    {
        $server = $this->server($serverId);
        $data = $request->validate(['fingerprint' => ['required', 'string', 'max:100']], [], $this->labels());
        $fp = trim((string) $data['fingerprint']);
        if (preg_match('/^(SHA256:[A-Za-z0-9+\/]{43}|[A-Fa-f0-9]{64})$/D', $fp) !== 1) {
            return back()->withErrors(['setup_fingerprint' => 'Paste the line the script printed: SHA256: followed by 43 characters, or 64 hex characters.']);
        }
        try {
            $config = (array) ($server->config ?? []);
            $connectors->update($server, $server->name, array_merge($config, ['ssh_host_key_sha256' => $fp, 'ssh_enabled' => true]), $request->user()?->id);
        } catch (ValidationException $e) {
            return back()->withErrors(['setup_fingerprint' => implode(' ', collect($e->errors())->flatten()->all())]);
        }

        return back()->with('status', 'The host key is pinned. Now use Import queues to check the connection.');
    }

    public function noServer(Request $request, PrintingSettings $settings, AuditLogger $audit): RedirectResponse
    {
        $on = $request->boolean('value');
        $settings->setNoPrintServer($on, $request->user()?->id);
        $audit->log('printing.settings.no_print_server', 'printing_settings', 'tenant', null, ['no_print_server' => $on], $request->user()?->id);

        return back()->with('status', $on ? 'Noted: you only use direct network printers.' : 'Noted: you use a print server.');
    }

    /** Field labels for validation messages, so they name the label on the form in the user's language, not the raw field key. */
    private function labels(): array
    {
        $localizer = app(UiTextLocalizer::class);
        $locale = app()->getLocale();
        $label = function (string $text) use ($localizer, $locale): string {
            $t = $localizer->translatePlain($text, $locale)['text'];

            // Lower-case the first letter inside a sentence, but keep acronyms such as "SSH" and "DMS" and Turkish dotted/dotless I as they are.
            $first = mb_substr($t, 0, 1);
            $second = mb_substr($t, 1, 1);

            return ($second !== '' && mb_strtolower($second) === $second && ! in_array($first, ['I', 'İ'], true)) ? mb_strtolower($first).mb_substr($t, 1) : $t;
        };

        return [
            'ssh_user' => $label('SSH user'),
            'admin_password' => $label('Your admin password'),
            'subnet' => $label('PCs may print from this subnet'),
            'dms_host' => $label('DMS server address'),
            'fingerprint' => $label('Host key fingerprint'),
        ];
    }

    private function server(string $id): ConnectorInstance
    {
        return ConnectorInstance::query()->whereIn('connector', ['cups', 'smb_print_server'])->findOrFail($id);
    }

    private function passwordOk(Request $request, string $password): bool
    {
        $user = $request->user();

        return $user !== null && Hash::check($password, (string) $user->password);
    }
}
