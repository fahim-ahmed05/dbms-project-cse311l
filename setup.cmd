@echo off
setlocal EnableExtensions

rem ---------------------------------------------------------------------
rem Inventory & POS - one-time project setup.
rem Downloads XAMPP into the project folder, extracts it locally, links the
rem project into XAMPP's htdocs, creates config/config.php and imports the
rem demo databases. Downloaded files live under xampp\ and downloads\ and
rem are ignored by Git.
rem ---------------------------------------------------------------------

cd /d "%~dp0"
for %%I in ("%CD%") do set "PROJECT_NAME=%%~nxI"
set "ROOT=%CD%"
set "XAMPP_DIR=%ROOT%\xampp"
set "DOWNLOADS_DIR=%ROOT%\downloads"
set "XAMPP_ARCHIVE=%DOWNLOADS_DIR%\xampp-windows-x64-8.2.12-0-VS16.7z"
set "XAMPP_URL=https://download.sourceforge.net/project/xampp/XAMPP%%20Windows/8.2.12/xampp-windows-x64-8.2.12-0-VS16.7z"
set "XAMPP_SHA1=44a447aaf9591e13b35c5a5e330b4579b983a2cb"
set "SEVENZIP="

echo ============================================================
echo  Inventory ^& POS - project setup
echo ============================================================
echo.

if exist "%XAMPP_DIR%\mysql\bin\mysqld.exe" goto xampp_ready

echo [1/5] Downloading XAMPP 8.2.12 ...
if not exist "%DOWNLOADS_DIR%" mkdir "%DOWNLOADS_DIR%"
if exist "%XAMPP_ARCHIVE%" goto check_archive

where curl.exe >nul 2>&1
if errorlevel 1 goto download_powershell

curl.exe -L --fail --retry 3 --output "%XAMPP_ARCHIVE%" "%XAMPP_URL%"
if errorlevel 1 goto fail_download
goto check_archive

:download_powershell
powershell -NoProfile -ExecutionPolicy Bypass -Command "[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12; Invoke-WebRequest -Uri $env:XAMPP_URL -OutFile $env:XAMPP_ARCHIVE"
if errorlevel 1 goto fail_download

:check_archive
echo [2/5] Verifying download...
set "ACTUAL_SHA1="
for /f "delims=" %%H in ('powershell -NoProfile -ExecutionPolicy Bypass -Command "(Get-FileHash -Algorithm SHA1 -LiteralPath $env:XAMPP_ARCHIVE).Hash.ToLower()"') do set "ACTUAL_SHA1=%%H"
if /i not "%ACTUAL_SHA1%"=="%XAMPP_SHA1%" (
    echo ERROR: Download checksum mismatch.
    del /f /q "%XAMPP_ARCHIVE%" >nul 2>&1
    goto fail_download
)

echo [3/5] Extracting XAMPP into the project folder...
call :find_7zip
if not defined SEVENZIP goto fail_7zip
if exist "%DOWNLOADS_DIR%\xampp-extract" rmdir /s /q "%DOWNLOADS_DIR%\xampp-extract"
"%SEVENZIP%" x "%XAMPP_ARCHIVE%" -o"%DOWNLOADS_DIR%\xampp-extract" -y >nul
if errorlevel 1 goto fail_extract
if exist "%XAMPP_DIR%" rmdir /s /q "%XAMPP_DIR%"
if exist "%DOWNLOADS_DIR%\xampp-extract\xampp\mysql\bin\mysqld.exe" goto move_inner
move "%DOWNLOADS_DIR%\xampp-extract" "%XAMPP_DIR%" >nul
if errorlevel 1 goto fail_extract
goto extracted

:move_inner
move "%DOWNLOADS_DIR%\xampp-extract\xampp" "%XAMPP_DIR%" >nul
if errorlevel 1 goto fail_extract

:extracted
rmdir /s /q "%DOWNLOADS_DIR%\xampp-extract" >nul 2>&1

echo [4/5] Configuring XAMPP for this folder...
rem XAMPP's setup script asks whether to refresh its paths; answer "1" (yes).
> "%DOWNLOADS_DIR%\xampp-answers.txt" (
    echo 1
    echo 1
    echo 1
)
pushd "%XAMPP_DIR%"
call setup_xampp.bat < "%DOWNLOADS_DIR%\xampp-answers.txt" > nul 2>&1
if errorlevel 1 goto fail_setup_xampp
findstr /i /c:"DIR = %XAMPP_DIR%" "%XAMPP_DIR%\install\install.sys" >nul
if errorlevel 1 goto fail_setup_xampp
popd
goto link_project

:xampp_ready
echo [1/5] XAMPP is already in "%XAMPP_DIR%".
echo [2/5] Skipping download.
echo [3/5] Skipping extraction.
echo [4/5] Configuring project link and config...

:link_project
if not exist "%XAMPP_DIR%\htdocs" mkdir "%XAMPP_DIR%\htdocs"
if exist "%XAMPP_DIR%\htdocs\%PROJECT_NAME%" goto config_ready
mklink /J "%XAMPP_DIR%\htdocs\%PROJECT_NAME%" "%ROOT%" >nul
if errorlevel 1 goto fail_link

:config_ready
if not exist "%ROOT%\config\config.php" goto create_config
echo config\config.php already exists - keeping it.
goto import_databases

:create_config
copy /Y "%ROOT%\config\config.example.php" "%ROOT%\config\config.php" >nul
powershell -NoProfile -ExecutionPolicy Bypass -Command "$p=Join-Path $env:ROOT 'config\config.php'; $c=[IO.File]::ReadAllText($p); $c=$c.Replace('http://localhost/dbms-project-cse311l/','http://localhost/' + $env:PROJECT_NAME + '/'); [IO.File]::WriteAllText($p, $c, (New-Object System.Text.UTF8Encoding($false)))"
if errorlevel 1 goto fail_config
echo Created config\config.php for http://localhost/%PROJECT_NAME%/.

:import_databases
echo [5/5] Starting MySQL and importing the demo databases...
set "MYSQL=%XAMPP_DIR%\mysql\bin\mysql.exe"
set "MYSQLADMIN=%XAMPP_DIR%\mysql\bin\mysqladmin.exe"
set "MYSQLD=%XAMPP_DIR%\mysql\bin\mysqld.exe"
set "STARTED_MYSQL=0"

"%MYSQLADMIN%" --host=127.0.0.1 --port=3306 --user=root ping >nul 2>&1
if not errorlevel 1 goto mysql_ready

echo Starting MySQL...
pushd "%XAMPP_DIR%"
start "POS setup MySQL" /min "%MYSQLD%" "--defaults-file=%XAMPP_DIR%\mysql\bin\my.ini" --standalone
popd
set "STARTED_MYSQL=1"
set /a WAIT_COUNT=0

:wait_mysql
"%MYSQLADMIN%" --host=127.0.0.1 --port=3306 --user=root ping >nul 2>&1
if not errorlevel 1 goto mysql_ready
set /a WAIT_COUNT+=1
if %WAIT_COUNT% GEQ 30 goto fail_mysql
timeout /t 1 /nobreak >nul
goto wait_mysql

:mysql_ready
for %%F in (pos_analytics_logs_db.sql pos_store_db.sql analytics_routines.sql seed_data.sql) do (
    set "IMPORT_FILE=%%F"
    echo Importing sql\%%F ...
    "%MYSQL%" --host=127.0.0.1 --port=3306 --user=root --default-character-set=utf8mb4 < "%ROOT%\sql\%%F"
    if errorlevel 1 goto fail_import
)

if "%STARTED_MYSQL%"=="1" "%MYSQLADMIN%" --host=127.0.0.1 --port=3306 --user=root shutdown >nul 2>&1

echo.
echo Setup finished successfully.
echo Run start.cmd to start everything and open the app in Chrome.
echo Demo logins: admin, cashier1, manager1 - password: admin123
echo.
pause
exit /b 0

rem ---------------------------------------------------------------------
rem Helpers
rem ---------------------------------------------------------------------

:find_7zip
where 7z.exe >nul 2>&1
if not errorlevel 1 set "SEVENZIP=7z.exe"
if defined SEVENZIP goto :eof
if exist "%ProgramFiles%\7-Zip\7z.exe" set "SEVENZIP=%ProgramFiles%\7-Zip\7z.exe"
if defined SEVENZIP goto :eof
if exist "%ProgramFiles(x86)%\7-Zip\7z.exe" set "SEVENZIP=%ProgramFiles(x86)%\7-Zip\7z.exe"
if defined SEVENZIP goto :eof
if exist "%DOWNLOADS_DIR%\7zr.exe" goto use_downloaded_7zip

echo Downloading 7-Zip standalone extractor...
where curl.exe >nul 2>&1
if errorlevel 1 goto download_7zip_powershell
curl.exe -L --fail --output "%DOWNLOADS_DIR%\7zr.exe" "https://www.7-zip.org/a/7zr.exe"
if errorlevel 1 exit /b 1
goto use_downloaded_7zip

:download_7zip_powershell
powershell -NoProfile -ExecutionPolicy Bypass -Command "[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12; Invoke-WebRequest -Uri 'https://www.7-zip.org/a/7zr.exe' -OutFile (Join-Path $env:DOWNLOADS_DIR '7zr.exe')"
if errorlevel 1 exit /b 1

:use_downloaded_7zip
if exist "%DOWNLOADS_DIR%\7zr.exe" set "SEVENZIP=%DOWNLOADS_DIR%\7zr.exe"
goto :eof

rem ---------------------------------------------------------------------
rem Errors
rem ---------------------------------------------------------------------

:fail_download
echo.
echo ERROR: Could not download XAMPP. Check your internet connection and run setup.cmd again.
goto fail

:fail_7zip
echo.
echo ERROR: 7-Zip extractor is unavailable. Install 7-Zip or check your internet connection and retry.
goto fail

:fail_extract
echo.
echo ERROR: Could not extract the XAMPP archive. Delete the downloads\ folder and run setup.cmd again.
goto fail

:fail_setup_xampp
popd
echo.
echo ERROR: XAMPP's setup script failed to configure the local paths.
echo Make sure the Microsoft Visual C++ runtime required by XAMPP is installed, then retry.
goto fail

:fail_link
echo.
echo ERROR: Could not create the htdocs link inside xampp\htdocs. Close anything using that folder and retry.
goto fail

:fail_config
echo.
echo ERROR: Could not create config\config.php. Copy config\config.example.php manually.
goto fail

:fail_mysql
echo.
echo ERROR: MySQL did not start within 30 seconds. Make sure port 3306 is free and try again.
goto fail

:fail_import
if "%STARTED_MYSQL%"=="1" "%MYSQLADMIN%" --host=127.0.0.1 --port=3306 --user=root shutdown >nul 2>&1
echo.
echo ERROR: Could not import sql\%IMPORT_FILE%. Check the MySQL error log and run setup.cmd again.
goto fail

:fail
echo.
pause
exit /b 1
