@echo off
title GP Retail ERP - Silent Printer Connector
cd /d "%~dp0"

echo =================================================================
echo   GP Retail ERP - Silent Printer Connector Service
echo =================================================================
echo.

set "NODE_EXE=node"
where node >nul 2>nul
if %errorlevel% neq 0 (
    if exist "D:\Program Files\nodejs\node.exe" set "NODE_EXE=D:\Program Files\nodejs\node.exe"
    if exist "C:\Program Files\nodejs\node.exe" set "NODE_EXE=C:\Program Files\nodejs\node.exe"
    if exist "C:\Program Files (x86)\nodejs\node.exe" set "NODE_EXE=C:\Program Files (x86)\nodejs\node.exe"
    if exist "%LOCALAPPDATA%\Programs\nodejs\node.exe" set "NODE_EXE=%LOCALAPPDATA%\Programs\nodejs\node.exe"
)

"%NODE_EXE%" -v >nul 2>nul
if errorlevel 1 (
    rem No Node.js yet: download the official LTS installer from nodejs.org and install it.
    powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0install_node.ps1"
    if exist "C:\Program Files\nodejs\node.exe" set "NODE_EXE=C:\Program Files\nodejs\node.exe"
    if exist "C:\Program Files (x86)\nodejs\node.exe" set "NODE_EXE=C:\Program Files (x86)\nodejs\node.exe"
)

"%NODE_EXE%" -v >nul 2>nul
if errorlevel 1 (
    echo [ERROR] Node.js could not be installed on this computer.
    echo Install Node.js from https://nodejs.org/ and run this file again.
    echo.
    pause
    exit /b 1
)

if "%1"=="configure" (
    "%NODE_EXE%" configure.js
    pause
    exit /b 0
)

powershell -NoProfile -Command "Get-NetTCPConnection -LocalPort 5001 -ErrorAction SilentlyContinue | Select-Object -ExpandProperty OwningProcess | Where-Object { $_ -gt 0 } | ForEach-Object { Stop-Process -Id $_ -Force -ErrorAction SilentlyContinue }" >nul 2>nul

echo Starting Local Silent Printer Service on ws://127.0.0.1:5001
echo.
echo =================================================================
echo   Keep this terminal window open in background for silent print.
echo =================================================================
echo.

"%NODE_EXE%" server.js

if %errorlevel% neq 0 (
    echo.
    echo The connector in this window has stopped.
    echo If install_autostart.bat was just run, that is expected: the connector now runs in the background.
    echo Click Reconnect on the Printing Configuration page to check it is connected.
)

pause
