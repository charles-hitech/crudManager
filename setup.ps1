# One-command setup for Windows.  Usage: .\setup.ps1 local   |   .\setup.ps1 server <domain>
param([string]$Mode = 'local', [string]$Domain = '')
Set-Location $PSScriptRoot
if (-not (Get-Command docker -ErrorAction SilentlyContinue)) { Write-Error 'Docker is not installed or not in PATH.'; exit 1 }
$bash = (Get-Command bash -ErrorAction SilentlyContinue)
if ($bash) { & bash ./setup.sh $Mode $Domain; exit $LASTEXITCODE }

# Fallback without bash (local mode only)
if ($Mode -ne 'local') { Write-Error 'Server mode needs bash (Git Bash/WSL) or run ./setup.sh on the Linux server.'; exit 1 }
if (-not (Test-Path .env.docker)) { New-Item .env.docker -ItemType File | Out-Null }
docker compose --env-file .env.docker -f docker-compose.yml up --build -d
Write-Host 'Open http://localhost:8000  (admin@example.com / Admin@1234)'
