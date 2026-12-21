<?php
/**
 * Custom Git MCP Repository Manager for the Standalone PHP MCP Proxy.
 *
 * Clones, sets up (Node.js / Python .venv), auto-detects stdio entrypoints,
 * pulls updates, and safely removes third-party MCP repos inside installed_mcps/.
 * Zero dependency on any bundled MCP server.
 */

declare(strict_types=1);

function mcpSanitizeRepoFolder(string $folder): string
{
    $folder = trim($folder);
    $folder = preg_replace('/\.git$/i', '', $folder) ?? $folder;
    $folder = preg_replace('/[^a-zA-Z0-9._-]+/', '-', $folder) ?? '';
    $folder = trim($folder, '.-');
    if (strlen($folder) > 64) {
        $folder = substr($folder, 0, 64);
    }
    return $folder;
}

function mcpValidateGitUrl(string $url): array
{
    $url = trim($url);
    if ($url === '') {
        return ['ok' => false, 'error' => 'Git repository URL is required.'];
    }
    $isHttp = preg_match('#^https?://[a-zA-Z0-9._:/@%-]+$#', $url) === 1;
    $isSsh = preg_match('#^git@[a-zA-Z0-9._-]+:[a-zA-Z0-9._/-]+$#', $url) === 1;
    if (!$isHttp && !$isSsh) {
        return ['ok' => false, 'error' => 'Invalid Git URL. Use https://... or git@host:owner/repo.git (no whitespace or shell characters).'];
    }
    if (strpos($url, '..') !== false) {
        return ['ok' => false, 'error' => 'Git URL cannot contain path traversal sequences.'];
    }
    return ['ok' => true, 'url' => $url];
}

function mcpDeriveFolderFromGitUrl(string $url): string
{
    $clean = rtrim(trim($url), '/');
    $base = basename(str_replace(':', '/', $clean));
    return mcpSanitizeRepoFolder($base);
}

function mcpReadGitOriginUrl(string $repoDir): string
{
    $cfg = $repoDir . DIRECTORY_SEPARATOR . '.git' . DIRECTORY_SEPARATOR . 'config';
    if (!is_file($cfg)) {
        return '';
    }
    $content = @file_get_contents($cfg);
    if ($content === false) {
        return '';
    }
    if (preg_match('/\[remote\s+"origin"\][^\[]*?url\s*=\s*(.+)/i', $content, $m)) {
        return trim($m[1]);
    }
    return '';
}

function mcpDetectRepoMeta(string $repoDir): array
{
    $stack = 'Unknown';
    $description = '';
    $version = '';

    $pkgJson = $repoDir . DIRECTORY_SEPARATOR . 'package.json';
    $pyproject = $repoDir . DIRECTORY_SEPARATOR . 'pyproject.toml';

    if (is_file($pkgJson)) {
        $stack = 'Node.js / TypeScript';
        $decoded = json_decode((string)@file_get_contents($pkgJson), true);
        if (is_array($decoded)) {
            $description = (string)($decoded['description'] ?? '');
            $version = (string)($decoded['version'] ?? '');
        }
    } elseif (is_file($pyproject)) {
        $stack = 'Python / pyproject';
        $raw = (string)@file_get_contents($pyproject);
        if (preg_match('/^\s*description\s*=\s*"([^"]+)"/m', $raw, $m)) {
            $description = trim($m[1]);
        }
        if (preg_match('/^\s*version\s*=\s*"([^"]+)"/m', $raw, $m)) {
            $version = trim($m[1]);
        }
    } elseif (is_file($repoDir . DIRECTORY_SEPARATOR . 'requirements.txt')) {
        $stack = 'Python';
    }

    return [
        'stack' => $stack,
        'description' => $description,
        'version' => $version,
    ];
}

function mcpVenvPythonPath(string $repoDir): string
{
    $rel = PHP_OS_FAMILY === 'Windows'
        ? '.venv' . DIRECTORY_SEPARATOR . 'Scripts' . DIRECTORY_SEPARATOR . 'python.exe'
        : '.venv' . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'python';
    return $repoDir . DIRECTORY_SEPARATOR . $rel;
}

/**
 * Auto-detects Node.js or Python stdio MCP launch command and build/dependency readiness.
 */
function mcpDetectStdioLaunch(string $repoDir, ?string $preferredEntrypoint = null, array $extraEnv = []): array
{
    $pkgJson = $repoDir . DIRECTORY_SEPARATOR . 'package.json';
    $pyproject = $repoDir . DIRECTORY_SEPARATOR . 'pyproject.toml';
    $reqTxt = $repoDir . DIRECTORY_SEPARATOR . 'requirements.txt';

    // 1. Node.js / TypeScript MCP server
    if (is_file($pkgJson)) {
        $pkg = json_decode((string)@file_get_contents($pkgJson), true);
        if (!is_array($pkg)) {
            $pkg = [];
        }
        $entryRel = '';
        if (!empty($pkg['main']) && is_string($pkg['main'])) {
            $entryRel = $pkg['main'];
        } elseif (!empty($pkg['bin'])) {
            if (is_string($pkg['bin'])) {
                $entryRel = $pkg['bin'];
            } elseif (is_array($pkg['bin'])) {
                $entryRel = (string)reset($pkg['bin']);
            }
        }
        if ($entryRel === '') {
            foreach (['build/index.js', 'dist/index.js', 'index.js'] as $cand) {
                if (is_file($repoDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $cand))) {
                    $entryRel = $cand;
                    break;
                }
            }
        }
        $entryFull = $entryRel !== '' ? ($repoDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $entryRel)) : '';
        $hasBuildScript = is_array($pkg['scripts'] ?? null) && !empty($pkg['scripts']['build']);
        $hasNodeModules = is_dir($repoDir . DIRECTORY_SEPARATOR . 'node_modules');
        $hasEntry = $entryFull !== '' && is_file($entryFull);
        $ready = $hasNodeModules && $hasEntry;

        return [
            'supported' => $entryRel !== '',
            'runtime' => 'node',
            'command' => $entryRel !== '' ? ['node', $entryFull] : [],
            'command_preview' => $entryRel !== '' ? ('node ' . $entryRel) : '',
            'cwd' => $repoDir,
            'env' => $extraEnv,
            'ready' => $ready,
            'needs_setup' => !$ready,
            'setup_hint' => $hasBuildScript ? 'npm install && npm run build' : 'npm install',
        ];
    }

    // 2. Python MCP server (pyproject.toml / requirements.txt / server.py / main.py)
    if (
        is_file($pyproject)
        || is_file($reqTxt)
        || is_file($repoDir . DIRECTORY_SEPARATOR . 'server.py')
        || is_file($repoDir . DIRECTORY_SEPARATOR . 'main.py')
        || ($preferredEntrypoint !== null && $preferredEntrypoint !== '')
    ) {
        $venvPy = mcpVenvPythonPath($repoDir);
        $hasVenv = is_file($venvPy);
        $pyBin = $hasVenv
            ? $venvPy
            : (getenv('MCP_PYTHON_BIN') ?: getenv('SANTA_PYTHON_BIN') ?: (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3'));

        $env = $extraEnv;
        $pyPaths = [];
        if (is_dir($repoDir . DIRECTORY_SEPARATOR . 'src')) {
            $pyPaths[] = $repoDir . DIRECTORY_SEPARATOR . 'src';
        }
        $pyPaths[] = $repoDir;
        $env['PYTHONPATH'] = implode(PATH_SEPARATOR, $pyPaths);

        $command = [];
        $preview = '';
        if ($preferredEntrypoint !== null && preg_match('/^([a-zA-Z0-9_.-]+):([a-zA-Z0-9_]+)$/', trim($preferredEntrypoint), $m)) {
            $mod = $m[1];
            $fn = $m[2];
            $command = [$pyBin, '-c', "from {$mod} import {$fn}; {$fn}()"];
            $preview = ($hasVenv ? '.venv/python' : 'python') . " -c \"from {$mod} import {$fn}; {$fn}()\"";
        }
        if (empty($command) && is_file($pyproject)) {
            $raw = (string)@file_get_contents($pyproject);
            if (preg_match('/\[project\.scripts\][^\[]*?=\s*"([a-zA-Z0-9_.-]+):([a-zA-Z0-9_]+)"/s', $raw, $m)) {
                $mod = $m[1];
                $fn = $m[2];
                $command = [$pyBin, '-c', "from {$mod} import {$fn}; {$fn}()"];
                $preview = ($hasVenv ? '.venv/python' : 'python') . " -c \"from {$mod} import {$fn}; {$fn}()\"";
            }
        }
        if (empty($command)) {
            foreach (['server.py', 'main.py'] as $cand) {
                $p = $repoDir . DIRECTORY_SEPARATOR . $cand;
                if (is_file($p)) {
                    $command = [$pyBin, $p];
                    $preview = ($hasVenv ? '.venv/python ' : 'python ') . $cand;
                    break;
                }
            }
        }

        return [
            'supported' => !empty($command),
            'runtime' => 'python',
            'command' => $command,
            'command_preview' => $preview,
            'cwd' => $repoDir,
            'env' => $env,
            'ready' => !empty($command) && $hasVenv,
            'needs_setup' => !$hasVenv,
            'setup_hint' => is_file($pyproject) ? 'python -m venv .venv && pip install -e .' : 'python -m venv .venv && pip install -r requirements.txt',
        ];
    }

    $isDocker = is_file($repoDir . DIRECTORY_SEPARATOR . 'Dockerfile') || is_file($repoDir . DIRECTORY_SEPARATOR . 'docker-compose.yml');
    return [
        'supported' => false,
        'runtime' => $isDocker ? 'docker' : 'unknown',
        'command' => [],
        'command_preview' => '',
        'cwd' => $repoDir,
        'env' => [],
        'ready' => false,
        'needs_setup' => false,
        'setup_hint' => $isDocker ? 'Docker-only MCP (run separately and connect via HTTP Upstream)' : 'No package.json or pyproject.toml entrypoint detected',
    ];
}

function mcpRunProcess(array $cmd, string $cwd): array
{
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $descriptors, $pipes, $cwd);
    if (!is_resource($proc)) {
        return ['ok' => false, 'exit_code' => -1, 'output' => 'Failed to start: ' . implode(' ', $cmd)];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    $combined = trim($stdout . ($stderr !== '' ? "\n" . $stderr : ''));
    return [
        'ok' => $code === 0,
        'exit_code' => $code,
        'output' => strlen($combined) > 3000 ? substr($combined, -3000) : $combined,
    ];
}

function mcpSetupInstalledRepo(string $repoDir): array
{
    $launch = mcpDetectStdioLaunch($repoDir);
    $runtime = $launch['runtime'];

    if ($runtime === 'node') {
        $npmBin = PHP_OS_FAMILY === 'Windows' ? 'npm.cmd' : 'npm';
        $r1 = mcpRunProcess([$npmBin, 'install'], $repoDir);
        if (!$r1['ok']) {
            return ['ok' => false, 'step' => 'npm install', 'output' => $r1['output']];
        }
        $pkg = json_decode((string)@file_get_contents($repoDir . DIRECTORY_SEPARATOR . 'package.json'), true);
        if (is_array($pkg) && !empty($pkg['scripts']['build'])) {
            $r2 = mcpRunProcess([$npmBin, 'run', 'build'], $repoDir);
            if (!$r2['ok']) {
                return ['ok' => false, 'step' => 'npm run build', 'output' => $r2['output']];
            }
            return ['ok' => true, 'step' => 'npm install + npm run build', 'output' => $r2['output'] ?: 'Build complete.'];
        }
        return ['ok' => true, 'step' => 'npm install', 'output' => $r1['output'] ?: 'Dependencies installed.'];
    }

    if ($runtime === 'python') {
        $sysPy = getenv('MCP_PYTHON_BIN') ?: getenv('SANTA_PYTHON_BIN') ?: (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3');
        $venvPy = mcpVenvPythonPath($repoDir);
        if (!is_file($venvPy)) {
            $rVenv = mcpRunProcess([$sysPy, '-m', 'venv', '.venv'], $repoDir);
            if (!$rVenv['ok']) {
                return ['ok' => false, 'step' => 'python -m venv .venv', 'output' => $rVenv['output']];
            }
        }
        if (is_file($repoDir . DIRECTORY_SEPARATOR . 'pyproject.toml')) {
            $rPip = mcpRunProcess([$venvPy, '-m', 'pip', 'install', '-e', '.'], $repoDir);
            return [
                'ok' => $rPip['ok'],
                'step' => '.venv pip install -e .',
                'output' => $rPip['output'] ?: ($rPip['ok'] ? 'Installed into .venv.' : 'pip install failed.'),
            ];
        }
        if (is_file($repoDir . DIRECTORY_SEPARATOR . 'requirements.txt')) {
            $rPip = mcpRunProcess([$venvPy, '-m', 'pip', 'install', '-r', 'requirements.txt'], $repoDir);
            return [
                'ok' => $rPip['ok'],
                'step' => '.venv pip install -r requirements.txt',
                'output' => $rPip['output'] ?: ($rPip['ok'] ? 'Installed requirements into .venv.' : 'pip install failed.'),
            ];
        }
        return ['ok' => true, 'step' => 'python -m venv .venv', 'output' => 'Virtualenv ready.'];
    }

    return [
        'ok' => false,
        'step' => $runtime,
        'output' => $launch['setup_hint'] ?: 'Unsupported runtime for automatic setup.',
    ];
}

function mcpListCommunityMcps(array $state, string $installRoot): array
{
    $cacheInstalled = [];
    foreach ($state['installed_cache_mcps'] ?? [] as $item) {
        if (is_array($item) && !empty($item['folder'])) {
            $cacheInstalled[(string)$item['folder']] = true;
        }
    }

    $savedByFolder = [];
    foreach ($state['community_mcps'] ?? [] as $item) {
        if (is_array($item) && !empty($item['folder'])) {
            $savedByFolder[(string)$item['folder']] = $item;
        }
    }

    $upstreamByFolder = [];
    foreach ($state['upstreams'] ?? [] as $up) {
        if (is_array($up) && !empty($up['community_folder'])) {
            $upstreamByFolder[(string)$up['community_folder']] = $up;
        }
    }

    $found = [];
    $entries = @scandir($installRoot);
    if (is_array($entries)) {
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..' || $entry[0] === '.' || isset($cacheInstalled[$entry])) {
                continue;
            }
            $full = $installRoot . DIRECTORY_SEPARATOR . $entry;
            if (!is_dir($full)) {
                continue;
            }
            $hasGit = is_dir($full . DIRECTORY_SEPARATOR . '.git') || is_file($full . DIRECTORY_SEPARATOR . '.git');
            $saved = $savedByFolder[$entry] ?? [];
            $origin = mcpReadGitOriginUrl($full);
            $meta = mcpDetectRepoMeta($full);
            $launch = mcpDetectStdioLaunch($full);
            $linkedUp = $upstreamByFolder[$entry] ?? null;
            $found[$entry] = [
                'folder' => $entry,
                'path' => $full,
                'git_url' => $origin !== '' ? $origin : (string)($saved['git_url'] ?? ''),
                'stack' => $meta['stack'],
                'version' => $meta['version'],
                'description' => (string)(($saved['notes'] ?? '') !== '' ? $saved['notes'] : $meta['description']),
                'installed' => true,
                'has_git' => $hasGit,
                'added_at' => $saved['added_at'] ?? gmdate('c', @filemtime($full) ?: time()),
                'source' => isset($savedByFolder[$entry]) ? 'tracked' : 'discovered',
                'runtime' => $launch['runtime'],
                'stdio_supported' => $launch['supported'],
                'stdio_ready' => $launch['ready'],
                'needs_setup' => $launch['needs_setup'],
                'command_preview' => $launch['command_preview'],
                'setup_hint' => $launch['setup_hint'],
                'loaded' => is_array($linkedUp) && !empty($linkedUp['enabled']),
                'upstream_id' => is_array($linkedUp) ? (string)($linkedUp['id'] ?? '') : '',
                'loaded_tools_count' => is_array($linkedUp) && is_array($linkedUp['cached_tools'] ?? null) ? count($linkedUp['cached_tools']) : 0,
                'load_status' => is_array($linkedUp) ? (string)($linkedUp['last_status'] ?? 'unchecked') : 'unloaded',
                'load_error' => is_array($linkedUp) ? ($linkedUp['last_error'] ?? null) : null,
            ];
        }
    }

    ksort($found);
    return array_values($found);
}

function mcpRunGitCommand(array $args, string $cwd): array
{
    $cmd = array_merge(['git'], $args);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open($cmd, $descriptors, $pipes, $cwd);
    if (!is_resource($proc)) {
        return ['ok' => false, 'output' => 'Failed to start git process. Is git installed on PATH?'];
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    $combined = trim($stdout . ($stderr !== '' ? "\n" . $stderr : ''));
    return [
        'ok' => $code === 0,
        'exit_code' => $code,
        'output' => $combined !== '' ? $combined : ($code === 0 ? 'OK' : "git exited with code {$code}"),
    ];
}

function mcpDetectEnvVarHints(string $repoDir): array
{
    if ($repoDir === '' || !is_dir($repoDir)) {
        return [];
    }

    $ignore = array_flip([
        'PATH', 'HOME', 'USER', 'USERNAME', 'USERPROFILE', 'PYTHONPATH', 'PYTHONUTF8',
        'PYTHONIOENCODING', 'TEMP', 'TMP', 'TMPDIR', 'PWD', 'SHELL', 'OS', 'COMSPEC',
        'SYSTEMROOT', 'APPDATA', 'LOCALAPPDATA', 'PROGRAMDATA', 'XDG_CONFIG_HOME',
        'XDG_DATA_HOME', 'XDG_CACHE_HOME', 'TERM', 'NODE_ENV', 'LANG', 'LC_ALL',
        'CI', 'DEBUG', 'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'VIRTUAL_ENV',
    ]);

    $found = [];
    $scanned = 0;

    try {
        $dirIt = new RecursiveDirectoryIterator($repoDir, FilesystemIterator::SKIP_DOTS);
        $filter = new RecursiveCallbackFilterIterator($dirIt, static function ($current): bool {
            $name = $current->getFilename();
            if ($current->isDir()) {
                return !in_array(strtolower($name), ['.git', '.venv', 'venv', 'node_modules', '__pycache__', 'dist', 'build', '.pytest_cache'], true);
            }
            return true;
        });
        $it = new RecursiveIteratorIterator($filter);
        $it->setMaxDepth(3);

        foreach ($it as $file) {
            if ($scanned >= 30) {
                break;
            }
            if (!$file->isFile()) {
                continue;
            }
            $base = strtolower($file->getFilename());
            $ext = strtolower($file->getExtension());
            $isEnvExample = in_array($base, ['.env.example', '.env.sample', '.env.template'], true);
            if (!$isEnvExample && !in_array($ext, ['py', 'js', 'ts', 'mjs', 'cjs'], true)) {
                continue;
            }
            $scanned++;
            $content = @file_get_contents($file->getPathname(), false, null, 0, 65536);
            if (!is_string($content) || $content === '') {
                continue;
            }

            if ($isEnvExample) {
                if (preg_match_all('/^\s*([A-Z][A-Z0-9_]{2,})\s*=/m', $content, $m)) {
                    foreach ($m[1] as $k) {
                        if (!isset($ignore[$k])) {
                            $found[$k] = true;
                        }
                    }
                }
                continue;
            }

            $patterns = [
                '/os\.getenv\(\s*[\'"]([A-Z][A-Z0-9_]{2,})[\'"]/',
                '/os\.environ(?:\.get)?[\(\[]\s*[\'"]([A-Z][A-Z0-9_]{2,})[\'"]/',
                '/process\.env\.([A-Z][A-Z0-9_]{2,})\b/',
                '/process\.env\[\s*[\'"]([A-Z][A-Z0-9_]{2,})[\'"]\s*\]/',
            ];
            foreach ($patterns as $pat) {
                if (preg_match_all($pat, $content, $m)) {
                    foreach ($m[1] as $k) {
                        if (!isset($ignore[$k])) {
                            $found[$k] = true;
                        }
                    }
                }
            }
        }
    } catch (Throwable $e) {
        return [];
    }

    $keys = array_keys($found);
    sort($keys);
    $out = [];
    foreach ($keys as $k) {
        $out[] = [
            'key' => $k,
            'is_secret' => function_exists('mcpIsSecretEnvKey') ? mcpIsSecretEnvKey($k) : false,
        ];
    }
    return $out;
}

function mcpSafeDeleteDirectory(string $targetDir, string $allowedParent): array
{
    $realRoot = realpath($allowedParent);
    $realTarget = realpath($targetDir);
    if ($realRoot === false || $realTarget === false || !is_dir($realTarget)) {
        return ['ok' => false, 'error' => 'Directory does not exist.'];
    }

    $parent = dirname($realTarget);
    if (strcasecmp($parent, $realRoot) !== 0) {
        return ['ok' => false, 'error' => 'Refused: target must be a direct child folder of installed_mcps/.'];
    }

    try {
        $it = new RecursiveDirectoryIterator($realTarget, FilesystemIterator::SKIP_DOTS);
        $files = new RecursiveIteratorIterator($it, RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $fileInfo) {
            $p = $fileInfo->getPathname();
            if ($fileInfo->isDir() && !$fileInfo->isLink()) {
                @chmod($p, 0777);
                @rmdir($p);
            } else {
                @chmod($p, 0666);
                @unlink($p);
            }
        }
        @chmod($realTarget, 0777);
        $removed = @rmdir($realTarget);
        return $removed
            ? ['ok' => true]
            : ['ok' => false, 'error' => 'Could not fully remove directory (files may be locked by another process).'];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    }
}
