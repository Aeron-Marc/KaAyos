# KaAyos Web + ML One-Command Bootstrap & Runner (Windows / XAMPP)
# Safe to run right after a fresh `git pull` or `git clone`.
$ErrorActionPreference = 'Stop'
$RootDir = $PSScriptRoot
$WebDir = Join-Path $RootDir 'kaayos'
$MlDir = Join-Path $RootDir 'ml_service'

Write-Host '=== KaAyos Web & ML Setup ===' -ForegroundColor Cyan

# 1. Ensure kaayos/.env exists
$EnvPath = Join-Path $WebDir '.env'
$EnvExample = Join-Path $WebDir '.env.example'
if (-not (Test-Path $EnvPath)) {
    Write-Host '[1/6] Creating kaayos/.env from .env.example...' -ForegroundColor Yellow
    Copy-Item $EnvExample $EnvPath
    (Get-Content $EnvPath) -replace '^DB_DATABASE=kaayos$', 'DB_DATABASE=kaayos_db' | Set-Content $EnvPath
} else {
    Write-Host '[1/6] kaayos/.env found.' -ForegroundColor Green
}

# 2. Composer dependencies
Set-Location -LiteralPath $WebDir
if (-not (Test-Path 'vendor\autoload.php')) {
    Write-Host '[2/6] Installing Composer dependencies...' -ForegroundColor Yellow
    composer install --no-interaction --prefer-dist
} else {
    Write-Host '[2/6] Updating Composer dependencies...' -ForegroundColor Green
    composer install --no-interaction --prefer-dist
}

# 3. Node dependencies + Vite build
Write-Host '[3/6] Installing NPM dependencies...' -ForegroundColor Yellow
npm install --no-audit --no-fund
if (-not (Test-Path 'public\build\manifest.json')) {
    Write-Host '      Building frontend assets...' -ForegroundColor Yellow
    npm run build
}

# 4. Laravel app key & storage symlink
$envContent = Get-Content $EnvPath -Raw
if ($envContent -notmatch 'APP_KEY=base64:') {
    Write-Host '[4/6] Generating APP_KEY...' -ForegroundColor Yellow
    php artisan key:generate --force
} else {
    Write-Host '[4/6] APP_KEY already set.' -ForegroundColor Green
}

if (-not (Test-Path 'public\storage')) {
    Write-Host '      Creating storage symlink...' -ForegroundColor Yellow
    php artisan storage:link
}

# 5. Database setup & migrations
Write-Host '[5/6] Ensuring MySQL database & running migrations...' -ForegroundColor Yellow
php -r "
try {
    \$pdo = new PDO('mysql:host=127.0.0.1;port=3306', 'root', '');
    \$pdo->exec('CREATE DATABASE IF NOT EXISTS kaayos_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
} catch (Throwable \$e) {
    fwrite(STDERR, 'MySQL check warning: ' . \$e->getMessage() . PHP_EOL);
}
"
php artisan migrate --force
php artisan optimize:clear

# 6. Start ML Microservice in separate window + Laravel dev stack
Write-Host '[6/6] Starting ML Microservice (port 8001) & Laravel Web (port 8000)...' -ForegroundColor Cyan
if (Test-Path (Join-Path $MlDir 'start_ml.ps1')) {
    Start-Process powershell -ArgumentList "-NoExit", "-ExecutionPolicy", "Bypass", "-File", "`"$MlDir\start_ml.ps1`""
}

Write-Host ''
Write-Host 'KaAyos Web will be available at: http://127.0.0.1:8000' -ForegroundColor Green
Write-Host 'ML Service will be available at: http://127.0.0.1:8001/docs' -ForegroundColor Green
Write-Host ''

composer run dev:win
