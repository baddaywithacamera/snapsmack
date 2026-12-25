@echo off
setlocal EnableExtensions
REM -------------------------------------------------------------------------
REM  SMACK UP YOUR BACKUP - onedir build and install (SS-1419)
REM  Builds:   dist\suyb\suyb.exe + dist\suyb\_internal + dist\suyb\version.txt
REM  Installs: %SNAPSMACK_HOME%\suyb (default C:\snapsmack\suyb), the exact
REM            folder SNAP HQ launches.
REM
REM  1. The version is READ, never bumped: BUILD_VERSION in _version.py must
REM     already have a "## <version>" entry in CHANGELOG.md, and must be newer
REM     than the installed version.txt. A desktop update never reverts a version.
REM  2. The build sources must be committed; that commit is what SNAP HQ records.
REM  3. smackupyourbackup.spec builds the onedir bundle; verify_staged_build.py
REM     checks the staged exe, its entry script, version, icon and every runtime
REM     file before anything installed is touched.
REM  4. The installed build is REPLACED. No previous-executable copy is kept
REM     (Sean, 26 November 2026; tools\DESKTOP-RELEASE-CHECKLIST.md step 6).
REM  5. The installed folder is verified again, then trusted and recorded:
REM     tools\DESKTOP-RELEASE-CHECKLIST.md step 7.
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

"%BUILD_PYTHON%" build_checks.py not-older "%INSTALL_DIR%" "%BUILD_VER%"
if errorlevel 1 goto fail

set "BUILD_COMMIT="
for /f "delims=" %%C in ('call "%BUILD_PYTHON%" build_checks.py source-clean "..\.." tools/smack-up-your-backup tools/_shared tools/take-your-shit-with-you tools/_build tools/hub/icons') do set "BUILD_COMMIT=%%C"
if not defined BUILD_COMMIT (
    echo ERROR: Commit the SUYB build sources first. Nothing was built.
    goto fail
)
echo Build commit:  %BUILD_COMMIT%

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
    goto fail
)

set "EXE_SHA="
for /f "delims=" %%S in ('call "%BUILD_PYTHON%" ..\hub\trust-installed-exe.py "%INSTALL_DIR%\suyb.exe"') do set "EXE_SHA=%%S"
if not defined EXE_SHA (
    echo ERROR: Failed to record the trusted executable pin for SNAP HQ.
    goto fail
)
echo Trusted:       %INSTALL_DIR%\suyb.exe sha256 %EXE_SHA%

"%BUILD_PYTHON%" ..\hub\record-installed-build.py suyb --version "%BUILD_VER%" --commit "%BUILD_COMMIT%" --sha256 "%EXE_SHA%"
if errorlevel 1 (
    echo ERROR: Failed to write SNAP HQ's build record for SUYB.
    goto fail
)

echo.
echo Build and install complete: %INSTALL_DIR%\suyb.exe v%BUILD_VER% at %BUILD_COMMIT%
popd
endlocal
exit /b 0

:fail
popd
endlocal
exit /b 1
