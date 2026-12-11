<?php

/*
 * The built-in app catalog (Packages, App catalog). Each entry becomes a winget package with one click; every PC then installs it
 * with winget from the vendor (machine-wide where the app supports it). All apps here are free to use; adding one accepts its
 * vendor licence for your organisation (winget passes --accept-package-agreements).
 *
 * installer_type: for a package that offers several installers, which one winget takes (PowerShell: the MSI, not the MSIX).
 * uninstall_command: the vendor's own silent uninstall, used instead of winget's (Mozilla: winget reported success but the app stayed).
 *   Python: its 32-bit bundle, installed as SYSTEM, records its cached uninstaller under system32 but Windows stores it under
 *   SysWOW64, so winget cannot find it; the cached bundle is looked up and run with /uninstall /quiet (its MSI parts refuse a direct removal).
 * Every entry was installed through DMS on a Windows 11 lab PC (2026-12-08); the detection paths are the ones found there. The apps added
 *   on 2026-12-11 (PDFsam to LibreCAD) were installed and uninstalled through DMS on a Windows 11 PC the same way, and the PC's software
 *   list was checked afterwards (apps without a detection file included). Zotero, HandBrake and LibreCAD stayed on the PC after winget
 *   reported "Successfully uninstalled", so they use their own silent uninstaller. RStudio's winget package also installs R.
 *   Left out after that test: Arduino IDE (its installer fails with 1603 when run for the whole PC as SYSTEM), DBeaver (stayed on the
 *   PC after both winget and its own uninstaller reported success) and Scribus (winget's uninstall leaves it; its own uninstaller sits
 *   in a folder named after the version).
 * detection: a file the installed app always has (64-bit Program Files). Only paths that do not change between versions are listed;
 * an app without one is judged by winget's exit code. A wrong path would make a good install count as failed, so leave it out when unsure.
 * Organisations can add entries in config/app_catalog_local.php (same shape), which is merged in.
 */
return [
    'apps' => [
        // Browsers and communication
        ['key' => 'chrome', 'name' => 'Google Chrome', 'publisher' => 'Google', 'category' => 'Browsers', 'winget_id' => 'Google.Chrome', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe', 'description' => 'Web browser.'],
        ['key' => 'firefox', 'name' => 'Mozilla Firefox', 'publisher' => 'Mozilla', 'category' => 'Browsers', 'winget_id' => 'Mozilla.Firefox', 'scope' => 'machine', 'uninstall_command' => '"C:\\Program Files\\Mozilla Firefox\\uninstall\\helper.exe" /S', 'detection' => 'C:\\Program Files\\Mozilla Firefox\\firefox.exe', 'description' => 'Web browser.'],
        ['key' => 'thunderbird', 'name' => 'Mozilla Thunderbird', 'publisher' => 'Mozilla', 'category' => 'Communication', 'winget_id' => 'Mozilla.Thunderbird', 'scope' => 'machine', 'uninstall_command' => '"C:\\Program Files\\Mozilla Thunderbird\\uninstall\\helper.exe" /S', 'detection' => 'C:\\Program Files\\Mozilla Thunderbird\\thunderbird.exe', 'description' => 'Email client.'],
        ['key' => 'zoom', 'name' => 'Zoom Workplace', 'publisher' => 'Zoom', 'category' => 'Communication', 'winget_id' => 'Zoom.Zoom', 'scope' => 'machine', 'detection' => null, 'description' => 'Video meetings.'],

        // Office and PDF
        ['key' => 'libreoffice', 'name' => 'LibreOffice', 'publisher' => 'The Document Foundation', 'category' => 'Office and PDF', 'winget_id' => 'TheDocumentFoundation.LibreOffice', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\LibreOffice\\program\\soffice.exe', 'description' => 'Office suite: documents, spreadsheets, presentations.'],
        ['key' => 'acrobat-reader', 'name' => 'Adobe Acrobat Reader', 'publisher' => 'Adobe', 'category' => 'Office and PDF', 'winget_id' => 'Adobe.Acrobat.Reader.64-bit', 'scope' => 'machine', 'detection' => null, 'description' => 'PDF reader.'],
        ['key' => 'sumatra', 'name' => 'SumatraPDF', 'publisher' => 'Krzysztof Kowalczyk', 'category' => 'Office and PDF', 'winget_id' => 'SumatraPDF.SumatraPDF', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\SumatraPDF\\SumatraPDF.exe', 'description' => 'Light PDF and e-book reader.'],
        ['key' => 'notepadpp', 'name' => 'Notepad++', 'publisher' => 'Notepad++ Team', 'category' => 'Utilities', 'winget_id' => 'Notepad++.Notepad++', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\Notepad++\\notepad++.exe', 'description' => 'Text and code editor.'],
        ['key' => 'pdfsam', 'name' => 'PDFsam Basic', 'publisher' => 'Sober Lemur', 'category' => 'Office and PDF', 'winget_id' => 'PDFsam.PDFsam', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\PDFsam Basic\\pdfsam.exe', 'description' => 'Merge, split and rotate PDF files.'],
        ['key' => 'zotero', 'name' => 'Zotero', 'publisher' => 'Corporation for Digital Scholarship', 'category' => 'Office and PDF', 'winget_id' => 'DigitalScholar.Zotero', 'scope' => 'machine', 'uninstall_command' => '"C:\\Program Files\\Zotero\\uninstall\\helper.exe" /S', 'detection' => 'C:\\Program Files\\Zotero\\zotero.exe', 'description' => 'Collects and cites research sources.'],

        // Media and graphics
        ['key' => 'vlc', 'name' => 'VLC media player', 'publisher' => 'VideoLAN', 'category' => 'Media and graphics', 'winget_id' => 'VideoLAN.VLC', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\VideoLAN\\VLC\\vlc.exe', 'description' => 'Plays almost every audio and video format.'],
        ['key' => 'audacity', 'name' => 'Audacity', 'publisher' => 'Audacity Team', 'category' => 'Media and graphics', 'winget_id' => 'Audacity.Audacity', 'scope' => 'machine', 'detection' => null, 'description' => 'Audio recording and editing.'],
        ['key' => 'inkscape', 'name' => 'Inkscape', 'publisher' => 'Inkscape', 'category' => 'Media and graphics', 'winget_id' => 'Inkscape.Inkscape', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\Inkscape\\bin\\inkscape.exe', 'description' => 'Vector graphics editor.'],
        ['key' => 'obs', 'name' => 'OBS Studio', 'publisher' => 'OBS Project', 'category' => 'Media and graphics', 'winget_id' => 'OBSProject.OBSStudio', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\obs-studio\\bin\\64bit\\obs64.exe', 'description' => 'Screen recording and streaming.'],
        ['key' => 'gimp', 'name' => 'GIMP', 'publisher' => 'The GIMP Team', 'category' => 'Media and graphics', 'winget_id' => 'GIMP.GIMP.3', 'scope' => 'machine', 'detection' => null, 'description' => 'Photo and image editor.'],
        ['key' => 'krita', 'name' => 'Krita', 'publisher' => 'KDE', 'category' => 'Media and graphics', 'winget_id' => 'KDE.Krita', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\Krita (x64)\\bin\\krita.exe', 'description' => 'Digital painting.'],
        ['key' => 'blender-lts', 'name' => 'Blender 4.5 LTS', 'publisher' => 'Blender Foundation', 'category' => 'Media and graphics', 'winget_id' => 'BlenderFoundation.Blender.LTS.4.5', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\Blender Foundation\\Blender 4.5\\blender.exe', 'description' => '3D modelling, animation and rendering (long-term support).'],
        ['key' => 'paintdotnet', 'name' => 'Paint.NET', 'publisher' => 'dotPDN', 'category' => 'Media and graphics', 'winget_id' => 'dotPDN.PaintDotNet', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\paint.net\\paintdotnet.exe', 'description' => 'Simple image and photo editor.'],
        ['key' => 'handbrake', 'name' => 'HandBrake', 'publisher' => 'HandBrake Team', 'category' => 'Media and graphics', 'winget_id' => 'HandBrake.HandBrake', 'scope' => 'machine', 'uninstall_command' => '"C:\\Program Files\\HandBrake\\uninst.exe" /S', 'detection' => 'C:\\Program Files\\HandBrake\\HandBrake.exe', 'description' => 'Video converter.'],
        ['key' => 'shotcut', 'name' => 'Shotcut', 'publisher' => 'Meltytech', 'category' => 'Media and graphics', 'winget_id' => 'Meltytech.Shotcut', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\Shotcut\\shotcut.exe', 'description' => 'Video editor.'],
        ['key' => 'drawio', 'name' => 'draw.io', 'publisher' => 'JGraph', 'category' => 'Media and graphics', 'winget_id' => 'JGraph.Draw', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\draw.io\\draw.io.exe', 'description' => 'Diagrams and flowcharts.'],

        // Utilities
        ['key' => '7zip', 'name' => '7-Zip', 'publisher' => 'Igor Pavlov', 'category' => 'Utilities', 'winget_id' => '7zip.7zip', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\7-Zip\\7z.exe', 'description' => 'File archiver (zip, 7z, rar and more).'],
        ['key' => 'keepassxc', 'name' => 'KeePassXC', 'publisher' => 'KeePassXC Team', 'category' => 'Utilities', 'winget_id' => 'KeePassXCTeam.KeePassXC', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\KeePassXC\\KeePassXC.exe', 'description' => 'Password manager.'],
        ['key' => 'putty', 'name' => 'PuTTY', 'publisher' => 'Simon Tatham', 'category' => 'Utilities', 'winget_id' => 'PuTTY.PuTTY', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\PuTTY\\putty.exe', 'description' => 'SSH and telnet client.'],
        ['key' => 'winscp', 'name' => 'WinSCP', 'publisher' => 'Martin Prikryl', 'category' => 'Utilities', 'winget_id' => 'WinSCP.WinSCP', 'scope' => 'machine', 'detection' => null, 'description' => 'SFTP, FTP and SCP file transfer.'],
        ['key' => 'winmerge', 'name' => 'WinMerge', 'publisher' => 'WinMerge Team', 'category' => 'Utilities', 'winget_id' => 'WinMerge.WinMerge', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\WinMerge\\WinMergeU.exe', 'description' => 'Compares and merges files and folders.'],
        ['key' => 'greenshot', 'name' => 'Greenshot', 'publisher' => 'Greenshot', 'category' => 'Utilities', 'winget_id' => 'Greenshot.Greenshot', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\Greenshot\\Greenshot.exe', 'description' => 'Screenshots with notes and arrows.'],
        ['key' => 'sharex', 'name' => 'ShareX', 'publisher' => 'ShareX Team', 'category' => 'Utilities', 'winget_id' => 'ShareX.ShareX', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\ShareX\\ShareX.exe', 'description' => 'Screenshots and screen recordings.'],
        ['key' => 'everything', 'name' => 'Everything', 'publisher' => 'voidtools', 'category' => 'Utilities', 'winget_id' => 'voidtools.Everything', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\Everything\\Everything.exe', 'description' => 'Finds files by name instantly.'],
        ['key' => 'powertoys', 'name' => 'PowerToys', 'publisher' => 'Microsoft', 'category' => 'Utilities', 'winget_id' => 'Microsoft.PowerToys', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\PowerToys\\PowerToys.exe', 'description' => 'Extra Windows tools (window layouts, colour picker, text extractor).'],
        ['key' => 'powershell','name' => 'PowerShell 7', 'publisher' => 'Microsoft', 'category' => 'Utilities', 'winget_id' => 'Microsoft.PowerShell', 'scope' => 'machine', 'installer_type' => 'msi', 'detection' => 'C:\\Program Files\\PowerShell\\7\\pwsh.exe', 'description' => 'Current PowerShell, next to Windows PowerShell 5.1.'],

        // Development
        ['key' => 'vscode', 'name' => 'Visual Studio Code', 'publisher' => 'Microsoft', 'category' => 'Development', 'winget_id' => 'Microsoft.VisualStudioCode', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\Microsoft VS Code\\Code.exe', 'description' => 'Code editor.'],
        ['key' => 'git', 'name' => 'Git', 'publisher' => 'Git', 'category' => 'Development', 'winget_id' => 'Git.Git', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\Git\\cmd\\git.exe', 'description' => 'Version control.'],
        ['key' => 'python312', 'name' => 'Python 3.12', 'publisher' => 'Python Software Foundation', 'category' => 'Development', 'winget_id' => 'Python.Python.3.12', 'scope' => 'machine', 'uninstall_command' => 'powershell.exe -NoProfile -ExecutionPolicy Bypass -Command "$dirs = @((Join-Path $env:ProgramData \'Package Cache\'), \'C:\\Windows\\SysWOW64\\config\\systemprofile\\AppData\\Local\\Package Cache\', \'C:\\Windows\\System32\\config\\systemprofile\\AppData\\Local\\Package Cache\'); $b = foreach ($d in $dirs) { if (Test-Path $d) { Get-ChildItem $d -Recurse -Filter \'python-3.12*-amd64.exe\' -ErrorAction SilentlyContinue } }; $b = $b | Select-Object -First 1; if (-not $b) { Write-Output \'The cached Python installer was not found.\'; exit 2 }; $p = Start-Process $b.FullName -ArgumentList \'/uninstall\', \'/quiet\' -Wait -PassThru; exit $p.ExitCode"', 'detection' => 'C:\\Program Files\\Python312\\python.exe', 'description' => 'Python programming language.'],
        ['key' => 'nodejs-lts', 'name' => 'Node.js LTS', 'publisher' => 'OpenJS Foundation', 'category' => 'Development', 'winget_id' => 'OpenJS.NodeJS.LTS', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\nodejs\\node.exe', 'description' => 'JavaScript runtime (long-term support).'],
        ['key' => 'temurin-jdk-21', 'name' => 'Java 21 JDK (Eclipse Temurin)', 'publisher' => 'Eclipse Adoptium', 'category' => 'Development', 'winget_id' => 'EclipseAdoptium.Temurin.21.JDK', 'scope' => 'machine', 'detection' => null, 'description' => 'Free Java development kit.'],

        // Science and education
        ['key' => 'r', 'name' => 'R', 'publisher' => 'The R Foundation', 'category' => 'Science and education', 'winget_id' => 'RProject.R', 'scope' => 'machine', 'detection' => null, 'description' => 'Statistics programming language.'],
        ['key' => 'rstudio', 'name' => 'RStudio Desktop', 'publisher' => 'Posit', 'category' => 'Science and education', 'winget_id' => 'Posit.RStudio', 'scope' => 'machine', 'detection' => 'C:\\Program Files\\RStudio\\rstudio.exe', 'description' => 'Editor for R (install R as well).'],
        ['key' => 'octave', 'name' => 'GNU Octave', 'publisher' => 'GNU Project', 'category' => 'Science and education', 'winget_id' => 'GNU.Octave', 'scope' => 'machine', 'detection' => null, 'description' => 'Numerical computing, mostly compatible with MATLAB.'],
        ['key' => 'qgis-ltr', 'name' => 'QGIS (long-term release)', 'publisher' => 'OSGeo', 'category' => 'Science and education', 'winget_id' => 'OSGeo.QGIS_LTR', 'scope' => 'machine', 'detection' => null, 'description' => 'Maps and geographic data (GIS).'],

        // Engineering and CAD
        ['key' => 'freecad', 'name' => 'FreeCAD', 'publisher' => 'FreeCAD', 'category' => 'Engineering and CAD', 'winget_id' => 'FreeCAD.FreeCAD', 'scope' => 'machine', 'detection' => null, 'description' => '3D parametric CAD.'],
        ['key' => 'kicad', 'name' => 'KiCad', 'publisher' => 'KiCad', 'category' => 'Engineering and CAD', 'winget_id' => 'KiCad.KiCad', 'scope' => 'machine', 'detection' => null, 'description' => 'Electronics: schematics and circuit boards.'],
        ['key' => 'librecad', 'name' => 'LibreCAD', 'publisher' => 'LibreCAD', 'category' => 'Engineering and CAD', 'winget_id' => 'LibreCAD.LibreCAD', 'scope' => 'machine', 'uninstall_command' => '"C:\\Program Files\\LibreCAD\\Uninstall.exe" /S', 'detection' => 'C:\\Program Files\\LibreCAD\\LibreCAD.exe', 'description' => '2D CAD drawing.'],

        // Runtimes
        ['key' => 'temurin-jre-21', 'name' => 'Java 21 Runtime (Eclipse Temurin)', 'publisher' => 'Eclipse Adoptium', 'category' => 'Runtimes', 'winget_id' => 'EclipseAdoptium.Temurin.21.JRE', 'scope' => 'machine', 'detection' => null, 'description' => 'Free Java runtime.'],
        ['key' => 'dotnet-desktop-8', 'name' => '.NET Desktop Runtime 8', 'publisher' => 'Microsoft', 'category' => 'Runtimes', 'winget_id' => 'Microsoft.DotNet.DesktopRuntime.8', 'scope' => 'machine', 'detection' => null, 'description' => 'Needed by many Windows desktop apps.'],
        ['key' => 'vcredist', 'name' => 'Visual C++ Redistributable (x64)', 'publisher' => 'Microsoft', 'category' => 'Runtimes', 'winget_id' => 'Microsoft.VCRedist.2015+.x64', 'scope' => 'machine', 'detection' => null, 'description' => 'Needed by many Windows programs.'],
    ],

    /*
     * Search over the whole public winget catalog (App catalog page). Microsoft's index (an MSIX with Public/index.db, SQLite) is
     * downloaded once a day by dms:packages:winget-index. Turn it off on servers without internet access.
     */
    'winget_index' => [
        'enabled' => (bool) env('DMS_WINGET_INDEX_ENABLED', true),
        'url' => env('DMS_WINGET_INDEX_URL', 'https://cdn.winget.microsoft.com/cache/source2.msix'),
        'max_bytes' => (int) env('DMS_WINGET_INDEX_MAX_BYTES', 64 * 1024 * 1024),
        'max_db_bytes' => 256 * 1024 * 1024,
    ],
];
