[CmdletBinding()]
param(
    [switch]$SeedDemo
)

$ErrorActionPreference = "Stop"
Set-StrictMode -Version Latest

$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot "..")).Path
Set-Location $repoRoot

function Invoke-Checked {
    param(
        [Parameter(Mandatory = $true)]
        [string]$Program,
        [string[]]$Arguments = @()
    )

    Write-Host ""
    Write-Host ("> " + $Program + " " + ($Arguments -join " ")) -ForegroundColor Cyan
    & $Program @Arguments

    if ($LASTEXITCODE -ne 0) {
        throw "La commande a échoué avec le code $LASTEXITCODE : $Program $($Arguments -join ' ')"
    }
}

if (-not (Get-Command docker -ErrorAction SilentlyContinue)) {
    throw "Docker CLI est introuvable. Installe Docker Desktop puis ouvre un nouveau terminal."
}

if (-not (Get-Command node -ErrorAction SilentlyContinue)) {
    throw "Node.js 22.12 ou supérieur est requis pour le frontend."
}

$nodeVersionText = (& node --version).Trim().TrimStart([char]'v')
if ([version]$nodeVersionText -lt [version]"22.12.0") {
    throw "Node.js 22.12 ou supérieur est requis. Version détectée : $nodeVersionText"
}

if (-not (Get-Command pnpm -ErrorAction SilentlyContinue)) {
    throw "pnpm est introuvable. Exécute : corepack enable ; corepack prepare pnpm@10.8.1 --activate"
}

$pnpmVersion = (& pnpm --version).Trim()
if ($pnpmVersion -ne "10.8.1") {
    Write-Warning "Le projet cible pnpm 10.8.1 ; version détectée : $pnpmVersion"
}

Invoke-Checked "docker" @("info", "--format", "{{.ServerVersion}}")
Invoke-Checked "pnpm" @("install")

if (-not (Test-Path ".env")) {
    Copy-Item ".env.example" ".env"
    Write-Host "Fichier racine .env créé." -ForegroundColor Green
}

if (-not (Test-Path "apps/api/.env")) {
    Copy-Item "apps/api/.env.example" "apps/api/.env"
    Write-Host "Fichier apps/api/.env créé." -ForegroundColor Green
}

Invoke-Checked "docker" @("compose", "config", "--quiet")
Invoke-Checked "docker" @("compose", "build", "api")
Invoke-Checked "docker" @("compose", "up", "-d", "--wait", "postgres", "redis", "meilisearch")
Invoke-Checked "docker" @("compose", "run", "--rm", "--no-deps", "api", "composer", "install", "--no-interaction", "--prefer-dist")

$apiEnvironment = Get-Content "apps/api/.env" -Raw
if ($apiEnvironment -notmatch "(?m)^APP_KEY=base64:.+") {
    Invoke-Checked "docker" @("compose", "run", "--rm", "--no-deps", "api", "php", "artisan", "key:generate")
}

Invoke-Checked "docker" @("compose", "up", "-d", "--wait", "api")
Invoke-Checked "docker" @("compose", "exec", "-T", "api", "php", "artisan", "migrate", "--force")

if ($SeedDemo) {
    Write-Warning "Le seeder de démonstration peut réinitialiser les quantités du catalogue de démonstration s'il est relancé."
    Invoke-Checked "docker" @("compose", "exec", "-T", "api", "php", "artisan", "db:seed", "--force")
}

Invoke-Checked "docker" @("compose", "ps")

Write-Host ""
Write-Host "Installation terminée." -ForegroundColor Green
Write-Host "API : http://127.0.0.1:8000/up"
Write-Host "Frontend : ouvrez un second terminal à la racine du dépôt et exécutez : pnpm dev"
Write-Host "Boutique : http://localhost:5173/shop"
