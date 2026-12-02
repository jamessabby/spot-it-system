@echo off
title S.P.O.T.-IT - detector (with video window)
REM Same as start_detector.bat, plus a live window showing the ROI boxes (tuning / demo).
REM Start XAMPP Apache + MySQL FIRST. Close this window (or press Q in the video) to stop.
cd /d "%~dp0.."
set SPOTIT_DEPLOY=local
set SPOTIT_GUI=1
set /p ROOM=Room to monitor (e.g. MLH305, MLB101):
echo.
REM Two-camera rooms: answer 1 (LEFT) or 2 (RIGHT). One-camera rooms: just press Enter.
set CAM=1
set /p CAM=Camera number for this window (1 = LEFT, 2 = RIGHT) [1]:
if "%CAM%"=="2" (set SPOTIT_CAMERA=2) else (set SPOTIT_CAMERA=)
echo.
py -3 detector\main.py %ROOM%
pause
