# setup.ps1 - One-click setup for CCT Digital Thesis Repository
# Run this from PowerShell (right-click -> Run with PowerShell, or .\setup.ps1)

$ErrorActionPreference = "Stop"
$ProjectRoot = Split-Path -Parent $MyInvocation.MyCommand.Path
$SeedFile = Join-Path $ProjectRoot "backend\database\Dump20261117.sql"
$EnvFile  = Join-Path $ProjectRoot "backend\.env"

Write-Host "=== City College of Tagaytay Digital Thesis Repository Setup ===" -ForegroundColor Cyan
Write-Host ""

# ---------------------------------------------------------------
# 1. Detect PHP
# ---------------------------------------------------------------
$phpPath = $null
if (Get-Command "php" -ErrorAction SilentlyContinue) {
    $phpPath = (Get-Command "php").Source
    Write-Host "[OK] PHP found: $phpPath" -ForegroundColor Green
} else {
    $paths = @(
        "C:\xampp\php\php.exe",
        "C:\laragon\bin\php\*\php.exe",
        "C:\wamp64\bin\php\php*\php.exe"
    )
    foreach ($pattern in $paths) {
        $found = Get-ChildItem $pattern -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($found) { $phpPath = $found.FullName; break }
    }
    if (-not $phpPath) {
        Write-Host "[WARN] PHP not found in PATH or common locations." -ForegroundColor Yellow
        Write-Host "       Install XAMPP (https://www.apachefriends.org) or Laragon (https://laragon.org)" -ForegroundColor Yellow
        Write-Host "       then re-run this script."
    } else {
        Write-Host "[OK] PHP found: $phpPath" -ForegroundColor Green
    }
}

# ---------------------------------------------------------------
# 2. Detect MySQL/MariaDB
# ---------------------------------------------------------------
$mysqlPath = $null
$mysqldumpPath = $null
$usingService = $false

# Try via commands
if (Get-Command "mysql" -ErrorAction SilentlyContinue) {
    $mysqlPath = "mysql"
    $mysqldumpPath = "mysqldump"
    Write-Host "[OK] MySQL CLI found in PATH" -ForegroundColor Green
    $usingService = $true
} else {
    $candidates = @(
        "C:\Program Files\MySQL\MySQL Server 8.0\bin\mysql.exe",
        "C:\Program Files\MySQL\MySQL Server *\bin\mysql.exe",
        "C:\xampp\mysql\bin\mysql.exe",
        "C:\laragon\bin\mysql\*\bin\mysql.exe",
        "C:\wamp64\bin\mysql\mysql*\bin\mysql.exe"
    )
    foreach ($pattern in $candidates) {
        $found = Get-ChildItem $pattern -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($found) { $mysqlPath = $found.FullName; break }
    }
    if ($mysqlPath) {
        $mysqldumpPath = $mysqlPath -replace "mysql\.exe$", "mysqldump.exe"
        Write-Host "[OK] MySQL found: $mysqlPath" -ForegroundColor Green
    } else {
        Write-Host "[WARN] MySQL CLI not found." -ForegroundColor Yellow
        Write-Host "       Make sure MySQL/MariaDB is installed and running." -ForegroundColor Yellow
    }
}

# ---------------------------------------------------------------
# 3. Check if MySQL service is running
# ---------------------------------------------------------------
$mysqlRunning = $false
if ($usingService) {
    # Try to connect via PHP or mysql command
    $testResult = & $mysqlPath "-u" $dbUser "-e" "SELECT 1" 2>$null
    if ($LASTEXITCODE -eq 0) { $mysqlRunning = $true }
}
if (-not $mysqlRunning) {
    # Check Windows services
    $services = @("MySQL", "MariaDB", "mysql", "mariadb")
    foreach ($svc in $services) {
        $s = Get-Service -Name $svc -ErrorAction SilentlyContinue
        if ($s -and $s.Status -eq "Running") { $mysqlRunning = $true; break }
    }
}

if (-not $mysqlRunning) {
    Write-Host "[INFO] MySQL/MariaDB does not appear to be running." -ForegroundColor Yellow
    Write-Host "       Starting XAMPP MySQL..." -ForegroundColor Yellow
    $xamppControl = "C:\xampp\xampp-control.exe"
    if (Test-Path $xamppControl) {
        Start-Process -FilePath "C:\xampp\mysql\bin\mysqld.exe" -NoNewWindow
        Start-Sleep -Seconds 3
        Write-Host "[OK] MySQL started via XAMPP" -ForegroundColor Green
        $mysqlRunning = $true
    } else {
        Write-Host "[WARN] Could not auto-start MySQL. Start it manually then re-run." -ForegroundColor Yellow
    }
} else {
    Write-Host "[OK] MySQL/MariaDB is running" -ForegroundColor Green
}
Write-Host ""

# ---------------------------------------------------------------
# 4. Configure .env
# ---------------------------------------------------------------
Write-Host "=== Database Configuration ===" -ForegroundColor Cyan
$dbHost = Read-Host "DB Host (default: 127.0.0.1)"
if (-not $dbHost) { $dbHost = "127.0.0.1" }

$dbPort = Read-Host "DB Port (default: 3306)"
if (-not $dbPort) { $dbPort = "3306" }

$dbUser = Read-Host "DB Username (default: root)"
if (-not $dbUser) { $dbUser = "root" }

$dbPass = Read-Host "DB Password (press Enter for none)"

$dbName = Read-Host "Database Name (default: digital_repository)"
if (-not $dbName) { $dbName = "digital_repository" }

Write-Host ""
Write-Host "=== Email / SMTP Configuration (optional, for signup verification) ===" -ForegroundColor Cyan
$smtpHost = Read-Host "SMTP Host (press Enter to skip)"
$smtpPort = "587"
$smtpUser = ""
$smtpPass = ""
$smtpFrom = ""

if ($smtpHost) {
    $smtpPort = Read-Host "SMTP Port (default: 587)"
    if (-not $smtpPort) { $smtpPort = "587" }
    $smtpUser = Read-Host "SMTP Username"
    $smtpPass = Read-Host "SMTP Password"
    $smtpFrom = Read-Host "SMTP From Name (default: City College of Tagaytay Digital Thesis Repository)"
    if (-not $smtpFrom) { $smtpFrom = "City College of Tagaytay Digital Thesis Repository" }
}

Write-Host ""
Write-Host "Writing .env file..." -ForegroundColor Cyan

@"
DB_HOST=$dbHost
DB_PORT=$dbPort
DB_USERNAME=$dbUser
DB_PASSWORD=$dbPass
DB_NAME=$dbName

SMTP_HOST=$smtpHost
SMTP_PORT=$smtpPort
SMTP_USER=$smtpUser
SMTP_PASS=$smtpPass
SMTP_FROM_NAME="$smtpFrom"
"@ | Out-File -FilePath $EnvFile -Encoding UTF8

Write-Host "[OK] .env file created at: $EnvFile" -ForegroundColor Green
Write-Host ""

# ---------------------------------------------------------------
# 5. Create database and import seed
# ---------------------------------------------------------------
if ($mysqlRunning -and $mysqlPath) {
    Write-Host "=== Database Setup ===" -ForegroundColor Cyan

    # Create database if not exists
    $createDbCmd = "CREATE DATABASE IF NOT EXISTS `$dbName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
    $savedMysqlPwd = $env:MYSQL_PWD
    if ($dbPass) { $env:MYSQL_PWD = $dbPass }
    & $mysqlPath "-u" $dbUser "-e" $createDbCmd 2>$null
    $env:MYSQL_PWD = $savedMysqlPwd

    if ($LASTEXITCODE -eq 0) {
        Write-Host "[OK] Database '$dbName' ready" -ForegroundColor Green
    } else {
        Write-Host "[WARN] Could not create database. It may already exist." -ForegroundColor Yellow
    }

    # Import seed data
    if (Test-Path $SeedFile) {
        Write-Host "Importing seed data from: $SeedFile" -ForegroundColor Cyan
        if ($dbPass) { $env:MYSQL_PWD = $dbPass }
        & $mysqlPath "-u" $dbUser $dbName "-e" "source $SeedFile" 2>$null
        $env:MYSQL_PWD = $savedMysqlPwd

        if ($LASTEXITCODE -eq 0) {
            Write-Host "[OK] Seed data imported successfully!" -ForegroundColor Green
        } else {
            Write-Host "[WARN] Seed import had issues. Try importing manually:" -ForegroundColor Yellow
            Write-Host "       $mysqlPath -u $dbUser $dbName < `"$SeedFile`"" -ForegroundColor Yellow
        }
    } else {
        Write-Host "[WARN] Seed file not found at: $SeedFile" -ForegroundColor Yellow
    }
} else {
    Write-Host "[SKIP] MySQL not available. Import the SQL file manually:" -ForegroundColor Yellow
    Write-Host "       $mysqlPath -u $dbUser $dbName < `"$SeedFile`"" -ForegroundColor Yellow
}
Write-Host ""

# ---------------------------------------------------------------
# 6. Check PHP extensions
# ---------------------------------------------------------------
if ($phpPath) {
    Write-Host "=== Checking PHP Extensions ===" -ForegroundColor Cyan
    $extensions = @("mysqli", "mbstring", "openssl", "gd", "zip", "xml")
    $missingExts = @()
    $phpModules = cmd /c "`"$phpPath`" -m 2>nul"
    foreach ($ext in $extensions) {
        $result = $phpModules | Select-String -Pattern "^$ext$" -SimpleMatch
        if ($result) {
            Write-Host "  [OK] $ext" -ForegroundColor Green
        } else {
            Write-Host "  [MISS] $ext" -ForegroundColor Yellow
            $missingExts += $ext
        }
    }
    if ($missingExts.Count -gt 0) {
        $phpIni = cmd /c "`"$phpPath`" --ini 2>nul" | Select-String "Loaded Configuration File" | ForEach-Object { $_ -replace ".*:\s*", "" }
        Write-Host ""
        Write-Host "  To enable missing extensions, edit: $phpIni" -ForegroundColor White
        Write-Host "  Uncomment (remove ';') the following lines:" -ForegroundColor White
        foreach ($ext in $missingExts) {
            Write-Host "    extension=$ext" -ForegroundColor Cyan
        }
    }
    Write-Host ""
}

# ---------------------------------------------------------------
# 7. Update .htaccess RewriteBase
# ---------------------------------------------------------------
Write-Host "=== Web Server Notes ===" -ForegroundColor Cyan
Write-Host "The project is auto-configured to work from any subdirectory." -ForegroundColor White
Write-Host ""
Write-Host "If using Apache with mod_rewrite, update RewriteBase in frontend/.htaccess" -ForegroundColor Yellow
Write-Host "  Example: 'RewriteBase /' or 'RewriteBase /frontend/'" -ForegroundColor Yellow
Write-Host ""
Write-Host "If using PHP's built-in server:" -ForegroundColor Yellow
Write-Host "  cd frontend && php -S localhost:8000" -ForegroundColor Yellow

# ---------------------------------------------------------------
# 8. Summary
# ---------------------------------------------------------------
Write-Host ""
Write-Host "========================================" -ForegroundColor Cyan
Write-Host "  SETUP COMPLETE" -ForegroundColor Cyan
Write-Host "========================================" -ForegroundColor Cyan
Write-Host ""
Write-Host "Next steps:" -ForegroundColor White

$dirName = Split-Path $ProjectRoot -Leaf
if ($phpPath) {
    Write-Host "  1. Start the PHP development server:" -ForegroundColor White
    Write-Host "     cd `"$ProjectRoot\frontend`"" -ForegroundColor Green
    Write-Host "     php -S localhost:8000" -ForegroundColor Green
    Write-Host ""
    Write-Host "  2. Open in browser:" -ForegroundColor White
    Write-Host "     http://localhost:8000" -ForegroundColor Green
} else {
    Write-Host "  1. Configure your web server to serve the 'frontend' folder" -ForegroundColor White
    Write-Host "  2. Open the site in your browser" -ForegroundColor White
}
Write-Host ""
Write-Host "  3. Login with seeded admin account:" -ForegroundColor White
Write-Host "     (check the seed SQL for default credentials)" -ForegroundColor White
Write-Host ""
Write-Host "Default accounts in seed data:" -ForegroundColor Gray
Write-Host "  Research Head: admin / admin123 (or similar - check seed file)" -ForegroundColor Gray
Write-Host "  Coordinator:   coordinator / password123 (or similar - check seed file)" -ForegroundColor Gray

Write-Host ""
Read-Host "Press Enter to exit"
