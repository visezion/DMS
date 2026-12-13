<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Services\AuditLogger;
use App\Services\Settings\SettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Settings > Organization: name, support contact, time zone, default locale and optional network-form presets, stored
 * through SettingsService. Viewing needs settings.manage; saving needs platform.admin (these are platform-level values).
 */
class OrganizationSettingsController extends Controller
{
    private const KEYS = [
        'org.name' => 'org_name',
        'org.support_contact' => 'org_support_contact',
        'org.timezone' => 'org_timezone',
        'org.locale' => 'org_locale',
        'network.preset_dns_primary' => 'preset_dns_primary',
        'network.preset_dns_secondary' => 'preset_dns_secondary',
        'network.preset_address' => 'preset_address',
        'network.preset_gateway' => 'preset_gateway',
    ];

    public function show(SettingsService $settings, Request $request): View
    {
        $values = [];
        foreach (self::KEYS as $key => $field) {
            $values[$field] = (string) ($settings->get($key) ?? '');
        }

        return view('admin.settings-organization', [
            'values' => $values,
            'timezones' => \DateTimeZone::listIdentifiers(),
            'locales' => ['en' => 'English', 'fr' => 'Français', 'es' => 'Español', 'de' => 'Deutsch', 'pt' => 'Português'],
            'canSave' => (bool) $request->user()?->hasPermission('platform.admin'),
        ]);
    }

    public function update(Request $request, SettingsService $settings, AuditLogger $audit): RedirectResponse
    {
        $ip = ['nullable', 'ip'];
        $validator = Validator::make($request->all(), [
            'org_name' => ['nullable', 'string', 'max:120'],
            'org_support_contact' => ['nullable', 'string', 'max:200'],
            'org_timezone' => ['nullable', 'timezone:all'],
            'org_locale' => ['nullable', 'string', 'regex:/^[a-z]{2}(-[A-Za-z]{2})?$/'],
            'preset_dns_primary' => $ip,
            'preset_dns_secondary' => $ip,
            'preset_address' => $ip,
            'preset_gateway' => $ip,
        ], [], [
            'org_name' => trans('validation.labels.field_org_name'), 'org_support_contact' => trans('validation.labels.field_support_contact'), 'org_timezone' => trans('validation.labels.field_time_zone'),
            'org_locale' => trans('validation.labels.field_default_language'), 'preset_dns_primary' => trans('validation.labels.field_dns_primary'), 'preset_dns_secondary' => trans('validation.labels.field_dns_secondary'),
            'preset_address' => trans('validation.labels.field_example_ip'), 'preset_gateway' => trans('validation.labels.field_default_gateway'),
        ]);
        if ($validator->fails()) {
            return redirect()->route('admin.settings.organization')->withErrors($validator)->withInput();
        }

        $before = [];
        $after = [];
        foreach (self::KEYS as $key => $field) {
            $new = trim((string) $request->input($field, ''));
            $old = (string) ($settings->get($key) ?? '');
            if ($new === $old) {
                continue;
            }
            $before[$key] = $old === '' ? null : $old;
            $after[$key] = $new === '' ? null : $new;
            $new === '' ? $settings->forget($key) : $settings->set($key, $new, $request->user()?->id);
        }
        if ($after !== []) {
            $audit->log('settings.organization.updated', 'platform_settings', 'organization', $before, $after, $request->user()?->id);
        }

        return redirect()->route('admin.settings.organization')->with('status', $after === [] ? 'Nothing changed.' : 'Organization settings saved ('.count($after).' changed).');
    }
}
