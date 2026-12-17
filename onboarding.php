<?php
/**
 * First-Run Readiness Probe & Guided Tour for the Standalone PHP MCP Proxy.
 *
 * Pure PHP — checks only what the proxy itself needs (PHP, Python for stdio bridge,
 * Git/Node for installing servers from mcp-cache or community Git repos).
 * Zero bundled MCP servers are assumed.
 */

declare(strict_types=1);

function mcpTourStepIds(): array
{
    return ['env_check', 'connect_cache', 'install_or_upstream', 'connect_client'];
}

function mcpFindBinary(string $name): ?string
{
    $safe = preg_replace('/[^a-zA-Z0-9._-]/', '', $name) ?? '';
    if ($safe === '') {
        return null;
    }

    $isWin = PHP_OS_FAMILY === 'Windows';
    $cmd = $isWin ? ['where.exe', $safe] : ['/bin/sh', '-c', 'command -v ' . escapeshellarg($safe)];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];

    $proc = @proc_open($cmd, $descriptors, $pipes);
    if (!is_resource($proc)) {
        return null;
    }
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    if ($code !== 0) {
        return null;
    }
    $lines = preg_split('/\r?\n/', trim($stdout)) ?: [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed !== '') {
            return $trimmed;
        }
    }
    return null;
}

function mcpProbePython(string $workspaceRoot): array
{
    $preferred = trim((string)(getenv('MCP_PYTHON_BIN') ?: getenv('SANTA_PYTHON_BIN') ?: ''));
    $candidates = [];
    if ($preferred !== '') {
        $candidates[] = $preferred;
    }
    if (PHP_OS_FAMILY === 'Windows') {
        $candidates[] = 'python';
        $candidates[] = 'py';
        $candidates[] = 'python3';
    } else {
        $candidates[] = 'python3';
        $candidates[] = 'python';
    }

    $pythonBin = null;
    $pythonPath = null;
    foreach (array_values(array_unique($candidates)) as $cand) {
        if (is_file($cand)) {
            $pythonBin = $cand;
            $pythonPath = $cand;
            break;
        }
        $found = mcpFindBinary($cand);
        if ($found !== null) {
            if (PHP_OS_FAMILY === 'Windows' && stripos($found, 'WindowsApps') !== false) {
                continue;
            }
            $pythonBin = $cand;
            $pythonPath = $found;
            break;
        }
    }

    if ($pythonBin === null) {
        return [
            'found' => false,
            'binary' => null,
            'path' => null,
            'version' => null,
            'mcp_installed' => false,
        ];
    }

    $code = 'import importlib.util, json, sys; print(json.dumps({"version": sys.version.split()[0], "executable": sys.executable, "mcp": importlib.util.find_spec("mcp") is not None}))';
    $proc = @proc_open([$pythonBin, '-X', 'utf8', '-c', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $workspaceRoot);
    if (!is_resource($proc)) {
        return ['found' => true, 'binary' => $pythonBin, 'path' => $pythonPath, 'version' => null, 'mcp_installed' => false];
    }
    fclose($pipes[0]);
    $stdout = trim((string)stream_get_contents($pipes[1]));
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exitCode = proc_close($proc);
    $decoded = $exitCode === 0 ? json_decode($stdout, true) : null;

    return [
        'found' => is_array($decoded),
        'binary' => $pythonBin,
        'path' => is_array($decoded) ? (string)($decoded['executable'] ?? $pythonPath) : $pythonPath,
        'version' => is_array($decoded) ? (string)($decoded['version'] ?? '') : null,
        'mcp_installed' => is_array($decoded) && !empty($decoded['mcp']),
    ];
}

function mcpProbeEnvironment(string $workspaceRoot): array
{
    $python = mcpProbePython($workspaceRoot);
    $gitPath = mcpFindBinary('git');
    $nodePath = mcpFindBinary('node');

    return [
        'checked_at' => gmdate('c'),
        'os_family' => PHP_OS_FAMILY,
        'is_windows' => PHP_OS_FAMILY === 'Windows',
        'proxy_root' => $workspaceRoot,
        'install_dir' => mcpInstalledRoot(),
        'php' => [
            'ok' => true,
            'version' => PHP_VERSION,
            'curl' => function_exists('curl_init'),
            'openssl' => in_array('https', stream_get_wrappers(), true),
        ],
        'python' => $python,
        'git' => ['found' => $gitPath !== null, 'path' => $gitPath],
        'node' => ['found' => $nodePath !== null, 'path' => $nodePath],
    ];
}

function mcpBuildTourPayload(array $env, array $state, string $endpointUrl, string $mode = 'local'): array
{
    $onboarding = mcpNormalizeOnboarding($state['onboarding'] ?? null);
    $completedSet = array_flip($onboarding['completed_steps']);
    $hasCache = !empty($state['cache_sources']);
    $hasUpstream = !empty($state['upstreams']);
    $envReady = !empty($env['php']['ok']) && !empty($env['python']['found']);

    $steps = [
        [
            'id' => 'env_check',
            'number' => 1,
            'title' => 'Verify Proxy Runtimes (PHP, Python, Git)',
            'status' => isset($completedSet['env_check']) || $envReady ? 'done' : 'action_needed',
            'completed' => isset($completedSet['env_check']) || $envReady,
            'summary' => $envReady
                ? "PHP {$env['php']['version']} and Python {$env['python']['version']} are ready on {$env['os_family']}."
                : 'PHP is running, but Python 3 is needed for running stdio MCP servers.',
            'details' => [
                'This proxy ships with ZERO bundled MCP servers — every tool comes from servers you install or connect.',
                'Python 3 powers stdio_bridge.py for local Python/Node stdio MCP servers; Git enables installing from GitHub.',
            ],
        ],
        [
            'id' => 'connect_cache',
            'number' => 2,
            'title' => 'Add an MCP Cache Catalog Source',
            'status' => isset($completedSet['connect_cache']) || $hasCache ? 'done' : 'ready',
            'completed' => isset($completedSet['connect_cache']) || $hasCache,
            'summary' => $hasCache
                ? count($state['cache_sources']) . ' MCP cache catalog source(s) configured.'
                : 'Point the MCP Cache tab at your mcp-cache GitHub repo URL (or local checkout) to browse installable servers.',
            'details' => [
                'Open the "MCP Cache Catalog" tab and add a GitHub repo URL (e.g. https://github.com/<owner>/mcp-cache) or a local folder path containing catalog.json.',
                'Each server is installed cleanly into installed_mcps/<id>/ with its own isolated .venv.',
            ],
        ],
        [
            'id' => 'install_or_upstream',
            'number' => 3,
            'title' => 'Install a Server or Connect an HTTP Upstream',
            'status' => isset($completedSet['install_or_upstream']) || $hasUpstream ? 'done' : 'ready',
            'completed' => isset($completedSet['install_or_upstream']) || $hasUpstream,
            'summary' => $hasUpstream
                ? count($state['upstreams']) . ' upstream/installed MCP server(s) wired into this proxy.'
                : 'Install any server from the MCP Cache, clone a custom Git MCP repo, or add a remote HTTP/SSE MCP endpoint.',
            'details' => [
                'Use tool-name prefixes to avoid collisions across multiple servers.',
                'Switch to Compact ("See More") mode in Client Setup when running many servers to keep LLM context lean.',
            ],
        ],
        [
            'id' => 'connect_client',
            'number' => 4,
            'title' => 'Point Your AI Client at This Single URL',
            'status' => isset($completedSet['connect_client']) || $onboarding['first_run_completed'] ? 'done' : 'ready',
            'completed' => isset($completedSet['connect_client']) || $onboarding['first_run_completed'],
            'summary' => 'Configure VS Code, Claude, Antigravity, or Gemini CLI with this single Streamable HTTP endpoint.',
            'endpoint_url' => $endpointUrl,
            'gemini_cli_command' => 'gemini mcp add --transport http mcp-proxy ' . rtrim($endpointUrl, '/'),
            'details' => [
                'Copy the MCP JSON config from the top bar or the Client Setup tab.',
                'Any server you install, toggle, or sync takes effect on the next tools/list call.',
            ],
        ],
    ];

    $doneCount = 0;
    $nextStep = null;
    foreach ($steps as $s) {
        if (!empty($s['completed'])) {
            $doneCount++;
        } elseif ($nextStep === null) {
            $nextStep = $s['id'];
        }
    }

    return [
        'mode' => $mode,
        'bundled_servers' => 0,
        'first_run_completed' => $onboarding['first_run_completed'],
        'dismissed' => $onboarding['dismissed'],
        'completed_at' => $onboarding['completed_at'],
        'completed_steps' => $onboarding['completed_steps'],
        'progress' => [
            'completed' => $doneCount,
            'total' => count($steps),
            'next_step' => $nextStep,
        ],
        'environment' => $env,
        'steps' => $steps,
    ];
}
