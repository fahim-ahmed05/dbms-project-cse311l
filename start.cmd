@echo off
setlocal EnableExtensions

rem ---------------------------------------------------------------------
rem Inventory & POS - start the local stack and open the app in Chrome.
rem Starts the project-local XAMPP services (MySQL + Apache) when needed,
rem waits for the login page, then launches Chrome.
rem ---------------------------------------------------------------------

cd /d "%~dp0"
for %%I in ("%CD%") do set "PROJECT_NAME=%%~nxI"
set "ROOT=%CD%"
set "XAMPP_DIR=%ROOT%\xampp"
set "URL=http://localhost/%PROJECT_NAME%/login.php"

if not exist "%XAMPP_DIR%\mysql\bin\mysqld.exe" (
    echo XAMPP is not installed yet. Run setup.cmd first.
    echo.
    pause
    exit /b 1
)

if not exist "%ROOT%\config\config.php" (
    echo config\config.php is missing. Run setup.cmd first.
    echo.
    pause
    exit /b 1
)

set "MYSQLADMIN=%XAMPP_DIR%\mysql\bin\mysqladmin.exe"
set "MYSQLD=%XAMPP_DIR%\mysql\bin\mysqld.exe"

echo Starting MySQL...
"%MYSQLADMIN%" --host=127.0.0.1 --port=3306 --user=root ping >nul 2>&1
if not errorlevel 1 goto mysql_running
pushd "%XAMPP_DIR%"
start "POS MySQL" /min "%MYSQLD%" "--defaults-file=%XAMPP_DIR%\mysql\bin\my.ini" --standalone
popd
call :wait_for_mysql
if errorlevel 1 goto fail_mysql
goto check_apache

:mysql_running
echo MySQL is already running.

:check_apache
curl.exe -s -o nul --max-time 2 "http://localhost/" >nul 2>&1
if not errorlevel 1 goto apache_running
echo Starting Apache...
pushd "%XAMPP_DIR%"
start "POS Apache" /min "%XAMPP_DIR%\apache\bin\httpd.exe"
popd
goto wait_for_app

:apache_running
echo Apache is already running.

:wait_for_app
echo Waiting for the app...
set /a WAIT_COUNT=0

:wait_for_app_loop
curl.exe -s -o nul --max-time 2 "%URL%" >nul 2>&1
if not errorlevel 1 goto launch_chrome
set /a WAIT_COUNT+=1
if %WAIT_COUNT% GEQ 30 goto launch_chrome
timeout /t 1 /nobreak >nul
goto wait_for_app_loop

:launch_chrome
echo Opening %URL% ...
set "CHROME="
if exist "%ProgramFiles%\Google\Chrome\Application\chrome.exe" set "CHROME=%ProgramFiles%\Google\Chrome\Application\chrome.exe"
if not defined CHROME if exist "%ProgramFiles(x86)%\Google\Chrome\Application\chrome.exe" set "CHROME=%ProgramFiles(x86)%\Google\Chrome\Application\chrome.exe"
if not defined CHROME if exist "%LocalAppData%\Google\Chrome\Application\chrome.exe" set "CHROME=%LocalAppData%\Google\Chrome\Application\chrome.exe"
if defined CHROME goto launch_found_chrome

start "" "%URL%"
exit /b 0

:launch_found_chrome
start "" "%CHROME%" "%URL%"
exit /b 0

:wait_for_mysql
set /a WAIT_COUNT=0

:wait_for_mysql_loop
"%MYSQLADMIN%" --host=127.0.0.1 --port=3306 --user=root ping >nul 2>&1
if not errorlevel 1 exit /b 0
set /a WAIT_COUNT+=1
if %WAIT_COUNT% GEQ 30 exit /b 1
timeout /t 1 /nobreak >nul
goto wait_for_mysql_loop

:fail_mysql
echo.
echo ERROR: MySQL did not start within 30 seconds. Make sure port 3306 is free and try again.
echo.
pause
exit /b 1
