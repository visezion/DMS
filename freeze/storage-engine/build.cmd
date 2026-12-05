@echo off
rem ===========================================================================
rem  DMS Freeze storage engine - build, check and test (MSVC, no CMake needed)
rem
rem  usage:  build.cmd [clean] [noasan] [nokernel] [nobench] [notest] [analyze]
rem                    [quick] [help]
rem
rem    clean     delete build\ first
rem    noasan    skip the AddressSanitizer variant
rem    nokernel  skip the cl /kernel compile check and the import check
rem    nobench   skip building/running the benchmark
rem    notest    build only
rem    analyze   additionally run MSVC /analyze over the core sources
rem              (a Python scan, tools\scan_core.py, runs automatically when Python is available)
rem    quick     benchmark on a 32 MiB image instead of 256 MiB (the full benchmark takes about 15 s)
rem
rem  environment (all optional):
rem    DMSFZ_VSROOT      Visual Studio installation directory to use instead of
rem                      "vswhere -latest" (e.g. C:\Program Files\Microsoft Visual Studio\2022\Community)
rem    DMSFZ_TEST_ARGS   extra arguments for dmsfz_tests.exe, e.g. --seed 0x1234 --long --repeat 5
rem    DMSFZ_BENCH_ARGS  extra arguments for dmsfz_bench.exe
rem
rem  Everything is built with /std:c17 /W4 /WX.  Outputs go to build\ (gitignored).
rem  The tests and the benchmark only touch memory buffers and ordinary scratch
rem  files in %TEMP%; they never open a disk or volume.
rem ===========================================================================
setlocal EnableExtensions

set "ROOT=%~dp0"
if "%ROOT:~-1%"=="\" set "ROOT=%ROOT:~0,-1%"
set "OUT=%ROOT%\build"

set DO_CLEAN=0
set DO_ASAN=1
set DO_KERNEL=1
set DO_BENCH=1
set DO_TEST=1
set DO_ANALYZE=0
set BENCH_QUICK=0

:parse
if "%~1"=="" goto parsed
if /i "%~1"=="clean" set DO_CLEAN=1
if /i "%~1"=="noasan" set DO_ASAN=0
if /i "%~1"=="nokernel" set DO_KERNEL=0
if /i "%~1"=="nobench" set DO_BENCH=0
if /i "%~1"=="notest" set DO_TEST=0
if /i "%~1"=="analyze" set DO_ANALYZE=1
if /i "%~1"=="quick" set BENCH_QUICK=1
if /i "%~1"=="help" goto usage
if /i "%~1"=="/?" goto usage
shift
goto parse

:usage
echo usage: build.cmd [clean] [noasan] [nokernel] [nobench] [notest] [analyze] [quick]
echo see the comment block at the top of build.cmd for the options and environment variables
exit /b 0

:parsed
if "%DO_CLEAN%"=="1" if exist "%OUT%" rmdir /s /q "%OUT%"
if not exist "%OUT%" mkdir "%OUT%"

rem ---- locate the toolchain ---------------------------------------------------
set "VSINST=%ProgramFiles(x86)%\Microsoft Visual Studio\Installer"
if exist "%VSINST%\vswhere.exe" set "PATH=%PATH%;%VSINST%"
set "VSROOT=%DMSFZ_VSROOT%"
if defined VSROOT goto have_vsroot
for /f "usebackq delims=" %%i in (`vswhere.exe -latest -products * -requires Microsoft.VisualStudio.Component.VC.Tools.x86.x64 -property installationPath`) do set "VSROOT=%%i"
:have_vsroot
if not defined VSROOT goto err_novs
if not exist "%VSROOT%\VC\Auxiliary\Build\vcvars64.bat" goto err_novs
echo [build] toolchain: %VSROOT%
call "%VSROOT%\VC\Auxiliary\Build\vcvars64.bat" >nul
if not defined VCToolsInstallDir goto err_novs
for /f "delims=" %%v in ('cl 2^>^&1 ^| findstr /i "Version"') do echo [build] %%v

set "CFLAGS=/nologo /std:c17 /W4 /WX /Z7 /Iinclude /Isrc"
set "CORE_SRC=src\dmsfz_crc32c.c src\dmsfz_status.c src\dmsfz_blockmap.c src\dmsfz_slots.c src\dmsfz_overlay_ram.c src\dmsfz_overlay_disk.c src\dmsfz_engine.c src\dmsfz_ctl.c"
set "TEST_DEFS=/D_CRT_SECURE_NO_WARNINGS /D_CRT_NONSTDC_NO_WARNINGS"

cd /d "%ROOT%"

rem ---- 1. core library (optimised) ---------------------------------------------
echo.
echo [build] core library (release, /W4 /WX)
if not exist "%OUT%\release\core" mkdir "%OUT%\release\core"
cl %CFLAGS% /O2 /DNDEBUG /MT /MP /c %CORE_SRC% /Fo"%OUT%\release\core\\"
if errorlevel 1 goto err_build
lib /nologo /OUT:"%OUT%\release\dmsfz.lib" "%OUT%\release\core\*.obj"
if errorlevel 1 goto err_build

rem ---- 2. kernel-compatibility checks ---------------------------------------------
if "%DO_KERNEL%"=="0" goto after_kernel
echo.
echo [build] kernel-mode compile check: cl /kernel /W4 /WX /c  (no linking, no WDK headers)
if not exist "%OUT%\kernel" mkdir "%OUT%\kernel"
cl /nologo /kernel /std:c17 /W4 /WX /Z7 /Iinclude /Isrc /MP /c %CORE_SRC% /Fo"%OUT%\kernel\\"
if errorlevel 1 goto err_kernel
echo [build] /kernel compile check: OK
call :check_imports
if errorlevel 1 goto err_imports
:after_kernel

rem ---- 2b. static scan of the core (needs Python; skipped when it is not usable) -----------
python -c "pass" >nul 2>&1
if errorlevel 1 goto scan_skipped
echo.
python -I "%ROOT%\tools\scan_core.py"
if errorlevel 1 goto err_scan
goto after_scan
:scan_skipped
echo [build] static scan skipped: Python is not available
:after_scan

rem ---- 3. static analysis (optional) ----------------------------------------------
if "%DO_ANALYZE%"=="0" goto after_analyze
echo.
echo [build] /analyze over the core sources
if not exist "%OUT%\analyze" mkdir "%OUT%\analyze"
cl /nologo /std:c17 /W4 /WX /wd28251 /analyze /Iinclude /Isrc /c %CORE_SRC% /Fo"%OUT%\analyze\\"
if errorlevel 1 goto err_analyze
echo [build] /analyze: no findings
:after_analyze

rem ---- 4. test executable (optimised) ----------------------------------------------
echo.
echo [build] tests (release)
if not exist "%OUT%\release\tests" mkdir "%OUT%\release\tests"
cl %CFLAGS% %TEST_DEFS% /O2 /MT /MP tests\*.c "%OUT%\release\dmsfz.lib" /Fo"%OUT%\release\tests\\" /Fe"%OUT%\release\dmsfz_tests.exe" /link /INCREMENTAL:NO
if errorlevel 1 goto err_build

rem ---- 5. benchmark ---------------------------------------------------------------------
if "%DO_BENCH%"=="0" goto after_bench_build
if not exist "%ROOT%\bench\bench_main.c" goto after_bench_build
echo.
echo [build] benchmark (release)
if not exist "%OUT%\release\bench" mkdir "%OUT%\release\bench"
cl %CFLAGS% %TEST_DEFS% /O2 /MT bench\bench_main.c "%OUT%\release\dmsfz.lib" /Fo"%OUT%\release\bench\\" /Fe"%OUT%\release\dmsfz_bench.exe" /link /INCREMENTAL:NO
if errorlevel 1 goto err_build
:after_bench_build

rem ---- 6. AddressSanitizer variant -----------------------------------------------------
if "%DO_ASAN%"=="0" goto after_asan_build
echo.
echo [build] AddressSanitizer variant (debug CRT, /fsanitize=address)
if not exist "%OUT%\asan" mkdir "%OUT%\asan"
cl %CFLAGS% %TEST_DEFS% /Od /MDd /fsanitize=address /MP %CORE_SRC% tests\*.c /Fo"%OUT%\asan\\" /Fe"%OUT%\asan\dmsfz_tests_asan.exe" /link /INCREMENTAL:NO
if errorlevel 1 goto err_build
:after_asan_build

if "%DO_TEST%"=="0" goto done

rem ---- 7. run -----------------------------------------------------------------------------
echo.
echo [test] release build
"%OUT%\release\dmsfz_tests.exe" %DMSFZ_TEST_ARGS%
if errorlevel 1 goto err_tests

if "%DO_ASAN%"=="0" goto after_asan_run
echo.
echo [test] AddressSanitizer build
"%OUT%\asan\dmsfz_tests_asan.exe" %DMSFZ_TEST_ARGS%
if errorlevel 1 goto err_tests_asan
:after_asan_run

if "%DO_BENCH%"=="0" goto done
if not exist "%OUT%\release\dmsfz_bench.exe" goto done
echo.
echo [bench] user-mode simulation (NOT driver performance)
set "BENCH_FLAGS="
if "%BENCH_QUICK%"=="1" set "BENCH_FLAGS=--quick"
"%OUT%\release\dmsfz_bench.exe" %BENCH_FLAGS% %DMSFZ_BENCH_ARGS%
if errorlevel 1 goto err_bench

:done
echo.
echo [build] ALL STEPS PASSED
exit /b 0

rem ---------------------------------------------------------------------------------------------
rem  Import check.  Links the /kernel objects with NO default libraries and lists what stays
rem  unresolved: that is exactly what the core needs from outside.  Allowed: the compiler memory
rem  intrinsics and the /GS stack-cookie support (the WDK links BufferOverflowFastFailK.lib for
rem  that).  Anything else (heap, stdio, OS calls) fails the build.
rem ---------------------------------------------------------------------------------------------
:check_imports
set "LINKLOG=%OUT%\kernel\link_probe.txt"
link /nologo /DLL /NOENTRY /NODEFAULTLIB /OUT:"%OUT%\kernel\probe.dll" "%OUT%\kernel\*.obj" > "%LINKLOG%" 2>&1
set "BADIMPORTS=0"
set "SEEN="
for /f "tokens=8" %%s in ('findstr /c:"unresolved external symbol" "%LINKLOG%"') do call :one_import %%s
if "%BADIMPORTS%"=="1" exit /b 1
echo [build] import check: the core needs only%SEEN%
exit /b 0

:one_import
if /i "%~1"=="memcpy" goto seen_import
if /i "%~1"=="memset" goto seen_import
if /i "%~1"=="memcmp" goto seen_import
if /i "%~1"=="__security_check_cookie" goto seen_import
if /i "%~1"=="__security_cookie" goto seen_import
if /i "%~1"=="__GSHandlerCheck" goto seen_import
echo [build] UNEXPECTED external reference in the core: %~1
set "BADIMPORTS=1"
exit /b 0
:seen_import
echo %SEEN% | findstr /c:" %~1" >nul
if errorlevel 1 set "SEEN=%SEEN% %~1"
exit /b 0

:err_novs
echo [build] ERROR: no Visual Studio with the x64 C++ tools was found.
echo         Set DMSFZ_VSROOT to a Visual Studio installation directory.
exit /b 2
:err_build
echo [build] ERROR: compilation failed (warnings are errors: /W4 /WX).
exit /b 1
:err_kernel
echo [build] ERROR: cl /kernel /W4 /WX failed.
exit /b 1
:err_imports
echo [build] ERROR: the core references symbols other than the memory intrinsics.
exit /b 1
:err_scan
echo [build] ERROR: tools\scan_core.py reported findings.
exit /b 1
:err_analyze
echo [build] ERROR: /analyze reported findings.
exit /b 1
:err_tests
echo [test] FAILED (release build)
exit /b 1
:err_tests_asan
echo [test] FAILED (AddressSanitizer build)
exit /b 1
:err_bench
echo [bench] FAILED
exit /b 1
