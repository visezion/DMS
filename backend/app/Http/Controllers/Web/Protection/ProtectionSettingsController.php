<?php

namespace App\Http\Controllers\Web\Protection;

use App\Exceptions\ProtectionException;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Protection\LocalPasswordService;
use App\Services\Protection\ProtectionSettings;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Protection Settings: thresholds and limits, and the local console password.
 *
 * The password is only ever received in the POST that sets it. It is hashed by LocalPasswordService (PBKDF2), never
 * stored, logged, audited, flashed or rendered back; the page shows only whether one is configured and when it was set.
 * Pushing the stored hash to devices goes through ProtectionActionController (`set_local_password`).
 */
class ProtectionSettingsController extends ProtectionWebController
{
    public function index(Request $request, ProtectionSettings $settings): View
    {
        $meta = $settings->localPasswordMeta();

        return view('admin.protection.settings', [
            'can' => $this->access($request)->flags(),
            'settings' => $settings->all(),
            'passwordSetBy' => $meta['set_by'] !== null ? User::query()->whereKey($meta['set_by'])->value('name') : null,
            'groups' => $this->groupOptions(),
            'passwordMinLength' => LocalPasswordService::MIN_LENGTH,
            'passwordMaxLength' => LocalPasswordService::MAX_LENGTH,
        ]);
    }

    public function update(Request $request, ProtectionSettings $settings, AuditLogger $audit): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'offline_after_minutes' => ['required', 'integer', 'min:1', 'max:1440'],
            'default_command_expiry_minutes' => ['required', 'integer', 'min:5', 'max:10080'],
            'max_maintenance_concurrency' => ['required', 'integer', 'min:1', 'max:500'],
            'recovery_max_codes_per_device_per_hour' => ['required', 'integer', 'min:1', 'max:100'],
            'event_retention_days' => ['required', 'integer', 'min:7', 'max:3650'],
            'artifact_base_url' => ['nullable', 'url:http,https', 'max:255'],
        ]);
        // As the page says: client PCs cannot reach a link to localhost. It was only refused later, when a download link was made.
        $validator->after(function ($v) use ($request): void {
            $host = strtolower(trim((string) parse_url((string) $request->input('artifact_base_url', ''), PHP_URL_HOST), '[]'));
            if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_starts_with($host, '127.') || $host === '::1' || $host === '0.0.0.0') {
                $v->errors()->add('artifact_base_url', 'Client PCs cannot reach localhost. Use this server\'s LAN address or DNS name.');
            }
        });
        if ($validator->fails()) {
            return redirect()->route('admin.protection.settings')->withErrors($validator)->withInput();
        }
        $data = $validator->validated();
        $user = $this->actor($request);

        $changes = $settings->update([
            'offline_after_minutes' => (int) $data['offline_after_minutes'],
            'default_command_expiry_minutes' => (int) $data['default_command_expiry_minutes'],
            'max_maintenance_concurrency' => (int) $data['max_maintenance_concurrency'],
            'recovery_max_codes_per_device_per_hour' => (int) $data['recovery_max_codes_per_device_per_hour'],
            'event_retention_days' => (int) $data['event_retention_days'],
            'artifact_base_url' => isset($data['artifact_base_url']) && trim((string) $data['artifact_base_url']) !== '' ? (string) $data['artifact_base_url'] : null,
        ], $user->id);

        if ($changes === []) {
            return redirect()->route('admin.protection.settings')->with('status', 'Nothing changed: the settings already had these values.');
        }

        // Same audit entry the REST endpoint writes.
        $audit->log('protection.settings.update', 'protection_settings', 'protection', array_map(fn ($c) => $c['from'], $changes), array_map(fn ($c) => $c['to'], $changes), $user->id);

        return redirect()->route('admin.protection.settings')->with('status', 'Protection settings saved ('.count($changes).' changed).');
    }

    /**
     * Sets the console password. The plaintext never leaves this request.
     */
    public function setPassword(Request $request, LocalPasswordService $passwords): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'password' => ['required', 'string', 'min:'.LocalPasswordService::MIN_LENGTH, 'max:'.LocalPasswordService::MAX_LENGTH],
            'password_confirmation' => ['required', 'same:password'],
        ], [
            'password.required' => 'Enter the password.',
            'password_confirmation.required' => 'Repeat the password.',
            'password_confirmation.same' => 'The two passwords do not match.',
        ], ['password' => 'password']);
        if ($validator->fails()) {
            return redirect()->route('admin.protection.settings')->withErrors($validator, 'password');
        }

        try {
            $passwords->set((string) $validator->validated()['password'], $this->actor($request)->id);
        } catch (ProtectionException $e) {
            return redirect()->route('admin.protection.settings')->with('protection_error', self::errorFlash($e));
        }

        return redirect()->route('admin.protection.settings')->with('status', 'The local console password was saved. Push it to devices to apply it; devices keep the password they already have until then.');
    }

    public function clearPassword(Request $request, LocalPasswordService $passwords): RedirectResponse
    {
        $passwords->clear($this->actor($request)->id);

        return redirect()->route('admin.protection.settings')->with('status', 'The stored console password was removed from the server. Devices keep the hash they already received.');
    }
}
