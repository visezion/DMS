namespace Dms.Freeze.Core.Providers.Uwf;

/// <summary>
/// PowerShell script bodies for the UWF WMI provider (namespace <c>root\standardcimv2\embedded</c>). Class, property and
/// method names are taken from Microsoft Learn ("Unified Write Filter WMI provider reference"): UWF_Filter (CurrentEnabled,
/// NextEnabled, Enable, Disable, RestartSystem), UWF_Volume (CurrentSession, DriveLetter, Protected, Protect, Unprotect,
/// AddExclusion, RemoveExclusion, GetExclusions, CommitFile), UWF_Overlay (OverlayConsumption, AvailableSpace,
/// WarningOverlayThreshold, CriticalOverlayThreshold, SetWarningThreshold, SetCriticalThreshold), UWF_OverlayConfig
/// (CurrentSession, Type 0=RAM 1=DISK, MaximumSize, SetType, SetMaximumSize), UWF_RegistryFilter (CurrentSession,
/// PersistDomainSecretKey, AddExclusion, RemoveExclusion, GetExclusions, CommitRegistry), UWF_Servicing (CurrentSession,
/// ServicingEnabled, Enable, Disable).
/// <para>
/// Scripts receive data only through the <c>$in</c> object (decoded from an environment variable) and never interpolate it
/// into code. Values that end up inside a WQL filter (drive letters) are validated again inside the script.
/// </para>
/// </summary>
internal static class UwfScripts
{
    public const string Namespace = @"root\standardcimv2\embedded";

    /// <summary>Reads every UWF class. Each section carries its own <c>ok</c>/<c>error</c> so one failure does not hide the rest.</summary>
    public const string Read = """
        $ns = 'root\standardcimv2\embedded'
        function Read-Section([scriptblock]$body) {
          try { return [ordered]@{ ok = $true; items = @(& $body) } }
          catch {
            $e = $_.Exception
            $native = ''
            try { $native = [string]$e.NativeErrorCode } catch { }
            return [ordered]@{ ok = $false; error = [ordered]@{ type = $e.GetType().Name; message = $e.Message; native = $native } }
          }
        }
        $result = [ordered]@{ namespace = $ns }
        $result.filter = Read-Section {
          Get-CimInstance -Namespace $ns -ClassName UWF_Filter | ForEach-Object {
            [ordered]@{ Id = [string]$_.Id; CurrentEnabled = $_.CurrentEnabled; NextEnabled = $_.NextEnabled }
          }
        }
        $result.volumes = Read-Section {
          Get-CimInstance -Namespace $ns -ClassName UWF_Volume | ForEach-Object {
            $v = $_
            $names = @(); $ok = $true; $err = $null
            try {
              $r = Invoke-CimMethod -InputObject $v -MethodName GetExclusions
              if ($r.ExcludedFiles) { $names = @($r.ExcludedFiles | ForEach-Object { [string]$_.FileName }) }
            } catch { $ok = $false; $err = $_.Exception.Message }
            [ordered]@{
              CurrentSession = $v.CurrentSession; DriveLetter = [string]$v.DriveLetter; VolumeName = [string]$v.VolumeName
              Protected = $v.Protected; BindByDriveLetter = $v.BindByDriveLetter
              ExclusionsOk = $ok; ExclusionsError = $err; Exclusions = $names
            }
          }
        }
        $result.overlay = Read-Section {
          Get-CimInstance -Namespace $ns -ClassName UWF_Overlay | ForEach-Object {
            [ordered]@{
              OverlayConsumption = $_.OverlayConsumption; AvailableSpace = $_.AvailableSpace
              CriticalOverlayThreshold = $_.CriticalOverlayThreshold; WarningOverlayThreshold = $_.WarningOverlayThreshold
            }
          }
        }
        $result.overlay_config = Read-Section {
          Get-CimInstance -Namespace $ns -ClassName UWF_OverlayConfig | ForEach-Object {
            [ordered]@{ CurrentSession = $_.CurrentSession; Type = $_.Type; MaximumSize = $_.MaximumSize }
          }
        }
        $result.registry = Read-Section {
          Get-CimInstance -Namespace $ns -ClassName UWF_RegistryFilter | ForEach-Object {
            $rf = $_
            $keys = @(); $ok = $true; $err = $null
            try {
              $r = Invoke-CimMethod -InputObject $rf -MethodName GetExclusions
              if ($r.ExcludedKeys) { $keys = @($r.ExcludedKeys | ForEach-Object { [string]$_.RegistryKey }) }
            } catch { $ok = $false; $err = $_.Exception.Message }
            [ordered]@{
              CurrentSession = $rf.CurrentSession; PersistDomainSecretKey = $rf.PersistDomainSecretKey; PersistTSCAL = $rf.PersistTSCAL
              ExclusionsOk = $ok; ExclusionsError = $err; Exclusions = $keys
            }
          }
        }
        $result.servicing = Read-Section {
          Get-CimInstance -Namespace $ns -ClassName UWF_Servicing | ForEach-Object {
            $enabled = $_.ServicingEnabled
            if ($null -eq $enabled) { $enabled = $_.ServiceEnabled }
            [ordered]@{ CurrentSession = $_.CurrentSession; ServicingEnabled = $enabled }
          }
        }
        $result
        """;

    /// <summary>Optional feature state (needs elevation). Language neutral: the enum name, not localised text.</summary>
    public const string FeatureState = """
        $f = Get-WindowsOptionalFeature -Online -FeatureName 'Client-UnifiedWriteFilter'
        [ordered]@{ state = [string]$f.State; restart_needed = [bool]$f.RestartNeeded }
        """;

    private const string StepHelpers = """
        $ns = 'root\standardcimv2\embedded'
        $steps = New-Object System.Collections.ArrayList
        function Add-Step([string]$name, [bool]$ok, [string]$detail) {
          [void]$steps.Add([ordered]@{ step = $name; ok = $ok; detail = $detail })
        }
        function Format-Hr($code) { return ('0x{0:X8}' -f ([uint32]$code)) }
        function Invoke-Uwf($instance, [string]$method, $arguments) {
          if ($null -ne $arguments) { $r = Invoke-CimMethod -InputObject $instance -MethodName $method -Arguments $arguments }
          else { $r = Invoke-CimMethod -InputObject $instance -MethodName $method }
          return [uint32]$r.ReturnValue
        }
        function Test-Drive([string]$drive) { if ($drive -notmatch '^[A-Za-z]:$') { throw 'invalid drive letter' } }
        """;

    /// <summary>Input: <c>{ filter: bool|null, volumes: [{ drive, protect }] }</c>. Volumes first, the filter switch last.</summary>
    public static readonly string ConfigureNextSession = StepHelpers + """

        foreach ($v in @($in.volumes)) {
          $drive = [string]$v.drive
          $verb = 'unprotect'
          if ($v.protect) { $verb = 'protect' }
          $name = "volume.$verb $drive"
          try {
            Test-Drive $drive
            $inst = Get-CimInstance -Namespace $ns -ClassName UWF_Volume -Filter "CurrentSession = False AND DriveLetter = '$drive'"
            if ($null -eq $inst -and $v.protect) {
              $inst = New-CimInstance -Namespace $ns -ClassName UWF_Volume -Property @{ CurrentSession = $false; DriveLetter = $drive }
            }
            if ($null -eq $inst) { Add-Step $name $true 'volume is not known to UWF (already unprotected)'; continue }
            $method = 'Unprotect'
            if ($v.protect) { $method = 'Protect' }
            $rv = Invoke-Uwf $inst $method $null
            Add-Step $name ($rv -eq 0) (Format-Hr $rv)
          } catch { Add-Step $name $false $_.Exception.Message }
        }
        if ($null -ne $in.filter) {
          $name = 'filter.disable'
          if ($in.filter) { $name = 'filter.enable' }
          try {
            $f = Get-CimInstance -Namespace $ns -ClassName UWF_Filter
            if ($null -eq $f) { throw 'UWF_Filter instance not found' }
            $method = 'Disable'
            if ($in.filter) { $method = 'Enable' }
            $rv = Invoke-Uwf $f $method $null
            Add-Step $name ($rv -eq 0) (Format-Hr $rv)
          } catch { Add-Step $name $false $_.Exception.Message }
        }
        [ordered]@{ steps = @($steps) }
        """;

    /// <summary>Input: <c>{ remove: bool, items: [{ drive, path }] }</c> with volume relative paths (<c>\ProgramData\X</c>).</summary>
    public static readonly string FileExclusions = StepHelpers + """

        $method = 'AddExclusion'
        if ($in.remove) { $method = 'RemoveExclusion' }
        foreach ($item in @($in.items)) {
          $drive = [string]$item.drive
          $path = [string]$item.path
          $name = "file.$method $drive$path"
          try {
            Test-Drive $drive
            $inst = Get-CimInstance -Namespace $ns -ClassName UWF_Volume -Filter "CurrentSession = False AND DriveLetter = '$drive'"
            if ($null -eq $inst) {
              if ($in.remove) { Add-Step $name $true 'volume not known to UWF; nothing to remove'; continue }
              $inst = New-CimInstance -Namespace $ns -ClassName UWF_Volume -Property @{ CurrentSession = $false; DriveLetter = $drive }
            }
            $existing = @()
            $g = Invoke-CimMethod -InputObject $inst -MethodName GetExclusions
            if ($g.ExcludedFiles) { $existing = @($g.ExcludedFiles | ForEach-Object { [string]$_.FileName }) }
            $present = $existing -contains $path
            if ($in.remove -and -not $present) { Add-Step $name $true 'not present'; continue }
            if ((-not $in.remove) -and $present) { Add-Step $name $true 'already present'; continue }
            $rv = Invoke-Uwf $inst $method @{ FileName = $path }
            Add-Step $name ($rv -eq 0) (Format-Hr $rv)
          } catch { Add-Step $name $false $_.Exception.Message }
        }
        [ordered]@{ steps = @($steps) }
        """;

    /// <summary>Input: <c>{ remove: bool, keys: [string], persist_domain_secret: bool|null }</c>. Keys use <c>HKEY_LOCAL_MACHINE\...</c>.</summary>
    public static readonly string RegistryExclusions = StepHelpers + """

        $method = 'AddExclusion'
        if ($in.remove) { $method = 'RemoveExclusion' }
        $rf = $null
        try { $rf = Get-CimInstance -Namespace $ns -ClassName UWF_RegistryFilter -Filter 'CurrentSession = False' } catch { Add-Step 'registry.filter' $false $_.Exception.Message }
        if ($null -ne $rf) {
          $existing = @()
          $readOk = $true
          try {
            $g = Invoke-CimMethod -InputObject $rf -MethodName GetExclusions
            if ($g.ExcludedKeys) { $existing = @($g.ExcludedKeys | ForEach-Object { [string]$_.RegistryKey }) }
          } catch { $readOk = $false; Add-Step 'registry.read' $false $_.Exception.Message }
          if ($readOk) {
            foreach ($key in @($in.keys)) {
              $name = "registry.$method $key"
              try {
                $present = $existing -contains [string]$key
                if ($in.remove -and -not $present) { Add-Step $name $true 'not present'; continue }
                if ((-not $in.remove) -and $present) { Add-Step $name $true 'already present'; continue }
                $rv = Invoke-Uwf $rf $method @{ RegistryKey = [string]$key }
                Add-Step $name ($rv -eq 0) (Format-Hr $rv)
              } catch { Add-Step $name $false $_.Exception.Message }
            }
          }
          if ($null -ne $in.persist_domain_secret) {
            $name = "registry.PersistDomainSecretKey=$($in.persist_domain_secret)"
            try {
              Set-CimInstance -InputObject $rf -Property @{ PersistDomainSecretKey = [bool]$in.persist_domain_secret }
              Add-Step $name $true 'set'
            } catch { Add-Step $name $false $_.Exception.Message }
          }
        }
        [ordered]@{ steps = @($steps) }
        """;

    /// <summary>
    /// Input: <c>{ type: 0|1|null, max_size_mb: int|null, warning_mb: int|null, critical_mb: int|null }</c>.
    /// Type and size can only change while UWF is disabled in the current session (Microsoft documentation). While it is enabled, a
    /// request whose type and size equal the next-session <c>UWF_OverlayConfig</c> values (<c>CurrentSession = False</c>) changes
    /// nothing and records a successful <c>unchanged</c> step; a value that differs, or a next-session value that cannot be read, is
    /// refused with <c>filter_enabled_in_current_session</c> (the provider maps it to <c>state_conflict</c>). The engine makes the same
    /// decision before it changes anything else; this is the second line of defence. Thresholds are applied either way.
    /// </summary>
    public static readonly string Overlay = StepHelpers + """

        if ($null -ne $in.type -or $null -ne $in.max_size_mb) {
          try {
            $f = Get-CimInstance -Namespace $ns -ClassName UWF_Filter
            if ($null -eq $f) { throw 'UWF_Filter instance not found' }
            if ($f.CurrentEnabled -eq $true) {
              $same = $false
              try {
                $next = Get-CimInstance -Namespace $ns -ClassName UWF_OverlayConfig -Filter 'CurrentSession = False'
                if ($null -ne $next) {
                  $typeSame = ($null -eq $in.type) -or ($null -ne $next.Type -and [uint32]$next.Type -eq [uint32]$in.type)
                  $sizeSame = ($null -eq $in.max_size_mb) -or ($null -ne $next.MaximumSize -and [uint32]$next.MaximumSize -eq [uint32]$in.max_size_mb)
                  $same = ($typeSame -and $sizeSame)
                }
              } catch { $same = $false }
              if ($same) {
                Add-Step 'overlay.config' $true 'unchanged: the requested overlay type and size are already configured for the next session'
              } else {
                Add-Step 'overlay.config' $false 'filter_enabled_in_current_session: UWF is enabled in the current session and the requested overlay type or size differs from the next session; overlay type and size can only be changed while it is disabled'
              }
            } else {
              $cfg = Get-CimInstance -Namespace $ns -ClassName UWF_OverlayConfig -Filter 'CurrentSession = False'
              if ($null -eq $cfg) { throw 'UWF_OverlayConfig (next session) not found' }
              if ($null -ne $in.max_size_mb) {
                $rv = Invoke-Uwf $cfg 'SetMaximumSize' @{ size = [uint32]$in.max_size_mb }
                Add-Step 'overlay.SetMaximumSize' ($rv -eq 0) (Format-Hr $rv)
              }
              if ($null -ne $in.type) {
                $rv = Invoke-Uwf $cfg 'SetType' @{ type = [uint32]$in.type }
                Add-Step 'overlay.SetType' ($rv -eq 0) (Format-Hr $rv)
              }
            }
          } catch { Add-Step 'overlay.config' $false $_.Exception.Message }
        }
        if ($null -ne $in.warning_mb -or $null -ne $in.critical_mb) {
          try {
            $ov = Get-CimInstance -Namespace $ns -ClassName UWF_Overlay
            if ($null -eq $ov) { throw 'UWF_Overlay instance not found' }
            $criticalFirst = ($null -ne $in.warning_mb -and $null -ne $in.critical_mb -and [uint32]$in.warning_mb -ge [uint32]$ov.CriticalOverlayThreshold)
            $order = @('warning', 'critical')
            if ($criticalFirst) { $order = @('critical', 'warning') }
            foreach ($which in $order) {
              if ($which -eq 'warning' -and $null -ne $in.warning_mb) {
                $rv = Invoke-Uwf $ov 'SetWarningThreshold' @{ size = [uint32]$in.warning_mb }
                Add-Step 'overlay.SetWarningThreshold' ($rv -eq 0) (Format-Hr $rv)
              }
              if ($which -eq 'critical' -and $null -ne $in.critical_mb) {
                $rv = Invoke-Uwf $ov 'SetCriticalThreshold' @{ size = [uint32]$in.critical_mb }
                Add-Step 'overlay.SetCriticalThreshold' ($rv -eq 0) (Format-Hr $rv)
              }
            }
          } catch { Add-Step 'overlay.thresholds' $false $_.Exception.Message }
        }
        [ordered]@{ steps = @($steps) }
        """;

    /// <summary>Input: <c>{ enabled: bool }</c>. Servicing mode for the next session.</summary>
    public static readonly string Servicing = StepHelpers + """

        $name = 'servicing.disable'
        if ($in.enabled) { $name = 'servicing.enable' }
        try {
          $s = Get-CimInstance -Namespace $ns -ClassName UWF_Servicing -Filter 'CurrentSession = False'
          if ($null -eq $s) { throw 'UWF_Servicing (next session) not found' }
          $method = 'Disable'
          if ($in.enabled) { $method = 'Enable' }
          $rv = Invoke-Uwf $s $method $null
          Add-Step $name ($rv -eq 0) (Format-Hr $rv)
        } catch { Add-Step $name $false $_.Exception.Message }
        [ordered]@{ steps = @($steps) }
        """;

    /// <summary>Input: <c>{ drive, path }</c> (volume relative). Commits one file from the overlay.</summary>
    public static readonly string CommitFile = StepHelpers + """

        $drive = [string]$in.drive
        $path = [string]$in.path
        $name = "file.commit $drive$path"
        try {
          Test-Drive $drive
          $inst = Get-CimInstance -Namespace $ns -ClassName UWF_Volume -Filter "CurrentSession = True AND DriveLetter = '$drive'"
          if ($null -eq $inst) { throw "volume $drive is not protected in the current session" }
          $rv = Invoke-Uwf $inst 'CommitFile' @{ FileName = $path }
          Add-Step $name ($rv -eq 0) (Format-Hr $rv)
        } catch { Add-Step $name $false $_.Exception.Message }
        [ordered]@{ steps = @($steps) }
        """;

    /// <summary>Input: <c>{ key, value }</c>. Commits a registry key (and optionally one value) from the overlay.</summary>
    public static readonly string CommitRegistry = StepHelpers + """

        $name = "registry.commit $($in.key)"
        try {
          $rf = Get-CimInstance -Namespace $ns -ClassName UWF_RegistryFilter -Filter 'CurrentSession = True'
          if ($null -eq $rf) { throw 'UWF_RegistryFilter (current session) not found' }
          $valueName = ''
          if ($null -ne $in.value) { $valueName = [string]$in.value }
          $rv = Invoke-Uwf $rf 'CommitRegistry' @{ RegistryKey = [string]$in.key; ValueName = $valueName }
          Add-Step $name ($rv -eq 0) (Format-Hr $rv)
        } catch { Add-Step $name $false $_.Exception.Message }
        [ordered]@{ steps = @($steps) }
        """;

    /// <summary>Restarts through UWF, which is safe even when the overlay is full.</summary>
    public static readonly string SafeRestart = StepHelpers + """

        try {
          $f = Get-CimInstance -Namespace $ns -ClassName UWF_Filter
          if ($null -eq $f) { throw 'UWF_Filter instance not found' }
          $rv = Invoke-Uwf $f 'RestartSystem' $null
          Add-Step 'filter.RestartSystem' ($rv -eq 0) (Format-Hr $rv)
        } catch { Add-Step 'filter.RestartSystem' $false $_.Exception.Message }
        [ordered]@{ steps = @($steps) }
        """;
}
