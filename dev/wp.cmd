@echo off
rem WP-CLI wrapper for this local install: dev\wp.cmd <args>
setlocal
cd /d "%~dp0.."
".tools\php\php.exe" -c ".tools\php\php.ini" ".tools\wp-cli.phar" %* --path="%CD%\wp"
