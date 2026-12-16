@echo off
REM Laravel's PHP router expects the current directory to be public.
cd /d "%~dp0public"
REM Use PHP 8.4 for this process because the locked spreadsheet package does not support PHP 8.5.
set "PATH=C:\php84;%PATH%"
REM The asset overview serializes thousands of rows; keep enough memory for the local Inertia response.
"C:\php84\php.exe" -d memory_limit=512M -S 127.0.0.1:8000 "%~dp0vendor\laravel\framework\src\Illuminate\Foundation\resources\server.php"
REM Keep startup errors visible after the server exits.
pause
