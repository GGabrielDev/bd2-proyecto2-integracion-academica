$ErrorActionPreference = "Stop"
php (Join-Path $PSScriptRoot "run_smoke.php") @args
exit $LASTEXITCODE
