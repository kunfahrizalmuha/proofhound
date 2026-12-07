@echo off
rem Keeps the autonomous loop (pool scout + watchlist) running every minute without any visitors.
cd /d "%~dp0.."
"C:\xampp\php\php.exe" bin\proofhound.php loop
