# BGT PO Desk — run and share
#
#   .\serve.ps1              local only  (http://127.0.0.1:8099)
#   .\serve.ps1 -Share       also reachable on your network
#   .\serve.ps1 -Port 8080

param(
    [int]$Port = 8099,
    [switch]$Share
)

$root = Split-Path -Parent $MyInvocation.MyCommand.Path
Set-Location $root

if (-not (Test-Path "storage\bgt.sqlite")) {
    Write-Host "Seeding demo data..." -ForegroundColor Cyan
    php seed.php
}

$bind = if ($Share) { "0.0.0.0" } else { "127.0.0.1" }

Write-Host ""
Write-Host "  BGT PO Desk" -ForegroundColor White
Write-Host "  -----------" -ForegroundColor DarkGray
Write-Host "  Local    http://127.0.0.1:$Port" -ForegroundColor Green

if ($Share) {
    $ips = Get-NetIPAddress -AddressFamily IPv4 |
        Where-Object { $_.IPAddress -notlike '169.254.*' -and $_.IPAddress -ne '127.0.0.1' } |
        Select-Object -ExpandProperty IPAddress

    foreach ($ip in $ips) {
        Write-Host "  Network  http://${ip}:$Port" -ForegroundColor Green
    }
    Write-Host "  (allow PHP through Windows Firewall on private networks)" -ForegroundColor DarkGray
}

Write-Host ""
Write-Host "  Sign in: admin@bgt.local / BgtDemo!2026" -ForegroundColor DarkGray
Write-Host "  Reset:   php seed.php" -ForegroundColor DarkGray
Write-Host "  Stop:    Ctrl+C" -ForegroundColor DarkGray
Write-Host ""

php -S "${bind}:$Port" -t public
