@echo off
REM SMACKPRESS -- build a portable Windows exe (SNAPSMACK). Qt shell on COLD SNAP's engine.
cd /d "%~dp0"
set "BUILD_PYTHON=C:\dev\snapsmack\.python-build\python.exe"
echo === Checking isolated build environment ===
"%BUILD_PYTHON%" -c "import PyInstaller, PySide6, requests, keyring"
if errorlevel 1 goto fail
echo === Building SmackPress.exe ===
REM SmackPress.spec lists everything the program needs. Do not list it again here.
"%BUILD_PYTHON%" -m PyInstaller --noconfirm --clean SmackPress.spec
if errorlevel 1 goto fail
echo === Starting the finished program in a private folder ===
set "CHECK_DIR=%TEMP%\smackpress-self-check-%RANDOM%"
setlocal
set "SNAPSMACK_HOME=%CHECK_DIR%\home"
set "QT_QPA_PLATFORM=offscreen"
set "QT_QPA_FONTDIR=%WINDIR%\Fonts"
start "" /wait "dist\SmackPress.exe" --self-check "%CHECK_DIR%"
endlocal & set "CHECK_RESULT=%ERRORLEVEL%"
echo Result and two window pictures: %CHECK_DIR%
if not "%CHECK_RESULT%"=="0" goto fail
set DEPLOY=C:\snapsmack\smackpress
if not exist "%DEPLOY%" mkdir "%DEPLOY%"
copy /y "dist\SmackPress.exe" "%DEPLOY%\SmackPress.exe"
C:\dev\snapsmack\.python-build\python.exe ..\hub\trust-installed-exe.py "%DEPLOY%\SmackPress.exe" --version-from-exe --commit-from-git
echo === Done: %DEPLOY%\SmackPress.exe ===
goto end
:fail
echo BUILD FAILED
exit /b 1
:end
