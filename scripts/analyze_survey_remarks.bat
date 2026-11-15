@echo off
REM Tags new survey remarks with themes using Gemini. Run it after new surveys come in.
cd /d "%~dp0.."
C:\xampp\php\php.exe scripts\analyze_survey_remarks.php %*
pause
