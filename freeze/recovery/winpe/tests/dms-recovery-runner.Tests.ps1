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

    Context 'USB kit (bare metal)' {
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
