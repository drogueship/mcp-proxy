<?php
/**
 * MCP Cache Catalog Reader & One-Click Server Installer.
 *
 * Connects the server-free mcp-proxy to one or more mcp-cache repositories
 * (GitHub/Git URLs, raw catalog.json URLs, or local directories containing catalog.json),
 * installs individual servers into installed_mcps/<id>/, and wires them into the
 * proxy's stdio upstream router.
 */

declare(strict_types=1);

function mcpHttpGetViaCurl(string $url, int $timeout = 10): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 4,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min($timeout, 6),
        CURLOPT_HTTPHEADER => ['Accept: application/json', 'User-Agent: MCP-Proxy/3.0'],
    ]);
    $body = curl_exec($ch);
    $errNo = curl_errno($ch);
    $errMsg = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($errNo !== 0 || $body === false) {
        return ['ok' => false, 'status' => $status, 'error' => $errMsg ?: "Failed to fetch {$url}"];
    }
    if ($status >= 400) {
        return ['ok' => false, 'status' => $status, 'error' => "HTTP {$status} fetching {$url}"];
    }
    return ['ok' => true, 'status' => $status, 'body' => (string)$body];
}

function mcpHttpGetViaPhpStream(string $url, int $timeout = 10): array
{
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "Accept: application/json\r\nUser-Agent: MCP-Proxy/3.0\r\n",
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
    ]);

    $errStr = '';
    set_error_handler(static function (int $errno, string $msg) use (&$errStr): bool {
        $errStr = $msg;
        return true;
    });
    $body = file_get_contents($url, false, $ctx);
    restore_error_handler();

    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $m)) {
            $status = (int)$m[1];
        }
    }

    if ($body === false) {
        return ['ok' => false, 'status' => $status, 'error' => $errStr !== '' ? $errStr : "Failed to fetch {$url}"];
    }
    if ($status >= 400) {
        return ['ok' => false, 'status' => $status, 'error' => "HTTP {$status} fetching {$url}"];
    }
    return ['ok' => true, 'status' => $status ?: 200, 'body' => (string)$body];
}

function mcpHttpGetViaPython(string $url, int $timeout = 10): array
{
    $pythonBin = getenv('MCP_PYTHON_BIN') ?: getenv('SANTA_PYTHON_BIN') ?: (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3');
    $payloadB64 = base64_encode(json_encode([
        'url' => $url,
        'timeout' => $timeout,
    ], JSON_UNESCAPED_SLASHES));

    $py = <<<'PY'
import base64, json, sys, urllib.request, urllib.error
d = json.loads(base64.b64decode(sys.argv[1]))
req = urllib.request.Request(
    d["url"],
    headers={"Accept": "application/json", "User-Agent": "MCP-Proxy/3.0"},
    method="GET",
)
try:
    with urllib.request.urlopen(req, timeout=float(d["timeout"])) as resp:
        body = resp.read().decode("utf-8", errors="replace")
        print(json.dumps({"ok": True, "status": resp.status, "body": body}))
except urllib.error.HTTPError as e:
    print(json.dumps({"ok": False, "status": e.code, "error": f"HTTP {e.code} fetching {d['url']}"}))
except Exception as e:
    print(json.dumps({"ok": False, "status": 0, "error": str(e)}))
PY;

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open([$pythonBin, '-X', 'utf8', '-c', $py, $payloadB64], $descriptors, $pipes, __DIR__);
    if (!is_resource($proc)) {
        return ['ok' => false, 'status' => 0, 'spawn_failed' => true, 'error' => 'Failed to start Python HTTP helper.'];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);

    $decoded = json_decode(trim((string)$stdout), true);
    if (!is_array($decoded)) {
        return [
            'ok' => false,
            'status' => 0,
            'spawn_failed' => true,
            'error' => trim((string)$stderr) ?: "Failed to fetch {$url}",
        ];
    }
    return $decoded;
}

function mcpHttpGetViaCurlCli(string $url, int $timeout = 10): array
{
    $curlBin = PHP_OS_FAMILY === 'Windows' ? 'curl.exe' : 'curl';
    $cmd = [
        $curlBin,
        '-sSL',
        '--max-time', (string)$timeout,
        '--connect-timeout', (string)min($timeout, 6),
        '-H', 'Accept: application/json',
        '-H', 'User-Agent: MCP-Proxy/3.0',
        '-w', "\n%{http_code}",
        $url,
    ];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $descriptors, $pipes, __DIR__);
    if (!is_resource($proc)) {
        return ['ok' => false, 'status' => 0, 'error' => 'Failed to start curl CLI helper.'];
    }
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = trim((string)stream_get_contents($pipes[2]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    if ($code !== 0) {
        return ['ok' => false, 'status' => 0, 'error' => $stderr !== '' ? $stderr : "Failed to fetch {$url}"];
    }

    $pos = strrpos($stdout, "\n");
    if ($pos === false) {
        return ['ok' => false, 'status' => 0, 'error' => "Failed to parse HTTP status fetching {$url}"];
    }
    $body = substr($stdout, 0, $pos);
    $status = (int)trim(substr($stdout, $pos + 1));
    if ($status >= 400) {
        return ['ok' => false, 'status' => $status, 'error' => "HTTP {$status} fetching {$url}"];
    }
    return ['ok' => true, 'status' => $status ?: 200, 'body' => $body];
}

function mcpHttpGetText(string $url, int $timeout = 10): array
{
    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $primaryErr = null;

    if (function_exists('curl_init')) {
        $res = mcpHttpGetViaCurl($url, $timeout);
        if ($res['ok'] || (int)($res['status'] ?? 0) >= 400) {
            return $res;
        }
        $primaryErr = $res;
    } else {
        $wrappers = stream_get_wrappers();
        if ($scheme === 'http' || ($scheme === 'https' && in_array('https', $wrappers, true))) {
            $res = mcpHttpGetViaPhpStream($url, $timeout);
            if ($res['ok'] || (int)($res['status'] ?? 0) >= 400) {
                return $res;
            }
            $primaryErr = $res;
        }
    }

    // Automatic Python urllib.request fallback (e.g. Windows PHP without curl/openssl or CA bundle)
    $pyRes = mcpHttpGetViaPython($url, $timeout);
    if ($pyRes['ok'] || (int)($pyRes['status'] ?? 0) >= 400) {
        return $pyRes;
    }

    // Last-resort curl CLI fallback when Python is unavailable
    if (!empty($pyRes['spawn_failed'])) {
        $cliRes = mcpHttpGetViaCurlCli($url, $timeout);
        if ($cliRes['ok'] || (int)($cliRes['status'] ?? 0) >= 400) {
            return $cliRes;
        }
    }

    return $primaryErr ?? [
        'ok' => false,
        'status' => (int)($pyRes['status'] ?? 0),
        'error' => (string)($pyRes['error'] ?? "Failed to fetch {$url}"),
    ];
}

function mcpCopyDirectoryRecursive(string $src, string $dst): void
{
    if (!is_dir($dst)) {
        mkdir($dst, 0775, true);
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($it as $item) {
        $rel = $it->getSubPathName();
        // Skip build artifacts / caches / git dirs
        if (preg_match('#(^|[\\\\/])(__pycache__|\.git|\.venv|node_modules)([\\\\/]|$)#i', $rel)) {
            continue;
        }
        $target = $dst . DIRECTORY_SEPARATOR . $rel;
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0775, true);
            }
        } else {
            $parent = dirname($target);
            if (!is_dir($parent)) {
                mkdir($parent, 0775, true);
            }
            copy($item->getPathname(), $target);
        }
    }
}

function mcpResolveCatalogSource(string $location, string $branch = 'main'): array
{
    $loc = trim($location);
    $branch = trim($branch) !== '' ? trim($branch) : 'main';

    // 1. Local directory or local catalog.json file
    if (!preg_match('#^(https?://|git@)#i', $loc)) {
        $path = $loc;
        if (is_file($path) && strtolower(basename($path)) === 'catalog.json') {
            $dir = dirname(realpath($path) ?: $path);
            return [
                'ok' => true,
                'kind' => 'local',
                'catalog_file' => realpath($path) ?: $path,
                'root_dir' => $dir,
                'git_url' => '',
                'branch' => $branch,
            ];
        }
        $candidate = rtrim($path, '/\\') . DIRECTORY_SEPARATOR . 'catalog.json';
        if (is_file($candidate)) {
            $realDir = realpath($path) ?: $path;
            return [
                'ok' => true,
                'kind' => 'local',
                'catalog_file' => realpath($candidate) ?: $candidate,
                'root_dir' => $realDir,
                'git_url' => '',
                'branch' => $branch,
            ];
        }
        return ['ok' => false, 'error' => "Local catalog.json not found at '{$loc}'."];
    }

    // 2. Direct HTTPS catalog.json URL
    if (preg_match('#^https?://.+\.json$#i', $loc)) {
        $gitUrl = '';
        if (preg_match('#^https://raw\.githubusercontent\.com/([^/]+)/([^/]+)/([^/]+)/catalog\.json$#i', $loc, $m)) {
            $gitUrl = "https://github.com/{$m[1]}/{$m[2]}.git";
            $branch = $m[3];
        }
        return [
            'ok' => true,
            'kind' => 'remote',
            'catalog_url' => $loc,
            'git_url' => $gitUrl,
            'branch' => $branch,
        ];
    }

    // 3. GitHub repo URL -> derive raw catalog.json URL
    if (preg_match('#^https?://(?:www\.)?github\.com/([^/]+)/([^/]+?)(?:\.git)?/?$#i', $loc, $m)) {
        $owner = $m[1];
        $repo = $m[2];
        $fallbackBranch = $branch === 'main' ? 'master' : ($branch === 'master' ? 'main' : '');
        return [
            'ok' => true,
            'kind' => 'remote',
            'catalog_url' => "https://raw.githubusercontent.com/{$owner}/{$repo}/{$branch}/catalog.json",
            'fallback_branch' => $fallbackBranch,
            'fallback_catalog_url' => $fallbackBranch !== ''
                ? "https://raw.githubusercontent.com/{$owner}/{$repo}/{$fallbackBranch}/catalog.json"
                : '',
            'git_url' => "https://github.com/{$owner}/{$repo}.git",
            'branch' => $branch,
        ];
    }

    return [
        'ok' => true,
        'kind' => 'git',
        'git_url' => $loc,
        'branch' => $branch,
    ];
}

function mcpLoadCatalogFromSource(array $source): array
{
    $location = (string)($source['location'] ?? '');
    $branch = (string)($source['branch'] ?? 'main');
    $resolved = mcpResolveCatalogSource($location, $branch);
    if (empty($resolved['ok'])) {
        return ['ok' => false, 'error' => $resolved['error'] ?? 'Invalid cache source', 'servers' => []];
    }

    $rawJson = '';
    if ($resolved['kind'] === 'local') {
        $raw = @file_get_contents($resolved['catalog_file']);
        if ($raw === false) {
            return ['ok' => false, 'error' => 'Could not read local catalog.json', 'servers' => []];
        }
        $rawJson = $raw;
    } elseif ($resolved['kind'] === 'remote') {
        $res = mcpHttpGetText($resolved['catalog_url'], 10);
        if (!$res['ok'] && (int)($res['status'] ?? 0) === 404 && !empty($resolved['fallback_catalog_url'])) {
            $fallbackRes = mcpHttpGetText($resolved['fallback_catalog_url'], 10);
            if ($fallbackRes['ok']) {
                $res = $fallbackRes;
                if (!empty($resolved['fallback_branch'])) {
                    $resolved['branch'] = $resolved['fallback_branch'];
                }
            }
        }
        if (!$res['ok']) {
            return ['ok' => false, 'error' => $res['error'] ?? 'Failed to fetch remote catalog.json', 'servers' => []];
        }
        $rawJson = (string)$res['body'];
    } else {
        return ['ok' => false, 'error' => 'Provide a GitHub repo URL, raw catalog.json URL, or local mcp-cache directory.', 'servers' => []];
    }

    $decoded = json_decode($rawJson, true);
    if (!is_array($decoded) || !is_array($decoded['servers'] ?? null)) {
        return ['ok' => false, 'error' => 'catalog.json is invalid or missing a "servers" array.', 'servers' => []];
    }

    $servers = [];
    foreach ($decoded['servers'] as $srv) {
        if (!is_array($srv) || empty($srv['id']) || empty($srv['path'])) {
            continue;
        }
        $srv['source_id'] = (string)($source['id'] ?? '');
        $srv['source_name'] = (string)($source['name'] ?? ($decoded['name'] ?? 'MCP Cache'));
        $srv['source_location'] = $location;
        $srv['source_kind'] = $resolved['kind'];
        $srv['source_git_url'] = (string)($decoded['git_url'] ?? $resolved['git_url'] ?? '');
        $srv['source_branch'] = (string)($resolved['branch'] ?? 'main');
        $servers[] = $srv;
    }

    return [
        'ok' => true,
        'name' => (string)($decoded['name'] ?? ($source['name'] ?? 'MCP Cache')),
        'description' => (string)($decoded['description'] ?? ''),
        'servers' => $servers,
    ];
}

function mcpCurrentPlatform(): string
{
    return match (PHP_OS_FAMILY) {
        'Windows' => 'windows',
        'Darwin' => 'macos',
        'Linux' => 'linux',
        default => strtolower(PHP_OS_FAMILY),
    };
}

function mcpNormalizePlatformName(string $platform): string
{
    $p = strtolower(trim($platform));
    return match ($p) {
        'win', 'win32', 'win64', 'windows' => 'windows',
        'mac', 'osx', 'darwin', 'macos' => 'macos',
        'linux' => 'linux',
        default => $p,
    };
}

function mcpCheckServerPlatform(array $serverEntry, ?string $currentPlatform = null): array
{
    $os = mcpNormalizePlatformName($currentPlatform ?? mcpCurrentPlatform());
    $rawPlatforms = $serverEntry['platforms'] ?? null;
    if (!is_array($rawPlatforms) || empty($rawPlatforms)) {
        return [
            'supported' => true,
            'current_platform' => $os,
            'platforms' => [],
            'reason' => null,
        ];
    }

    $normPlatforms = [];
    foreach ($rawPlatforms as $p) {
        $n = mcpNormalizePlatformName((string)$p);
        if ($n !== '' && !in_array($n, $normPlatforms, true)) {
            $normPlatforms[] = $n;
        }
    }

    if (empty($normPlatforms) || in_array($os, $normPlatforms, true)) {
        return [
            'supported' => true,
            'current_platform' => $os,
            'platforms' => $normPlatforms,
            'reason' => null,
        ];
    }

    $label = (string)($serverEntry['name'] ?? $serverEntry['id'] ?? 'This MCP server');
    return [
        'supported' => false,
        'current_platform' => $os,
        'platforms' => $normPlatforms,
        'reason' => sprintf(
            '%s is not supported on %s (supported platforms: %s).',
            $label,
            $os,
            implode(', ', $normPlatforms)
        ),
    ];
}

function mcpLoadAllCatalogs(array $state, string $installRoot): array
{
    $installedById = [];
    foreach ($state['installed_cache_mcps'] ?? [] as $item) {
        if (is_array($item) && !empty($item['id'])) {
            $installedById[(string)$item['id']] = $item;
        }
    }
    $upstreamByCacheId = [];
    foreach ($state['upstreams'] ?? [] as $up) {
        if (is_array($up) && !empty($up['cache_server_id'])) {
            $upstreamByCacheId[(string)$up['cache_server_id']] = $up;
        }
    }

    $sourcesOut = [];
    $allServers = [];

    foreach ($state['cache_sources'] ?? [] as $src) {
        if (!is_array($src) || empty($src['location'])) {
            continue;
        }
        $loaded = mcpLoadCatalogFromSource($src);
        $sourcesOut[] = [
            'id' => (string)($src['id'] ?? ''),
            'name' => (string)($src['name'] ?? $loaded['name'] ?? 'MCP Cache'),
            'location' => (string)$src['location'],
            'branch' => (string)($src['branch'] ?? 'main'),
            'ok' => !empty($loaded['ok']),
            'error' => $loaded['error'] ?? null,
            'count' => count($loaded['servers']),
        ];

        foreach ($loaded['servers'] as $srv) {
            $sid = (string)$srv['id'];
            $folder = mcpSanitizeRepoFolder($sid);
            $targetDir = $installRoot . DIRECTORY_SEPARATOR . $folder;
            $isInstalled = is_dir($targetDir);
            $launch = $isInstalled
                ? mcpDetectStdioLaunch(
                    $targetDir,
                    (string)($srv['entrypoint'] ?? ''),
                    is_array($srv['env'] ?? null) ? $srv['env'] : []
                )
                : null;
            $linkedUp = $upstreamByCacheId[$sid] ?? null;
            $instMeta = $installedById[$sid] ?? [];
            $platCheck = mcpCheckServerPlatform($srv);

            $allServers[] = array_merge($srv, [
                'folder' => $folder,
                'installed' => $isInstalled,
                'installed_at' => $instMeta['installed_at'] ?? null,
                'installed_path' => $isInstalled ? $targetDir : null,
                'platform_supported' => $platCheck['supported'],
                'platform_reason' => $platCheck['reason'],
                'stdio_supported' => $launch ? !empty($launch['supported']) : true,
                'stdio_ready' => $launch ? !empty($launch['ready']) : false,
                'needs_setup' => $launch ? !empty($launch['needs_setup']) : false,
                'command_preview' => $launch ? (string)$launch['command_preview'] : '',
                'loaded' => is_array($linkedUp) && !empty($linkedUp['enabled']),
                'upstream_id' => is_array($linkedUp) ? (string)($linkedUp['id'] ?? '') : '',
                'has_web_ui' => is_array($linkedUp) && function_exists('mcpFindServerWebUi') && mcpFindServerWebUi($linkedUp) !== null,
                'loaded_tools_count' => is_array($linkedUp) && is_array($linkedUp['cached_tools'] ?? null) ? count($linkedUp['cached_tools']) : 0,
                'load_status' => is_array($linkedUp) ? (string)($linkedUp['last_status'] ?? 'unchecked') : 'unloaded',
                'load_error' => is_array($linkedUp) ? ($linkedUp['last_error'] ?? null) : null,
            ]);
        }
    }

    return [
        'sources' => $sourcesOut,
        'servers' => $allServers,
    ];
}

/**
 * Installs a single MCP server from a local or Git-hosted mcp-cache repo into installed_mcps/<id>/.
 */
function mcpInstallServerFromCatalog(array $serverEntry, string $installRoot): array
{
    $sid = (string)($serverEntry['id'] ?? '');
    $relPath = trim(str_replace('\\', '/', (string)($serverEntry['path'] ?? '')), '/');
    if ($sid === '' || $relPath === '' || strpos($relPath, '..') !== false) {
        return ['ok' => false, 'error' => 'Invalid catalog server entry.'];
    }

    $platCheck = mcpCheckServerPlatform($serverEntry);
    if (!$platCheck['supported']) {
        return [
            'ok' => false,
            'unsupported_platform' => true,
            'error' => (string)$platCheck['reason'],
        ];
    }

    $folder = mcpSanitizeRepoFolder($sid);
    $destDir = $installRoot . DIRECTORY_SEPARATOR . $folder;
    $sourceKind = (string)($serverEntry['source_kind'] ?? 'local');
    $sourceLoc = (string)($serverEntry['source_location'] ?? '');

    if ($sourceKind === 'local') {
        $resolved = mcpResolveCatalogSource($sourceLoc, (string)($serverEntry['source_branch'] ?? 'main'));
        if (empty($resolved['ok']) || empty($resolved['root_dir'])) {
            return ['ok' => false, 'error' => 'Local cache source directory could not be resolved.'];
        }
        $srcSubdir = $resolved['root_dir'] . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
        if (!is_dir($srcSubdir)) {
            return ['ok' => false, 'error' => "Server path '{$relPath}' does not exist in local cache."];
        }
        if (is_dir($destDir)) {
            mcpSafeDeleteDirectory($destDir, $installRoot);
        }
        mcpCopyDirectoryRecursive($srcSubdir, $destDir);
        return ['ok' => true, 'folder' => $folder, 'path' => $destDir, 'method' => 'local_copy'];
    }

    $gitUrl = (string)($serverEntry['source_git_url'] ?? '');
    $branch = (string)($serverEntry['source_branch'] ?? 'main');
    $val = mcpValidateGitUrl($gitUrl);
    if (!$val['ok']) {
        return ['ok' => false, 'error' => 'Cache source does not provide a valid Git URL for installation: ' . ($val['error'] ?? '')];
    }

    $tmpDir = $installRoot . DIRECTORY_SEPARATOR . '.tmp_cache_' . bin2hex(random_bytes(4));
    $clone = mcpRunGitCommand(
        ['clone', '--depth', '1', '--filter=blob:none', '--sparse', '--branch', $branch, $val['url'], $tmpDir],
        $installRoot
    );
    if (!$clone['ok']) {
        if (is_dir($tmpDir)) {
            mcpSafeDeleteDirectory($tmpDir, $installRoot);
        }
        // Fallback: plain shallow clone without partial/sparse flags
        $clone = mcpRunGitCommand(['clone', '--depth', '1', $val['url'], $tmpDir], $installRoot);
        if (!$clone['ok']) {
            if (is_dir($tmpDir)) {
                mcpSafeDeleteDirectory($tmpDir, $installRoot);
            }
            return ['ok' => false, 'error' => 'git clone failed: ' . $clone['output']];
        }
    } else {
        $sparse = mcpRunGitCommand(['sparse-checkout', 'set', $relPath], $tmpDir);
        if (!$sparse['ok']) {
            mcpSafeDeleteDirectory($tmpDir, $installRoot);
            return ['ok' => false, 'error' => 'git sparse-checkout failed: ' . $sparse['output']];
        }
    }

    $srcSubdir = $tmpDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relPath);
    if (!is_dir($srcSubdir)) {
        mcpSafeDeleteDirectory($tmpDir, $installRoot);
        return ['ok' => false, 'error' => "Subdirectory '{$relPath}' not found in cloned cache repo."];
    }

    if (is_dir($destDir)) {
        mcpSafeDeleteDirectory($destDir, $installRoot);
    }
    mcpCopyDirectoryRecursive($srcSubdir, $destDir);
    mcpSafeDeleteDirectory($tmpDir, $installRoot);

    return ['ok' => true, 'folder' => $folder, 'path' => $destDir, 'method' => 'git_sparse'];
}
