@echo off
setlocal EnableExtensions
REM -------------------------------------------------------------------------
REM  SMACK UP YOUR BACKUP - onedir build and install (SS-1419)
REM  Builds:   dist\suyb\suyb.exe + dist\suyb\_internal + dist\suyb\version.txt
REM  Installs: %SNAPSMACK_HOME%\suyb (default C:\snapsmack\suyb), the exact
REM            folder SNAP HQ launches.
REM
REM  1. The version is READ, never bumped: BUILD_VERSION in _version.py must
REM     already have a "## <version>" entry in CHANGELOG.md (dev refused this
REM     before SS-1419 too).
REM  2. WARNINGS, not refusals (PM ruling 2026-12-25: no new refusals without
REM     Sean's yes): reinstalling the same or an older version than the one
REM     installed, uncommitted build sources, and SNAP HQ's build record
REM     refusing the write. Each prints WARNING and the build continues.
REM     git failing to report the commit warns too, but SNAP HQ cannot trust
REM     a build without one (SS-1891), so the trust step then stops it.
REM     With uncommitted sources SNAP HQ's build record gets the last commit
REM     AND "dirty": true (trust-installed-exe.py --dirty), so the record
REM     never claims the build came from a clean commit. "Uncommitted" means
REM     a tracked build source that differs from HEAD (checked before the
REM     build) OR any file PyInstaller actually bundled that is untracked,
REM     ignored by git, or differs from HEAD (checked after the build, from
REM     the Analysis TOC: build_checks.py bundled-state). Only the build
REM     environment roots named in build_checks.py DEPENDENCY_ROOTS are not
REM     counted, and the check prints them.
REM     A same-version or older reinstall passes --replace-same-version to the
REM     record, so SNAP HQ's build record describes the executable just
REM     installed instead of refusing it (PM ruling 2026-12-25). When the
REM     installed version.txt cannot be read, the version in SNAP HQ's
REM     existing build record decides the warning and the flag instead.
REM  3. smackupyourbackup.spec builds the onedir bundle; verify_staged_build.py
REM     checks the staged exe, its entry script, version, icon and every runtime
REM     file before anything installed is touched.
REM  4. The installed build is REPLACED. No previous-executable copy is kept
REM     (Sean, 26 November 2026; tools\DESKTOP-RELEASE-CHECKLIST.md step 6).
REM  5. The installed folder is verified again, then trusted and recorded:
REM     tools\DESKTOP-RELEASE-CHECKLIST.md step 7.
REM  Refusals that stay, because continuing would damage the install: no
REM  PyInstaller/PySide6, a failed build or staged verify, suyb.exe in use, a
REM  failed copy into the install folder, a failed verify of the installed
REM  folder, and a failed trust pin.
REM -------------------------------------------------------------------------
pushd "%~dp0"
if errorlevel 1 exit /b 1

REM Same interpreter choice as tools\hub\build.bat: the suite's own build Python.
if not defined BUILD_PYTHON set "BUILD_PYTHON=%~dp0..\..\.python-build\python.exe"
if not exist "%BUILD_PYTHON%" set "BUILD_PYTHON=python"

REM Same root SNAP HQ launches from (tools\hub\main.py _shared_root).
set "SUYB_ROOT=C:\snapsmack"
if defined SNAPSMACK_HOME set "SUYB_ROOT=%SNAPSMACK_HOME%"
set "INSTALL_DIR=%SUYB_ROOT%\suyb"
set "STAGE_DIR=dist\suyb"
set "COLLECT_TOC=build\smackupyourbackup\COLLECT-00.toc"
set "ANALYSIS_TOC=build\smackupyourbackup\Analysis-00.toc"
set "WARNED="
set "DIRTY_FLAG="
set "REPLACE_FLAG="

"%BUILD_PYTHON%" -c "import PyInstaller, PySide6"
if errorlevel 1 (
    echo ERROR: %BUILD_PYTHON% has no PyInstaller or PySide6. Nothing was built.
    goto fail
)

set "BUILD_VER="
for /f "delims=" %%V in ('call "%BUILD_PYTHON%" build_checks.py version') do set "BUILD_VER=%%V"
if not defined BUILD_VER (
    echo ERROR: No changelog-matched BUILD_VERSION. Nothing was built.
    goto fail
)
echo Build version: %BUILD_VER% ^(verified in CHANGELOG.md^)

set "VER_NOTE="
for /f "delims=" %%N in ('call "%BUILD_PYTHON%" build_checks.py not-older "%INSTALL_DIR%" "%BUILD_VER%"') do set "VER_NOTE=%%N"
if not defined VER_NOTE set "VER_NOTE=WARNING: could not compare %BUILD_VER% with the installed version. Continuing."
echo %VER_NOTE%
if /i "%VER_NOTE:~0,8%"=="WARNING:" set "WARNED=1"
for /f "delims=" %%R in ('call "%BUILD_PYTHON%" build_checks.py replace-flag "%INSTALL_DIR%" "%BUILD_VER%"') do set "REPLACE_FLAG=%%R"

set "BUILD_COMMIT="
set "SOURCE_STATE="
for /f "tokens=1,2" %%C in ('call "%BUILD_PYTHON%" build_checks.py source-state "..\.." tools/smack-up-your-backup tools/_shared tools/take-your-shit-with-you tools/_build tools/hub/icons') do (
    set "BUILD_COMMIT=%%C"
    set "SOURCE_STATE=%%D"
)
if not defined BUILD_COMMIT (
    set "WARNED=1"
    set "SOURCE_STATE=unknown"
    echo WARNING: git could not report the commit of the SUYB build sources. Continuing.
    echo WARNING: SNAP HQ cannot trust a build with no commit; the trust step will fail.
) else if /i "%SOURCE_STATE%"=="dirty" (
    set "WARNED=1"
    set "DIRTY_FLAG=--dirty"
    echo WARNING: building from UNCOMMITTED sources. Continuing.
    echo WARNING: SNAP HQ's build record will mark this build dirty: commit %BUILD_COMMIT%
    echo          PLUS uncommitted changes, not a clean commit.
    echo Build commit:  %BUILD_COMMIT% plus uncommitted changes
) else (
    echo Build commit:  %BUILD_COMMIT%
)

if exist build (
    echo Cleaning previous build folder...
    rmdir /s /q build
)
if exist dist (
    echo Cleaning previous dist folder...
    rmdir /s /q dist
)

set "SUYB_BUILD_VER=%BUILD_VER%"
echo.
echo Building onedir %STAGE_DIR%\suyb.exe from smackupyourbackup.spec...
"%BUILD_PYTHON%" -m PyInstaller --noconfirm --clean smackupyourbackup.spec
if errorlevel 1 (
    echo ERROR: PyInstaller build failed. The installed build was not changed.
    goto fail
)

"%BUILD_PYTHON%" verify_staged_build.py "%STAGE_DIR%" "%COLLECT_TOC%" "%BUILD_VER%"
if errorlevel 1 (
    echo ERROR: Staged SUYB verification failed. The installed build was not changed.
    goto fail
)

REM What PyInstaller bundled, from its own Analysis TOC: an untracked or
REM changed bundled file makes the build dirty. Never a refusal.
set "BUNDLED_STATE="
for /f "delims=" %%B in ('call "%BUILD_PYTHON%" build_checks.py bundled-state "..\.." "%ANALYSIS_TOC%"') do set "BUNDLED_STATE=%%B"
if /i "%BUNDLED_STATE%"=="clean" goto bundled_done
set "WARNED=1"
if /i not "%BUNDLED_STATE%"=="dirty" echo WARNING: could not check whether every bundled file is committed. Treating the build as dirty.
if not defined BUILD_COMMIT goto bundled_done
if /i "%SOURCE_STATE%"=="dirty" goto bundled_done
set "SOURCE_STATE=dirty"
set "DIRTY_FLAG=--dirty"
echo WARNING: the build bundled UNCOMMITTED files. Continuing.
echo WARNING: SNAP HQ's build record will mark this build dirty: commit %BUILD_COMMIT%
echo          PLUS uncommitted files, not a clean commit.
:bundled_done

echo.
echo Installing the verified build into %INSTALL_DIR%...
if not exist "%INSTALL_DIR%" mkdir "%INSTALL_DIR%"
if errorlevel 1 goto fail
if exist "%INSTALL_DIR%\suyb.exe" (
    2>nul ( >>"%INSTALL_DIR%\suyb.exe" (call ) ) || (
        echo ERROR: %INSTALL_DIR%\suyb.exe is in use. Close SUYB and run this again.
        echo The installed build was not changed.
        goto fail
    )
)
copy /b /y "%STAGE_DIR%\suyb.exe" "%INSTALL_DIR%\suyb.exe.new" >nul
if errorlevel 1 (
    echo ERROR: Could not stage suyb.exe in %INSTALL_DIR%. The installed build was not changed.
    goto fail
)
robocopy "%STAGE_DIR%\_internal" "%INSTALL_DIR%\_internal" /MIR /NFL /NDL /NJH /NJS /NP >nul
if errorlevel 8 (
    echo ERROR: Could not replace %INSTALL_DIR%\_internal. The install is incomplete; run this again.
    goto fail
)
move /y "%INSTALL_DIR%\suyb.exe.new" "%INSTALL_DIR%\suyb.exe" >nul
if errorlevel 1 (
    echo ERROR: Could not replace %INSTALL_DIR%\suyb.exe. The install is incomplete; run this again.
    goto fail
)
REM Top-level files only (version.txt); suyb.exe is already in place.
robocopy "%STAGE_DIR%" "%INSTALL_DIR%" /XF suyb.exe /NFL /NDL /NJH /NJS /NP >nul
if errorlevel 8 (
    echo ERROR: Could not copy version.txt into %INSTALL_DIR%. The install is incomplete; run this again.
    goto fail
)

"%BUILD_PYTHON%" verify_staged_build.py "%INSTALL_DIR%" "%COLLECT_TOC%" "%BUILD_VER%"
if errorlevel 1 (
    echo ERROR: The installed SUYB folder does not match the verified build.
    echo It was NOT trusted or recorded for SNAP HQ. Run this again.
    goto fail
)

REM SNAP HQ pins and records in ONE step (SS-1891): trust-installed-exe.py
REM needs the version and the commit. The dirty and replace flags ride along
REM (SS-1419). Exit 3 means the pin is written but the record was refused:
REM a warning, as before. Any other non-zero exit means not trusted.
if not defined BUILD_COMMIT (
    echo ERROR: git could not report the commit, so SNAP HQ cannot trust this build.
    echo It is installed but NOT trusted or recorded. Fix git and run this again.
    goto fail
)
set "TRUST_OUT=%TEMP%\suyb-trust-%RANDOM%%RANDOM%.txt"
"%BUILD_PYTHON%" ..\hub\trust-installed-exe.py "%INSTALL_DIR%\suyb.exe" --version "%BUILD_VER%" --commit "%BUILD_COMMIT%" %DIRTY_FLAG% %REPLACE_FLAG% > "%TRUST_OUT%"
set "TRUST_RC=%ERRORLEVEL%"
set "EXE_SHA="
if exist "%TRUST_OUT%" set /p EXE_SHA=<"%TRUST_OUT%"
if exist "%TRUST_OUT%" del "%TRUST_OUT%"
if not "%TRUST_RC%"=="0" if not "%TRUST_RC%"=="3" set "EXE_SHA="
if not defined EXE_SHA (
    echo ERROR: Failed to record the trusted executable pin for SNAP HQ.
    goto fail
)
echo Trusted:       %INSTALL_DIR%\suyb.exe sha256 %EXE_SHA%
if "%TRUST_RC%"=="3" (
    set "WARNED=1"
    echo WARNING: SNAP HQ's build record was NOT updated; it still describes the previous
    echo          install. The new build is installed and trusted. Continuing.
) else if /i "%SOURCE_STATE%"=="dirty" (
    echo WARNING: SNAP HQ's build record marks this build dirty: commit %BUILD_COMMIT%
    echo          PLUS uncommitted changes. SNAP HQ's tool list does not show the mark.
)

echo.
if /i "%SOURCE_STATE%"=="dirty" (
    echo Build and install complete: %INSTALL_DIR%\suyb.exe v%BUILD_VER% from %BUILD_COMMIT% plus uncommitted changes
) else if /i "%SOURCE_STATE%"=="unknown" (
    echo Build and install complete: %INSTALL_DIR%\suyb.exe v%BUILD_VER%, commit unknown
) else (
    echo Build and install complete: %INSTALL_DIR%\suyb.exe v%BUILD_VER% at %BUILD_COMMIT%
)
if defined WARNED echo There were WARNINGS above. Read them.
popd
endlocal
exit /b 0

:fail
popd
endlocal
exit /b 1
