@echo off
title Hybrid Race - keep this window open
chcp 65001 >nul
set PYTHONUTF8=1
cd /d "%~dp0"

:findpython
set PY=py -3
%PY% -c "import sys; sys.exit(sys.version_info < (3, 9))" >nul 2>nul && goto haspython
set PY=python
%PY% -c "import sys; sys.exit(sys.version_info < (3, 9))" >nul 2>nul && goto haspython
set PY="%LocalAppData%\Programs\Python\Python313\python.exe"
%PY% -c "import sys; sys.exit(sys.version_info < (3, 9))" >nul 2>nul && goto haspython
if defined TRIED goto nopython
set TRIED=1
echo Installing Python 3.13 (one time only, a few minutes)...
winget install -e --id Python.Python.3.13 --source winget --scope user
goto findpython

:haspython
rem First run only: lets other PCs on the local network open the race pages. Windows asks for permission.
netsh advfirewall firewall show rule name="Hybrid Race 8095" >nul 2>nul && goto token
echo Opening port 8095 for the local network. Click Yes when Windows asks.
powershell -NoProfile -Command "Start-Process -FilePath '%~dp0open-port-windows.cmd' -Verb RunAs -Wait"

:token
if not exist bridge.ini goto noini
findstr /r /c:"^ *token *= *hrt_" bridge.ini >nul && goto start
if defined ASKED goto wait
set ASKED=1
echo Paste the token after "token =" in Notepad, then press Ctrl+S. This window continues by itself.
start "" notepad bridge.ini

:wait
rem Do not wait for Notepad to close: on Windows 11 it can stay in the background
timeout /t 2 >nul
goto token

:start
rem Lets Windows fetch the website's root certificate, which Python cannot do by itself
curl.exe -s -m 15 -o nul https://hybridssw.srisawan.com/robots.txt
%PY% race_bridge.py --check
echo.
set OPEN=--open

:again
%PY% race_bridge.py %OPEN%
if %errorlevel%==0 goto end
if %errorlevel%==3 goto end
set OPEN=
echo Stopped. Restarting in 5 seconds...
timeout /t 5 >nul
goto again

:nopython
echo Could not install Python. Get it from https://www.python.org/downloads/windows/ then open this file again.
goto end

:noini
echo bridge.ini is missing. Unzip the whole folder first, do not run this from inside the zip.

:end
pause
