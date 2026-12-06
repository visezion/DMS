<#
  Pester tests (3.4 syntax, the version Windows ships) for the WinPE recovery runner's logic. External programs (DISM, robocopy, bcdedit,
  bcdboot, mountvol, reg) are replaced by mocking Invoke-Tool; the purge and the personalization run against a folder in TestDrive.
  Run:  Invoke-Pester F:\DMS\project\freeze\recovery\winpe\tests
#>
$runner = Join-Path (Split-Path -Parent $PSScriptRoot) 'dms-recovery-runner.ps1'

Describe 'dms-recovery-runner' {
    . $runner -NoMain

    function New-Volume {
        $vol = Join-Path $TestDrive ([guid]::NewGuid().ToString('N'))
        New-Item -ItemType Directory -Path $vol | Out-Null
        return ($vol.TrimEnd('\') + '\')
    }

    Context 'boot configuration parsing' {
        It 'finds only the loader entries that boot from a VHD' {
            $enum = @"
Windows Boot Loader
-------------------
identifier              {11111111-1111-1111-1111-111111111111}
device                  vhd=[D:]\DMSNative\child-a.vhdx,locate=custom:12000002
path                    \Windows\system32\winload.efi
description             DMS Native (frozen)
osdevice                vhd=[D:]\DMSNative\child-a.vhdx,locate=custom:22000002

Windows Boot Loader
-------------------
identifier              {22222222-2222-2222-2222-222222222222}
device                  partition=C:
path                    \Windows\system32\winload.efi
description             Windows 11

Windows Boot Loader
-------------------
identifier              {33333333-3333-3333-3333-333333333333}
device                  ramdisk=[C:]\DMSRecovery\winpe\boot.wim,{44444444-4444-4444-4444-444444444444}
description             DMS Recovery (WinPE)
"@
            $ids = @(Get-VhdLoaderIds $enum)
            $ids.Count | Should Be 1
            $ids[0] | Should Be '{11111111-1111-1111-1111-111111111111}'
        }
    }

    Context 'purge' {
        It 'keeps the recovery folder and the keep paths, removes the rest, and removes a junction as a link only' {
            $HostRoot = New-Volume
            $script:Pending = [pscustomobject]@{ keep_paths = @('DMSRecovery', 'Persistent') }
            New-Item -ItemType Directory -Path (Join-Path $HostRoot 'DMSRecovery\images') -Force | Out-Null
            Set-Content -LiteralPath (Join-Path $HostRoot 'DMSRecovery\images\baseline-g1.wim') -Value 'image'
            New-Item -ItemType Directory -Path (Join-Path $HostRoot 'Persistent') | Out-Null
            Set-Content -LiteralPath (Join-Path $HostRoot 'Persistent\keep.txt') -Value 'data'
            New-Item -ItemType Directory -Path (Join-Path $HostRoot 'Windows\System32') -Force | Out-Null
            Set-Content -LiteralPath (Join-Path $HostRoot 'Windows\System32\a.dll') -Value 'x'
            New-Item -ItemType Directory -Path (Join-Path $HostRoot 'Users\student') -Force | Out-Null
            Set-Content -LiteralPath (Join-Path $HostRoot 'bootmgr') -Value 'x'
            # A junction back into the recovery folder (like "Documents and Settings" points into the volume): following it would delete the image.
            cmd /c mklink /J "$(Join-Path $HostRoot 'Loop')" "$(Join-Path $HostRoot 'DMSRecovery')" | Out-Null

            Mock Invoke-Tool { [pscustomobject]@{ ExitCode = 1; Output = '' } } -ParameterFilter { $FilePath -eq 'robocopy.exe' }

            $err = Clear-Volume
            $err | Should BeNullOrEmpty
            Test-Path -LiteralPath (Join-Path $HostRoot 'DMSRecovery\images\baseline-g1.wim') | Should Be $true
            Test-Path -LiteralPath (Join-Path $HostRoot 'Persistent\keep.txt') | Should Be $true
            Test-Path -LiteralPath (Join-Path $HostRoot 'Windows') | Should Be $false
            Test-Path -LiteralPath (Join-Path $HostRoot 'Users') | Should Be $false
            Test-Path -LiteralPath (Join-Path $HostRoot 'bootmgr') | Should Be $false
            Test-Path -LiteralPath (Join-Path $HostRoot 'Loop') | Should Be $false
        }

        It 'reports a robocopy failure without touching anything else' {
            $HostRoot = New-Volume
            $script:Pending = [pscustomobject]@{ keep_paths = @() }
            New-Item -ItemType Directory -Path (Join-Path $HostRoot 'Windows') | Out-Null
            Mock Invoke-Tool { [pscustomobject]@{ ExitCode = 16; Output = '' } } -ParameterFilter { $FilePath -eq 'robocopy.exe' }

            Clear-Volume | Should Be 'robocopy exit 16'
            Test-Path -LiteralPath (Join-Path $HostRoot 'Windows') | Should Be $true
        }

        It 'passes the keep names to robocopy and never follows junctions' {
            $HostRoot = New-Volume
            $script:Pending = [pscustomobject]@{ keep_paths = @('Persistent') }
            $script:robo = $null
            Mock Invoke-Tool { $script:robo = $Arguments; [pscustomobject]@{ ExitCode = 0; Output = '' } } -ParameterFilter { $FilePath -eq 'robocopy.exe' }

            Clear-Volume | Out-Null
            ($script:robo -contains '/XJ') | Should Be $true
            ($script:robo -contains '/MIR') | Should Be $true
            ($script:robo -contains (Join-Path $HostRoot 'DMSRecovery')) | Should Be $true
            ($script:robo -contains (Join-Path $HostRoot 'Persistent')) | Should Be $true
        }
    }

    Context 'purge with nested junctions' {
        It 'removes a junction below the root as a link and never deletes what it points to' {
            $HostRoot = New-Volume
            $script:Pending = [pscustomobject]@{ keep_paths = @('DMSRecovery') }
            New-Item -ItemType Directory -Path (Join-Path $HostRoot 'DMSRecovery\images') -Force | Out-Null
            Set-Content -LiteralPath (Join-Path $HostRoot 'DMSRecovery\images\baseline-g1.wim') -Value 'image'
            New-Item -ItemType Directory -Path (Join-Path $HostRoot 'Users\student\AppData') -Force | Out-Null
            Set-Content -LiteralPath (Join-Path $HostRoot 'Users\student\AppData\x.dat') -Value 'x'
            cmd /c mklink /J "$(Join-Path $HostRoot 'Users\student\Back')" "$(Join-Path $HostRoot 'DMSRecovery')" | Out-Null
            cmd /c mklink /J "$(Join-Path $HostRoot 'Users\student\AppData\Deep')" "$(Join-Path $HostRoot 'DMSRecovery\images')" | Out-Null
            # robocopy "fails" softly (exit 1 = copied something) and leaves everything to the fallback.
            Mock Invoke-Tool { [pscustomobject]@{ ExitCode = 1; Output = '' } } -ParameterFilter { $FilePath -eq 'robocopy.exe' }

            Clear-Volume | Should BeNullOrEmpty
            Test-Path -LiteralPath (Join-Path $HostRoot 'Users') | Should Be $false
            Test-Path -LiteralPath (Join-Path $HostRoot 'DMSRecovery\images\baseline-g1.wim') | Should Be $true
        }
    }

    Context 'external programs' {
        It 'does not throw when a tool writes to stderr and returns its exit code and text' {
            $script:LogDir = $null
            $r = Invoke-Tool 'cmd.exe' @('/c', 'echo to-stderr 1>&2 & echo to-stdout & exit 3')
            $r.ExitCode | Should Be 3
            $r.Output | Should Match 'to-stderr'
            $r.Output | Should Match 'to-stdout'
        }

        It 'keeps a recovery password out of tools.log' {
            $dir = Join-Path $TestDrive 'toollogs'
            New-Item -ItemType Directory -Path $dir | Out-Null
            $script:LogDir = $dir
            $key = '111111-222222-333333-444444-555555-666666-777777-888888'
            Invoke-Tool 'cmd.exe' @('/c', 'echo', $key, '-RecoveryPassword', $key) | Out-Null
            $text = Get-Content -LiteralPath (Join-Path $dir 'tools.log') -Raw
            $script:LogDir = $null
            $text | Should Not Match '111111'
            $text | Should Not Match '888888'
            (Hide-Secrets @('-unlock', 'C:', '-RecoveryPassword', $key)) | Should Be '-unlock C: -RecoveryPassword <hidden>'
        }
    }

    Context 'after the purge' {
        # A volume with a staged request; returns its root (the tests assign it to $HostRoot).
        function Initialize-Rig {
            $root = New-Volume
            New-Item -ItemType Directory -Path (Join-Path $root 'DMSRecovery\logs') -Force | Out-Null
            New-Item -ItemType Directory -Path (Join-Path $root 'DMSRecovery\stage\bootstrap') -Force | Out-Null
            Set-Content -LiteralPath (Join-Path $root 'DMSRecovery\stage\unattend.xml') -Value '<unattend/>'
            Set-Content -LiteralPath (Join-Path $root 'DMSRecovery\stage\bootstrap\imaging-bootstrap.ps1') -Value '#'
            return @{
                Root    = $root
                Pending = [pscustomobject]@{ op = 'reimage'; nonce = 'n1'; entry_id = '{33333333-3333-3333-3333-333333333333}'; bitlocker = [pscustomobject]@{ state = 'off' }; personalize = [pscustomobject]@{ unattend = 'stage\unattend.xml'; bootstrap = 'stage\bootstrap'; bcdboot = $true } }
            }
        }

        BeforeEach {
            Mock Test-ImageRequest { @{ Image = 'x.wim'; Index = 1 } }
            Mock Test-VolumeReadable { }
            Mock Write-Result { }
            Mock Clear-Volume { $script:purges++; $null }
            Mock Invoke-Tool { [pscustomobject]@{ ExitCode = 0; Output = '' } }
            Mock Set-BootBackToRecovery { $script:bootBack++ }
        }

        It 'makes the recovery entry the default again and restarts when personalization throws' {
            $rig = Initialize-Rig; $HostRoot = $rig.Root; $script:Pending = $rig.Pending; $script:LogDir = Join-Path $HostRoot 'DMSRecovery\logs'
            $script:PurgeStarted = $false; $script:State = $null; $script:stops = @(); $script:purges = 0; $script:bootBack = 0
            Mock Get-FirmwareType { 'UEFI' }
            Mock Invoke-Personalize { throw 'boom' }
            Mock Stop-Run { $script:stops += ('{0}|{1}' -f $message, $reboot) }

            Invoke-Reimage

            $script:purges | Should Be 1
            $script:bootBack | Should Be 1
            $script:stops.Count | Should Be 1
            $script:stops[0] | Should Match 'boom'
            $script:stops[0] | Should Match '\|True$'
        }

        It 'does the same when the volume cannot even be purged because Clear-Volume throws' {
            $rig = Initialize-Rig; $HostRoot = $rig.Root; $script:Pending = $rig.Pending; $script:LogDir = Join-Path $HostRoot 'DMSRecovery\logs'
            $script:PurgeStarted = $false; $script:State = $null; $script:stops = @(); $script:purges = 0; $script:bootBack = 0
            Mock Get-FirmwareType { 'UEFI' }
            Mock Clear-Volume { throw 'access denied' }
            Mock Stop-Run { $script:stops += ('{0}|{1}' -f $message, $reboot) }

            Invoke-Reimage

            $script:bootBack | Should Be 1
            $script:stops[0] | Should Match 'access denied'
        }

        It 'refuses before the purge when the firmware is not UEFI' {
            $rig = Initialize-Rig; $HostRoot = $rig.Root; $script:Pending = $rig.Pending; $script:LogDir = Join-Path $HostRoot 'DMSRecovery\logs'
            $script:PurgeStarted = $false; $script:State = $null; $script:stops = @(); $script:purges = 0; $script:bootBack = 0
            Mock Get-FirmwareType { 'Legacy' }
            Mock Stop-Run { throw ('STOP ' + $message) }

            { Invoke-Reimage } | Should Throw 'not UEFI'
            $script:purges | Should Be 0
        }

        It 'leaves the recovery entry alone when the crash is before the purge' {
            $rig = Initialize-Rig; $HostRoot = $rig.Root; $script:Pending = $rig.Pending; $script:LogDir = Join-Path $HostRoot 'DMSRecovery\logs'
            $script:PurgeStarted = $false; $script:State = $null; $script:stops = @(); $script:purges = 0; $script:bootBack = 0
            Mock Get-FirmwareType { 'UEFI' }
            Mock Read-State { throw 'state unreadable' }
            Mock Stop-Run { $script:stops += $message }

            { Invoke-Reimage } | Should Throw 'state unreadable'
            $script:purges | Should Be 0
            Stop-AfterCrash 'state unreadable'
            $script:bootBack | Should Be 0
            $script:stops[0] | Should Match 'Nothing more was changed'
        }
    }

    Context 'volume serial number' {
        It 'is read from fsutil without depending on the language' {
            Mock Invoke-Tool { [pscustomobject]@{ ExitCode = 0; Output = "Volumenummer : 0x1A2B3C4D`r`nMax. Komponentenlaenge : 255" } }
            Get-VolumeSerial 'D:\' | Should Be '1a2b3c4d'
        }
    }

    Context 'which volume the request belongs to' {
        It 'accepts a request without a recorded serial number (older engine) without asking the volume' {
            Mock Get-VolumeSerial { 'ffff' }
            Test-HostIdentity 'D:\' ([pscustomobject]@{ op = 'reimage' }) | Should BeNullOrEmpty
            Assert-MockCalled Get-VolumeSerial -Times 0
        }

        It 'accepts the volume whose serial number matches and refuses another one' {
            Mock Get-VolumeSerial { 'a1b2c3d4' }
            Test-HostIdentity 'D:\' ([pscustomobject]@{ host_volume_serial = 'A1B2C3D4' }) | Should BeNullOrEmpty
            Test-HostIdentity 'D:\' ([pscustomobject]@{ host_volume_serial = '99999999' }) | Should Match 'serial number a1b2c3d4'
        }

        It 'refuses when the serial number of the volume cannot be read' {
            Mock Get-VolumeSerial { $null }
            Test-HostIdentity 'D:\' ([pscustomobject]@{ host_volume_serial = '99999999' }) | Should Match 'cannot be read'
        }

    }

    Context 'USB kit (bare metal)' {
        It 'treats placeholder serial numbers as missing and falls back to the MAC address, then a random number' {
            Get-KitComputerName 'PC-{serial}' 'To Be Filled By O.E.M.' '00:1A:2B:3C:4D:5E' 1 | Should Be 'PC-3C4D5E'
            Get-KitComputerName 'PC-{serial}' 'Default string' '00:1A:2B:3C:4D:5E' 1 | Should Be 'PC-3C4D5E'
            Get-KitComputerName 'PC-{serial}' '0' '00:1A:2B:3C:4D:5E' 1 | Should Be 'PC-3C4D5E'
            Get-KitComputerName 'PC-{serial}' 'System Serial Number' '' 1 | Should Match '^PC-\d{6}$'
            Get-KitComputerName 'PC-{serial}' '' '' 1 | Should Match '^PC-\d{6}$'
        }

        It 'never offers the disk that holds the kit or a disk with a DMSKit folder' {
            Mock Get-InternalDisks { @([pscustomobject]@{ Number = 0 }, [pscustomobject]@{ Number = 1 }, [pscustomobject]@{ Number = 2 }) }
            Mock Get-DiskNumberOfDrive { 1 }
            Mock Test-DiskHoldsKit { $diskNumber -eq 2 }
            $disks = @(Get-BareMetalDisks 'E:\')
            $disks.Count | Should Be 1
            $disks[0].Number | Should Be 0
        }

        It 'offers no disk at all when the disk of the kit cannot be found' {
            Mock Get-InternalDisks { @([pscustomobject]@{ Number = 0 }) }
            Mock Get-DiskNumberOfDrive { $null }
            Get-BareMetalDisks 'E:\' | Should BeNullOrEmpty
        }

        It 'picks two different free drive letters' {
            $esp = Find-FreeLetter
            $win = Find-FreeLetter -Exclude @($esp)
            $esp | Should Match '^[A-Z]:$'
            $win | Should Not Be $esp
        }

        It 'accepts a partitioning only when diskpart succeeded and the letters sit on the chosen disk' {
            Mock Start-Sleep { }
            Mock Invoke-Tool { [pscustomobject]@{ ExitCode = 0; Output = 'DiskPart succeeded in creating the specified partition.' } } -ParameterFilter { $FilePath -eq 'diskpart.exe' }
            Mock Test-DiskLetter { $true }
            New-KitDiskLayout 3 'S:' 'W:' | Should BeNullOrEmpty

            Mock Test-DiskLetter { $false }
            New-KitDiskLayout 3 'S:' 'W:' | Should Match 'does not show the new volumes'

            Mock Invoke-Tool { [pscustomobject]@{ ExitCode = 0; Output = 'Virtual Disk Service error: The disk is write protected.' } } -ParameterFilter { $FilePath -eq 'diskpart.exe' }
            New-KitDiskLayout 3 'S:' 'W:' | Should Match 'diskpart reported an error'

            Mock Invoke-Tool { [pscustomobject]@{ ExitCode = 2; Output = '' } } -ParameterFilter { $FilePath -eq 'diskpart.exe' }
            New-KitDiskLayout 3 'S:' 'W:' | Should Be 'diskpart exit 2'
        }

        It 'makes a 23 character local admin password from a cryptographic generator' {
            $a = New-LocalAdminPassword
            $b = New-LocalAdminPassword
            $a.Length | Should Be 23
            $a | Should Not Be $b
        }

        It 'names the PC from the pattern within 15 characters' {
            Get-KitComputerName 'LAB2-{serial}' 'CZC 1234-5678' '' 1 | Should Be 'LAB2-CZC12345678'.Substring(0, 15)
            Get-KitComputerName 'LAB2-{n:3}' '' '' 7 | Should Be 'LAB2-007'
            Get-KitComputerName 'PC{mac}' '' '00:1A:2B:3C:4D:5E' 1 | Should Be 'PC3C4D5E'
            Get-KitComputerName 'bad pattern' 'x' '' 1 | Should BeNullOrEmpty
        }

        It 'picks the driver pack of the model and honours a SKU when the pack names one' {
            $manifest = @(
                [pscustomobject]@{ file = 'a.zip'; manufacturer = 'Dell Inc.'; model = 'OptiPlex 7010'; sku = $null },
                [pscustomobject]@{ file = 'b.zip'; manufacturer = 'LENOVO'; model = '11JN'; sku = '11JN000AUS' }
            )
            (Select-KitDriverPack $manifest 'dell inc.' 'OPTIPLEX 7010' 'X').file | Should Be 'a.zip'
            (Select-KitDriverPack $manifest 'LENOVO' '11JN' '11JN000AUS').file | Should Be 'b.zip'
            Select-KitDriverPack $manifest 'LENOVO' '11JN' 'OTHER' | Should BeNullOrEmpty
        }
    }

    Context 'personalization' {
        It 'replaces answer files that came with the image by the per-PC one' {
            $HostRoot = New-Volume
            $script:Pending = [pscustomobject]@{ personalize = [pscustomobject]@{ unattend = 'stage\unattend.xml'; bootstrap = 'stage\bootstrap' } }
            New-Item -ItemType Directory -Path (Join-Path $HostRoot 'DMSRecovery\stage') -Force | Out-Null
            Set-Content -LiteralPath (Join-Path $HostRoot 'DMSRecovery\stage\unattend.xml') -Value '<unattend>per-pc</unattend>'
            New-Item -ItemType Directory -Path (Join-Path $HostRoot 'Windows\Panther\Unattend') -Force | Out-Null
            Set-Content -LiteralPath (Join-Path $HostRoot 'Windows\Panther\Unattend\unattend.xml') -Value 'image'
            New-Item -ItemType Directory -Path (Join-Path $HostRoot 'Windows\System32\Sysprep') -Force | Out-Null
            Set-Content -LiteralPath (Join-Path $HostRoot 'Windows\System32\Sysprep\unattend.xml') -Value 'image'

            Set-AnswerFile $HostRoot
            (Get-Content -LiteralPath (Join-Path $HostRoot 'Windows\Panther\unattend.xml') -Raw) | Should Match 'per-pc'
            Test-Path -LiteralPath (Join-Path $HostRoot 'Windows\Panther\Unattend') | Should Be $false
            Test-Path -LiteralPath (Join-Path $HostRoot 'Windows\System32\Sysprep\unattend.xml') | Should Be $false
        }

        It 'writes SetupComplete.cmd that starts the bootstrap from the recovery folder' {
            $HostRoot = New-Volume
            $script:Pending = [pscustomobject]@{ personalize = [pscustomobject]@{ bootstrap = 'stage\bootstrap' } }
            Set-SetupComplete $HostRoot
            $cmd = Get-Content -LiteralPath (Join-Path $HostRoot 'Windows\Setup\Scripts\SetupComplete.cmd') -Raw
            $cmd | Should Match ([regex]::Escape('%SystemDrive%\DMSRecovery\stage\bootstrap\imaging-bootstrap.ps1'))
            $cmd | Should Match '-Source SetupComplete'
        }

        It 'removes the seal and the image token of a sealed agent so the DMS bootstrap enrols the PC' {
            $HostRoot = New-Volume
            $dms = Join-Path $HostRoot 'ProgramData\DMS'
            New-Item -ItemType Directory -Force -Path $dms | Out-Null
            foreach ($n in 'seal.json', 'enrollment-token.txt', 'api-base-url.txt') { Set-Content -LiteralPath (Join-Path $dms $n) -Value 'x' }
            $script:Pending = [pscustomobject]@{ personalize = [pscustomobject]@{ bootstrap = 'stage\bootstrap' } }
            Set-SetupComplete $HostRoot
            Test-Path -LiteralPath (Join-Path $dms 'seal.json') | Should Be $false
            Test-Path -LiteralPath (Join-Path $dms 'enrollment-token.txt') | Should Be $false
            Test-Path -LiteralPath (Join-Path $dms 'api-base-url.txt') | Should Be $true
        }

        It 'rebuilds the boot files with the 2023 CA files when asked and removes the old VHD entries' {
            $HostRoot = New-Volume
            $script:Pending = [pscustomobject]@{ personalize = [pscustomobject]@{ boot_ex = $true; bcdboot = $true } }
            $script:calls = New-Object System.Collections.Generic.List[string]
            Mock Invoke-Tool {
                $script:calls.Add(($FilePath + ' ' + ($Arguments -join ' ')))
                if ($FilePath -eq 'bcdedit.exe' -and $Arguments[0] -eq '/enum') {
                    return [pscustomobject]@{ ExitCode = 0; Output = "Windows Boot Loader`r`n-------------------`r`nidentifier              {aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa}`r`ndevice                  vhd=[D:]\DMSNative\child-b.vhdx`r`n" }
                }
                [pscustomobject]@{ ExitCode = 0; Output = '' }
            }

            Update-BootFiles $HostRoot | Should BeNullOrEmpty
            ($script:calls | Where-Object { $_ -like 'bcdboot.exe *' }) | Should Match '/f UEFI /bootex'
            ($script:calls | Where-Object { $_ -like 'bcdedit.exe /delete*' }) | Should Match 'aaaaaaaa-aaaa-aaaa-aaaa-aaaaaaaaaaaa'
            $script:calls[$script:calls.Count - 1] | Should Match 'mountvol.exe .* /D'
        }

        It 'reports a bcdboot failure so the request is tried again' {
            $HostRoot = New-Volume
            $script:Pending = [pscustomobject]@{ personalize = [pscustomobject]@{ boot_ex = $false; bcdboot = $true } }
            Mock Invoke-Tool {
                if ($FilePath -eq 'bcdboot.exe') { return [pscustomobject]@{ ExitCode = 1; Output = 'Failure when attempting to copy boot files.' } }
                [pscustomobject]@{ ExitCode = 0; Output = '' }
            }
            Update-BootFiles $HostRoot | Should Match 'bcdboot exit 1'
        }

        It 'lists the recovery folder, Windows-owned root files and the keep paths as kept' {
            $script:Pending = [pscustomobject]@{ keep_paths = @('DMSRecovery', 'Persistent') }
            $names = Get-KeepNames
            ($names -contains 'DMSRecovery') | Should Be $true
            ($names -contains 'Persistent') | Should Be $true
            ($names -contains 'pagefile.sys') | Should Be $true
            @($names | Where-Object { $_ -eq 'DMSRecovery' }).Count | Should Be 1
        }
    }
}
