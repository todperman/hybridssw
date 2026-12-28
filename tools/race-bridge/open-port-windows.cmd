@echo off
rem Lets other PCs on the same local network open the race pages (TCP 8095 only)
net session >nul 2>nul || goto admin
netsh advfirewall firewall delete rule name="Hybrid Race 8095" >nul
netsh advfirewall firewall add rule name="Hybrid Race 8095" dir=in action=allow protocol=TCP localport=8095 remoteip=LocalSubnet
exit /b

:admin
echo Right-click this file and choose "Run as administrator".
pause
