<?php

namespace App\Http\Controllers\Web\Settings;

use App\Http\Controllers\Controller;
use App\Models\ControlPlaneSetting;
use App\Services\AuditLogger;
use App\Services\Uploads\SecureUploadStore;
use App\Support\Admin\AuthorizesAdminAccess;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BrandingController extends Controller
{
    use AuthorizesAdminAccess, ReadsControlPlaneSettings;

    public function branding(): View
    {
        $this->ensureSuperAdminAccess();

        return view('admin.settings-branding', [
            'branding' => $this->brandingSettings(),
        ]);
    }

    public function updateBranding(Request $request, AuditLogger $auditLogger): RedirectResponse
    {
        $this->ensureSuperAdminAccess();

        $data = $request->validate([
            'project_name' => ['nullable', 'string', 'max:80'],
            'project_tagline' => ['nullable', 'string', 'max:160'],
            'primary_color' => ['nullable', 'string', 'regex:/^#([A-Fa-f0-9]{6})$/'],
            'accent_color' => ['nullable', 'string', 'regex:/^#([A-Fa-f0-9]{6})$/'],
            'background_color' => ['nullable', 'string', 'regex:/^#([A-Fa-f0-9]{6})$/'],
            'sidebar_tint' => ['nullable', 'string', 'regex:/^#([A-Fa-f0-9]{6})$/'],
            'border_radius_px' => ['nullable', 'integer', 'min:0', 'max:32'],
            'logo' => ['nullable', 'image', 'max:2048'],
            'favicon' => ['nullable', 'image', 'max:1024'],
            'remove_logo' => ['nullable', 'boolean'],
            'remove_favicon' => ['nullable', 'boolean'],
            'reset_defaults' => ['nullable', 'boolean'],
            // One wallpaper for every modern page, the Command Center and the sign-in pages, for everyone.
            'wallpaper' => ['nullable', 'string', 'in:'.implode(',', \App\Support\Branding::WALLPAPERS)],
            'wallpaper_file' => ['nullable', 'file', 'max:'.intdiv(SecureUploadStore::WALLPAPER_MAX_BYTES, 1024)],
            'remove_wallpaper' => ['nullable', 'boolean'],
            'dock_mode' => ['nullable', 'string', 'in:'.implode(',', \App\Support\Branding::DOCK_MODES)],
            'menu_mode' => ['nullable', 'string', 'in:'.implode(',', \App\Support\Branding::MENU_MODES)],
        ], ['wallpaper_file.max' => 'Choose a PNG, JPEG or WebP picture of at most 25 MB.'], [
            'project_name' => trans('validation.labels.field_project_name'), 'project_tagline' => trans('validation.labels.field_project_tagline'),
            'primary_color' => trans('validation.labels.field_primary_color'), 'accent_color' => trans('validation.labels.field_accent_color'),
            'background_color' => trans('validation.labels.field_background_color'), 'sidebar_tint' => trans('validation.labels.field_sidebar_tint'),
            'border_radius_px' => trans('validation.labels.field_border_radius'), 'logo' => trans('validation.labels.field_logo'), 'favicon' => trans('validation.labels.field_favicon'),
        ]);

        $previous = $this->brandingSettings();
        if ($request->boolean('reset_defaults')) {
            $branding = $this->brandingDefaults();
        } else {
            $branding = array_merge($this->brandingDefaults(), $this->brandingSettings());
            $branding['project_name'] = trim((string) ($data['project_name'] ?? $branding['project_name']));
            $branding['project_tagline'] = trim((string) ($data['project_tagline'] ?? $branding['project_tagline']));
            $branding['primary_color'] = strtoupper((string) ($data['primary_color'] ?? $branding['primary_color']));
            $branding['accent_color'] = strtoupper((string) ($data['accent_color'] ?? $branding['accent_color']));
            $branding['background_color'] = strtoupper((string) ($data['background_color'] ?? $branding['background_color']));
            $branding['sidebar_tint'] = strtoupper((string) ($data['sidebar_tint'] ?? $branding['sidebar_tint']));
            $branding['border_radius_px'] = (int) ($data['border_radius_px'] ?? $branding['border_radius_px']);
            $branding['wallpaper'] = (string) ($data['wallpaper'] ?? $branding['wallpaper']);
            $branding['dock_mode'] = (string) ($data['dock_mode'] ?? $branding['dock_mode']);
            $branding['menu_mode'] = (string) ($data['menu_mode'] ?? $branding['menu_mode']);
        }

        // Stored as a path on this server, not url(): it keeps working when DMS is opened by another name or over https.
        $uploads = app(SecureUploadStore::class);

        if ($request->boolean('remove_logo')) {
            $branding['logo_url'] = null;
        }
        if ($request->boolean('remove_favicon')) {
            $branding['favicon_url'] = null;
        }

        if ($request->hasFile('logo')) {
            $logoFile = $request->file('logo');
            if ($logoFile) {
                $branding['logo_url'] = $uploads->storeImage($logoFile, 'branding', 'logo', 'logo');
            }
        }
        if ($request->hasFile('favicon')) {
            $faviconFile = $request->file('favicon');
            if ($faviconFile) {
                $branding['favicon_url'] = $uploads->storeImage($faviconFile, 'branding', 'favicon', 'favicon');
            }
        }

        // Wallpaper: a new picture replaces the kept one (the old file is deleted); removing it goes back to the painting.
        if ($request->hasFile('wallpaper_file')) {
            $picture = $uploads->storeWallpaper($request->file('wallpaper_file'));
            $branding['wallpaper_url'] = $picture['path'];
            $branding['wallpaper_width'] = $picture['width'];
            $branding['wallpaper_height'] = $picture['height'];
            $branding['wallpaper'] = 'custom';
        } elseif ($request->boolean('remove_wallpaper') || $request->boolean('reset_defaults')) {
            $branding['wallpaper_url'] = null;
            $branding['wallpaper_width'] = null;
            $branding['wallpaper_height'] = null;
            if ($branding['wallpaper'] === 'custom') {
                $branding['wallpaper'] = 'painting';
            }
        }
        if ($branding['wallpaper'] === 'custom' && empty($branding['wallpaper_url'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['wallpaper_file' => 'Choose the picture to use as the wallpaper.']);
        }
        if (! empty($previous['wallpaper_url']) && ($previous['wallpaper_url'] ?? null) !== ($branding['wallpaper_url'] ?? null)) {
            $uploads->deleteBranding((string) $previous['wallpaper_url']);
        }

        ControlPlaneSetting::query()->updateOrCreate(
            ['key' => 'ui.branding'],
            ['value' => ['value' => $branding], 'updated_by' => $request->user()?->id]
        );

        \App\Support\Branding::flush();
        $auditLogger->log('settings.branding.update.web', 'control_plane_settings', 'ui.branding', null, $branding, $request->user()?->id);

        return back()->with('status', 'Branding updated successfully.');
    }

    private function brandingDefaults(): array
    {
        return [
            'project_name' => 'DMS',
            'project_tagline' => 'Centralized control for Windows fleet operations',
            'primary_color' => '#0EA5E9',
            'accent_color' => '#F97316',
            'background_color' => '#F1F5F9',
            'sidebar_tint' => '#FFFFFF',
            'border_radius_px' => 12,
            'logo_url' => null,
            'favicon_url' => null,
            'wallpaper' => \App\Support\Branding::DEFAULT_WALLPAPER,
            'wallpaper_url' => null,
            'wallpaper_width' => null,
            'wallpaper_height' => null,
            'dock_mode' => \App\Support\Branding::DEFAULT_DOCK_MODE,
            'menu_mode' => \App\Support\Branding::DEFAULT_MENU_MODE,
        ];
    }

    private function brandingSettings(): array
    {
        $defaults = $this->brandingDefaults();
        $stored = $this->settingArray('ui.branding', []);
        return array_merge($defaults, is_array($stored) ? $stored : []);
    }
}
