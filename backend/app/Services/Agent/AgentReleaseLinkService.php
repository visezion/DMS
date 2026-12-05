<?php

namespace App\Services\Agent;

use App\Models\AgentRelease;
use Illuminate\Support\Facades\URL;

class AgentReleaseLinkService
{
    public function buildSignedUrl(string $publicBaseUrl, string $routeName, \DateTimeInterface $expiration, array $parameters = []): string
    {
        $defaultRoot = rtrim((string) config('app.url'), '/');
        URL::forceRootUrl(rtrim($publicBaseUrl, '/'));

        try {
            return URL::temporarySignedRoute($routeName, $expiration, $parameters);
        } finally {
            if ($defaultRoot !== '') {
                URL::forceRootUrl($defaultRoot);
            }
        }
    }

    public function releaseTenantRouteValue(AgentRelease $release): string
    {
        if ((bool) config('dms.standalone_mode', true)) {
            return 'platform';
        }

        $tenantId = is_string($release->tenant_id) ? trim((string) $release->tenant_id) : '';

        return $tenantId !== '' ? $tenantId : 'platform';
    }

    public function buildAgentInstallLauncherScript(string $scriptUrl): string
    {
        $cmdSafeScriptUrl = str_replace('%', '%%', $scriptUrl);

        return str_replace('__SCRIPT_URL__', $cmdSafeScriptUrl, <<<'CMD'
@echo off
setlocal
set "SCRIPT_URL=__SCRIPT_URL__"
set "SCRIPT_PATH=%TEMP%\install-dms-agent.ps1"

echo Downloading DMS installer...
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Invoke-WebRequest -UseBasicParsing '%SCRIPT_URL%' -OutFile '%SCRIPT_PATH%'"
if errorlevel 1 (
  echo Failed to download installer script.
  pause
  exit /b 1
)

echo Requesting administrator permission...
powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath 'powershell.exe' -Verb RunAs -ArgumentList @('-NoProfile','-ExecutionPolicy','Bypass','-File','%SCRIPT_PATH%')"
if errorlevel 1 (
  echo Elevation was canceled or failed.
  pause
  exit /b 1
)

exit /b 0
CMD);
    }
}
