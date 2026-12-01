@echo off
title CCT Digital Thesis Repository - Setup
cd /d "%~dp0"

echo ========================================
echo  CCT Digital Thesis Repository Setup
echo ========================================
echo.
echo This script will launch the PowerShell setup.
echo.
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0setup.ps1"
if %ERRORLEVEL% NEQ 0 (
    echo.
    echo Setup exited with error code %ERRORLEVEL%.
    echo Try running setup.ps1 manually from PowerShell:
    echo   powershell -ExecutionPolicy Bypass -File "%~dp0setup.ps1"
    pause
)
