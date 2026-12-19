@echo off
REM ─────────────────────────────────────────────────────────────────────────
REM  Unzucker — build script
REM  Requires: Python 3.11+, pip install -r requirements.txt
REM  Output:   C:\snapsmack\unzucker\unzucker.exe
REM  Auto-increments the patch version in main.py on every build.
REM ─────────────────────────────────────────────────────────────────────────

REM ── Read current BUILD_VERSION from main.py ───────────────────────────────
for /f "tokens=3 delims= " %%V in ('findstr /C:"BUILD_VERSION = " main.py') do set RAW_VER=%%V
set OLD_VER=%RAW_VER:"=%

REM ── Increment patch number ────────────────────────────────────────────────
for /f "tokens=1,2,3 delims=." %%A in ("%OLD_VER%") do (
    set MAJOR=%%A
    set MINOR=%%B
    set /a PATCH=%%C+1
)
set BUILD_VER=%MAJOR%.%MINOR%.%PATCH%

REM ── Write new version back to main.py ────────────────────────────────────
REM    Use explicit UTF-8 (no BOM) to avoid corrupting non-ASCII chars in source.
powershell -Command "$c = [System.IO.File]::ReadAllText('main.py', [System.Text.Encoding]::UTF8); $c = $c -replace 'BUILD_VERSION = \"%OLD_VER%\"', 'BUILD_VERSION = \"%BUILD_VER%\"'; [System.IO.File]::WriteAllText('main.py', $c, (New-Object System.Text.UTF8Encoding $false))"

set EXE_NAME=unzucker-%BUILD_VER%.exe
echo Previous version: %OLD_VER%
echo Build version:    %BUILD_VER%
echo Output name:      %EXE_NAME%

echo Installing dependencies...
pip install -r requirements.txt

echo.
echo Building %EXE_NAME%...
python ..\_build\desktop_version.py resource main.py UNZUCKER build\version-resource.txt
if errorlevel 1 exit /b 1

pyinstaller ^
    --version-file build\version-resource.txt ^
    --onefile ^
    --windowed ^
    --clean ^
    --name unzucker-%BUILD_VER% ^
    --hidden-import=tkinter ^
    --hidden-import=tkinter.ttk ^
    --hidden-import=PIL ^
    --hidden-import=PIL.Image ^
    --hidden-import=PIL.ImageTk ^
    --hidden-import=piexif ^
    --paths=..\_shared ^
    --hidden-import=snap_connections ^
    --hidden-import=snap_profiles ^
    --hidden-import=snap_creds ^
    --hidden-import=snap_home ^
    --hidden-import=snap_site_settings ^
    --hidden-import=snap_vault ^
    main.py

echo.
if errorlevel 1 exit /b 1

if exist dist\%EXE_NAME% (
    python ..\_build\desktop_version.py sidecar dist\%EXE_NAME% %BUILD_VER%
    if errorlevel 1 exit /b 1
    echo Build successful: dist\%EXE_NAME%
    echo.
    echo Deploying to C:\snapsmack\unzucker...
    if not exist C:\snapsmack\unzucker mkdir C:\snapsmack\unzucker
    copy /Y dist\%EXE_NAME% C:\snapsmack\unzucker\%EXE_NAME%
    copy /Y dist\%EXE_NAME% C:\snapsmack\unzucker\unzucker.exe
    if errorlevel 1 exit /b 1
    copy /Y dist\version.txt C:\snapsmack\unzucker\version.txt
    if errorlevel 1 exit /b 1
    C:\dev\snapsmack\.python-build\python.exe ..\hub\trust-installed-exe.py C:\snapsmack\unzucker\unzucker.exe --version-from-exe --commit-from-git
    echo Done. Launch: C:\snapsmack\unzucker\unzucker.exe
) else (
    echo Build FAILED. Check output above for errors.
)
pause

REM ===== SNAPSMACK EOF =====
