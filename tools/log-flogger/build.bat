@echo off
REM ─────────────────────────────────────────────────────────────────────────
REM  TRAFFIC COP — onedir build & install script (SS-1887)
REM  Requires: Python 3.10+, pip install -r requirements.txt
REM  Output:   C:\snapsmack\traffic-cop\traffic-cop.exe (+ _internal)
REM ─────────────────────────────────────────────────────────────────────────
pushd "%~dp0"
if errorlevel 1 exit /b 1

for /f "delims=" %%V in ('python -c "import _version; print(_version.BUILD_VERSION)"') do set BUILD_VER=%%V

if exist build rmdir /s /q build
if exist dist rmdir /s /q dist

echo Building onedir dist\traffic-cop\traffic-cop.exe (v%BUILD_VER%)...
pyinstaller --noconfirm --clean traffic-cop.spec
if errorlevel 1 (
    echo ERROR: PyInstaller build failed.
    popd
    exit /b 1
)

if not exist "dist\traffic-cop\traffic-cop.exe" (
    echo ERROR: dist\traffic-cop\traffic-cop.exe was not produced.
    popd
    exit /b 1
)

if not exist "C:\snapsmack\traffic-cop" mkdir "C:\snapsmack\traffic-cop"
robocopy "dist\traffic-cop" "C:\snapsmack\traffic-cop" /E /NFL /NDL /NJH /NJS >nul
if errorlevel 8 (
    echo ERROR: robocopy deployment failed.
    popd
    exit /b 1
)

python ..\hub\trust-installed-exe.py "C:\snapsmack\traffic-cop\traffic-cop.exe" --version-from-exe --commit-from-git
if errorlevel 1 (
    echo ERROR: Failed to record trusted executable pin for SNAP HQ.
    popd
    exit /b 1
)

echo Build and deployment complete: C:\snapsmack\traffic-cop\traffic-cop.exe (v%BUILD_VER%)
popd
