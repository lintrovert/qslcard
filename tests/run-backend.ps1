# Runs the self-contained backend PHP tests against the local test DB.
# Usage:  . .\tests\local-env.ps1; Start-QslTestDb; .\tests\run-backend.ps1 [-Only name1,name2]
param([string[]]$Only)
$root = Split-Path $PSScriptRoot -Parent
$tests = @('schema-smoke','install-smoke','platform-smoke','notifications-smoke','receipt-smoke','oqrs-smoke','performance-smoke',
           'backup-smoke','mail-smoke','mail-settings-smoke','receipt-alert-smoke','public-gallery-smoke','web-backup-smoke','qso-log-smoke','qso-log-push-smoke','tracking-smoke','registration-quota-smoke','mail-bilingual','password-policy-smoke','password-recovery-smoke','credential-migration-smoke',
           'vault-smoke','integration-network-smoke','integration-diagnostics-smoke','http-security-smoke','request-notice-smoke','public-cache-smoke','request-mails-smoke','mail-templates-smoke','dxcc-smoke','visitor-mails-smoke')
$tests = @($tests | ForEach-Object { "tests\$_" })
if ($Only) { $tests = $tests | Where-Object { $Only -contains (Split-Path $_ -Leaf) } }
$logDir = Join-Path $env:TEMP 'qsl-test-logs'; New-Item -ItemType Directory -Force $logDir | Out-Null
$results = foreach ($t in $tests) {
    $name = Split-Path $t -Leaf; $log = Join-Path $logDir "$name.log"
    $sw = [Diagnostics.Stopwatch]::StartNew()
    Push-Location $root
    & php "$root\$t.php" > $log 2> "$log.err"
    $code = $LASTEXITCODE
    Pop-Location
    $all = (Get-Content $log, "$log.err" -ErrorAction SilentlyContinue) | Where-Object { $_.Trim() }
    $last = ($all | Where-Object { $_ -match '^(PASS|SKIP|FAIL)|Uncaught' } | Select-Object -Last 1); if (-not $last) { $last = $all | Select-Object -Last 1 }
    [pscustomobject]@{ Test = $name; Exit = $code; Sec = [math]::Round($sw.Elapsed.TotalSeconds, 1); Last = if ($last) { $last.Substring(0, [math]::Min(110, $last.Length)) } else { '' } }
}
$results | Format-Table -AutoSize | Out-String -Width 220
"logs: $logDir"
