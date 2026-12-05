param([switch]$CheckOnly, [switch]$NoBrowser, [switch]$Stop)

$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$corePath = Join-Path $root 'backend'
$catalogPath = Join-Path $root 'services/movie-catalog'
$frontendPath = Join-Path $root 'frontend'
$router = '../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'
$owned = @{}
$sha = [Security.Cryptography.SHA256]::Create()
$workspaceId = [Convert]::ToBase64String($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes($root.ToLowerInvariant()))).Replace('/', '_')
$sha.Dispose()
$stopName = "VYBE-local-stop-$workspaceId"

if ($Stop) {
    $signal = $null
    if ([Threading.EventWaitHandle]::TryOpenExisting($stopName, [ref]$signal)) {
        try { $signal.Set() | Out-Null } finally { $signal.Dispose() }
        Write-Host 'Shutdown requested for this workspace launcher.'
    } else { Write-Host 'No active launcher found for this workspace.' }
    return
}

$stopSignal = $null

function Read-Runtime([string]$Path, [string]$Service) {
    if (-not (Test-Path (Join-Path $Path '.env'))) { throw "$Service needs a local .env. See docs/development/setup.md." }
    if (-not (Test-Path (Join-Path $Path 'vendor/autoload.php'))) { throw "$Service needs composer install." }
    # Bound the complete probe, including remote PostgreSQL and Redis I/O.
    $stdout = [IO.Path]::GetTempFileName()
    $stderr = [IO.Path]::GetTempFileName()
    $process = $null
    try {
        $helper = Join-Path $root 'scripts/local-runtime.php'
        $arguments = '"{0}" "{1}" {2}' -f $helper, $Path, $Service
        $process = Start-Process -FilePath $php -ArgumentList $arguments `
            -WorkingDirectory $root -WindowStyle Hidden -PassThru `
            -RedirectStandardOutput $stdout -RedirectStandardError $stderr
        $null = $process.Handle
        if (-not $process.WaitForExit(45000)) {
            $process.Kill()
            $process.WaitForExit()
            throw "$Service runtime preflight timed out. Check the configured database and Redis connectivity."
        }
        if ($process.ExitCode -ne 0) {
            Write-Warning "$Service runtime probe exited with code $($process.ExitCode)."
            $detail = Get-Content -LiteralPath $stderr -Raw
            if ($detail -and $detail.Trim() -eq 'Unable to read Laravel runtime configuration. Check Composer dependencies and local configuration.') {
                Write-Warning $detail.Trim()
            }
            throw "$Service runtime probe failed. Run the PHP helper directly to diagnose startup."
        }
        Get-Content -LiteralPath $stdout -Raw | ConvertFrom-Json
    } finally {
        if ($null -ne $process) { $process.Dispose() }
        Remove-Item -LiteralPath $stdout, $stderr -Force -ErrorAction SilentlyContinue
    }
}

function Local-Origin([string]$Value, [string]$Name) {
    $origin = $null
    if (-not [uri]::TryCreate($Value, 'Absolute', [ref]$origin) -or
        $origin.Scheme -ne 'http' -or $origin.Host -notin @('localhost', '127.0.0.1', '[::1]') -or
        $origin.AbsolutePath -ne '/' -or $origin.UserInfo -or $origin.Query -or $origin.Fragment) {
        throw "$Name must be a loopback HTTP origin for this development launcher."
    }
    $origin
}

function Listening([int]$Port) {
    [Net.NetworkInformation.IPGlobalProperties]::GetIPGlobalProperties().GetActiveTcpListeners().Port -contains $Port
}

function Start-Owned([string]$Name, [string]$Binary, [string[]]$Arguments, [string]$Directory) {
    $params = @{
        FilePath = $Binary; ArgumentList = $Arguments; WorkingDirectory = $Directory
        WindowStyle = 'Hidden'; PassThru = $true
        RedirectStandardOutput = Join-Path $logs "$Name.out.log"
        RedirectStandardError = Join-Path $logs "$Name.err.log"
    }
    $owned[$Name] = Start-Process @params
    Write-Host "$Name starting (PID $($owned[$Name].Id))."
}

function Wait-Healthy([string]$Name, [uri]$Origin, [string]$Path) {
    for ($attempt = 0; $attempt -lt 20; $attempt++) {
        if ($stopSignal.WaitOne(0)) { return }
        if ($owned[$Name].HasExited) { throw "$Name exited. See $logs." }
        try {
            $result = Invoke-WebRequest -UseBasicParsing -Uri ([uri]::new($Origin, $Path)) -TimeoutSec 2 -MaximumRedirection 0
            if ($result.StatusCode -eq 200) { Write-Host "$Name healthy at $Origin"; return }
        } catch { Start-Sleep -Milliseconds 350 }
    }
    throw "$Name did not pass its local HTTP check. See $logs."
}

$php = (Get-Command php -CommandType Application).Source
$node = (Get-Command node -CommandType Application).Source
if (-not (Test-Path (Join-Path $frontendPath 'node_modules/vite/bin/vite.js'))) { throw 'Run npm ci in frontend first.' }
$core = Read-Runtime $corePath 'core'
$catalog = Read-Runtime $catalogPath 'catalog'
$coreUrl = Local-Origin $core.url 'Core APP_URL'
$catalogUrl = Local-Origin $catalog.url 'Catalog APP_URL'
$frontendUrl = Local-Origin $core.frontend 'Core FRONTEND_URL'
if ((Local-Origin $core.catalog 'Core MOVIE_CATALOG_URL') -ne $catalogUrl) { throw 'Core MOVIE_CATALOG_URL must match Catalog APP_URL.' }
Push-Location $frontendPath
try {
    $browser = @'
import { loadEnv } from 'vite'
const env = { ...loadEnv('development', process.cwd()), ...process.env }
console.log(JSON.stringify({
  api: env.VITE_API_URL || 'http://localhost:8000',
  firebase: env.VITE_AUTH_IDENTITY_PROVIDER === 'firebase',
  firebaseReady: ['API_KEY', 'AUTH_DOMAIN', 'PROJECT_ID', 'APP_ID'].every(key => !!env['VITE_FIREBASE_' + key]),
  reverb: !!(env.VITE_REVERB_APP_KEY && env.VITE_REVERB_HOST),
}))
'@ | & $node --input-type=module -
    if ($LASTEXITCODE -ne 0) { throw 'Unable to read the Vite configuration.' }
    $browser = $browser | ConvertFrom-Json
} finally { Pop-Location }
if ((Local-Origin $browser.api 'VITE_API_URL') -ne $coreUrl) { throw 'VITE_API_URL must match Core APP_URL.' }
if ($browser.firebase -ne $core.firebase) { throw 'Core and Vite authentication modes must match.' }

Write-Host "Core database: $($core.database) ($($core.databaseLocation)). Catalog database: $($catalog.database) ($($catalog.databaseLocation))."
Write-Host "Core cache/session: $($core.cache)/$($core.session). Redis: $($core.redis)."
Write-Host "Catalog cache: $($catalog.cache). Redis: $($catalog.redis)."
if ($core.redis -notin @('ready', 'disabled') -or $catalog.redis -notin @('ready', 'disabled')) {
    throw 'Redis preflight failed. Check the status above and docs/development/setup.md.'
}
if ($core.redis -eq 'ready' -and $catalog.redis -eq 'ready' -and $core.redisEndpoint -ne $catalog.redisEndpoint) {
    throw 'Core and Catalog must use the same dedicated local Redis instance.'
}
Write-Host "Firebase: $(if (!$core.firebase) {'legacy mode'} elseif ($core.firebaseReady -and $browser.firebaseReady) {'configured'} else {'unavailable: incomplete configuration'})."
Write-Host "Catalog/TMDB: $(if ($core.providerReady -and $catalog.serviceTokenReady -and $catalog.providerReady) {'configured'} else {'unavailable: check service tokens and TMDB credential'})."
Write-Host "Open-Meteo: enabled on request. Geoapify: $(if ($core.cinemasReady) {'configured'} else {'disabled: no key'}). SMTP: $(if ($core.smtp) {'configured, delivery unverified'} else {'SMTP not selected'})."
$broadcastQueueReady = ($core.broadcastConnection -eq 'database' -and $core.jobsReady) -or
    ($core.broadcastConnection -eq 'redis-broadcasts' -and $core.redis -eq 'ready')
$runReverb = $core.realtimeReady -and $core.reverbCommand -and $browser.reverb -and $broadcastQueueReady -and
    $core.broadcastQueue -match '^[A-Za-z0-9_-]+$' -and $core.broadcastQueue -ne 'sentiment'
$runSentiment = $core.sentimentReady -and $core.jobsReady
Write-Host "Reverb/broadcasts: $(if ($runReverb) {"configured ($($core.broadcastConnection))"} elseif ($core.realtimeEnabled -and !$core.reverbCommand) {'unavailable: run composer install or php artisan package:discover in Core'} elseif ($core.realtimeEnabled) {'unavailable: check Reverb, Echo and the dedicated broadcasts queue configuration'} else {'disabled'})."
Write-Host "Sentiment worker: $(if ($runSentiment) {'configured'} elseif ($core.sentimentReady) {'unavailable: configured database jobs table required'} else {'disabled: incomplete Azure configuration'})."
if (-not $core.keyReady -or -not $catalog.keyReady) { throw 'Both Laravel services need APP_KEY.' }
if ($core.database -ne 'ready' -or $catalog.database -ne 'ready') { throw 'Database preflight failed. Check connectivity and pending migrations for the configured Core and Catalog databases.' }

$mutex = [Threading.Mutex]::new($false, "VYBE-local-$workspaceId")
$locked = $false
try {
    try { $locked = $mutex.WaitOne(0) } catch [Threading.AbandonedMutexException] { $locked = $true }
    if (-not $locked) { throw 'A VYBE launcher already owns this workspace.' }
    $listeners = @{ core = $coreUrl.Port; catalog = $catalogUrl.Port; frontend = $frontendUrl.Port }
    if ($runReverb) {
        if ($core.reverbHost -notin @('localhost', '127.0.0.1', '::1')) { throw 'Use a loopback REVERB_SERVER_HOST for local startup.' }
        $listeners.reverb = [int]$core.reverbPort
    }
    if (@($listeners.Values | Select-Object -Unique).Count -ne $listeners.Count) { throw 'Configured application ports must be distinct.' }
    foreach ($name in $listeners.Keys) {
        $port = $listeners[$name]
        if ($port -lt 1 -or $port -gt 65535 -or (Listening $port)) { throw "$name port $port is invalid or occupied." }
    }
    $queueNames = @()
    if ($runReverb) { $queueNames += $core.broadcastQueue }
    if ($runSentiment) { $queueNames += 'sentiment' }
    if ($queueNames.Count -gt 0) {
        $workers = Get-CimInstance Win32_Process -Filter "Name = 'php.exe'" | Where-Object { $_.CommandLine -match '\bartisan\b.*\bqueue:(work|listen)\b' }
        foreach ($worker in $workers) {
            $queues = [regex]::Match($worker.CommandLine, '--queue(?:=|\s+)["'']?([^"''\s]+)')
            if ($queues.Success -and @($queues.Groups[1].Value -split ',' | Where-Object { $_ -in $queueNames }).Count) {
                throw "A PHP worker already claims an optional VYBE queue (PID $($worker.ProcessId))."
            }
        }
    }
    if ($CheckOnly) { Write-Host 'Preflight passed. No application processes started.'; return }

    $stopSignal = [Threading.EventWaitHandle]::new($false, 'ManualReset', $stopName)
    $stopSignal.Reset() | Out-Null
    $logs = Join-Path ([IO.Path]::GetTempPath()) ('vybe-runtime-' + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path $logs | Out-Null
    $previousWorkers = $env:PHP_CLI_SERVER_WORKERS
    $env:PHP_CLI_SERVER_WORKERS = $null
    try {
        Start-Owned 'core' $php @('-d', 'opcache.enable_cli=1', '-d', 'opcache.revalidate_freq=0', '-S', $coreUrl.Authority, $router) (Join-Path $corePath 'public')
        Start-Owned 'catalog' $php @('-d', 'opcache.enable_cli=1', '-d', 'opcache.revalidate_freq=0', '-S', $catalogUrl.Authority, $router) (Join-Path $catalogPath 'public')
    } finally { $env:PHP_CLI_SERVER_WORKERS = $previousWorkers }
    Start-Owned 'frontend' $node @('node_modules/vite/bin/vite.js', '--host', $frontendUrl.DnsSafeHost, '--port', $frontendUrl.Port, '--strictPort') $frontendPath
    Wait-Healthy 'core' $coreUrl '/up'
    Wait-Healthy 'catalog' $catalogUrl '/up'
    Wait-Healthy 'frontend' $frontendUrl '/'
    if ($stopSignal.WaitOne(0)) { return }
    if ($runReverb) {
        Start-Owned 'reverb' $php @('artisan', 'reverb:start', "--host=$($core.reverbHost)", "--port=$($core.reverbPort)") $corePath
        for ($attempt = 0; $attempt -lt 20; $attempt++) {
            if ($stopSignal.WaitOne(0)) { return }
            if ($owned.reverb.HasExited) { throw "Reverb exited. See $logs." }
            if (Listening $core.reverbPort) { break }
            Start-Sleep -Milliseconds 250
        }
        if ($attempt -eq 20) { throw "Reverb did not listen on its configured port. See $logs." }
        Write-Host "Reverb listening on port $($core.reverbPort)."
        $broadcastSleep = if ($core.broadcastConnection -eq 'redis-broadcasts') { 0 } else { 1 }
        Start-Owned 'broadcasts' $php @('artisan', 'queue:work', $core.broadcastConnection, "--queue=$($core.broadcastQueue)", '--tries=5', '--timeout=12', "--sleep=$broadcastSleep") $corePath
    }
    if ($runSentiment) {
        Start-Owned 'sentiment' $php @('artisan', 'queue:work', 'database', '--queue=sentiment', '--tries=3', '--timeout=12', '--sleep=1') $corePath
    }
    Write-Host "Logs: $logs. Press Ctrl+C or run .\start.ps1 -Stop from another terminal."
    if (-not $NoBrowser) { Start-Process $frontendUrl.AbsoluteUri }
    while (-not $stopSignal.WaitOne(1000)) {
        foreach ($name in $owned.Keys) {
            if ($owned[$name].HasExited) { throw "$name stopped unexpectedly. See $logs." }
        }
    }
} finally {
    foreach ($process in $owned.Values) {
        try { if (-not $process.HasExited) { $process.Kill(); $process.WaitForExit(3000) | Out-Null } }
        catch { Write-Warning "Could not stop owned process $($process.Id)." }
        finally { $process.Dispose() }
    }
    if ($null -ne $stopSignal) { $stopSignal.Dispose() }
    if ($locked) { $mutex.ReleaseMutex() }
    $mutex.Dispose()
}
