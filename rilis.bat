@echo off
REM STOCKWISE - rilis ke server lokal lalu Google Cloud. Pakai:  rilis "pesan perubahan"
REM Pilihan: -Migrate  -Test  -NoWait  -LocalOnly   (lihat deploy\rilis.ps1)
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0deploy\rilis.ps1" %*
