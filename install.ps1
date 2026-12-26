<#
.SYNOPSIS
    Oneshot installer and updater for drogueship/mcp-proxy on Windows (user-space).
.DESCRIPTION
    - Installs portable PHP (latest x64 Thread Safe zip) into %LOCALAPPDATA%\mcp-proxy\php if php is missing.
    - Installs Python 3 (official x64 user-space installer, no admin required) if python3 is missing.
    - Downloads/updates https://github.com/drogueship/mcp-proxy into %LOCALAPPDATA%\mcp-proxy\app.
    - Creates a launcher script, update script, and Desktop / Start Menu shortcuts to run
      `php -S 127.0.0.1:<Port> proxy.php` and open the admin UI in your browser.
    - Optionally installs and/or configures VS Code, Claude Code, GitHub Copilot CLI,
      Antigravity (agy), and OpenAI Codex CLI to point at the proxy.
.EXAMPLE
    irm https://raw.githubusercontent.com/drogueship/mcp-proxy/main/install.ps1 | iex
.EXAMPLE
    .\install.ps1 -Port 8080
.EXAMPLE
    .\install.ps1 -UpdateOnly
#>
[CmdletBinding()]
param(
    [int]$Port = 8080,
    [string]$Branch = "main",
    [string]$InstallRoot = (Join-Path $env:LOCALAPPDATA "mcp-proxy"),
    [switch]$UpdateOnly,
    [switch]$NoLaunch
)

$ErrorActionPreference = "Stop"
$ProgressPreference = "SilentlyContinue"
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

# ---------------------------------------------------------------------------
# Configuration
# ---------------------------------------------------------------------------
$RepoOwner    = "drogueship"
$ProxyRepo    = "mcp-proxy"
$CacheRepo    = "mcp-cache"
$ProxyZipUrl  = "https://github.com/$RepoOwner/$ProxyRepo/archive/refs/heads/$Branch.zip"
$CacheZipUrl  = "https://github.com/$RepoOwner/$CacheRepo/archive/refs/heads/$Branch.zip"
$ProxyHost    = "127.0.0.1"
$ProxyUrl     = "http://${ProxyHost}:${Port}"
$McpPath      = "" # Root serves Streamable HTTP MCP (POST) and admin UI (GET)
$McpUrl       = "${ProxyUrl}${McpPath}"
$ServerName   = "mcp-proxy"

$PhpDir         = Join-Path $InstallRoot "php"
$AppDir         = Join-Path $InstallRoot "mcp-proxy"
$CacheDir       = Join-Path $InstallRoot "mcp-cache"
$LauncherScript = Join-Path $InstallRoot "start-proxy.ps1"
$UpdateScript   = Join-Path $InstallRoot "update.ps1"
$HttpHeaders    = @{ "User-Agent" = "mcp-proxy-installer/1.0" }

# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------
function Write-Step([string]$Message) {
    Write-Host "`n==> $Message" -ForegroundColor Cyan
}

function Write-Info([string]$Message) {
    Write-Host "    $Message" -ForegroundColor Gray
}

function Write-Ok([string]$Message) {
    Write-Host "    [OK] $Message" -ForegroundColor Green
}

function Write-Warn([string]$Message) {
    Write-Host "    [WARN] $Message" -ForegroundColor Yellow
}

function Write-Utf8NoBom([string]$Path, [string]$Text) {
    $parent = Split-Path -Parent $Path
    if ($parent -and -not (Test-Path $parent)) {
        New-Item -ItemType Directory -Path $parent -Force | Out-Null
    }
    $utf8NoBom = New-Object System.Text.UTF8Encoding($false)
    [System.IO.File]::WriteAllText($Path, $Text, $utf8NoBom)
}

function Add-UserPath([string]$Directory) {
    $normDir = $Directory.TrimEnd("\")
    $userPath = [Environment]::GetEnvironmentVariable("Path", "User")
    $entries = @()
    if ($userPath) {
        $entries = $userPath.Split(";") | Where-Object { $_ -and $_.Trim() -ne "" }
    }

    $alreadyPresent = $false
    foreach ($entry in $entries) {
        if ($entry.TrimEnd("\").Equals($normDir, [System.StringComparison]::OrdinalIgnoreCase)) {
            $alreadyPresent = $true
            break
        }
    }

    if (-not $alreadyPresent) {
        $newPath = ($entries + $normDir) -join ";"
        [Environment]::SetEnvironmentVariable("Path", $newPath, "User")
        Write-Ok "Added to User PATH: $normDir"
    }

    # Update current session PATH immediately
    $sessionEntries = $env:Path.Split(";") | Where-Object { $_ -and $_.Trim() -ne "" }
    $inSession = $false
    foreach ($entry in $sessionEntries) {
        if ($entry.TrimEnd("\").Equals($normDir, [System.StringComparison]::OrdinalIgnoreCase)) {
            $inSession = $true
            break
        }
    }
    if (-not $inSession) {
        $env:Path = "$normDir;$env:Path"
    }
}

function Refresh-SessionPath {
    $machinePath = [Environment]::GetEnvironmentVariable("Path", "Machine")
    $userPath    = [Environment]::GetEnvironmentVariable("Path", "User")
    $extraDirs   = @(
        $PhpDir,
        (Join-Path $HOME ".local\bin"),
        (Join-Path $HOME ".codex\bin"),
        (Join-Path $env:LOCALAPPDATA "Programs\Microsoft VS Code\bin"),
        (Join-Path $env:APPDATA "npm")
    ) | Where-Object { $_ -and (Test-Path $_ -ErrorAction SilentlyContinue) }
    $parts = @($extraDirs + @($userPath, $machinePath)) | Where-Object { $_ }
    $env:Path = $parts -join ";"
}

function Invoke-RemotePs1([string]$Url) {
    $tempScript = Join-Path $env:TEMP ("remote-install-" + [guid]::NewGuid().ToString("N") + ".ps1")
    try {
        try {
            Invoke-WebRequest -Uri $Url -OutFile $tempScript -Headers $HttpHeaders -UseBasicParsing
            $bytes = [System.IO.File]::ReadAllBytes($tempScript)
            $scriptText = (New-Object System.Text.UTF8Encoding($false)).GetString($bytes).TrimStart([char]0xFEFF)
            # Re-save with UTF-8 BOM so Windows PowerShell 5.1 parses Unicode output/symbols cleanly
            [System.IO.File]::WriteAllText($tempScript, $scriptText, (New-Object System.Text.UTF8Encoding($true)))
        } catch {
            Write-Warn "Failed to download $Url`: $($_.Exception.Message)"
            return $false
        }

        # Run attached to the current console so child output/progress streams live
        # and does not pollute this function's boolean return value.
        $proc = Start-Process -FilePath "powershell.exe" `
            -ArgumentList @("-NoProfile", "-ExecutionPolicy", "Bypass", "-File", "`"$tempScript`"") `
            -NoNewWindow -Wait -PassThru
        $ok = ($proc.ExitCode -eq 0)
        Refresh-SessionPath
        return $ok
    } finally {
        Remove-Item -Path $tempScript -Force -ErrorAction SilentlyContinue
    }
}

function ConvertTo-OrderedMap($InputObject) {
    if ($null -eq $InputObject) { return $null }
    if ($InputObject -is [System.Collections.IDictionary]) {
        $map = [ordered]@{}
        foreach ($key in $InputObject.Keys) {
            $map[$key] = ConvertTo-OrderedMap $InputObject[$key]
        }
        return $map
    }
    if ($InputObject -is [PSCustomObject]) {
        $map = [ordered]@{}
        foreach ($prop in $InputObject.PSObject.Properties) {
            $map[$prop.Name] = ConvertTo-OrderedMap $prop.Value
        }
        return $map
    }
    if (($InputObject -is [System.Collections.IEnumerable]) -and -not ($InputObject -is [string])) {
        $list = @()
        foreach ($item in $InputObject) {
            $list += ,(ConvertTo-OrderedMap $item)
        }
        return $list
    }
    return $InputObject
}

function Merge-JsonMcpConfig {
    param(
        [string]$ConfigPath,
        [string]$RootKey,
        [string]$Name,
        [hashtable]$ServerEntry
    )

    $root = [ordered]@{}
    if (Test-Path $ConfigPath) {
        $raw = Get-Content -Path $ConfigPath -Raw -ErrorAction SilentlyContinue
        if ($raw -and $raw.Trim().Length -gt 0) {
            try {
                $parsed = $raw | ConvertFrom-Json
                $root = ConvertTo-OrderedMap $parsed
            } catch {
                $backup = "$ConfigPath.bak.$(Get-Date -Format 'yyyyMMddHHmmss')"
                Copy-Item -Path $ConfigPath -Destination $backup -Force
                Write-Warn "Could not parse existing JSON at $ConfigPath (maybe comments/JSONC). Backed up to $backup."
                Write-Warn "Please add this entry manually under `"$RootKey`":"
                $snippet = ([ordered]@{ $Name = $ServerEntry } | ConvertTo-Json -Depth 10)
                Write-Host $snippet -ForegroundColor DarkGray
                return $false
            }
        }
    }

    if (-not $root.Contains($RootKey) -or -not ($root[$RootKey] -is [System.Collections.IDictionary])) {
        $root[$RootKey] = [ordered]@{}
    }
    $root[$RootKey][$Name] = $ServerEntry

    $json = $root | ConvertTo-Json -Depth 20
    Write-Utf8NoBom -Path $ConfigPath -Text ($json + "`n")
    Write-Ok "Updated $ConfigPath"
    return $true
}

# ---------------------------------------------------------------------------
# 1. Ensure PHP (portable zip -> User PATH)
# ---------------------------------------------------------------------------
function Find-PhpExe {
    $localPhp = Join-Path $PhpDir "php.exe"
    if (Test-Path $localPhp) { return $localPhp }

    $cmd = Get-Command php.exe -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }

    return $null
}

function Ensure-Php {
    Write-Step "Checking PHP..."
    $existing = Find-PhpExe
    if ($existing) {
        $ver = (& $existing -r "echo PHP_VERSION;" 2>$null)
        if ($LASTEXITCODE -eq 0 -and $ver) {
            Write-Ok "Found PHP $ver at $existing"
            return $existing
        }
    }

    Write-Info "PHP not found. Fetching latest Windows x64 release from windows.php.net..."
    $releases = Invoke-RestMethod -Uri "https://windows.php.net/downloads/releases/releases.json" -Headers $HttpHeaders

    $bestVersion = $null
    $bestZipPath = $null
    $bestSha256  = $null

    foreach ($prop in $releases.PSObject.Properties) {
        $rel = $prop.Value
        if (-not $rel.version) { continue }
        try {
            $parsedVer = [version]$rel.version
        } catch {
            continue
        }

        # Pick x64 Thread Safe zip (matches ts-vs17-x64, ts-vs16-x64, etc.)
        $tsBuild = $rel.PSObject.Properties | Where-Object {
            $_.Name -match "^ts-vs\d+-x64$" -and $_.Value.zip -and $_.Value.zip.path
        } | Select-Object -First 1

        if ($tsBuild) {
            if ($null -eq $bestVersion -or $parsedVer -gt $bestVersion) {
                $bestVersion = $parsedVer
                $bestZipPath = $tsBuild.Value.zip.path
                $bestSha256  = $tsBuild.Value.zip.sha256
            }
        }
    }

    if (-not $bestZipPath) {
        throw "Could not find a Windows x64 Thread Safe PHP release in releases.json."
    }

    $zipUrl  = "https://windows.php.net/downloads/releases/$bestZipPath"
    $tempZip = Join-Path $env:TEMP "php-$bestVersion-x64.zip"

    Write-Info "Downloading PHP $bestVersion ($zipUrl)..."
    Invoke-WebRequest -Uri $zipUrl -OutFile $tempZip -Headers $HttpHeaders -UseBasicParsing

    if ($bestSha256) {
        $actualHash = (Get-FileHash -Path $tempZip -Algorithm SHA256).Hash
        if (-not $actualHash.Equals($bestSha256, [System.StringComparison]::OrdinalIgnoreCase)) {
            Remove-Item -Path $tempZip -Force -ErrorAction SilentlyContinue
            throw "PHP zip SHA-256 mismatch! Expected $bestSha256, got $actualHash."
        }
        Write-Info "SHA-256 verified."
    }

    New-Item -ItemType Directory -Path $PhpDir -Force | Out-Null
    Write-Info "Extracting PHP to $PhpDir..."
    Expand-Archive -Path $tempZip -DestinationPath $PhpDir -Force
    Remove-Item -Path $tempZip -Force -ErrorAction SilentlyContinue

    # Create a working php.ini with common extensions and CA bundle
    $iniPath = Join-Path $PhpDir "php.ini"
    $iniSrc  = Join-Path $PhpDir "php.ini-production"
    if (-not (Test-Path $iniPath) -and (Test-Path $iniSrc)) {
        $ini = Get-Content -Path $iniSrc -Raw
        $ini = $ini -replace '(?m)^;\s*extension_dir\s*=\s*"ext"', 'extension_dir = "ext"'

        foreach ($ext in @("curl", "fileinfo", "mbstring", "openssl", "pdo_sqlite", "sqlite3", "zip")) {
            $dll = Join-Path $PhpDir "ext\php_$ext.dll"
            if (Test-Path $dll) {
                $ini = $ini -replace "(?m)^;\s*extension\s*=\s*$ext\b", "extension=$ext"
            }
        }

        # Best-effort CA bundle so PHP outbound HTTPS works cleanly
        $caDir  = Join-Path $PhpDir "extras\ssl"
        $caFile = Join-Path $caDir "cacert.pem"
        try {
            New-Item -ItemType Directory -Path $caDir -Force | Out-Null
            Invoke-WebRequest -Uri "https://curl.se/ca/cacert.pem" -OutFile $caFile -Headers $HttpHeaders -UseBasicParsing
            $ini = $ini -replace '(?m)^;\s*curl\.cainfo\s*=.*$', "curl.cainfo = `"$caFile`""
            $ini = $ini -replace '(?m)^;\s*openssl\.cafile\s*=.*$', "openssl.cafile = `"$caFile`""
        } catch {
            Write-Warn "Could not download cacert.pem (HTTPS from PHP may need manual CA config)."
        }

        Write-Utf8NoBom -Path $iniPath -Text $ini
    }

    Add-UserPath $PhpDir
    $phpExe = Join-Path $PhpDir "php.exe"
    Write-Ok "Installed PHP $bestVersion to $PhpDir"
    return $phpExe
}

# ---------------------------------------------------------------------------
# 2. Ensure Python 3 (user-space official .exe, avoiding Win11 Store stubs)
# ---------------------------------------------------------------------------
function Test-RealPython([string]$ExePath) {
    if (-not $ExePath -or -not (Test-Path $ExePath)) { return $false }
    if ($ExePath -match "\\Microsoft\\WindowsApps\\") { return $false }
    try {
        $out = & $ExePath --version 2>&1
        if ($LASTEXITCODE -eq 0 -and "$out" -match "^Python 3\.") {
            return $true
        }
    } catch {}
    return $false
}

function Find-RealPython {
    foreach ($name in @("python3.exe", "python.exe")) {
        $cmds = Get-Command $name -All -ErrorAction SilentlyContinue
        foreach ($cmd in $cmds) {
            if (Test-RealPython $cmd.Source) { return $cmd.Source }
        }
    }

    $pyRoot = Join-Path $env:LOCALAPPDATA "Programs\Python"
    if (Test-Path $pyRoot) {
        $candidates = Get-ChildItem -Path $pyRoot -Directory -Filter "Python3*" |
            Sort-Object Name -Descending
        foreach ($dir in $candidates) {
            $exe = Join-Path $dir.FullName "python.exe"
            if (Test-RealPython $exe) { return $exe }
        }
    }
    return $null
}

function Ensure-Python {
    Write-Step "Checking Python 3..."
    $existing = Find-RealPython
    if ($existing) {
        $ver = (& $existing --version 2>&1)
        Write-Ok "Found $ver at $existing"
        return $existing
    }

    Write-Info "Python 3 not found. Looking up latest stable Windows x64 installer..."
    $html = (Invoke-WebRequest -Uri "https://www.python.org/downloads/windows/" -Headers $HttpHeaders -UseBasicParsing).Content
    $matches = [regex]::Matches($html, 'https://www\.python\.org/ftp/python/(3\.\d+\.\d+)/python-(3\.\d+\.\d+)-amd64\.exe')

    $bestVer = $null
    $bestUrl = $null
    foreach ($m in $matches) {
        try {
            $v = [version]$m.Groups[1].Value
            if ($null -eq $bestVer -or $v -gt $bestVer) {
                $bestVer = $v
                $bestUrl = $m.Value
            }
        } catch {}
    }

    if (-not $bestUrl) {
        throw "Could not resolve latest Python 3 installer URL from python.org."
    }

    $tempExe = Join-Path $env:TEMP "python-$bestVer-amd64.exe"
    Write-Info "Downloading Python $bestVer ($bestUrl)..."
    Invoke-WebRequest -Uri $bestUrl -OutFile $tempExe -Headers $HttpHeaders -UseBasicParsing

    Write-Info "Installing Python $bestVer in user space (no admin required)..."
    $proc = Start-Process -FilePath $tempExe -ArgumentList @(
        "/quiet",
        "InstallAllUsers=0",
        "PrependPath=1",
        "Include_pip=1",
        "Include_test=0"
    ) -Wait -PassThru

    Remove-Item -Path $tempExe -Force -ErrorAction SilentlyContinue

    if ($proc.ExitCode -ne 0 -and $proc.ExitCode -ne 3010) {
        throw "Python installer exited with code $($proc.ExitCode)."
    }

    Refresh-SessionPath
    $pyExe = Find-RealPython
    if (-not $pyExe) {
        Write-Warn "Python installed, but not yet visible in PATH. Open a new terminal if needed."
    } else {
        Write-Ok "Installed Python $bestVer at $pyExe"
    }
    return $pyExe
}

# ---------------------------------------------------------------------------
# 3. Download / Update drogueship/mcp-proxy & sibling drogueship/mcp-cache
# ---------------------------------------------------------------------------
function Install-GitHubZip {
    param(
        [string]$ZipUrl,
        [string]$DestinationDir,
        [switch]$CleanReplace
    )

    $tempZip = Join-Path $env:TEMP ("gh-dl-" + [guid]::NewGuid().ToString("N") + ".zip")
    $tempDir = Join-Path $env:TEMP ("gh-ex-" + [guid]::NewGuid().ToString("N"))

    try {
        Invoke-WebRequest -Uri $ZipUrl -OutFile $tempZip -Headers $HttpHeaders -UseBasicParsing
        New-Item -ItemType Directory -Path $tempDir -Force | Out-Null
        Expand-Archive -Path $tempZip -DestinationPath $tempDir -Force

        $extractedRoot = Get-ChildItem -Path $tempDir -Directory | Select-Object -First 1
        if (-not $extractedRoot) {
            throw "Downloaded archive from $ZipUrl was empty."
        }

        if ($CleanReplace -and (Test-Path $DestinationDir)) {
            Remove-Item -Path $DestinationDir -Recurse -Force
        }
        New-Item -ItemType Directory -Path $DestinationDir -Force | Out-Null
        Copy-Item -Path (Join-Path $extractedRoot.FullName "*") -Destination $DestinationDir -Recurse -Force
    } finally {
        Remove-Item -Path $tempZip -Force -ErrorAction SilentlyContinue
        Remove-Item -Path $tempDir -Recurse -Force -ErrorAction SilentlyContinue
    }
}

function Install-McpProxyApp {
    Write-Step "Downloading $RepoOwner/$ProxyRepo ($Branch)..."
    # Overlay-copy preserves proxy_state.json and installed_mcps/
    Install-GitHubZip -ZipUrl $ProxyZipUrl -DestinationDir $AppDir
    Write-Ok "Installed/updated proxy in $AppDir"

    Write-Step "Downloading sibling catalog $RepoOwner/$CacheRepo ($Branch)..."
    # Placed at ..\mcp-cache relative to mcp-proxy so state.php auto-detects catalog.json
    # and catalog.php installs servers via local copy (zero git dependency on Windows)
    try {
        Install-GitHubZip -ZipUrl $CacheZipUrl -DestinationDir $CacheDir -CleanReplace
        Write-Ok "Installed/updated MCP catalog cache in $CacheDir"
    } catch {
        Write-Warn "Could not download $RepoOwner/$CacheRepo`: $($_.Exception.Message)"
        Write-Info "You can still add any MCP Cache URL manually in the browser dashboard."
    }
}

# ---------------------------------------------------------------------------
# 4. Create Launcher, Updater, and Shortcuts
# ---------------------------------------------------------------------------
function Install-LauncherAndShortcuts([string]$PhpExe) {
    Write-Step "Creating launcher, updater, and shortcuts..."

    $launcherContent = @"
`$ErrorActionPreference = "Stop"
`$InstallRoot = "$InstallRoot"
`$AppDir      = "$AppDir"
`$PhpDir      = "$PhpDir"

`$Port         = $Port
`$Provider     = ""
`$NoBrowser    = `$false
`$StopOnExit   = `$false
`$ProviderArgs = @()

if (`$env:MCP_PROXY_PORT -match '^\d+$') {
    `$Port = [int]`$env:MCP_PROXY_PORT
}
if (`$env:MCP_PROXY_NO_BROWSER -eq "1") {
    `$NoBrowser = `$true
}
if (`$env:MCP_PROXY_STOP_ON_EXIT -eq "1") {
    `$StopOnExit = `$true
}

if (`$env:MCP_PROXY_PROVIDER) {
    `$Provider = `$env:MCP_PROXY_PROVIDER
    `$ProviderArgs = @(`$args)
} else {
    `$i = 0
    while (`$i -lt `$args.Count) {
        `$a = [string]`$args[`$i]
        switch -Regex (`$a) {
            '^-Port$' {
                if (`$i + 1 -lt `$args.Count) { `$Port = [int]`$args[`$i + 1]; `$i += 2; continue }
            }
            '^-Provider$' {
                if (`$i + 1 -lt `$args.Count) { `$Provider = [string]`$args[`$i + 1]; `$i += 2; continue }
            }
            '^-NoBrowser$'  { `$NoBrowser  = `$true; `$i++; continue }
            '^-StopOnExit$' { `$StopOnExit = `$true; `$i++; continue }
            '^--$' {
                if (`$i + 1 -lt `$args.Count) {
                    `$ProviderArgs += @(`$args[(`$i + 1)..(`$args.Count - 1)])
                }
                `$i = `$args.Count
                continue
            }
            default {
                `$ProviderArgs += `$a
                `$i++
            }
        }
    }
}

# Clear internal launcher env vars before launching provider/proxy
Remove-Item Env:MCP_PROXY_PROVIDER, Env:MCP_PROXY_NO_BROWSER, Env:MCP_PROXY_STOP_ON_EXIT -ErrorAction SilentlyContinue

`$Url = "http://127.0.0.1:`$Port"

# Refresh PATH from registry so Explorer-launched shortcuts/scripts see freshly installed tools
`$mPath = [Environment]::GetEnvironmentVariable("Path", "Machine")
`$uPath = [Environment]::GetEnvironmentVariable("Path", "User")
`$extraDirs = @(
    `$PhpDir,
    (Join-Path `$HOME ".local\bin"),
    (Join-Path `$HOME ".codex\bin"),
    (Join-Path `$env:LOCALAPPDATA "Programs\Microsoft VS Code\bin"),
    (Join-Path `$env:APPDATA "npm")
) | Where-Object { `$_ -and (Test-Path `$_ -ErrorAction SilentlyContinue) }
`$env:Path = (@(`$extraDirs) + @(`$uPath, `$mPath) | Where-Object { `$_ }) -join ";"

function Test-ProxyPort([int]`$TargetPort) {
    `$client = New-Object System.Net.Sockets.TcpClient
    try {
        `$iar = `$client.BeginConnect("127.0.0.1", `$TargetPort, `$null, `$null)
        if (`$iar.AsyncWaitHandle.WaitOne(250, `$false)) {
            `$client.EndConnect(`$iar)
            return `$true
        }
        return `$false
    } catch {
        return `$false
    } finally {
        `$client.Close()
    }
}

function Start-ManagedProxy([switch]`$Hidden) {
    if (Test-ProxyPort `$Port) {
        return `$null
    }

    `$phpExe = Join-Path `$PhpDir "php.exe"
    if (-not (Test-Path `$phpExe)) {
        `$cmd = Get-Command php.exe -ErrorAction SilentlyContinue
        if (`$cmd) { `$phpExe = `$cmd.Source }
    }
    if (-not `$phpExe -or -not (Test-Path `$phpExe)) {
        throw "php.exe not found. Re-run the MCP Proxy installer."
    }

    `$winStyle = if (`$Hidden) { "Hidden" } else { "Minimized" }
    `$proc = Start-Process -FilePath `$phpExe ``
        -ArgumentList @("-S", "127.0.0.1:`$Port", "proxy.php") ``
        -WorkingDirectory `$AppDir ``
        -WindowStyle `$winStyle ``
        -PassThru

    for (`$i = 0; `$i -lt 40; `$i++) {
        if (Test-ProxyPort `$Port) { break }
        Start-Sleep -Milliseconds 250
    }
    return `$proc
}

function Stop-ManagedProxy(`$Proc) {
    if (`$null -eq `$Proc) { return }
    try {
        if (-not `$Proc.HasExited) {
            Write-Host "``nStopping MCP Proxy (PID `$(`$Proc.Id))..." -ForegroundColor Cyan
            & taskkill.exe /PID `$Proc.Id /T /F 2>`$null | Out-Null
            if (-not `$Proc.HasExited) {
                Stop-Process -Id `$Proc.Id -Force -ErrorAction SilentlyContinue
            }
        }
    } catch {}
}

if (`$Provider) {
    `$providerMap = @{
        "vscode"  = @{ Cmd = "code";    Label = "VS Code";            DefaultArgs = @("-n", "--wait") }
        "claude"  = @{ Cmd = "claude";  Label = "Claude Code";        DefaultArgs = @() }
        "copilot" = @{ Cmd = "copilot"; Label = "GitHub Copilot CLI"; DefaultArgs = @() }
        "agy"     = @{ Cmd = "agy";     Label = "Antigravity (agy)";  DefaultArgs = @() }
        "codex"   = @{ Cmd = "codex";   Label = "OpenAI Codex CLI";   DefaultArgs = @() }
    }

    `$key = `$Provider.ToLowerInvariant()
    if (`$providerMap.ContainsKey(`$key)) {
        `$info = `$providerMap[`$key]
        `$cmdName     = `$info.Cmd
        `$label       = `$info.Label
        `$defaultArgs = @(`$info.DefaultArgs)
    } else {
        `$cmdName     = `$Provider
        `$label       = `$Provider
        `$defaultArgs = @()
    }

    `$cmdObj = Get-Command `$cmdName -ErrorAction SilentlyContinue
    if (-not `$cmdObj) {
        Write-Host "[ERROR] `$label (`$cmdName) was not found in PATH." -ForegroundColor Red
        Write-Host "Re-run the MCP Proxy installer or install `$label, then try again." -ForegroundColor Yellow
        Read-Host "Press Enter to close"
        exit 1
    }

    `$phpProc = Start-ManagedProxy -Hidden
    if (`$phpProc) {
        Write-Host "MCP Proxy started at `$Url (PID `$(`$phpProc.Id))" -ForegroundColor Green
    } else {
        Write-Host "MCP Proxy already running at `$Url" -ForegroundColor Yellow
    }

    `$runArgs = @()
    if (`$defaultArgs.Count -gt 0) { `$runArgs += `$defaultArgs }
    if (`$ProviderArgs -and `$ProviderArgs.Count -gt 0) {
        `$runArgs += `$ProviderArgs
    } elseif (`$key -eq "vscode") {
        `$runArgs += "."
    }

    `$exitCode = 0
    try {
        Write-Host "Launching `$label... (MCP Proxy will stop when `$label exits)" -ForegroundColor Cyan
        & `$cmdObj.Source @runArgs
        if (`$null -ne `$LASTEXITCODE) { `$exitCode = `$LASTEXITCODE }
    } finally {
        Stop-ManagedProxy `$phpProc
    }
    exit `$exitCode
}

if (`$StopOnExit) {
    `$phpProc = Start-ManagedProxy -Hidden
    if (`$phpProc) {
        Write-Host "MCP Proxy started at `$Url (PID `$(`$phpProc.Id))" -ForegroundColor Green
    } else {
        Write-Host "MCP Proxy already running at `$Url" -ForegroundColor Yellow
    }

    if (-not `$NoBrowser) {
        Start-Process `$Url
    }

    try {
        Read-Host "Press Enter (or Ctrl+C) to stop MCP Proxy and exit" | Out-Null
    } finally {
        Stop-ManagedProxy `$phpProc
    }
    exit 0
}

Start-ManagedProxy | Out-Null

if (-not `$NoBrowser) {
    Start-Process `$Url
}
"@
    Write-Utf8NoBom -Path $LauncherScript -Text $launcherContent

    $updaterContent = @"
param(
    [string]`$Branch = "$Branch"
)
`$ErrorActionPreference = "Stop"
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12

`$AppDir   = "$AppDir"
`$CacheDir = "$CacheDir"
`$Headers  = @{ "User-Agent" = "mcp-proxy-updater/1.0" }

function Update-RepoZip([string]`$ZipUrl, [string]`$DestDir, [switch]`$CleanReplace) {
    `$tmpZip = Join-Path `$env:TEMP ("mcp-upd-" + [guid]::NewGuid().ToString("N") + ".zip")
    `$tmpDir = Join-Path `$env:TEMP ("mcp-upd-" + [guid]::NewGuid().ToString("N"))
    try {
        Invoke-WebRequest -Uri `$ZipUrl -OutFile `$tmpZip -Headers `$Headers -UseBasicParsing
        Expand-Archive -Path `$tmpZip -DestinationPath `$tmpDir -Force
        `$src = Get-ChildItem -Path `$tmpDir -Directory | Select-Object -First 1
        if (`$CleanReplace -and (Test-Path `$DestDir)) {
            Remove-Item -Path `$DestDir -Recurse -Force
        }
        New-Item -ItemType Directory -Path `$DestDir -Force | Out-Null
        Copy-Item -Path (Join-Path `$src.FullName "*") -Destination `$DestDir -Recurse -Force
    } finally {
        Remove-Item -Path `$tmpZip -Force -ErrorAction SilentlyContinue
        Remove-Item -Path `$tmpDir -Recurse -Force -ErrorAction SilentlyContinue
    }
}

Write-Host "Updating $RepoOwner/$ProxyRepo (`$Branch)..." -ForegroundColor Cyan
Update-RepoZip "https://github.com/$RepoOwner/$ProxyRepo/archive/refs/heads/`$Branch.zip" `$AppDir
Write-Host "[OK] Updated `$AppDir (proxy_state.json and installed_mcps preserved)." -ForegroundColor Green

Write-Host "Updating $RepoOwner/$CacheRepo (`$Branch)..." -ForegroundColor Cyan
Update-RepoZip "https://github.com/$RepoOwner/$CacheRepo/archive/refs/heads/`$Branch.zip" `$CacheDir -CleanReplace
Write-Host "[OK] Updated `$CacheDir." -ForegroundColor Green
Write-Host "Restart MCP Proxy if it is currently running." -ForegroundColor Gray
"@
    Write-Utf8NoBom -Path $UpdateScript -Text $updaterContent

    # Create Desktop and Start Menu shortcuts
    $wsh = New-Object -ComObject WScript.Shell
    $iconPath = Join-Path $AppDir "icon.ico"
    $iconLoc  = if (Test-Path $iconPath) { "$iconPath,0" } else { "shell32.dll,14" }

    $shortcutPaths = @(
        (Join-Path ([Environment]::GetFolderPath("Desktop")) "MCP Proxy.lnk"),
        (Join-Path ([Environment]::GetFolderPath("Programs")) "MCP Proxy.lnk")
    )

    foreach ($lnkPath in $shortcutPaths) {
        try {
            $sc = $wsh.CreateShortcut($lnkPath)
            $sc.TargetPath       = "powershell.exe"
            $sc.Arguments        = "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$LauncherScript`""
            $sc.WorkingDirectory = $AppDir
            $sc.IconLocation     = $iconLoc
            $sc.Description      = "Start MCP Proxy ($ProxyUrl) and open admin page"
            $sc.Save()
            Write-Ok "Created shortcut: $lnkPath"
        } catch {
            Write-Warn "Could not create shortcut $lnkPath`: $($_.Exception.Message)"
        }
    }
}

function Install-DesktopProviderScripts([string[]]$Providers) {
    Write-Step "Creating Desktop start-proxy script(s)..."
    $desktopDir = [Environment]::GetFolderPath("Desktop")
    $created = @()

    if (-not $Providers -or $Providers.Count -eq 0) {
        $cmdPath = Join-Path $desktopDir "start-proxy.cmd"
        $cmdText = "@echo off`r`nsetlocal`r`nset `"MCP_PROXY_PORT=$Port`"`r`nset `"MCP_PROXY_STOP_ON_EXIT=1`"`r`npowershell.exe -NoProfile -ExecutionPolicy Bypass -File `"$LauncherScript`" %*`r`n"
        Write-Utf8NoBom -Path $cmdPath -Text $cmdText
        Write-Ok "Created Desktop launcher: $cmdPath"
        $created += $cmdPath
        return $created
    }

    foreach ($prov in ($Providers | Select-Object -Unique)) {
        $cmdPath = Join-Path $desktopDir "start-proxy-$prov.cmd"
        $cmdText = "@echo off`r`nsetlocal`r`nset `"MCP_PROXY_PORT=$Port`"`r`nset `"MCP_PROXY_PROVIDER=$prov`"`r`nset `"MCP_PROXY_NO_BROWSER=1`"`r`npowershell.exe -NoProfile -ExecutionPolicy Bypass -File `"$LauncherScript`" %*`r`n"
        Write-Utf8NoBom -Path $cmdPath -Text $cmdText
        Write-Ok "Created Desktop launcher: $cmdPath"
        $created += $cmdPath
    }
    return $created
}

# ---------------------------------------------------------------------------
# 5. Client Installation & MCP Registration
# ---------------------------------------------------------------------------
function Configure-VsCode {
    if (-not (Get-Command code -ErrorAction SilentlyContinue)) {
        if (Get-Command winget -ErrorAction SilentlyContinue) {
            Write-Info "Installing VS Code (user scope) via winget..."
            & winget install -e --id Microsoft.VisualStudioCode --scope user --accept-package-agreements --accept-source-agreements
            Refresh-SessionPath
        } else {
            Write-Info "VS Code not detected in PATH. Download from https://code.visualstudio.com"
        }
    }

    $cfg = Join-Path $env:APPDATA "Code\User\mcp.json"
    Merge-JsonMcpConfig -ConfigPath $cfg -RootKey "servers" -Name $ServerName -ServerEntry ([ordered]@{
        type = "http"
        url  = $McpUrl
    }) | Out-Null
}

function Configure-ClaudeCode {
    if (-not (Get-Command claude -ErrorAction SilentlyContinue)) {
        Write-Info "Installing Claude Code (https://claude.ai/install.ps1)..."
        if (-not (Invoke-RemotePs1 "https://claude.ai/install.ps1")) {
            Write-Warn "Claude Code installer returned a non-zero exit code."
        }
    }

    if (Get-Command claude -ErrorAction SilentlyContinue) {
        Write-Info "Registering $ServerName with Claude Code..."
        $prevEap = $ErrorActionPreference
        $ErrorActionPreference = "Continue"
        try {
            & claude mcp remove $ServerName 2>$null | Out-Null
            & claude mcp add --transport http --scope user $ServerName $McpUrl
            if ($LASTEXITCODE -eq 0) {
                Write-Ok "Added $ServerName to Claude Code."
                return
            }
        } finally {
            $ErrorActionPreference = $prevEap
        }
    }

    # Fallback: write directly to ~/.claude.json
    $cfg = Join-Path $HOME ".claude.json"
    Merge-JsonMcpConfig -ConfigPath $cfg -RootKey "mcpServers" -Name $ServerName -ServerEntry ([ordered]@{
        type = "http"
        url  = $McpUrl
    }) | Out-Null
}

function Configure-CopilotCli {
    if (-not (Get-Command copilot -ErrorAction SilentlyContinue)) {
        if (Get-Command winget -ErrorAction SilentlyContinue) {
            Write-Info "Installing GitHub Copilot CLI via winget (GitHub.Copilot)..."
            & winget install -e --id GitHub.Copilot --accept-package-agreements --accept-source-agreements
            Refresh-SessionPath
        } elseif (Get-Command npm -ErrorAction SilentlyContinue) {
            Write-Info "Installing GitHub Copilot CLI via npm (@github/copilot)..."
            & npm install -g @github/copilot
            Refresh-SessionPath
        } else {
            Write-Warn "GitHub Copilot CLI requires winget (winget install GitHub.Copilot) or Node.js/npm (npm install -g @github/copilot). Writing ~/.copilot/mcp-config.json anyway."
        }
    }

    $cfg = Join-Path $HOME ".copilot\mcp-config.json"
    Merge-JsonMcpConfig -ConfigPath $cfg -RootKey "mcpServers" -Name $ServerName -ServerEntry ([ordered]@{
        type = "http"
        url  = $McpUrl
    }) | Out-Null
}

function Configure-Antigravity {
    if (-not (Get-Command agy -ErrorAction SilentlyContinue)) {
        Write-Info "Installing Antigravity CLI (https://antigravity.google/cli/install.ps1)..."
        if (-not (Invoke-RemotePs1 "https://antigravity.google/cli/install.ps1")) {
            Write-Warn "Antigravity CLI installer returned a non-zero exit code. You can also install from https://antigravity.google"
        }
    }

    $cfg = Join-Path $HOME ".gemini\config\mcp_config.json"
    Merge-JsonMcpConfig -ConfigPath $cfg -RootKey "mcpServers" -Name $ServerName -ServerEntry ([ordered]@{
        url = $McpUrl
    }) | Out-Null
}

function Configure-CodexCli {
    if (-not (Get-Command codex -ErrorAction SilentlyContinue)) {
        Write-Info "Installing OpenAI Codex CLI (https://chatgpt.com/codex/install.ps1)..."
        if (-not (Invoke-RemotePs1 "https://chatgpt.com/codex/install.ps1")) {
            Write-Warn "Codex oneshot installer failed; trying fallback..."
        }

        if (-not (Get-Command codex -ErrorAction SilentlyContinue)) {
            if (Get-Command winget -ErrorAction SilentlyContinue) {
                Write-Info "Installing OpenAI Codex CLI via winget (OpenAI.Codex)..."
                & winget install -e --id OpenAI.Codex --accept-package-agreements --accept-source-agreements
                Refresh-SessionPath
            } elseif (Get-Command npm -ErrorAction SilentlyContinue) {
                Write-Info "Installing OpenAI Codex CLI via npm (@openai/codex)..."
                & npm install -g @openai/codex
                Refresh-SessionPath
            } else {
                Write-Warn "Could not install OpenAI Codex CLI automatically. Writing ~/.codex/config.toml anyway."
            }
        }
    }

    if (Get-Command codex -ErrorAction SilentlyContinue) {
        Write-Info "Registering $ServerName with Codex CLI..."
        $prevEap = $ErrorActionPreference
        $ErrorActionPreference = "Continue"
        try {
            & codex mcp remove $ServerName 2>$null | Out-Null
            & codex mcp add $ServerName --url $McpUrl
            if ($LASTEXITCODE -eq 0) {
                Write-Ok "Added $ServerName to Codex CLI."
                return
            }
        } finally {
            $ErrorActionPreference = $prevEap
        }
    }

    $codexCfg = Join-Path $HOME ".codex\config.toml"
    $content = if (Test-Path $codexCfg) { Get-Content -Path $codexCfg -Raw } else { "" }
    $sectionHeader = "[mcp_servers.$ServerName]"
    if ($content -match [regex]::Escape($sectionHeader)) {
        $content = [regex]::Replace(
            $content,
            "(?ms)^\[mcp_servers\.$([regex]::Escape($ServerName))\][^\[]*",
            "$sectionHeader`nurl = `"$McpUrl`"`n`n"
        )
    } else {
        if ($content -and -not $content.EndsWith("`n")) { $content += "`n" }
        $content += "`n$sectionHeader`nurl = `"$McpUrl`"`n"
    }
    Write-Utf8NoBom -Path $codexCfg -Text $content
    Write-Ok "Updated $codexCfg"
}

$script:SelectedProviders = @()

function Invoke-ClientMenu {
    Write-Step "Configure AI clients / VS Code"

    $hasCode    = [bool](Get-Command code -ErrorAction SilentlyContinue) -or (Test-Path (Join-Path $env:APPDATA "Code"))
    $hasClaude  = [bool](Get-Command claude -ErrorAction SilentlyContinue)
    $hasCopilot = [bool](Get-Command copilot -ErrorAction SilentlyContinue)
    $hasAgy     = [bool](Get-Command agy -ErrorAction SilentlyContinue)
    $hasCodex   = [bool](Get-Command codex -ErrorAction SilentlyContinue)

    $tag = { param($ok) if ($ok) { "(detected)" } else { "(not found - will install/preconfigure)" } }

    Write-Host "    Select tools to configure for $McpUrl (comma-separated, e.g. 1,2 or Enter to skip):" -ForegroundColor White
    Write-Host ("    [1] VS Code            " + (& $tag $hasCode))
    Write-Host ("    [2] Claude Code        " + (& $tag $hasClaude))
    Write-Host ("    [3] GitHub Copilot CLI " + (& $tag $hasCopilot))
    Write-Host ("    [4] Antigravity (agy)  " + (& $tag $hasAgy))
    Write-Host ("    [5] OpenAI Codex CLI   " + (& $tag $hasCodex))
    Write-Host  "    [0] Skip"

    $choice = Read-Host "    Selection"
    if (-not $choice -or $choice.Trim() -eq "0") {
        Write-Info "Skipped client configuration."
        return
    }

    $picks = $choice.Split(",") | ForEach-Object { $_.Trim() } | Where-Object { $_ }
    foreach ($pick in $picks) {
        switch ($pick) {
            "1" { Configure-VsCode;      $script:SelectedProviders += "vscode" }
            "2" { Configure-ClaudeCode;  $script:SelectedProviders += "claude" }
            "3" { Configure-CopilotCli;  $script:SelectedProviders += "copilot" }
            "4" { Configure-Antigravity; $script:SelectedProviders += "agy" }
            "5" { Configure-CodexCli;    $script:SelectedProviders += "codex" }
            default { Write-Warn "Unknown option: $pick" }
        }
    }
}

# ---------------------------------------------------------------------------
# Main
# ---------------------------------------------------------------------------
Write-Host "=== MCP Proxy Installer (Windows User-Space) ===" -ForegroundColor Magenta
Write-Info "Install dir: $InstallRoot"
Write-Info "Proxy URL:   $ProxyUrl"

if ($UpdateOnly) {
    Install-McpProxyApp
    Write-Host "`nUpdate complete!" -ForegroundColor Green
    exit 0
}

$phpExe = Ensure-Php
Ensure-Python | Out-Null
Install-McpProxyApp
Install-LauncherAndShortcuts -PhpExe $phpExe
Invoke-ClientMenu
$desktopLaunchers = @(Install-DesktopProviderScripts -Providers $script:SelectedProviders)

Write-Host "`n=== Done! ===" -ForegroundColor Green
Write-Info "Desktop shortcut: MCP Proxy"
foreach ($dl in $desktopLaunchers) {
    Write-Info "Desktop launcher: $dl (stops proxy on exit)"
}
Write-Info "Update anytime:   powershell -ExecutionPolicy Bypass -File `"$UpdateScript`""
Write-Info "Admin UI / MCPs:  $ProxyUrl"

if (-not $NoLaunch) {
    Write-Step "Starting MCP Proxy and opening $ProxyUrl in your browser..."
    & powershell.exe -NoProfile -ExecutionPolicy Bypass -File $LauncherScript -Port $Port
}
