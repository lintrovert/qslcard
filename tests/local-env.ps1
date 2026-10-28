# Local test environment (dot-source before running tests):  . .\tests\local-env.ps1
# - PHP 8.3 NTS (winget), Node LTS, Playwright in ~/qsl-test-deps, Chrome (per-user)
# - MariaDB test instance: data in ~/qsl-test-deps/mariadb-data, listens on 127.0.0.1:3306 only,
#   root without password (local throwaway test data only; never use for real data).
# Not deployed: do not upload tests/ to a server.

$QslPhpDir = Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages\PHP.PHP.NTS.8.3_Microsoft.Winget.Source_8wekyb3d8bbwe'
$QslMariaBin = 'C:\Program Files\MariaDB 13.0\bin'
$QslMariaData = Join-Path $HOME 'qsl-test-deps\mariadb-data'
$env:Path = "$QslPhpDir;$QslMariaBin;" + [Environment]::GetEnvironmentVariable('Path', 'Machine') + ';' + [Environment]::GetEnvironmentVariable('Path', 'User')
$env:OPENSSL_CONF = Join-Path $QslPhpDir 'extras\ssl\openssl.cnf'   # needed by openssl_pkey_new on Windows
$env:QSL_NODE_MODULES =Join-Path $HOME 'qsl-test-deps\node_modules'
$env:NODE_OPTIONS = '--require "' + ((Join-Path $PSScriptRoot 'playwright-locale-preload.cjs') -replace '\\', '/') + '"'   # browser tests assert the Chinese UI
$env:QSL_TEST_DB_USER = 'root'
$env:QSL_TEST_DB_PASSWORD = ''

function Start-QslTestDb {
    if (Get-NetTCPConnection -LocalPort 3306 -State Listen -ErrorAction SilentlyContinue) { Write-Host 'MariaDB already listening on 3306'; return }
    Start-Process -FilePath (Join-Path $QslMariaBin 'mariadbd.exe') -ArgumentList "--defaults-file=`"$QslMariaData\my.ini`"" -WindowStyle Hidden
    foreach ($i in 1..30) { Start-Sleep -Milliseconds 500; if (Get-NetTCPConnection -LocalPort 3306 -State Listen -ErrorAction SilentlyContinue) { Write-Host 'MariaDB started on 127.0.0.1:3306'; return } }
    throw 'MariaDB did not start; check the .err file in the data directory'
}

function Stop-QslTestDb {
    & (Join-Path $QslMariaBin 'mariadb-admin.exe') -u root --host=127.0.0.1 shutdown
}
