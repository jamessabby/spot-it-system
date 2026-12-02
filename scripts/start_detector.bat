@echo off
title S.P.O.T.-IT - detector
REM Start XAMPP Apache + MySQL FIRST. Close this window (or press Ctrl+C) to stop.
cd /d "%~dp0.."
set SPOTIT_DEPLOY=local
set /p ROOM=Room to monitor (e.g. MLH305, MLB101), or Enter to let the dashboard choose: 
echo.
REM Two-camera rooms: run this window TWICE for the same room - answer 1 (LEFT)
REM in one and 2 (RIGHT) in the other. One-camera rooms: just press Enter.
set CAM=1
if not "%ROOM%"=="" set /p CAM=Camera number for this window (1 = LEFT, 2 = RIGHT) [1]: 
if "%CAM%"=="2" (set SPOTIT_CAMERA=2) else (set SPOTIT_CAMERA=)
echo.
if "%ROOM%"=="" (py -3 detector\main.py) else (py -3 detector\main.py %ROOM%)
pause
