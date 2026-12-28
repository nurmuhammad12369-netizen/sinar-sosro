@echo off
REM Backup database Sinar Sosro WMS. Daftarkan file ini di Windows Task Scheduler (harian).
"C:\xampp\php\php.exe" "C:\xampp\htdocs\sinar_sosro_gudang\scripts\backup_db.php" >> "C:\xampp\htdocs\sinar_sosro_gudang\storage\logs\backup.log" 2>&1
