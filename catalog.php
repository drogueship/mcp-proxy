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

function mcpHttpGetText(string $url, int $timeout = 10): array
{
    if (function_exists('curl_init')) {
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
            return ['ok' => false, 'status' => $status, 'error' => $errMsg ?: 'HTTP GET failed'];
        }
        if ($status >= 400) {
            return ['ok' => false, 'status' => $status, 'error' => "HTTP {$status} fetching {$url}"];
        }
        return ['ok' => true, 'status' => $status, 'body' => (string)$body];
    }

    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'header' => "Accept: application/json\r\nUser-Agent: MCP-Proxy/3.0\r\n",
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    if ($body === false) {
        return ['ok' => false, 'status' => 0, 'error' => "Failed to fetch {$url}"];
    }
    return ['ok' => true, 'status' => 200, 'body' => (string)$body];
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
    if (preg_match('#^https?://github\.com/([^/]+)/([^/]+?)(?:\.git)?/?$#i', $loc, $m)) {
        $owner = $m[1];
        $repo = $m[2];
        return [
            'ok' => true,
            'kind' => 'remote',
            'catalog_url' => "https://raw.githubusercontent.com/{$owner}/{$repo}/{$branch}/catalog.json",
            'fallback_catalog_url' => "https://raw.githubusercontent.com/{$owner}/{$repo}/master/catalog.json",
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
        if (!$res['ok'] && !empty($resolved['fallback_catalog_url'])) {
            $res = mcpHttpGetText($resolved['fallback_catalog_url'], 10);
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

            $allServers[] = array_merge($srv, [
                'folder' => $folder,
                'installed' => $isInstalled,
                'installed_at' => $instMeta['installed_at'] ?? null,
                'installed_path' => $isInstalled ? $targetDir : null,
                'stdio_supported' => $launch ? !empty($launch['supported']) : true,
                'stdio_ready' => $launch ? !empty($launch['ready']) : false,
                'needs_setup' => $launch ? !empty($launch['needs_setup']) : false,
                'command_preview' => $launch ? (string)$launch['command_preview'] : '',
                'loaded' => is_array($linkedUp) && !empty($linkedUp['enabled']),
                'upstream_id' => is_array($linkedUp) ? (string)($linkedUp['id'] ?? '') : '',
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
        // Fallback: plain shallow clone without partial/sparse flags
        $clone = mcpRunGitCommand(['clone', '--depth', '1', $val['url'], $tmpDir], $installRoot);
        if (!$clone['ok']) {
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
