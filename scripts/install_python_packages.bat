@echo off
title S.P.O.T.-IT - install Python packages
REM One-time setup for the detector. Works from wherever the project folder is.
cd /d "%~dp0.."
echo Installing the detector's Python packages...
echo.
REM opencv-python (with GUI) instead of the -headless build listed in
REM detector\requirements.txt: the video window needs a desktop.
REM Never have BOTH opencv-python and opencv-python-headless installed.
py -3 -m pip uninstall -y opencv-python-headless >nul 2>&1
py -3 -m pip install --upgrade pip
py -3 -m pip install "opencv-python>=4.8,<5" "numpy>=1.24,<3" "requests>=2.31"
echo.
py -3 -c "import cv2, numpy, requests; print('OK  OpenCV', cv2.__version__, '| numpy', numpy.__version__)"
pause
