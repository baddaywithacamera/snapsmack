@echo off
setlocal
cd /d "%~dp0"
python -m PyInstaller --noconfirm --clean ptp.spec
if errorlevel 1 exit /b 1
echo Built dist\ptp.exe
