@echo off
setlocal
set "COLD_SNAP_STAGE="
REM Always resolve relative paths from this script's directory. SNAP HQ and
REM repository-root invocations otherwise look for bump_version.py/spec files
REM in the caller's working directory and abort before producing an EXE.
pushd "%~dp0"
if errorlevel 1 exit /b 1
REM ─────────────────────────────────────────────────────────────────────────
REM  COLD SNAP — build script
REM  Requires: Python 3.11+, pip install -r requirements.txt
REM  Output:   verified package in a fresh temporary build directory.
REM  UPX is disabled in the spec — builds finish in 2-5 min, not an hour.
REM ─────────────────────────────────────────────────────────────────────────

REM ── Auto-increment BUILD_VERSION (skip for debug rebuilds: build.bat norev) ─
if /I "%~1"=="norev" (
    echo Skipping version bump ^(norev^) — rebuilding current version.
) else (
    echo Bumping build version...
    python bump_version.py
    if errorlevel 1 (
        echo ERROR: version bump failed. Aborting build.
        goto fail
    )
)

REM ── Read BUILD_VERSION from _version.py (single source of truth) ──────────
for /f "tokens=3 delims= " %%V in ('findstr /C:"BUILD_VERSION = " _version.py') do set RAW_VER=%%V
set BUILD_VER=%RAW_VER:"=%
set EXE_NAME=coldsnap.exe
echo Build version: %BUILD_VER%
echo Output name:   %EXE_NAME%

REM ── Single fixed spec (COLD SNAP — the Qt shell IS coldsnap now; Sean,
REM    2026-09-06: "WE ARE NOT GOING BACK TO THE OLD VERSION IN ANY FASHION").
REM    The spec auto-bundles every local .py + the coldsnap_qt package.
set SPEC_FILE=coldsnap-qt.spec
if not exist %SPEC_FILE% (
    echo ERROR: Spec file %SPEC_FILE% not found.
    goto fail
)

REM Stage the complete folder bundle. Nothing here writes to the installed app.
set "COLD_SNAP_STAGE=%TEMP%\coldsnap-build-%RANDOM%-%RANDOM%"
if exist "%COLD_SNAP_STAGE%" goto fail
mkdir "%COLD_SNAP_STAGE%"
if errorlevel 1 goto fail

echo Installing dependencies...
python -m pip install -r requirements.txt pywin32
if errorlevel 1 goto fail

echo.
echo Building %EXE_NAME%...
python -m PyInstaller --clean %SPEC_FILE% --distpath "%COLD_SNAP_STAGE%\dist" --workpath "%COLD_SNAP_STAGE%\work"
if errorlevel 1 goto fail

echo Checking the finished package with a private profile...
python parity_run_windows.py "%COLD_SNAP_STAGE%\dist\coldsnap\%EXE_NAME%" "%COLD_SNAP_STAGE%\proof" --self-check
if errorlevel 1 goto fail

echo Verified package: %COLD_SNAP_STAGE%\dist\coldsnap
echo Self-check evidence: %COLD_SNAP_STAGE%\proof
popd
exit /b 0

:fail
echo Build or self-check failed. The installed program was not replaced.
if defined COLD_SNAP_STAGE echo Build files and any evidence: %COLD_SNAP_STAGE%
popd
exit /b 1

REM ===== SNAPSMACK EOF =====
