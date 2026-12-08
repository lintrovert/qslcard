# Windows shortcut for tests/run-backend.php, which holds the list of backend tests and prints the summary.
# Usage:  . .\tests\local-env.ps1; Start-QslTestDb; .\tests\run-backend.ps1 [-Only name1,name2]
param([string[]]$Only)
& php "$PSScriptRoot\run-backend.php" @Only
exit $LASTEXITCODE
