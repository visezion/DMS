<#
.SYNOPSIS
  Installs (or upgrades) DMS natively on Windows Server 2019/2022/2025 and Windows 10/11 Pro. No Docker.

.DESCRIPTION
  One command, run in an elevated Windows PowerShell 5.1 (or PowerShell 7) window:

    & ([scriptblock]::Create((irm https://raw.githubusercontent.com/visezion/DMS/<ref>/deploy/windows/install.ps1))) -Url https://dms.example.org -Ref <ref>

  It downloads every dependency with a pinned version (SHA-256 or publisher signature checked, see $script:Manifest below),
  clones the repository, builds the application and registers Windows services (WinSW): DmsPhp (php-cgi pool), DmsWeb (Caddy),
  DmsQueue, DmsScheduler and, with -WithIdentity, DmsAuthService. Running it again upgrades the installation (database backup first).
  After the setup wizard has created the internal CA, run it once more with -EnableTls to serve HTTPS.

  Layout (default -Dir C:\DMS):   repo\ (git checkout)   shared\ (.env, storage, backups)   tools\ (PHP, Node, Caddy ...)   logs\
                                  services\ (WinSW wrappers)   secrets\ (database superuser password)   pgdata\ (-Database pgsql)

.PARAMETER Url
  Public address of the server, for example https://dms.example.org or http://10.0.0.5. Becomes APP_URL. Required on first install.
.PARAMETER Ref
  Git branch or tag to install (default main). Use the same value in the download URL of the one-liner.
.PARAMETER Dir
  Installation folder (default C:\DMS). It is locked down to Administrators and SYSTEM on first creation.
.PARAMETER Port
  HTTP port (default 80).
.PARAMETER Database
  sqlite (default, simplest) or pgsql (PostgreSQL 17 from EDB, recommended for production).
.PARAMETER WithIdentity
  Also build and install the DMS Authentication Service (listens on -AuthPort, default 9443).
.PARAMETER EnableTls
  Switch Caddy to HTTPS using storage\app\pki\deploy\fullchain.pem and privkey.pem (created by the setup wizard / dms:pki init).
.PARAMETER TlsPort
  HTTPS port used with -EnableTls (default 443).
.PARAMETER PhpWorkers
  Number of php-cgi worker processes (default 8).
.PARAMETER AuthPort
  Port of the Authentication Service (default 9443).
.PARAMETER Repo
  Git repository to install from (default https://github.com/visezion/DMS.git).
.PARAMETER SkipBackup
  Upgrade without the pre-upgrade backup (not recommended).
.PARAMETER SetupToken
  Only print a fresh one-time setup-wizard token and exit.
.PARAMETER LoadOnly
  Define the functions and return (used by tests).
#>
[CmdletBinding()]
param(
    [string]$Url,
    [string]$Ref = 'main',
    [string]$Dir = 'C:\DMS',
    [ValidateRange(1, 65535)][int]$Port = 80,
    [ValidateSet('sqlite', 'pgsql')][string]$Database = 'sqlite',
    [switch]$WithIdentity,
    [switch]$EnableTls,
    [ValidateRange(1, 65535)][int]$TlsPort = 443,
    [ValidateRange(1, 64)][int]$PhpWorkers = 8,
    [ValidateRange(1, 65535)][int]$AuthPort = 9443,
    [string]$Repo = 'https://github.com/visezion/DMS.git',
    [switch]$SkipBackup,
    [switch]$SetupToken,
    [switch]$LoadOnly
)

$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
try { [Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12 } catch { }

# ======================================================================================================================
# Manifest: every download, pinned. Sha256 values were taken from the publisher where one exists and re-checked by downloading
# the file on 2026-12-04:
#   MinGit    GitHub release asset digest (git-for-windows/git)            Php       windows.php.net releases.json "sha256"
#   Node      nodejs.org SHASUMS256.txt                                    Caddy     GitHub release asset digest; matches the
#   WinSW     GitHub release asset digest (winsw/winsw)                              SHA-512 in caddy_2.11.9_checksums.txt
#   Composer  getcomposer.org/download/2.11.3/composer.phar.sha256sum
#   PostgreSQL (EDB) publishes no checksum file: the SHA-256 below is the hash of the file as downloaded from get.enterprisedb.com
#             on the date above (trust on first use by the DMS maintainers) AND the installer's Authenticode signature must be
#             valid and issued to EnterpriseDB Corporation.
#   VC++ redistributable and dotnet-install.ps1 are "latest" downloads at Microsoft (no stable hash): their Authenticode signature
#             must be valid and issued to Microsoft Corporation (dotnet-install.ps1 then verifies the SDK against Microsoft's own checksums).
#   CA bundle (curl.se cacert.pem): verified against the publisher's cacert.pem.sha256 fetched in the same run.
# To update a version: change Version/File/Urls/Sha256 here and nowhere else.
# ======================================================================================================================
$script:Manifest = [ordered]@{
    MinGit        = @{
        Version = '2.56.1.2'
        File    = 'MinGit-2.56.1.2-64-bit.zip'
        Urls    = @('https://github.com/git-for-windows/git/releases/download/v2.56.1.windows.2/MinGit-2.56.1.2-64-bit.zip')
        Sha256  = 'e9a9cad9be796c049d2bf709aadb728d85615011675b8e0c67548bda66f30d28'
    }
    Php           = @{
        Version = '8.3.37'
        File    = 'php-8.3.37-nts-Win32-vs16-x64.zip'
        Urls    = @(
            'https://windows.php.net/downloads/releases/php-8.3.37-nts-Win32-vs16-x64.zip',
            'https://windows.php.net/downloads/releases/archives/php-8.3.37-nts-Win32-vs16-x64.zip')
        Sha256  = '38808a798485e1c0938dfcce7e942131415fc6c7834f83a5a85a4c4edb5539d6'
    }
    Composer      = @{
        Version = '2.11.3'
        File    = 'composer.phar'
        Urls    = @('https://getcomposer.org/download/2.11.3/composer.phar')
        Sha256  = '04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec'
    }
    Node          = @{
        Version = '22.23.5'
        File    = 'node-v22.23.5-win-x64.zip'
        Urls    = @('https://nodejs.org/dist/v22.23.5/node-v22.23.5-win-x64.zip')
        Sha256  = '4a191082e9706866830379d577d2cc8a50c776fcd9436a8d061b063ed0d9a0e3'
    }
    Caddy         = @{
        Version = '2.11.9'
        File    = 'caddy_2.11.9_windows_amd64.zip'
        Urls    = @('https://github.com/caddyserver/caddy/releases/download/v2.11.9/caddy_2.11.9_windows_amd64.zip')
        Sha256  = 'ad93112d335ee687100c4c9f11bced16ca590377976b7fe7883882b9e797e472'
    }
    WinSW         = @{
        Version = '2.14.2'
        File    = 'WinSW-x64.exe'
        Urls    = @('https://github.com/winsw/winsw/releases/download/v2.14.2/WinSW-x64.exe')
        Sha256  = '77bc980a0ad882ada588d7682ad4281fcdf4a540e6dd599e35d3a28d1f622448'
    }
    PostgreSql    = @{
        Version = '17.12-2'
        File    = 'postgresql-17.12-2-windows-x64.exe'
        Urls    = @('https://get.enterprisedb.com/postgresql/postgresql-17.12-2-windows-x64.exe')
        Sha256  = 'b783e094354ddabacad02b4dc9eb89ca7ef901a05c53e430ebef8ac8324a96e9'
        Signer  = 'EnterpriseDB Corporation'
    }
    VcRedist      = @{
        Version = '2015-2022 x64 (latest)'
        File    = 'vc_redist.x64.exe'
        Urls    = @('https://aka.ms/vs/17/release/vc_redist.x64.exe')
        Signer  = 'Microsoft Corporation'
    }
    DotNetInstall = @{
        Version = 'SDK channel 8.0'
        File    = 'dotnet-install.ps1'
        Urls    = @('https://dot.net/v1/dotnet-install.ps1')
        Signer  = 'Microsoft Corporation'
        Channel = '8.0'
    }
    CaBundle      = @{
        File   = 'cacert.pem'
        Url    = 'https://curl.se/ca/cacert.pem'
        ShaUrl = 'https://curl.se/ca/cacert.pem.sha256'
    }
}

# Windows service ids (also the WinSW file names). Stop order; start order is the reverse, DmsAuthService last.
$script:ServiceIds = @('DmsAuthService', 'DmsWeb', 'DmsScheduler', 'DmsQueue', 'DmsPhp')
$script:FirewallGroup = 'DMS'
$script:InternalPort = 8081       # loopback-only Caddy listener for the Authentication Service's backend channel
$script:PhpBasePort = 9000
$script:RequiredPhpModules = @('bcmath', 'ctype', 'curl', 'dom', 'fileinfo', 'gd', 'intl', 'json', 'ldap', 'mbstring', 'openssl',
    'pdo', 'pdo_pgsql', 'pdo_sqlite', 'pgsql', 'sodium', 'sqlite3', 'tokenizer', 'xml', 'zip', 'Zend OPcache')

# ----------------------------------------------------------------------------------------------------------------- output

function Write-Step([string]$Text) { Write-Host ''; Write-Host "==> $Text" -ForegroundColor Cyan }
function Write-Info([string]$Text) { Write-Host "    $Text" }
function Write-Warn([string]$Text) { Write-Host "    [warn] $Text" -ForegroundColor Yellow }

# ------------------------------------------------------------------------------------------------------- pure helpers

function Get-RandomString {
    param([int]$Length = 32)
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789'
    $rng = New-Object System.Security.Cryptography.RNGCryptoServiceProvider
    try {
        $bytes = New-Object byte[] ($Length * 2)
        $sb = New-Object System.Text.StringBuilder
        while ($sb.Length -lt $Length) {
            $rng.GetBytes($bytes)
            foreach ($b in $bytes) {
                # 224 = 4 * 56: reject the remainder so every character is equally likely.
                if ($b -lt 224 -and $sb.Length -lt $Length) { [void]$sb.Append($chars[$b % $chars.Length]) }
            }
        }
        return $sb.ToString()
    }
    finally { $rng.Dispose() }
}

function New-AppKey {
    $rng = New-Object System.Security.Cryptography.RNGCryptoServiceProvider
    try {
        $bytes = New-Object byte[] 32
        $rng.GetBytes($bytes)
        return 'base64:' + [Convert]::ToBase64String($bytes)
    }
    finally { $rng.Dispose() }
}

function ConvertTo-ForwardSlash([string]$Path) { return ($Path -replace '\\', '/') }

function Write-TextFile {
    # UTF-8 without BOM and LF line endings (dotenv, Caddy and WinSW all prefer this).
    param([string]$Path, [string]$Content, [switch]$Crlf)
    $dir = Split-Path -Parent $Path
    if ($dir -and -not (Test-Path -LiteralPath $dir)) { New-Item -ItemType Directory -Path $dir -Force | Out-Null }
    $text = ($Content -replace "`r`n", "`n")
    if ($Crlf) { $text = $text -replace "`n", "`r`n" }
    [System.IO.File]::WriteAllText($Path, $text, (New-Object System.Text.UTF8Encoding($false)))
}

function Get-EnvFileValue {
    param([string]$Path, [string]$Key)
    if (-not (Test-Path -LiteralPath $Path)) { return '' }
    foreach ($line in [System.IO.File]::ReadAllLines($Path)) {
        if ($line -match ('^' + [regex]::Escape($Key) + '=(.*)$')) {
            $v = $Matches[1].Trim()
            if ($v.Length -ge 2 -and $v.StartsWith('"') -and $v.EndsWith('"')) { $v = $v.Substring(1, $v.Length - 2) }
            return $v
        }
    }
    return ''
}

function Set-EnvFileValue {
    # Replaces KEY=... in place (or appends it); the value is written verbatim, quoted only when it needs it.
    param([string]$Path, [string]$Key, [string]$Value)
    $text = $Value
    if ($Value -match '[\s#"''$]') { $text = '"' + ($Value -replace '"', '\"') + '"' }
    $lines = New-Object System.Collections.Generic.List[string]
    if (Test-Path -LiteralPath $Path) { foreach ($l in [System.IO.File]::ReadAllLines($Path)) { [void]$lines.Add($l) } }
    $found = $false
    for ($i = 0; $i -lt $lines.Count; $i++) {
        if ($lines[$i] -match ('^' + [regex]::Escape($Key) + '=')) {
            if (-not $found) { $lines[$i] = "$Key=$text"; $found = $true } else { $lines[$i] = $null }
        }
    }
    $out = @($lines | Where-Object { $null -ne $_ })
    if (-not $found) { $out += "$Key=$text" }
    Write-TextFile -Path $Path -Content (($out -join "`n") + "`n")
}

function Test-InstallParameters {
    # Returns an array of error strings (empty when everything is acceptable).
    param([string]$Url, [string]$Ref, [string]$Dir, [string]$Repo)
    $errors = @()
    if ($Url -and $Url -notmatch '^https?://[A-Za-z0-9._\-]+(:\d{1,5})?/?$' -and $Url -notmatch '^https?://\[[0-9A-Fa-f:]+\](:\d{1,5})?/?$') {
        $errors += "-Url must be a web root such as https://dms.example.org or http://10.0.0.5:8080 (no path, user name or query). Got: $Url"
    }
    if ($Ref -notmatch '^[A-Za-z0-9][A-Za-z0-9._/\-]*$') { $errors += "-Ref is not a valid branch or tag name: $Ref" }
    if ($Repo -notmatch '^https://[A-Za-z0-9._\-/]+(\.git)?$') { $errors += "-Repo must be an https:// git URL. Got: $Repo" }
    if ($Dir -notmatch '^[A-Za-z]:\\') { $errors += "-Dir must be an absolute local path like C:\DMS. Got: $Dir" }
    else {
        $full = $Dir.TrimEnd('\')
        if ($full -match '^[A-Za-z]:$') { $errors += '-Dir must not be a drive root.' }
        foreach ($bad in @($env:SystemRoot, $env:ProgramFiles, ${env:ProgramFiles(x86)}, $env:ProgramData)) {
            if ($bad -and ($full -ieq $bad.TrimEnd('\'))) { $errors += "-Dir must not be $bad itself." }
        }
        if ($Dir -match '\s') { $errors += '-Dir must not contain spaces (several tools mishandle them).' }
    }
    return $errors
}

function Get-DmsPaths {
    param([string]$Root)
    $Root = $Root.TrimEnd('\')
    $shared = Join-Path $Root 'shared'
    $tools = Join-Path $Root 'tools'
    $repo = Join-Path $Root 'repo'
    $storage = Join-Path $shared 'storage'
    return @{
        Root       = $Root
        Marker     = Join-Path $Root '.dms-install'
        Repo       = $repo
        App        = Join-Path $repo 'backend'
        Shared     = $shared
        Storage    = $storage
        Env        = Join-Path $shared '.env'
        State      = Join-Path $shared 'install.json'
        Runtime    = Join-Path $shared 'runtime'
        Tmp        = Join-Path $shared 'tmp'
        Backups    = Join-Path $shared 'backups'
        Tools      = $tools
        Bin        = Join-Path $tools 'bin'
        Scripts    = Join-Path $tools 'scripts'
        Dl         = Join-Path $tools '_dl'
        Git        = Join-Path $tools 'git'
        GitExe     = Join-Path (Join-Path $tools 'git') 'cmd\git.exe'
        Php        = Join-Path $tools 'php'
        PhpExe     = Join-Path (Join-Path $tools 'php') 'php.exe'
        Composer   = Join-Path (Join-Path $tools 'composer') 'composer.phar'
        Node       = Join-Path $tools 'node'
        Caddy      = Join-Path $tools 'caddy'
        CaddyExe   = Join-Path (Join-Path $tools 'caddy') 'caddy.exe'
        Caddyfile  = Join-Path (Join-Path $tools 'caddy') 'Caddyfile'
        WinSW      = Join-Path (Join-Path $tools 'winsw') 'WinSW-x64.exe'
        DotNet     = Join-Path $tools 'dotnet'
        Identity   = Join-Path $tools 'identity'
        Ssl        = Join-Path $tools 'ssl'
        Pg         = Join-Path $tools 'pgsql'
        PgData     = Join-Path $Root 'pgdata'
        Secrets    = Join-Path $Root 'secrets'
        Logs       = Join-Path $Root 'logs'
        Services   = Join-Path $Root 'services'
        PkiDeploy  = Join-Path $storage 'app\pki\deploy'
        IdentityDir = Join-Path $storage 'app\identity'
        PublicDir  = Join-Path (Join-Path $repo 'backend') 'public'
    }
}

function New-PhpIni {
    param([hashtable]$Paths)
    $php = $Paths.Php
    $ca = Join-Path $Paths.Ssl 'cacert.pem'
    $lines = @(
        '; Managed by deploy/windows/install.ps1 - regenerated on every install/upgrade. Put local overrides in a file',
        '; loaded through PHP_INI_SCAN_DIR if you need any; edits here are lost.',
        '[PHP]',
        'engine=On',
        'short_open_tag=Off',
        'precision=14',
        'output_buffering=4096',
        'expose_php=Off',
        'max_execution_time=300',
        'max_input_time=600',
        'memory_limit=512M',
        'error_reporting=E_ALL & ~E_DEPRECATED & ~E_STRICT',
        'display_errors=Off',
        'display_startup_errors=Off',
        'log_errors=On',
        ('error_log="' + (Join-Path $Paths.Logs 'php-error.log') + '"'),
        'variables_order="EGPCS"',
        'request_order="GP"',
        'default_charset="UTF-8"',
        'file_uploads=On',
        'upload_max_filesize=1024M',
        'post_max_size=1100M',
        'max_file_uploads=20',
        'allow_url_fopen=On',
        'cgi.force_redirect=0',
        'cgi.fix_pathinfo=1',
        'date.timezone=UTC',
        ('extension_dir="' + (Join-Path $php 'ext') + '"'),
        ('sys_temp_dir="' + $Paths.Tmp + '"'),
        ('upload_tmp_dir="' + $Paths.Tmp + '"'),
        '',
        '; Extensions needed by DMS (backend/composer.json: ext-ldap, sodium; Laravel; the app).',
        '; bcmath, ctype, dom, json, tokenizer, xml, filter, hash, session are built into the Windows build.',
        'extension=curl',
        'extension=fileinfo',
        'extension=gd',
        'extension=intl',
        'extension=ldap',
        'extension=mbstring',
        'extension=openssl',
        'extension=pdo_pgsql',
        'extension=pdo_sqlite',
        'extension=pgsql',
        'extension=sodium',
        'extension=sqlite3',
        'extension=zip',
        'zend_extension=opcache',
        '',
        '[curl]',
        ('curl.cainfo="' + $ca + '"'),
        '[openssl]',
        ('openssl.cafile="' + $ca + '"'),
        '[opcache]',
        'opcache.enable=1',
        'opcache.enable_cli=0',
        'opcache.memory_consumption=192',
        'opcache.interned_strings_buffer=16',
        'opcache.max_accelerated_files=20000',
        'opcache.validate_timestamps=1',
        'opcache.revalidate_freq=2',
        '[Session]',
        'session.use_strict_mode=1',
        'session.cookie_httponly=1'
    )
    return (($lines -join "`n") + "`n")
}

function New-Caddyfile {
    # Returns the Caddyfile text. Port = HTTP port; with -Tls also TlsPort and the certificate files.
    param(
        [hashtable]$Paths, [int]$Port, [int]$Workers, [int]$BasePort,
        [bool]$Tls, [int]$TlsPort, [bool]$Identity, [int]$InternalPort
    )
    $root = ConvertTo-ForwardSlash $Paths.PublicDir
    $upstreams = (0..($Workers - 1) | ForEach-Object { '127.0.0.1:' + ($BasePort + $_) }) -join ' '
    $cert = ConvertTo-ForwardSlash (Join-Path $Paths.PkiDeploy 'fullchain.pem')
    $key = ConvertTo-ForwardSlash (Join-Path $Paths.PkiDeploy 'privkey.pem')

    $text = @'
# Managed by deploy/windows/install.ps1 - regenerated on install/upgrade/-EnableTls. Edits are lost.
# Caddy (Apache-2.0) in front of the php-cgi pool (service DmsPhp, loopback ports @@FIRSTPORT@@ and up).
{
	admin off
	auto_https off
	persist_config off
	servers {
		protocols h1 h2
	}
}

(dms_php) {
	php_fastcgi @@UPSTREAMS@@ {
		lb_policy least_conn
		dial_timeout 5s
		read_timeout 300s
		write_timeout 300s
		# Mutual-TLS headers are ALWAYS set here, overriding anything a client sends (the application trusts them for mTLS).
		# They stay NONE until mutual TLS is configured on the proxy (see the commented block in the TLS site below).
		env HTTP_X_SSL_CLIENT_VERIFY NONE
		env HTTP_X_SSL_CLIENT_SERIAL ""
		env HTTP_X_SSL_CLIENT_FINGERPRINT ""
	}
}

(dms_site) {
	root * @@ROOT@@
	encode zstd gzip
	# Package files (Software packages, PaperCut client) may be up to 1 GB (dms.max_package_artifact_kb): only their two upload
	# addresses take request bodies that large; every other address stops at 100 MB.
	@dms_package_upload path_regexp dms_package_upload ^/admin/(packages/[0-9A-Fa-f-]+/versions|printing/papercut-client/upload)$
	@dms_other_request not path_regexp dms_other_request ^/admin/(packages/[0-9A-Fa-f-]+/versions|printing/papercut-client/upload)$
	request_body @dms_package_upload {
		max_size 1100MB
	}
	request_body @dms_other_request {
		max_size 100MB
	}
	header {
		X-Frame-Options "SAMEORIGIN"
		X-Content-Type-Options "nosniff"
		Referrer-Policy "strict-origin-when-cross-origin"
		-Server
	}
	@hidden {
		path_regexp hidden /\.
		not path /.well-known/*
	}
	handle @hidden {
		respond 404
	}
	handle {
		import dms_php
		file_server
	}
}

'@
    if (-not $Tls) {
        $text += @'
:@@PORT@@ {
	import dms_site
}

'@
    }
    else {
        $text += @'
:@@TLSPORT@@ {
	tls @@CERT@@ @@KEY@@
	# Optional mutual TLS for agents (Settings > Certificates & trust). Only together with the matching
	# env lines in (dms_php): use SUCCESS and {http.request.tls.client.serial} when the mode is require_and_verify.
	#tls @@CERT@@ @@KEY@@ {
	#	client_auth {
	#		mode verify_if_given
	#		trusted_ca_cert_file @@CACERT@@
	#	}
	#}
	import dms_site
}

# Plain HTTP only redirects to HTTPS, except the public root certificate (compare its fingerprint out of band).
:@@PORT@@ {
	@rootca path /pki/root-ca.pem
	handle @rootca {
		root * @@ROOT@@
		import dms_php
	}
	handle {
		redir https://{host}@@TLSSUFFIX@@{uri} 301
	}
}

'@
    }
    if ($Identity) {
        $text += @'
# Loopback-only backend channel for the Authentication Service. Serves nothing but /api/v1/identity/; the backend still requires
# the loopback peer AND the local service token.
http://127.0.0.1:@@INTERNALPORT@@ {
	bind 127.0.0.1
	root * @@ROOT@@
	handle /api/v1/identity/* {
		import dms_php
	}
	handle {
		respond 404
	}
}

'@
    }
    $suffix = ''
    if ($TlsPort -ne 443) { $suffix = ':' + $TlsPort }
    $text = $text.Replace('@@FIRSTPORT@@', [string]$BasePort).Replace('@@UPSTREAMS@@', $upstreams).Replace('@@ROOT@@', $root)
    $text = $text.Replace('@@PORT@@', [string]$Port).Replace('@@TLSPORT@@', [string]$TlsPort).Replace('@@TLSSUFFIX@@', $suffix)
    $text = $text.Replace('@@CERT@@', $cert).Replace('@@KEY@@', $key).Replace('@@INTERNALPORT@@', [string]$InternalPort)
    $text = $text.Replace('@@CACERT@@', (ConvertTo-ForwardSlash (Join-Path $Paths.PkiDeploy 'ca-chain.pem')))
    return $text
}

function New-WinSwXml {
    param(
        [string]$Id, [string]$Name, [string]$Description, [string]$Executable, [string]$Arguments,
        [string]$WorkingDirectory, [string]$LogPath, [System.Collections.IDictionary]$Environment, [string[]]$Depend = @()
    )
    $e = { param($s) [System.Security.SecurityElement]::Escape([string]$s) }
    $sb = New-Object System.Text.StringBuilder
    [void]$sb.AppendLine('<?xml version="1.0" encoding="UTF-8"?>')
    [void]$sb.AppendLine('<!-- Managed by deploy/windows/install.ps1 (WinSW, MIT). Regenerated on install/upgrade. -->')
    [void]$sb.AppendLine('<service>')
    [void]$sb.AppendLine('  <id>' + (& $e $Id) + '</id>')
    [void]$sb.AppendLine('  <name>' + (& $e $Name) + '</name>')
    [void]$sb.AppendLine('  <description>' + (& $e $Description) + '</description>')
    [void]$sb.AppendLine('  <executable>' + (& $e $Executable) + '</executable>')
    [void]$sb.AppendLine('  <arguments>' + (& $e $Arguments) + '</arguments>')
    [void]$sb.AppendLine('  <workingdirectory>' + (& $e $WorkingDirectory) + '</workingdirectory>')
    foreach ($k in $Environment.Keys) {
        [void]$sb.AppendLine('  <env name="' + (& $e $k) + '" value="' + (& $e $Environment[$k]) + '"/>')
    }
    foreach ($d in $Depend) { [void]$sb.AppendLine('  <depend>' + (& $e $d) + '</depend>') }
    [void]$sb.AppendLine('  <startmode>Automatic</startmode>')
    [void]$sb.AppendLine('  <onfailure action="restart" delay="5 sec"/>')
    [void]$sb.AppendLine('  <onfailure action="restart" delay="10 sec"/>')
    [void]$sb.AppendLine('  <onfailure action="restart" delay="30 sec"/>')
    [void]$sb.AppendLine('  <resetfailure>1 hour</resetfailure>')
    [void]$sb.AppendLine('  <stoptimeout>20 sec</stoptimeout>')
    [void]$sb.AppendLine('  <logpath>' + (& $e $LogPath) + '</logpath>')
    [void]$sb.AppendLine('  <log mode="roll-by-size">')
    [void]$sb.AppendLine('    <sizeThreshold>10240</sizeThreshold>')
    [void]$sb.AppendLine('    <keepFiles>8</keepFiles>')
    [void]$sb.AppendLine('  </log>')
    [void]$sb.AppendLine('</service>')
    return $sb.ToString()
}

# ------------------------------------------------------------------------------------------------- environment checks

function Assert-Elevated {
    $id = [Security.Principal.WindowsIdentity]::GetCurrent()
    $principal = New-Object Security.Principal.WindowsPrincipal($id)
    if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
        throw 'This installer must run as Administrator. Right-click Windows PowerShell, choose "Run as administrator", and run the command again.'
    }
}

function Assert-Platform {
    if (-not [Environment]::Is64BitOperatingSystem) { throw 'A 64-bit version of Windows is required.' }
    if (-not [Environment]::Is64BitProcess) { throw 'Start the 64-bit Windows PowerShell (not the x86 one).' }
    $build = [Environment]::OSVersion.Version.Build
    if ($build -lt 17763) { throw "Windows Server 2019 / Windows 10 1809 (build 17763) or newer is required. This is build $build." }
}

function Assert-DiskSpace {
    param([string]$Root, [long]$MinBytes = 6GB)
    $drive = Split-Path -Qualifier $Root
    $d = Get-PSDrive -Name $drive.TrimEnd(':') -ErrorAction SilentlyContinue
    if ($d -and $d.Free -lt $MinBytes) {
        throw ("Not enough free space on {0} ({1:N1} GB free, {2:N0} GB needed)." -f $drive, ($d.Free / 1GB), ($MinBytes / 1GB))
    }
}

function Get-PortOwner {
    param([int]$LocalPort)
    $conn = Get-NetTCPConnection -State Listen -LocalPort $LocalPort -ErrorAction SilentlyContinue | Select-Object -First 1
    if (-not $conn) { return $null }
    $p = Get-Process -Id $conn.OwningProcess -ErrorAction SilentlyContinue
    if ($p) { return ('{0} (pid {1})' -f $p.ProcessName, $p.Id) }
    return ('pid {0}' -f $conn.OwningProcess)
}

# --------------------------------------------------------------------------------------------------------- downloads

function Save-VerifiedDownload {
    # Downloads from the first URL that works and checks SHA-256 (and optionally the Authenticode signer). Never keeps a bad file.
    param(
        [string]$Name, [string[]]$Urls, [string]$OutFile, [string]$Sha256, [string]$Signer
    )
    if (-not (Test-Path -LiteralPath (Split-Path -Parent $OutFile))) { New-Item -ItemType Directory -Path (Split-Path -Parent $OutFile) -Force | Out-Null }
    if ((Test-Path -LiteralPath $OutFile) -and $Sha256) {
        if ((Get-FileHash -LiteralPath $OutFile -Algorithm SHA256).Hash -ieq $Sha256) { return }
        Remove-Item -LiteralPath $OutFile -Force
    }
    $lastError = ''
    foreach ($url in $Urls) {
        for ($attempt = 1; $attempt -le 3; $attempt++) {
            $tmp = $OutFile + '.part'
            try {
                Write-Info "downloading $Name ($url)"
                Invoke-WebRequest -UseBasicParsing -Uri $url -OutFile $tmp -TimeoutSec 900
                if ($Sha256) {
                    $actual = (Get-FileHash -LiteralPath $tmp -Algorithm SHA256).Hash
                    if ($actual -ine $Sha256) {
                        Remove-Item -LiteralPath $tmp -Force
                        throw "SHA-256 mismatch for $Name. Expected $Sha256 but the download is $actual. The file was discarded and nothing was installed. Try again; if it persists, the pinned version in install.ps1 may have been replaced upstream."
                    }
                }
                if ($Signer) { Assert-SignedBy -Path $tmp -Signer $Signer -Name $Name }
                Move-Item -LiteralPath $tmp -Destination $OutFile -Force
                return
            }
            catch {
                $lastError = $_.Exception.Message
                if (Test-Path -LiteralPath $tmp) { Remove-Item -LiteralPath $tmp -Force -ErrorAction SilentlyContinue }
                if ($lastError -like 'SHA-256 mismatch*' -or $lastError -like '*Authenticode*') { throw }
                if ($attempt -lt 3) { Start-Sleep -Seconds (2 * $attempt) }
            }
        }
    }
    throw "Could not download $Name from any source. Last error: $lastError"
}

function Assert-SignedBy {
    param([string]$Path, [string]$Signer, [string]$Name)
    $sig = Get-AuthenticodeSignature -LiteralPath $Path
    if ($sig.Status -ne 'Valid') {
        throw "Authenticode signature of $Name is not valid (status: $($sig.Status)). The file was discarded."
    }
    $subject = $sig.SignerCertificate.Subject
    if ($subject -notmatch ('CN=' + [regex]::Escape($Signer) + '(,|$)')) {
        throw "Authenticode signer of $Name is '$subject', expected '$Signer'. The file was discarded."
    }
}

function Expand-ZipTo {
    param([string]$Zip, [string]$Destination, [switch]$StripTopLevel)
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $stage = $Destination + '.new'
    if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
    [System.IO.Compression.ZipFile]::ExtractToDirectory($Zip, $stage)
    $source = $stage
    if ($StripTopLevel) {
        $children = @(Get-ChildItem -LiteralPath $stage)
        if ($children.Count -eq 1 -and $children[0].PSIsContainer) { $source = $children[0].FullName }
    }
    if (Test-Path -LiteralPath $Destination) { Remove-Item -LiteralPath $Destination -Recurse -Force }
    if ($source -eq $stage) { Move-Item -LiteralPath $stage -Destination $Destination }
    else {
        Move-Item -LiteralPath $source -Destination $Destination
        Remove-Item -LiteralPath $stage -Recurse -Force
    }
}

function Test-ToolCurrent {
    param([string]$Dir, [hashtable]$Spec, [string]$MainFile)
    $marker = Join-Path $Dir '.dms-version'
    if (-not ((Test-Path -LiteralPath $marker) -and (Test-Path -LiteralPath $MainFile))) { return $false }
    return ((Get-Content -LiteralPath $marker -Raw).Trim() -eq ($Spec.Version + '|' + $Spec.Sha256))
}

function Set-ToolMarker {
    param([string]$Dir, [hashtable]$Spec)
    Write-TextFile -Path (Join-Path $Dir '.dms-version') -Content ($Spec.Version + '|' + $Spec.Sha256)
}

function Install-ZipTool {
    param([string]$Label, [hashtable]$Spec, [string]$Dest, [string]$MainFile, [switch]$StripTopLevel)
    if (Test-ToolCurrent -Dir $Dest -Spec $Spec -MainFile $MainFile) { Write-Info "$Label $($Spec.Version): already installed"; return }
    $zip = Join-Path $script:P.Dl $Spec.File
    Save-VerifiedDownload -Name "$Label $($Spec.Version)" -Urls $Spec.Urls -OutFile $zip -Sha256 $Spec.Sha256
    Write-Info "installing $Label $($Spec.Version)"
    Expand-ZipTo -Zip $zip -Destination $Dest -StripTopLevel:$StripTopLevel
    if (-not (Test-Path -LiteralPath $MainFile)) { throw "$Label archive did not contain $MainFile" }
    Set-ToolMarker -Dir $Dest -Spec $Spec
}

function Invoke-Native {
    param([string]$File, [string[]]$Arguments = @(), [string]$WorkDir, [string]$What, [int[]]$OkCodes = @(0))
    if ($WorkDir) { Push-Location -LiteralPath $WorkDir }
    try {
        & $File @Arguments
        $code = $LASTEXITCODE
    }
    finally { if ($WorkDir) { Pop-Location } }
    if ($OkCodes -notcontains $code) { throw "$What failed (exit code $code)." }
}

# ---------------------------------------------------------------------------------------------------- prerequisites

function Install-VcRedist {
    $spec = $script:Manifest.VcRedist
    $key = 'HKLM:\SOFTWARE\Microsoft\VisualStudio\14.0\VC\Runtimes\X64'
    $v = Get-ItemProperty -Path $key -ErrorAction SilentlyContinue
    if ($v -and $v.Installed -eq 1 -and $v.Major -eq 14 -and $v.Minor -ge 29) {
        Write-Info "Visual C++ 2015-2022 runtime $($v.Major).$($v.Minor): already installed"
        return
    }
    $file = Join-Path $script:P.Dl $spec.File
    if (Test-Path -LiteralPath $file) { Remove-Item -LiteralPath $file -Force }
    Save-VerifiedDownload -Name 'Visual C++ 2015-2022 x64 redistributable' -Urls $spec.Urls -OutFile $file -Signer $spec.Signer
    Write-Info 'installing the Visual C++ runtime (silent)'
    $p = Start-Process -FilePath $file -ArgumentList '/install', '/quiet', '/norestart' -Wait -PassThru
    # 3010 = installed, restart pending (PHP works without it); 1638 = a newer version is already present.
    if (@(0, 1638, 3010) -notcontains $p.ExitCode) { throw "The Visual C++ redistributable installer failed (exit code $($p.ExitCode))." }
    if ($p.ExitCode -eq 3010) { Write-Warn 'Windows asked for a restart to finish the Visual C++ runtime; DMS will work, but restart when convenient.' }
}

function Install-CaBundle {
    $spec = $script:Manifest.CaBundle
    $target = Join-Path $script:P.Ssl $spec.File
    if (-not (Test-Path -LiteralPath $script:P.Ssl)) { New-Item -ItemType Directory -Path $script:P.Ssl -Force | Out-Null }
    try {
        $shaText = (Invoke-WebRequest -UseBasicParsing -Uri $spec.ShaUrl -TimeoutSec 60).Content
        if ($shaText -is [byte[]]) { $shaText = [System.Text.Encoding]::ASCII.GetString($shaText) }
        if ($shaText -notmatch '^\s*([0-9a-fA-F]{64})') { throw 'unexpected checksum file format' }
        $expected = $Matches[1]
        $tmp = $target + '.part'
        Invoke-WebRequest -UseBasicParsing -Uri $spec.Url -OutFile $tmp -TimeoutSec 120
        if ((Get-FileHash -LiteralPath $tmp -Algorithm SHA256).Hash -ine $expected) {
            Remove-Item -LiteralPath $tmp -Force
            throw 'SHA-256 of cacert.pem does not match the publisher checksum'
        }
        Move-Item -LiteralPath $tmp -Destination $target -Force
        Write-Info 'CA bundle (curl.se) verified against the publisher checksum'
    }
    catch {
        if (Test-Path -LiteralPath $target) { Write-Warn "Could not refresh the CA bundle ($($_.Exception.Message)); keeping the existing one." }
        else { Write-Warn "Could not download the CA bundle ($($_.Exception.Message)). HTTPS calls made by PHP (for example to OpenAI) will fail until $target exists." }
    }
}

function Install-PhpTools {
    $m = $script:Manifest
    Install-ZipTool -Label 'PHP' -Spec $m.Php -Dest $script:P.Php -MainFile $script:P.PhpExe
    Install-CaBundle
    Write-TextFile -Path (Join-Path $script:P.Php 'php.ini') -Content (New-PhpIni -Paths $script:P)
    # Minimal OpenSSL config so PHP's openssl extension never looks for a missing system file.
    Write-TextFile -Path (Join-Path $script:P.Ssl 'openssl.cnf') -Content "[req]`ndistinguished_name=req_dn`n[req_dn]`n"

    $previousPreference = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'   # PHP prints load warnings on stderr; they must not abort before our clearer message
    try { $loaded = & $script:P.PhpExe -c (Join-Path $script:P.Php 'php.ini') -m 2>&1 | ForEach-Object { "$_".Trim() } }
    finally { $ErrorActionPreference = $previousPreference }
    $missing = @($script:RequiredPhpModules | Where-Object { $loaded -notcontains $_ })
    if ($missing.Count -gt 0) { throw "PHP did not load these required extensions: $($missing -join ', '). Check the Visual C++ runtime and $(Join-Path $script:P.Php 'php.ini')." }
    Write-Info 'PHP extensions verified (ldap, sodium, intl, mbstring, openssl, curl, fileinfo, zip, bcmath, pdo_sqlite, pdo_pgsql, gd ...)'

    # Composer: single pinned phar, hash-checked.
    $cs = $m.Composer
    $composerDir = Split-Path -Parent $script:P.Composer
    if (-not (Test-ToolCurrent -Dir $composerDir -Spec $cs -MainFile $script:P.Composer)) {
        $dl = Join-Path $script:P.Dl $cs.File
        Save-VerifiedDownload -Name "Composer $($cs.Version)" -Urls $cs.Urls -OutFile $dl -Sha256 $cs.Sha256
        if (-not (Test-Path -LiteralPath $composerDir)) { New-Item -ItemType Directory -Path $composerDir -Force | Out-Null }
        Copy-Item -LiteralPath $dl -Destination $script:P.Composer -Force
        Set-ToolMarker -Dir $composerDir -Spec $cs
        Write-Info "installed Composer $($cs.Version)"
    }
    else { Write-Info "Composer $($cs.Version): already installed" }
}

function Install-BaseTools {
    $m = $script:Manifest
    Install-ZipTool -Label 'MinGit' -Spec $m.MinGit -Dest $script:P.Git -MainFile $script:P.GitExe
    Install-PhpTools
    Install-ZipTool -Label 'Node.js' -Spec $m.Node -Dest $script:P.Node -MainFile (Join-Path $script:P.Node 'node.exe') -StripTopLevel
    Install-ZipTool -Label 'Caddy' -Spec $m.Caddy -Dest $script:P.Caddy -MainFile $script:P.CaddyExe

    $w = $m.WinSW
    $winswDir = Split-Path -Parent $script:P.WinSW
    if (-not (Test-ToolCurrent -Dir $winswDir -Spec $w -MainFile $script:P.WinSW)) {
        $dl = Join-Path $script:P.Dl $w.File
        Save-VerifiedDownload -Name "WinSW $($w.Version)" -Urls $w.Urls -OutFile $dl -Sha256 $w.Sha256
        if (-not (Test-Path -LiteralPath $winswDir)) { New-Item -ItemType Directory -Path $winswDir -Force | Out-Null }
        Copy-Item -LiteralPath $dl -Destination $script:P.WinSW -Force
        Set-ToolMarker -Dir $winswDir -Spec $w
        Write-Info "installed WinSW $($w.Version)"
    }
    else { Write-Info "WinSW $($w.Version): already installed" }
}

function Install-DotNetSdk {
    $spec = $script:Manifest.DotNetInstall
    $dotnetExe = Join-Path $script:P.DotNet 'dotnet.exe'
    $script8 = Join-Path $script:P.Dl $spec.File
    if (Test-Path -LiteralPath $script8) { Remove-Item -LiteralPath $script8 -Force }
    try {
        Save-VerifiedDownload -Name 'dotnet-install.ps1' -Urls $spec.Urls -OutFile $script8 -Signer $spec.Signer
        Write-Info ".NET SDK $($spec.Channel) via Microsoft's dotnet-install.ps1 (it verifies the SDK against Microsoft checksums)"
        $args2 = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', $script8, '-Channel', $spec.Channel, '-InstallDir', $script:P.DotNet, '-Architecture', 'x64', '-NoPath')
        Invoke-Native -File (Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe') -Arguments $args2 -What 'dotnet-install.ps1'
    }
    catch {
        if (Test-Path -LiteralPath $dotnetExe) { Write-Warn "Could not update the .NET SDK ($($_.Exception.Message)); keeping the installed one." }
        else { throw }
    }
    if (-not (Test-Path -LiteralPath $dotnetExe)) { throw ".NET SDK installation did not produce $dotnetExe" }
}

# --------------------------------------------------------------------------------------------------- directories, ACLs

function Grant-Access {
    param([string]$Path, [string[]]$Accounts, [string]$Rights, [switch]$NoInherit)
    if (-not (Test-Path -LiteralPath $Path)) { return }
    foreach ($a in $Accounts) {
        if ($NoInherit) { $spec = "${a}:(${Rights})" } else { $spec = "${a}:(OI)(CI)(${Rights})" }
        & icacls.exe $Path /grant $spec | Out-Null
        if ($LASTEXITCODE -ne 0) { throw "icacls could not grant $Rights on $Path to $a" }
    }
}

function Initialize-Root {
    $root = $script:P.Root
    $marker = $script:P.Marker
    if (Test-Path -LiteralPath $root) {
        $hasMarker = Test-Path -LiteralPath $marker
        $items = @(Get-ChildItem -LiteralPath $root -Force -ErrorAction SilentlyContinue)
        if (-not $hasMarker -and $items.Count -gt 0) {
            throw "$root already exists and is not a DMS installation folder (no .dms-install marker). Pick an empty folder with -Dir, or remove it."
        }
        if ($hasMarker) { return }
    }
    else { New-Item -ItemType Directory -Path $root -Force | Out-Null }
    # First creation: only SYSTEM and Administrators (by SID, so it works on any Windows language). Without this, a folder created
    # directly under C:\ would be writable by every signed-in user, and it will hold .env with APP_KEY.
    & icacls.exe $root /inheritance:r | Out-Null
    & icacls.exe $root /grant:r '*S-1-5-18:(OI)(CI)F' '*S-1-5-32-544:(OI)(CI)F' | Out-Null
    if ($LASTEXITCODE -ne 0) { throw "Could not set permissions on $root" }
    Write-TextFile -Path $marker -Content ("DMS installation folder. Created {0:u}. Do not delete this file.`n" -f (Get-Date))
}

function Initialize-Directories {
    $p = $script:P
    $dirs = @($p.Repo, $p.Shared, $p.Tools, $p.Bin, $p.Scripts, $p.Dl, $p.Logs, $p.Services, $p.Secrets, $p.Runtime, $p.Tmp, $p.Backups,
        (Join-Path $p.Runtime 'caddy'), (Join-Path $p.Runtime 'composer'), (Join-Path $p.Runtime 'composer-cache'),
        (Join-Path $p.Runtime 'npm-cache'), (Join-Path $p.Runtime 'dotnet-home'), (Join-Path $p.Runtime 'nuget'),
        $p.Storage, (Join-Path $p.Storage 'app'), (Join-Path $p.Storage 'app\public'), (Join-Path $p.Storage 'app\keys'),
        $p.PkiDeploy, $p.IdentityDir, (Join-Path $p.Storage 'database'), (Join-Path $p.Storage 'runtime'),
        (Join-Path $p.Storage 'framework'), (Join-Path $p.Storage 'framework\cache'), (Join-Path $p.Storage 'framework\cache\data'),
        (Join-Path $p.Storage 'framework\sessions'), (Join-Path $p.Storage 'framework\views'), (Join-Path $p.Storage 'framework\testing'),
        (Join-Path $p.Storage 'logs'))
    foreach ($d in $dirs) { if (-not (Test-Path -LiteralPath $d)) { New-Item -ItemType Directory -Path $d -Force | Out-Null } }
}

function Set-ServiceAcls {
    # Services run as virtual accounts (NT SERVICE\<name>): no password to manage, no domain rights, and each gets only what it needs.
    param([bool]$Identity)
    $p = $script:P
    $php = @('NT SERVICE\DmsPhp', 'NT SERVICE\DmsQueue', 'NT SERVICE\DmsScheduler')
    $stamp = 'acl-v1|identity=' + $Identity
    $stampFile = Join-Path $p.Runtime 'acl.stamp'
    if ((Test-Path -LiteralPath $stampFile) -and ((Get-Content -LiteralPath $stampFile -Raw).Trim() -eq $stamp)) {
        Write-Info 'service permissions already in place'
        return
    }
    Write-Info 'granting each service account only the folders it needs'
    foreach ($d in @($p.Repo, $p.Tools, $p.Services)) { Grant-Access -Path $d -Accounts $php -Rights 'RX' }
    foreach ($d in @($p.Shared, $p.Logs, (Join-Path $p.Repo 'agent'), (Join-Path $p.Repo 'freeze'),
            (Join-Path $p.App 'bootstrap\cache'), (Join-Path $p.PublicDir 'uploads'))) {
        Grant-Access -Path $d -Accounts $php -Rights 'M'
    }
    $web = @('NT SERVICE\DmsWeb')
    Grant-Access -Path $p.Caddy -Accounts $web -Rights 'RX'
    Grant-Access -Path $p.Services -Accounts $web -Rights 'RX'
    Grant-Access -Path $p.PublicDir -Accounts $web -Rights 'RX'
    Grant-Access -Path (Join-Path $p.Storage 'app\public') -Accounts $web -Rights 'RX'
    Grant-Access -Path $p.PkiDeploy -Accounts $web -Rights 'R'
    Grant-Access -Path $p.Logs -Accounts $web -Rights 'M'
    Grant-Access -Path (Join-Path $p.Runtime 'caddy') -Accounts $web -Rights 'M'
    if ($Identity) {
        $id = @('NT SERVICE\DmsAuthService')
        foreach ($d in @($p.Identity, $p.DotNet, $p.Services)) { Grant-Access -Path $d -Accounts $id -Rights 'RX' }
        foreach ($d in @($p.PkiDeploy, $p.IdentityDir)) { Grant-Access -Path $d -Accounts $id -Rights 'R' }
        Grant-Access -Path $p.Logs -Accounts $id -Rights 'M'
    }
    if (Test-Path -LiteralPath $p.PgData) { Grant-Access -Path $p.PgData -Accounts @('*S-1-5-20') -Rights 'F' }
    if (Test-Path -LiteralPath $p.Pg) { Grant-Access -Path $p.Pg -Accounts @('*S-1-5-20') -Rights 'RX' }
    Write-TextFile -Path $stampFile -Content $stamp
}

# ------------------------------------------------------------------------------------------------------------ state

function Read-State {
    if (Test-Path -LiteralPath $script:P.State) {
        try { return (Get-Content -LiteralPath $script:P.State -Raw | ConvertFrom-Json) } catch { return $null }
    }
    return $null
}

function Save-State {
    param([hashtable]$Cfg, [string]$Commit)
    $obj = [ordered]@{
        schema       = 1
        ref          = $Cfg.Ref
        commit       = $Commit
        repo         = $Cfg.Repo
        url          = $Cfg.Url
        port         = $Cfg.Port
        tlsPort      = $Cfg.TlsPort
        tls          = [bool]$Cfg.Tls
        database     = $Cfg.Database
        withIdentity = [bool]$Cfg.WithIdentity
        authPort     = $Cfg.AuthPort
        phpWorkers   = $Cfg.PhpWorkers
        updatedAt    = (Get-Date).ToUniversalTime().ToString('o')
        versions     = [ordered]@{
            php = $script:Manifest.Php.Version; composer = $script:Manifest.Composer.Version; node = $script:Manifest.Node.Version
            caddy = $script:Manifest.Caddy.Version; winsw = $script:Manifest.WinSW.Version; mingit = $script:Manifest.MinGit.Version
        }
    }
    Write-TextFile -Path $script:P.State -Content ($obj | ConvertTo-Json -Depth 5)
}

# ---------------------------------------------------------------------------------------------------- process env

function Initialize-ProcessEnv {
    $p = $script:P
    $parts = @($p.Bin, $p.Php, $p.Node, (Join-Path $p.Git 'cmd'))
    if (Test-Path -LiteralPath (Join-Path $p.DotNet 'dotnet.exe')) { $parts += $p.DotNet }
    if (-not $env:PATH.StartsWith($p.Bin + ';')) { $env:PATH = (($parts + @($env:PATH)) -join ';') }
    $env:PHPRC = $p.Php
    $env:LARAVEL_STORAGE_PATH = $p.Storage
    $env:COMPOSER_HOME = Join-Path $p.Runtime 'composer'
    $env:COMPOSER_CACHE_DIR = Join-Path $p.Runtime 'composer-cache'
    $env:COMPOSER_NO_INTERACTION = '1'
    $env:COMPOSER_ALLOW_SUPERUSER = '1'
    $env:NPM_CONFIG_CACHE = Join-Path $p.Runtime 'npm-cache'
    $env:NPM_CONFIG_UPDATE_NOTIFIER = 'false'
    $env:NPM_CONFIG_FUND = 'false'
    $env:NPM_CONFIG_AUDIT = 'false'
    $env:OPENSSL_CONF = Join-Path $p.Ssl 'openssl.cnf'
    $env:AGENT_BUILD_REPO_PATH = Join-Path $p.Repo 'agent'
    $env:DOTNET_ROOT = $p.DotNet
    $env:DOTNET_CLI_HOME = Join-Path $p.Runtime 'dotnet-home'
    $env:NUGET_PACKAGES = Join-Path $p.Runtime 'nuget'
    $env:DOTNET_CLI_TELEMETRY_OPTOUT = '1'
    $env:DOTNET_NOLOGO = '1'
    $env:DOTNET_SKIP_FIRST_TIME_EXPERIENCE = '1'
}

function Write-CommandShims {
    $p = $script:P
    $cr = "`n"
    $composerCmd = '@echo off' + $cr + '"%~dp0..\php\php.exe" "%~dp0..\composer\composer.phar" %*' + $cr
    Write-TextFile -Path (Join-Path $p.Bin 'composer.cmd') -Content $composerCmd -Crlf
    $artisan = @(
        '@echo off',
        'rem Runs "php artisan ..." for the DMS installation with the same environment the services use.',
        'rem Example: C:\DMS\tools\bin\dms-artisan.cmd dms:setup --web',
        'setlocal',
        ('set "PHPRC=' + $p.Php + '"'),
        ('set "LARAVEL_STORAGE_PATH=' + $p.Storage + '"'),
        ('set "OPENSSL_CONF=' + (Join-Path $p.Ssl 'openssl.cnf') + '"'),
        ('set "AGENT_BUILD_REPO_PATH=' + (Join-Path $p.Repo 'agent') + '"'),
        ('cd /d "' + $p.App + '"'),
        ('"' + $p.PhpExe + '" artisan %*')
    ) -join $cr
    Write-TextFile -Path (Join-Path $p.Bin 'dms-artisan.cmd') -Content ($artisan + $cr) -Crlf
}

# ---------------------------------------------------------------------------------------------------------- git/app

function Sync-Repository {
    param([hashtable]$Cfg)
    $p = $script:P
    if (-not (Test-Path -LiteralPath $p.GitExe)) { throw 'Git is not installed.' }
    $git = @('-c', "safe.directory=$($p.Repo -replace '\\','/')", '-c', 'core.longpaths=true', '-c', 'core.autocrlf=false')
    if (-not (Test-Path -LiteralPath (Join-Path $p.Repo '.git'))) {
        Invoke-Native -File $p.GitExe -Arguments ($git + @('init', '-q', $p.Repo)) -What 'git init'
        Invoke-Native -File $p.GitExe -Arguments ($git + @('-C', $p.Repo, 'remote', 'add', 'origin', $Cfg.Repo)) -What 'git remote add'
    }
    else {
        Invoke-Native -File $p.GitExe -Arguments ($git + @('-C', $p.Repo, 'remote', 'set-url', 'origin', $Cfg.Repo)) -What 'git remote set-url'
    }
    Write-Info "fetching $($Cfg.Ref) from $($Cfg.Repo)"
    Invoke-Native -File $p.GitExe -Arguments ($git + @('-C', $p.Repo, 'fetch', '--depth', '1', '--no-tags', '--quiet', 'origin', $Cfg.Ref)) `
        -What "git fetch of '$($Cfg.Ref)' (does that branch or tag exist in $($Cfg.Repo)?)"
    Invoke-Native -File $p.GitExe -Arguments ($git + @('-C', $p.Repo, 'checkout', '--force', '--detach', '--quiet', 'FETCH_HEAD')) -What 'git checkout'
    $commit = & $p.GitExe @git -C $p.Repo rev-parse HEAD
    if (-not (Test-Path -LiteralPath (Join-Path $p.App 'artisan'))) { throw "The checkout has no backend\artisan: '$($Cfg.Ref)' is not a DMS ref." }
    if (-not (Test-Path -LiteralPath (Join-Path $p.Repo 'deploy\windows\php-pool.ps1'))) {
        throw "Ref '$($Cfg.Ref)' does not contain deploy\windows\ (the Windows installer). Use a branch or tag that includes it."
    }
    return ([string]$commit).Trim()
}

function Initialize-EnvFile {
    param([hashtable]$Cfg)
    $p = $script:P
    $first = -not (Test-Path -LiteralPath $p.Env)
    if ($first) {
        $template = Join-Path $p.Repo 'deploy\docker\laravel.env.example'
        if (-not (Test-Path -LiteralPath $template)) { $template = Join-Path $p.App '.env.example' }
        Copy-Item -LiteralPath $template -Destination $p.Env
        Write-TextFile -Path $p.Env -Content ((Get-Content -LiteralPath $p.Env -Raw) -replace "`r`n", "`n")
    }
    if (-not (Get-EnvFileValue $p.Env 'APP_KEY')) {
        Set-EnvFileValue $p.Env 'APP_KEY' (New-AppKey)
        Write-Warn "A new APP_KEY was generated in $($p.Env). It encrypts the CA and signing keys: back up the shared folder and never lose it."
    }
    $storageFs = ConvertTo-ForwardSlash $p.Storage
    if ($first) {
        Set-EnvFileValue $p.Env 'APP_ENV' 'production'
        Set-EnvFileValue $p.Env 'APP_DEBUG' 'false'
        Set-EnvFileValue $p.Env 'QUEUE_CONNECTION' 'database'
        Set-EnvFileValue $p.Env 'CACHE_STORE' 'database'
        Set-EnvFileValue $p.Env 'SESSION_DRIVER' 'database'
        Set-EnvFileValue $p.Env 'SESSION_SECURE_COOKIE' 'false'
        Set-EnvFileValue $p.Env 'LOG_STACK' 'daily'
        Set-EnvFileValue $p.Env 'DMS_SEED_ADMIN_PASSWORD' (Get-RandomString 32)
        Set-EnvFileValue $p.Env 'AGENT_BACKEND_WORKDIR' (ConvertTo-ForwardSlash (Join-Path $p.App 'agent-backend'))
        Set-EnvFileValue $p.Env 'AGENT_BACKEND_HOST' '127.0.0.1'
        if ($Cfg.Database -eq 'sqlite') {
            Set-EnvFileValue $p.Env 'DB_CONNECTION' 'sqlite'
            Set-EnvFileValue $p.Env 'DB_DATABASE' "$storageFs/database/database.sqlite"
        }
        else {
            Set-EnvFileValue $p.Env 'DB_CONNECTION' 'pgsql'
            Set-EnvFileValue $p.Env 'DB_HOST' '127.0.0.1'
            Set-EnvFileValue $p.Env 'DB_PORT' '5432'
            Set-EnvFileValue $p.Env 'DB_DATABASE' 'dms'
            Set-EnvFileValue $p.Env 'DB_USERNAME' 'dms'
            Set-EnvFileValue $p.Env 'DB_PASSWORD' (Get-RandomString 32)
        }
    }
    if ($Cfg.Url) { Set-EnvFileValue $p.Env 'APP_URL' $Cfg.Url }
    Set-EnvFileValue $p.Env 'AGENT_BUILD_REPO_PATH' (ConvertTo-ForwardSlash (Join-Path $p.Repo 'agent'))
    if ($Cfg.Database -eq 'sqlite') {
        $db = Join-Path $p.Storage 'database\database.sqlite'
        if (-not (Test-Path -LiteralPath $db)) { New-Item -ItemType File -Path $db -Force | Out-Null }
    }
    # Laravel reads <app>\.env: link it to the shared copy so the repository checkout stays clean and upgrades never touch it.
    $link = Join-Path $p.App '.env'
    $item = Get-Item -LiteralPath $link -Force -ErrorAction SilentlyContinue
    $linked = $false
    if ($item -and $item.LinkType -eq 'SymbolicLink' -and (@($item.Target) -contains $p.Env)) { $linked = $true }
    if (-not $linked) {
        if ($item) { Remove-Item -LiteralPath $link -Force }
        try { New-Item -ItemType SymbolicLink -Path $link -Target $p.Env | Out-Null }
        catch {
            Write-Warn 'Could not create a symbolic link for .env; using a hard link instead.'
            New-Item -ItemType HardLink -Path $link -Target $p.Env | Out-Null
        }
    }
}

function Invoke-ApplicationBuild {
    $p = $script:P
    Write-Step 'Installing PHP dependencies (composer install --no-dev -o)'
    Invoke-Native -File $p.PhpExe -Arguments @($p.Composer, 'install', '--no-dev', '--optimize-autoloader', '--prefer-dist', '--no-interaction', '--no-progress') `
        -WorkDir $p.App -What 'composer install'
    Write-Step 'Building the web assets (npm ci && npm run build)'
    $npm = Join-Path $p.Node 'npm.cmd'
    Invoke-Native -File $npm -Arguments @('ci', '--no-audit', '--no-fund') -WorkDir $p.App -What 'npm ci'
    Invoke-Native -File $npm -Arguments @('run', 'build') -WorkDir $p.App -What 'npm run build'
    if (-not (Test-Path -LiteralPath (Join-Path $p.PublicDir 'build\manifest.json'))) { throw 'npm run build finished but public\build\manifest.json is missing.' }
}

function Invoke-Artisan {
    param([string[]]$Arguments, [string]$What, [switch]$Capture, [int[]]$OkCodes = @(0))
    $p = $script:P
    Push-Location -LiteralPath $p.App
    try {
        if ($Capture) { $out = & $p.PhpExe 'artisan' @Arguments } else { & $p.PhpExe 'artisan' @Arguments }
        $code = $LASTEXITCODE
    }
    finally { Pop-Location }
    if ($OkCodes -notcontains $code) { throw "$What failed (exit code $code). See the output above and $($p.Storage)\logs." }
    if ($Capture) { return $out }
}

function Initialize-Database {
    $p = $script:P
    Write-Step 'Migrating the database'
    Invoke-Artisan -Arguments @('migrate', '--force', '--no-interaction') -What 'php artisan migrate'
    Invoke-Artisan -Arguments @('storage:link', '--force', '--no-interaction') -What 'php artisan storage:link' -OkCodes @(0, 1)
    Invoke-Artisan -Arguments @('config:cache', '--no-interaction') -What 'php artisan config:cache'
    # The agent trust root signs the command keys the PCs verify; without it every freshly installed agent fails every job
    # (E_SIG_UNKNOWN_KID). Idempotent: nothing is created when one exists, nothing is rotated, and a server that already has
    # enrolled PCs is only warned about. A failure is shown loudly but never undoes an otherwise good install or upgrade.
    try {
        Invoke-Artisan -Arguments @('dms:trust-root', 'ensure', '--no-interaction') -What 'php artisan dms:trust-root ensure'
    }
    catch {
        Write-Warn "The agent trust root is missing or unusable: PCs cannot run any job until it is fixed. $($_.Exception.Message) Run: php artisan dms:trust-root ensure, or use Settings > Certificates and trust in the dashboard."
    }
}

# ------------------------------------------------------------------------------------------------------- PostgreSQL

function Install-PostgreSql {
    param([hashtable]$Cfg)
    $p = $script:P
    $spec = $script:Manifest.PostgreSql
    $psql = Join-Path $p.Pg 'bin\psql.exe'
    $svc = 'DmsPostgres'
    $superFile = Join-Path $p.Secrets 'pg-superuser.txt'
    if (-not (Test-Path -LiteralPath $psql)) {
        if (Get-Service -Name $svc -ErrorAction SilentlyContinue) { throw "Service $svc exists but $psql is missing. Remove the service or repair the PostgreSQL installation." }
        Write-Step "Installing PostgreSQL $($spec.Version) (EDB, silent)"
        $installer = Join-Path $p.Dl $spec.File
        Save-VerifiedDownload -Name "PostgreSQL $($spec.Version)" -Urls $spec.Urls -OutFile $installer -Sha256 $spec.Sha256 -Signer $spec.Signer
        $super = Get-RandomString 40
        Write-TextFile -Path $superFile -Content $super
        # The superuser password goes through an option file, not the command line, so it never shows up in a process listing.
        $optFile = Join-Path $p.Dl 'pg-options.txt'
        Write-TextFile -Path $optFile -Content ("superpassword=$super`n")
        try {
            $argList = @('--mode', 'unattended', '--unattendedmodeui', 'none', '--optionfile', $optFile,
                '--prefix', $p.Pg, '--datadir', $p.PgData, '--serverport', '5432', '--servicename', $svc,
                '--enable-components', 'server,commandlinetools', '--disable-components', 'pgAdmin,stackbuilder', '--install_runtimes', '0')
            $proc = Start-Process -FilePath $installer -ArgumentList $argList -Wait -PassThru
        }
        finally { Remove-Item -LiteralPath $optFile -Force -ErrorAction SilentlyContinue }
        if ($proc.ExitCode -ne 0 -or -not (Test-Path -LiteralPath $psql)) {
            throw "The PostgreSQL installer failed (exit code $($proc.ExitCode)). Its log is %TEMP%\install-postgresql.log. Nothing else was changed."
        }
        Remove-Item -LiteralPath $installer -Force -ErrorAction SilentlyContinue
    }
    else { Write-Info 'PostgreSQL: already installed' }

    if (-not (Test-Path -LiteralPath $superFile)) { throw "PostgreSQL is installed but $superFile (superuser password) is missing. Restore it from your records." }
    $super = (Get-Content -LiteralPath $superFile -Raw).Trim()
    $service = Get-Service -Name $svc -ErrorAction Stop
    if ($service.Status -ne 'Running') { Start-Service -Name $svc }
    $service.WaitForStatus('Running', [TimeSpan]::FromSeconds(60))

    $pgIsReady = Join-Path $p.Pg 'bin\pg_isready.exe'
    $ready = $false
    for ($i = 0; $i -lt 30 -and -not $ready; $i++) {
        & $pgIsReady -h 127.0.0.1 -p 5432 | Out-Null
        if ($LASTEXITCODE -eq 0) { $ready = $true } else { Start-Sleep -Seconds 2 }
    }
    if (-not $ready) { throw 'PostgreSQL did not accept connections on 127.0.0.1:5432 in time.' }

    $dbPassword = Get-EnvFileValue $p.Env 'DB_PASSWORD'
    if (-not $dbPassword) { throw "DB_PASSWORD is missing in $($p.Env)." }
    $env:PGPASSWORD = $super
    try {
        $exists = & $psql -h 127.0.0.1 -p 5432 -U postgres -d postgres -v ON_ERROR_STOP=1 -tAc "SELECT 1 FROM pg_roles WHERE rolname='dms'"
        if ($LASTEXITCODE -ne 0) { throw 'Could not connect to PostgreSQL as the superuser.' }
        $verb = 'CREATE'
        if (([string]$exists).Trim() -eq '1') { $verb = 'ALTER' }
        # The new password is sent on stdin so it is not visible in the process list.
        ("$verb ROLE dms LOGIN PASSWORD '$dbPassword';") | & $psql -h 127.0.0.1 -p 5432 -U postgres -d postgres -v ON_ERROR_STOP=1 -q
        if ($LASTEXITCODE -ne 0) { throw 'Could not create/update the dms database role.' }
        $hasDb = & $psql -h 127.0.0.1 -p 5432 -U postgres -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname='dms'"
        if (([string]$hasDb).Trim() -ne '1') {
            & $psql -h 127.0.0.1 -p 5432 -U postgres -d postgres -v ON_ERROR_STOP=1 -q -c 'CREATE DATABASE dms OWNER dms ENCODING ''UTF8'' TEMPLATE template0'
            if ($LASTEXITCODE -ne 0) { throw 'Could not create the dms database.' }
        }
        # Only the DMS server itself talks to the database.
        & $psql -h 127.0.0.1 -p 5432 -U postgres -d postgres -q -c "ALTER SYSTEM SET listen_addresses = '127.0.0.1'" | Out-Null
    }
    finally { Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue }
    Restart-Service -Name $svc -Force
    (Get-Service -Name $svc).WaitForStatus('Running', [TimeSpan]::FromSeconds(60))
    Write-Info 'PostgreSQL ready (127.0.0.1:5432, database dms, role dms)'
}

# ----------------------------------------------------------------------------------------------------------- backup

function New-PreUpgradeBackup {
    param([hashtable]$Cfg)
    $p = $script:P
    $dir = Join-Path $p.Backups ('pre-upgrade-' + (Get-Date -Format 'yyyyMMdd-HHmmss'))
    New-Item -ItemType Directory -Path $dir -Force | Out-Null
    Copy-Item -LiteralPath $p.Env -Destination (Join-Path $dir 'dot-env')
    foreach ($sub in @('keys', 'pki')) {
        $src = Join-Path $p.Storage "app\$sub"
        if (Test-Path -LiteralPath $src) { Copy-Item -LiteralPath $src -Destination (Join-Path $dir $sub) -Recurse -Force }
    }
    $conn = Get-EnvFileValue $p.Env 'DB_CONNECTION'
    if ($conn -eq 'sqlite') {
        $db = Get-EnvFileValue $p.Env 'DB_DATABASE'
        if ($db -and (Test-Path -LiteralPath $db)) {
            foreach ($suffix in @('', '-wal', '-shm')) {
                if (Test-Path -LiteralPath ($db + $suffix)) { Copy-Item -LiteralPath ($db + $suffix) -Destination $dir }
            }
        }
    }
    elseif ($conn -eq 'pgsql') {
        $dump = Join-Path $dir 'database.dump'
        $env:PGPASSWORD = Get-EnvFileValue $p.Env 'DB_PASSWORD'
        try {
            & (Join-Path $p.Pg 'bin\pg_dump.exe') -h 127.0.0.1 -p 5432 -U (Get-EnvFileValue $p.Env 'DB_USERNAME') -d (Get-EnvFileValue $p.Env 'DB_DATABASE') -Fc -f $dump
            if ($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $dump) -or (Get-Item -LiteralPath $dump).Length -eq 0) {
                throw 'The pre-upgrade database dump failed or is empty; aborting before anything is changed.'
            }
        }
        finally { Remove-Item Env:\PGPASSWORD -ErrorAction SilentlyContinue }
    }
    # Keep the ten newest pre-upgrade backups.
    Get-ChildItem -LiteralPath $p.Backups -Directory -Filter 'pre-upgrade-*' | Sort-Object Name -Descending | Select-Object -Skip 10 |
        ForEach-Object { Remove-Item -LiteralPath $_.FullName -Recurse -Force -ErrorAction SilentlyContinue }
    Write-Info "backup written to $dir (it contains APP_KEY and every secret: keep it off this server too)"
    return $dir
}

# ------------------------------------------------------------------------------------------------------------ services

function Test-ServiceInstalled { param([string]$Id) return [bool](Get-Service -Name $Id -ErrorAction SilentlyContinue) }

function Stop-DmsService {
    param([string]$Id)
    $s = Get-Service -Name $Id -ErrorAction SilentlyContinue
    if (-not $s) { return }
    if ($s.Status -ne 'Stopped') {
        try { Stop-Service -Name $Id -Force -ErrorAction Stop } catch { Write-Warn "Stopping $Id : $($_.Exception.Message)" }
        try { (Get-Service -Name $Id).WaitForStatus('Stopped', [TimeSpan]::FromSeconds(45)) } catch { Write-Warn "$Id did not stop in 45 s." }
    }
}

function Stop-AllDmsServices {
    foreach ($id in $script:ServiceIds) { Stop-DmsService -Id $id }
}

function Remove-DmsService {
    param([string]$Id)
    $wrapper = Join-Path $script:P.Services ($Id + '.exe')
    Stop-DmsService -Id $Id
    if (Test-Path -LiteralPath $wrapper) { & $wrapper uninstall | Out-Null } else { & sc.exe delete $Id | Out-Null }
    for ($i = 0; $i -lt 30; $i++) {
        if (-not (Get-Service -Name $Id -ErrorAction SilentlyContinue)) { return }
        Start-Sleep -Seconds 1
    }
    throw "Service $Id is still marked for deletion. Close services.msc / Task Manager windows that show it and run the installer again."
}

function Get-AppServiceEnvironment {
    $p = $script:P
    $sys = $env:SystemRoot
    $pathList = @($p.Bin, $p.Php, (Join-Path $p.Git 'cmd'), (Join-Path $sys 'System32'), $sys, (Join-Path $sys 'System32\Wbem'),
        (Join-Path $sys 'System32\WindowsPowerShell\v1.0'))
    return [ordered]@{
        PATH                       = ($pathList -join ';')
        PHPRC                      = $p.Php
        LARAVEL_STORAGE_PATH       = $p.Storage
        OPENSSL_CONF               = (Join-Path $p.Ssl 'openssl.cnf')
        AGENT_BUILD_REPO_PATH      = (Join-Path $p.Repo 'agent')
        TEMP                       = $p.Tmp
        TMP                        = $p.Tmp
        DOTNET_CLI_HOME            = (Join-Path $p.Runtime 'dotnet-home')
        NUGET_PACKAGES             = (Join-Path $p.Runtime 'nuget')
        DOTNET_CLI_TELEMETRY_OPTOUT = '1'
    }
}

function Get-ServiceDefinitions {
    param([hashtable]$Cfg)
    $p = $script:P
    $ps = Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe'
    $common = '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File '
    $defs = @()
    $dbDepend = @()
    if ($Cfg.Database -eq 'pgsql') { $dbDepend = @('DmsPostgres') }

    $defs += @{
        Id = 'DmsPhp'; Name = 'DMS PHP FastCGI pool'; Description = 'php-cgi workers for the DMS web application (part of DMS).'
        Exe = $ps; WorkDir = $p.App; Env = (Get-AppServiceEnvironment); Depend = $dbDepend
        Args = ($common + '"' + (Join-Path $p.Scripts 'php-pool.ps1') + '" -PhpDir "' + $p.Php + '" -WorkDir "' + $p.PublicDir + '" -Workers ' + $Cfg.PhpWorkers + ' -BasePort ' + $script:PhpBasePort)
    }
    $defs += @{
        Id = 'DmsWeb'; Name = 'DMS web server (Caddy)'; Description = 'Caddy web server for DMS (HTTP/HTTPS, forwards PHP to DmsPhp).'
        Exe = $p.CaddyExe; WorkDir = $p.Caddy; Depend = @('DmsPhp')
        Env = ([ordered]@{ XDG_DATA_HOME = (Join-Path $p.Runtime 'caddy'); XDG_CONFIG_HOME = (Join-Path $p.Runtime 'caddy') })
        Args = ('run --config "' + $p.Caddyfile + '" --adapter caddyfile')
    }
    $defs += @{
        Id = 'DmsQueue'; Name = 'DMS queue worker'; Description = 'Runs DMS background jobs (php artisan queue:work, database queue).'
        Exe = $ps; WorkDir = $p.App; Env = (Get-AppServiceEnvironment); Depend = $dbDepend
        Args = ($common + '"' + (Join-Path $p.Scripts 'dms-worker.ps1') + '" -Kind queue -PhpExe "' + $p.PhpExe + '" -AppDir "' + $p.App + '"')
    }
    $defs += @{
        Id = 'DmsScheduler'; Name = 'DMS scheduler'; Description = 'Runs DMS scheduled tasks (php artisan schedule:work).'
        Exe = $ps; WorkDir = $p.App; Env = (Get-AppServiceEnvironment); Depend = $dbDepend
        Args = ($common + '"' + (Join-Path $p.Scripts 'dms-worker.ps1') + '" -Kind scheduler -PhpExe "' + $p.PhpExe + '" -AppDir "' + $p.App + '"')
    }
    if ($Cfg.WithIdentity) {
        $authEnv = [ordered]@{
            DOTNET_ROOT                               = $p.DotNet
            DOTNET_CLI_TELEMETRY_OPTOUT               = '1'
            ASPNETCORE_ENVIRONMENT                    = 'Production'
            AuthService__Server__Listen               = ('https://0.0.0.0:' + $Cfg.AuthPort)
            AuthService__Server__TlsCertificatePath   = (Join-Path $p.PkiDeploy 'fullchain.pem')
            AuthService__Server__TlsKeyPath           = (Join-Path $p.PkiDeploy 'privkey.pem')
            AuthService__Backend__BaseUrl             = ('http://127.0.0.1:' + $script:InternalPort)
            AuthService__Backend__TokenFile           = (Join-Path $p.IdentityDir 'service.token')
        }
        $defs += @{
            Id = 'DmsAuthService'; Name = 'DMS Authentication Service'; Description = 'Verifies Windows sign-ins against OpenLDAP and aligns Samba AD (part of DMS).'
            Exe = (Join-Path $p.Identity 'Dms.Identity.AuthService.exe'); WorkDir = $p.Identity; Env = $authEnv; Depend = @('DmsWeb'); Args = ''
        }
    }
    return $defs
}

function Install-DmsServices {
    param([hashtable]$Cfg)
    $p = $script:P
    $defs = Get-ServiceDefinitions -Cfg $Cfg
    # Services that are no longer wanted (identity switched off) are removed.
    if (-not $Cfg.WithIdentity -and (Test-ServiceInstalled 'DmsAuthService')) { Remove-DmsService -Id 'DmsAuthService' }
    foreach ($d in $defs) {
        $wrapper = Join-Path $p.Services ($d.Id + '.exe')
        $xmlPath = Join-Path $p.Services ($d.Id + '.xml')
        $xml = New-WinSwXml -Id $d.Id -Name $d.Name -Description $d.Description -Executable $d.Exe -Arguments $d.Args `
            -WorkingDirectory $d.WorkDir -LogPath $p.Logs -Environment $d.Env -Depend $d.Depend
        $current = ''
        if (Test-Path -LiteralPath $xmlPath) { $current = [System.IO.File]::ReadAllText($xmlPath) }
        $installed = Test-ServiceInstalled $d.Id
        if ($installed -and ($current -eq ($xml -replace "`r`n", "`n")) -and (Test-Path -LiteralPath $wrapper)) {
            Write-Info "$($d.Id): configuration unchanged"
            continue
        }
        if ($installed) { Remove-DmsService -Id $d.Id }
        Copy-Item -LiteralPath $p.WinSW -Destination $wrapper -Force
        Write-TextFile -Path $xmlPath -Content $xml
        & $wrapper install | Out-Null
        if ($LASTEXITCODE -ne 0) { throw "WinSW could not register service $($d.Id)." }
        & sc.exe config $d.Id obj= ('NT SERVICE\' + $d.Id) | Out-Null
        if ($LASTEXITCODE -ne 0) { throw "Could not set the virtual service account for $($d.Id)." }
        Write-Info "$($d.Id): registered (automatic start, restart on failure, runs as NT SERVICE\$($d.Id))"
    }
}

function Start-DmsServices {
    param([hashtable]$Cfg)
    $p = $script:P
    $order = @('DmsPhp', 'DmsQueue', 'DmsScheduler', 'DmsWeb')
    foreach ($id in $order) {
        Start-Service -Name $id
        (Get-Service -Name $id).WaitForStatus('Running', [TimeSpan]::FromSeconds(60))
        Write-Info "$id started"
    }
    if ($Cfg.WithIdentity) {
        if ((Test-Path -LiteralPath (Join-Path $p.PkiDeploy 'fullchain.pem')) -and (Test-Path -LiteralPath (Join-Path $p.PkiDeploy 'privkey.pem'))) {
            Start-Service -Name 'DmsAuthService'
            Write-Info 'DmsAuthService started'
        }
        else {
            Write-Warn 'DmsAuthService is installed but not started yet: it needs the server certificate. Finish the setup wizard (certificates step), then run install.ps1 -EnableTls.'
        }
    }
}

# ------------------------------------------------------------------------------------------------------------ firewall

function Set-FirewallRule {
    param([string]$Name, [int]$LocalPort)
    Get-NetFirewallRule -DisplayName $Name -ErrorAction SilentlyContinue | Remove-NetFirewallRule
    New-NetFirewallRule -DisplayName $Name -Group $script:FirewallGroup -Direction Inbound -Protocol TCP -LocalPort $LocalPort -Action Allow -Profile Any | Out-Null
    Write-Info "firewall: allow inbound TCP $LocalPort ($Name)"
}

function Set-FirewallRules {
    param([hashtable]$Cfg)
    Set-FirewallRule -Name 'DMS Web (HTTP)' -LocalPort $Cfg.Port
    if ($Cfg.Tls) { Set-FirewallRule -Name 'DMS Web (HTTPS)' -LocalPort $Cfg.TlsPort }
    if ($Cfg.WithIdentity) { Set-FirewallRule -Name 'DMS Authentication Service' -LocalPort $Cfg.AuthPort }
}

# --------------------------------------------------------------------------------------------------------- health, TLS

function Get-HttpStatus {
    param([string]$Url)
    try {
        $req = [System.Net.HttpWebRequest]::Create($Url)
        $req.AllowAutoRedirect = $false
        $req.Timeout = 15000
        $resp = $req.GetResponse()
        $code = [int]$resp.StatusCode
        $resp.Close()
        return $code
    }
    catch [System.Net.WebException] {
        if ($_.Exception.Response) { return [int]$_.Exception.Response.StatusCode }
        return 0
    }
    catch { return 0 }
}

function Test-DmsHealth {
    param([hashtable]$Cfg)
    for ($i = 0; $i -lt 40; $i++) {
        if ($Cfg.Tls) {
            # HTTP only redirects in TLS mode; the root-certificate route reaches PHP (200, or 404 before a CA exists).
            $code = Get-HttpStatus ("http://127.0.0.1:$($Cfg.Port)/pki/root-ca.pem")
            if ($code -ge 200 -and $code -lt 500) { return $true }
        }
        else {
            if ((Get-HttpStatus ("http://127.0.0.1:$($Cfg.Port)/up")) -eq 200) { return $true }
        }
        Start-Sleep -Seconds 3
    }
    return $false
}

function Write-CaddyConfig {
    param([hashtable]$Cfg)
    $text = New-Caddyfile -Paths $script:P -Port $Cfg.Port -Workers $Cfg.PhpWorkers -BasePort $script:PhpBasePort `
        -Tls ([bool]$Cfg.Tls) -TlsPort $Cfg.TlsPort -Identity ([bool]$Cfg.WithIdentity) -InternalPort $script:InternalPort
    Write-TextFile -Path $script:P.Caddyfile -Content $text
    $env:XDG_DATA_HOME = Join-Path $script:P.Runtime 'caddy'
    $env:XDG_CONFIG_HOME = Join-Path $script:P.Runtime 'caddy'
    Invoke-Native -File $script:P.CaddyExe -Arguments @('validate', '--config', $script:P.Caddyfile, '--adapter', 'caddyfile') -What 'Caddyfile validation'
}

function Register-TlsReloadTask {
    # Caddy loads certificate files at start only. The scheduler renews the server certificate daily (03:25); this task restarts
    # the web server (and the Authentication Service) at 03:40 when the files changed.
    $p = $script:P
    $body = @'
$ErrorActionPreference = 'Stop'
$deploy = '@@DEPLOY@@'
$stamp = '@@STAMP@@'
$files = @((Join-Path $deploy 'fullchain.pem'), (Join-Path $deploy 'privkey.pem'))
foreach ($f in $files) { if (-not (Test-Path -LiteralPath $f)) { exit 0 } }
$sha = [System.Security.Cryptography.SHA256]::Create()
$bytes = @()
foreach ($f in $files) { $bytes += [System.IO.File]::ReadAllBytes($f) }
$hash = [BitConverter]::ToString($sha.ComputeHash([byte[]]$bytes))
$old = ''
if (Test-Path -LiteralPath $stamp) { $old = (Get-Content -LiteralPath $stamp -Raw).Trim() }
if ($hash -ne $old) {
    Restart-Service -Name DmsWeb
    if (Get-Service -Name DmsAuthService -ErrorAction SilentlyContinue) { Restart-Service -Name DmsAuthService }
    [System.IO.File]::WriteAllText($stamp, $hash)
}
'@
    $body = $body.Replace('@@DEPLOY@@', $p.PkiDeploy).Replace('@@STAMP@@', (Join-Path $p.Runtime 'tls.hash'))
    $file = Join-Path $p.Scripts 'reload-tls.ps1'
    Write-TextFile -Path $file -Content $body
    $action = New-ScheduledTaskAction -Execute (Join-Path $env:SystemRoot 'System32\WindowsPowerShell\v1.0\powershell.exe') `
        -Argument ('-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' + $file + '"')
    $trigger = New-ScheduledTaskTrigger -Daily -At '03:40'
    $principal = New-ScheduledTaskPrincipal -UserId 'SYSTEM' -LogonType ServiceAccount -RunLevel Highest
    Register-ScheduledTask -TaskName 'DMS TLS reload' -Action $action -Trigger $trigger -Principal $principal `
        -Description 'Restarts the DMS web server after the server certificate was renewed.' -Force | Out-Null
    Write-Info 'scheduled task "DMS TLS reload" registered (daily 03:40)'
}

function Invoke-EnableTls {
    param([hashtable]$Cfg)
    $p = $script:P
    foreach ($f in @('fullchain.pem', 'privkey.pem')) {
        if (-not (Test-Path -LiteralPath (Join-Path $p.PkiDeploy $f))) {
            throw "No server certificate yet ($($p.PkiDeploy)\$f is missing). Finish the setup wizard (certificates step, internal CA) or run:`n  $($p.Bin)\dms-artisan.cmd dms:pki init --host=<your server name>`nthen run this command again."
        }
    }
    Write-Step 'Switching the web server to HTTPS'
    $Cfg.Tls = $true
    $appUrl = Get-EnvFileValue $p.Env 'APP_URL'
    if (-not $Cfg.Url) {
        $hostName = 'localhost'
        try { $hostName = ([uri]$appUrl).Host } catch { }
        $Cfg.Url = 'https://' + $hostName
        if ($Cfg.TlsPort -ne 443) { $Cfg.Url += ':' + $Cfg.TlsPort }
    }
    Set-EnvFileValue $p.Env 'APP_URL' $Cfg.Url
    Set-EnvFileValue $p.Env 'SESSION_SECURE_COOKIE' 'true'
    Initialize-ProcessEnv
    Write-CaddyConfig -Cfg $Cfg
    Invoke-Artisan -Arguments @('config:cache', '--no-interaction') -What 'php artisan config:cache'
    Set-FirewallRules -Cfg $Cfg
    Register-TlsReloadTask
    Stop-DmsService -Id 'DmsWeb'
    Stop-DmsService -Id 'DmsAuthService'
    Start-Service -Name 'DmsWeb'
    (Get-Service -Name 'DmsWeb').WaitForStatus('Running', [TimeSpan]::FromSeconds(60))
    if ($Cfg.WithIdentity -and (Test-ServiceInstalled 'DmsAuthService')) {
        Start-Service -Name 'DmsAuthService'
        Write-Info 'DmsAuthService started'
    }
    if (-not (Test-DmsHealth -Cfg $Cfg)) { throw "DMS did not answer after the switch. See $($p.Logs)\DmsWeb.err.log" }
    $commit = ''
    $st = Read-State
    if ($st) { $commit = [string]$st.commit }
    Save-State -Cfg $Cfg -Commit $commit
    Write-Host ''
    Write-Host "HTTPS is on: $($Cfg.Url)" -ForegroundColor Green
    Write-Host '  Browsers and PCs must trust the DMS root CA (download it from /pki/root-ca.pem, compare the SHA-256 fingerprint shown in the wizard,'
    Write-Host '  then: certutil -addstore -f Root dms-root-ca.pem  as administrator). HTTP now redirects to HTTPS.'
}

# ------------------------------------------------------------------------------------------------------------ main

function Resolve-Configuration {
    param([System.Collections.IDictionary]$Bound)
    $state = Read-State
    $cfg = @{
        Url = $Url; Ref = $Ref; Dir = $Dir; Port = $Port; TlsPort = $TlsPort; AuthPort = $AuthPort; Database = $Database
        WithIdentity = [bool]$WithIdentity; PhpWorkers = $PhpWorkers; Repo = $Repo; Tls = $false; First = $true
    }
    if ($state) {
        $cfg.First = $false
        foreach ($pair in @(@('Ref', 'ref'), @('Url', 'url'), @('Port', 'port'), @('TlsPort', 'tlsPort'), @('AuthPort', 'authPort'),
                @('PhpWorkers', 'phpWorkers'), @('Repo', 'repo'), @('Database', 'database'))) {
            if (-not $Bound.ContainsKey($pair[0]) -and $state.($pair[1])) { $cfg[$pair[0]] = $state.($pair[1]) }
        }
        if (-not $Bound.ContainsKey('WithIdentity')) { $cfg.WithIdentity = [bool]$state.withIdentity }
        $cfg.Tls = [bool]$state.tls
        if ($Bound.ContainsKey('Database') -and $state.database -and ($Database -ne $state.database)) {
            throw "This installation uses $($state.database); switching to $Database is not supported by the installer. Use the in-app backup/restore instead."
        }
    }
    foreach ($k in @('Port', 'TlsPort', 'AuthPort', 'PhpWorkers')) { $cfg[$k] = [int]$cfg[$k] }
    if ($cfg.Url) { $cfg.Url = $cfg.Url.TrimEnd('/') }
    return $cfg
}

function Invoke-DmsInstall {
    param([System.Collections.IDictionary]$Bound)
    Assert-Elevated
    Assert-Platform
    $script:P = Get-DmsPaths $Dir
    $cfg = Resolve-Configuration -Bound $Bound
    $problems = Test-InstallParameters -Url $cfg.Url -Ref $cfg.Ref -Dir $Dir -Repo $cfg.Repo
    if ($problems.Count -gt 0) { throw ($problems -join "`n") }
    if ($cfg.First -and -not $EnableTls -and -not $SetupToken -and -not $cfg.Url) {
        throw 'First install: -Url is required, for example  -Url https://dms.example.org  (or http://<server-ip>).'
    }
    if ($cfg.Port -eq $cfg.TlsPort -or $cfg.Port -eq $cfg.AuthPort -or $cfg.Port -eq $script:InternalPort -or $cfg.TlsPort -eq $cfg.AuthPort) {
        throw 'Port, TlsPort and AuthPort must all be different (and not 8081, which DMS uses on loopback).'
    }
    Initialize-ProcessEnv

    if ($SetupToken) {
        Invoke-Artisan -Arguments @('dms:setup', '--web', '--no-interaction') -What 'php artisan dms:setup --web'
        return
    }
    if ($EnableTls) {
        if ($cfg.First) { throw 'DMS is not installed yet. Install first, create the CA in the setup wizard, then run -EnableTls.' }
        Invoke-EnableTls -Cfg $cfg
        return
    }

    Initialize-Root
    Initialize-Directories
    $logFile = Join-Path $script:P.Logs ('install-' + (Get-Date -Format 'yyyyMMdd-HHmmss') + '.log')
    try { Start-Transcript -Path $logFile -Force | Out-Null } catch { $logFile = $null }

    $finished = $false
    $tokenOutput = $null
    try {
        Write-Step ("DMS for Windows: {0} (ref {1}) into {2}" -f $(if ($cfg.First) { 'installing' } else { 'upgrading' }), $cfg.Ref, $Dir)
        Write-Info "database: $($cfg.Database); identity service: $($cfg.WithIdentity); HTTP port: $($cfg.Port)"
        Assert-DiskSpace -Root $Dir
        if (-not (Test-ServiceInstalled 'DmsWeb')) {
            $owner = Get-PortOwner -LocalPort $cfg.Port
            if ($owner) { throw "TCP port $($cfg.Port) is already used by $owner. Stop it (for example IIS: iisreset /stop and set the site to manual) or choose another port with -Port." }
        }

        Write-Step 'Checking prerequisites'
        Install-VcRedist
        Write-Step 'Installing tools (pinned versions, checksums verified)'
        Initialize-ProcessEnv
        $webWasRunning = Test-ServiceInstalled 'DmsWeb'
        if ($webWasRunning) { Write-Info 'stopping DMS services for the upgrade'; Stop-AllDmsServices }
        Install-BaseTools
        if ($cfg.WithIdentity) { Install-DotNetSdk }
        Write-CommandShims
        Initialize-ProcessEnv

        Write-Step 'Fetching the application'
        $commit = Sync-Repository -Cfg $cfg
        Write-Info "commit $commit"
        Copy-Item -LiteralPath (Join-Path $script:P.Repo 'deploy\windows\php-pool.ps1') -Destination $script:P.Scripts -Force
        Copy-Item -LiteralPath (Join-Path $script:P.Repo 'deploy\windows\dms-worker.ps1') -Destination $script:P.Scripts -Force

        Write-Step 'Configuration'
        Initialize-EnvFile -Cfg $cfg
        if ($cfg.Database -eq 'pgsql') { Install-PostgreSql -Cfg $cfg }

        if (-not $cfg.First -and -not $SkipBackup) {
            Write-Step 'Backing up before the upgrade'
            $null = New-PreUpgradeBackup -Cfg $cfg
        }

        Invoke-ApplicationBuild
        if ($cfg.WithIdentity) { Publish-IdentityService }
        Initialize-Database
        Write-CaddyConfig -Cfg $cfg

        Write-Step 'Registering and starting Windows services'
        Install-DmsServices -Cfg $cfg
        Set-ServiceAcls -Identity ([bool]$cfg.WithIdentity)
        Set-FirewallRules -Cfg $cfg
        if ($cfg.Tls) { Register-TlsReloadTask }
        Start-DmsServices -Cfg $cfg

        Write-Step 'Health check'
        if (-not (Test-DmsHealth -Cfg $cfg)) {
            throw "DMS did not answer on port $($cfg.Port). See $($script:P.Logs) (DmsWeb.err.log, DmsPhp.out.log, php-error.log) and $($script:P.Storage)\logs."
        }
        Save-State -Cfg $cfg -Commit $commit
        Get-ChildItem -LiteralPath $script:P.Dl -ErrorAction SilentlyContinue | Remove-Item -Recurse -Force -ErrorAction SilentlyContinue
        if ($cfg.First) {
            try { $tokenOutput = Invoke-Artisan -Arguments @('dms:setup', '--web', '--no-interaction') -What 'php artisan dms:setup --web' -Capture }
            catch { $tokenOutput = @("(no token issued: $($_.Exception.Message) Run install.ps1 -SetupToken to try again.)") }
        }
        $finished = $true
    }
    catch {
        if (-not $cfg.First) {
            Write-Host ''
            Write-Host 'The upgrade stopped part-way. Your data was backed up first (see shared\backups\pre-upgrade-*). Fix the error above and run the same command again.' -ForegroundColor Yellow
        }
        throw
    }
    finally {
        if ($logFile) { try { Stop-Transcript | Out-Null } catch { } }
    }

    if ($finished) {
        $uri = [uri]$cfg.Url
        $open = 'http://' + $uri.Host
        if ($cfg.Port -ne 80) { $open += ':' + $cfg.Port }
        Write-Host ''
        Write-Host 'DMS is running.' -ForegroundColor Green
        if ($cfg.First) {
            Write-Host "  Setup wizard:  $open/setup" -ForegroundColor Green
            Write-Host '  One-time setup token (valid 120 minutes; run install.ps1 -SetupToken for a new one):'
            foreach ($line in @($tokenOutput)) { Write-Host "    $line" }
            Write-Host ''
            Write-Host '  Next: finish the wizard (it creates the internal CA), then run install.ps1 -EnableTls to serve HTTPS.'
            if ($cfg.Database -eq 'sqlite') { Write-Host '  Note: SQLite is fine for a lab or a small site; use -Database pgsql for production.' }
        }
        else { Write-Host "  Open: $open" }
        Write-Host "  Install log: $logFile"
        Write-Host "  Tools: $($script:P.Bin)\dms-artisan.cmd <artisan command>    Logs: $($script:P.Logs)"
    }
}

function Publish-IdentityService {
    $p = $script:P
    Write-Step 'Building the DMS Authentication Service (dotnet publish)'
    $proj = Join-Path $p.Repo 'identity\auth-service\src\Dms.Identity.AuthService\Dms.Identity.AuthService.csproj'
    if (-not (Test-Path -LiteralPath $proj)) { throw "Identity service sources not found: $proj" }
    $dotnet = Join-Path $p.DotNet 'dotnet.exe'
    $stage = $p.Identity + '.new'
    if (Test-Path -LiteralPath $stage) { Remove-Item -LiteralPath $stage -Recurse -Force }
    Invoke-Native -File $dotnet -Arguments @('publish', $proj, '-c', 'Release', '-o', $stage, '--nologo', '-v', 'minimal') -What 'dotnet publish'
    if (-not (Test-Path -LiteralPath (Join-Path $stage 'Dms.Identity.AuthService.exe'))) { throw 'dotnet publish did not produce Dms.Identity.AuthService.exe' }
    if (Test-Path -LiteralPath $p.Identity) { Remove-Item -LiteralPath $p.Identity -Recurse -Force }
    Move-Item -LiteralPath $stage -Destination $p.Identity
}

if ($LoadOnly) { return }

try {
    Invoke-DmsInstall -Bound $PSBoundParameters
}
catch {
    Write-Host ''
    Write-Host "ERROR: $($_.Exception.Message)" -ForegroundColor Red
    Write-Host 'Nothing was left half-configured that a re-run cannot repair. The installer is safe to run again.' -ForegroundColor Red
    if ($PSCommandPath) { exit 1 }
    $global:LASTEXITCODE = 1
    return
}
