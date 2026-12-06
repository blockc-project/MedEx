@echo off
REM MedEx Olongapo - database backup for Windows + XAMPP (double-click or schedule with Task Scheduler)
REM Restore: C:\xampp\mysql\bin\mysql.exe -u root medex_olongapo < database\backups\medex_YYYYMMDD_HHMM.sql
setlocal
set MYSQLDUMP=C:\xampp\mysql\bin\mysqldump.exe
set DB=medex_olongapo
if not exist "%~dp0backups" mkdir "%~dp0backups"
for /f %%i in ('powershell -NoProfile -Command "Get-Date -Format yyyyMMdd_HHmm"') do set STAMP=%%i
"%MYSQLDUMP%" -u root --single-transaction --routines --triggers --events --default-character-set=utf8mb4 %DB% > "%~dp0backups\medex_%STAMP%.sql"
if errorlevel 1 (echo Backup FAILED & exit /b 1)
echo Backup saved: %~dp0backups\medex_%STAMP%.sql
