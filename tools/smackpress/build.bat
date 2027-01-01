@echo off
REM SMACKPRESS -- build the Windows program from SmackPress.spec. It is a folder: the exe needs _internal beside it.
cd /d "%~dp0"
set "BUILD_PYTHON=C:\dev\snapsmack\.python-build\python.exe"
echo === Checking isolated build environment ===
"%BUILD_PYTHON%" -c "import PyInstaller, PySide6, requests, keyring"
if errorlevel 1 goto fail
echo === Building SmackPress.exe ===
"%BUILD_PYTHON%" -m PyInstaller --noconfirm --clean SmackPress.spec
if errorlevel 1 goto fail
set DEPLOY=C:\snapsmack\smackpress
if not exist "%DEPLOY%" mkdir "%DEPLOY%"
robocopy "dist\SmackPress" "%DEPLOY%" /E /NJH /NJS /NDL /NFL
if errorlevel 8 goto fail
C:\dev\snapsmack\.python-build\python.exe ..\hub\trust-installed-exe.py "%DEPLOY%\SmackPress.exe" --version-from-exe --commit-from-git
echo === Done: %DEPLOY%\SmackPress.exe ===
goto end
:fail
echo BUILD FAILED
exit /b 1
:end
