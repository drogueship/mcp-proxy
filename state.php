<?php
/**
 * Persistent state & configuration management for the Standalone PHP MCP Proxy.
 *
 * Stores tool toggles, exposure mode, upstream MCP servers (HTTP/SSE & stdio),
 * configured MCP cache sources (catalog.json), installed servers, and local
 * blocklist entries in proxy_state.json using atomic locked writes.
 */

declare(strict_types=1);

function mcpStatePath(): string
{
    $override = trim((string)(getenv('MCP_PROXY_STATE_FILE') ?: ''));
    if ($override !== '') {
        return $override;
    }
    return __DIR__ . DIRECTORY_SEPARATOR . 'proxy_state.json';
}

function mcpInstalledRoot(): string
{
    $override = trim((string)(getenv('MCP_PROXY_INSTALL_DIR') ?: ''));
    $dir = $override !== '' ? $override : (__DIR__ . DIRECTORY_SEPARATOR . 'installed_mcps');
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir;
}

function mcpDefaultWebAuth(): array
{
    return [
        'enabled' => false,
        'users' => [],
    ];
}

function mcpNormalizeWebAuth($raw): array
{
    $default = mcpDefaultWebAuth();
    if (!is_array($raw)) {
        return $default;
    }
    $users = [];
    $rawUsers = is_array($raw['users'] ?? null) ? $raw['users'] : [];
    foreach ($rawUsers as $username => $entry) {
        $u = trim((string)$username);
        if ($u === '') {
            continue;
        }
        if (is_string($entry) && $entry !== '') {
            $users[$u] = [
                'hash' => $entry,
                'created_at' => gmdate('c'),
            ];
        } elseif (is_array($entry) && !empty($entry['hash']) && is_string($entry['hash'])) {
            $users[$u] = [
                'hash' => $entry['hash'],
                'created_at' => is_string($entry['created_at'] ?? null) && $entry['created_at'] !== ''
                    ? $entry['created_at']
                    : gmdate('c'),
            ];
        }
    }
    return [
        'enabled' => !empty($raw['enabled']) && !empty($users),
        'users' => $users,
    ];
}

function mcpFormatWebAuthForUi(array $state, ?string $loggedInUser = null): array
{
    $auth = mcpNormalizeWebAuth($state['web_auth'] ?? null);
    $usersUi = [];
    foreach ($auth['users'] as $username => $entry) {
        $hash = (string)($entry['hash'] ?? '');
        $preview = strlen($hash) > 14
            ? (substr($hash, 0, 10) . '••••' . substr($hash, -4))
            : '••••';
        $usersUi[] = [
            'username' => (string)$username,
            'hash_preview' => $preview,
            'created_at' => (string)($entry['created_at'] ?? ''),
        ];
    }
    return [
        'enabled' => $auth['enabled'],
        'user_count' => count($usersUi),
        'logged_in_user' => $loggedInUser,
        'users' => $usersUi,
    ];
}

function mcpDefaultOnboarding(): array
{
    return [
        'first_run_completed' => false,
        'dismissed' => false,
        'completed_steps' => [],
        'completed_at' => null,
    ];
}

function mcpNormalizeOnboarding($raw): array
{
    $default = mcpDefaultOnboarding();
    if (!is_array($raw)) {
        return $default;
    }
    $out = array_merge($default, $raw);
    $out['first_run_completed'] = !empty($out['first_run_completed']);
    $out['dismissed'] = !empty($out['dismissed']);
    $out['completed_steps'] = array_values(array_unique(array_filter(
        is_array($out['completed_steps'] ?? null) ? array_map('strval', $out['completed_steps']) : [],
        static fn(string $v): bool => $v !== ''
    )));
    $out['completed_at'] = is_string($out['completed_at'] ?? null) && $out['completed_at'] !== ''
        ? $out['completed_at']
        : null;
    return $out;
}

function mcpDefaultPinnedCoreTools(): array
{
    return ['mcp_tour'];
}

function mcpNormalizeExposureMode($raw): string
{
    $mode = strtolower(trim((string)($raw ?? 'full')));
    if (in_array($mode, ['compact', 'lazy', 'see_more'], true)) {
        return 'compact';
    }
    return 'full';
}

function mcpNormalizePinnedTools($raw): array
{
    if (!is_array($raw)) {
        return mcpDefaultPinnedCoreTools();
    }
    return array_values(array_unique(array_filter(
        array_map(static fn($v): string => trim((string)$v), $raw),
        static fn(string $v): bool => $v !== '' && !in_array($v, ['mcp_discover_tools', 'mcp_call_tool'], true)
    )));
}

function mcpCompactMetaTools(): array
{
    return [
        [
            'name' => 'mcp_discover_tools',
            'description' => 'Lazy Discovery ("See More"): Browse connected upstream/installed MCP servers or search enabled tools by keyword, returning matching names, descriptions, and inputSchemas on demand.',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'query' => [
                        'type' => 'string',
                        'description' => 'Optional keyword(s) to search across tool names, descriptions, and server names.',
                    ],
                    'group' => [
                        'type' => 'string',
                        'description' => "Optional upstream prefix/name, 'proxy', or 'list' to view connected servers.",
                    ],
                    'include_schema' => [
                        'type' => 'boolean',
                        'description' => 'Include full JSON inputSchema for each matched tool (default: true when query/group filter is set).',
                    ],
                    'limit' => [
                        'type' => 'integer',
                        'description' => 'Max tools to return per page (1-50, default: 15).',
                    ],
                    'offset' => [
                        'type' => 'integer',
                        'description' => 'Pagination offset (default: 0).',
                    ],
                ],
            ],
        ],
        [
            'name' => 'mcp_call_tool',
            'description' => 'Lazy Discovery ("See More"): Execute any enabled proxy or upstream MCP tool by name (use mcp_discover_tools first to inspect tool names and schemas).',
            'inputSchema' => [
                'type' => 'object',
                'properties' => [
                    'name' => [
                        'type' => 'string',
                        'description' => 'Exact name of the enabled tool to execute.',
                    ],
                    'arguments' => [
                        'type' => 'object',
                        'description' => 'Arguments object matching the target tool inputSchema.',
                    ],
                ],
                'required' => ['name'],
            ],
        ],
    ];
}

function mcpResolveListedTools(array $effective, array $state): array
{
    $mode = mcpNormalizeExposureMode($state['tool_exposure_mode'] ?? 'full');
    if ($mode !== 'compact') {
        return array_values($effective['all_exposed']);
    }

    $pinned = mcpNormalizePinnedTools($state['pinned_core_tools'] ?? null);
    $listed = [];
    foreach ($pinned as $toolName) {
        if (isset($effective['all_exposed'][$toolName])) {
            $listed[$toolName] = $effective['all_exposed'][$toolName];
        }
    }
    foreach (mcpCompactMetaTools() as $metaTool) {
        $listed[$metaTool['name']] = $metaTool;
    }
    return array_values($listed);
}

function mcpDefaultCacheSources(): array
{
    $envSource = trim((string)(getenv('MCP_CACHE_URL') ?: ''));
    if ($envSource !== '') {
        return [[
            'id' => 'cache_env',
            'name' => 'Configured MCP Cache',
            'location' => $envSource,
            'branch' => trim((string)(getenv('MCP_CACHE_BRANCH') ?: 'main')),
            'added_at' => gmdate('c'),
        ]];
    }
    // Auto-detect sibling ../mcp-cache checkout when running side-by-side locally
    $sibling = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'mcp-cache';
    if (is_file($sibling . DIRECTORY_SEPARATOR . 'catalog.json')) {
        return [[
            'id' => 'cache_local_sibling',
            'name' => 'Local MCP Cache (../mcp-cache)',
            'location' => $sibling,
            'branch' => 'main',
            'added_at' => gmdate('c'),
        ]];
    }
    return [];
}

function mcpDefaultState(): array
{
    return [
        'version' => 2,
        'tool_exposure_mode' => 'full',
        'pinned_core_tools' => mcpDefaultPinnedCoreTools(),
        'disabled_tools' => [],
        'upstreams' => [],
        'cache_sources' => mcpDefaultCacheSources(),
        'installed_cache_mcps' => [],
        'community_mcps' => [],
        'blocklist' => [],
        'onboarding' => mcpDefaultOnboarding(),
        'web_auth' => mcpDefaultWebAuth(),
        'updated_at' => gmdate('c'),
    ];
}

function mcpLoadState(): array
{
    $path = mcpStatePath();
    $default = mcpDefaultState();
    if (!is_file($path)) {
        return $default;
    }

    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return $default;
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return $default;
    }

    $state = array_merge($default, $decoded);
    $state['tool_exposure_mode'] = mcpNormalizeExposureMode($state['tool_exposure_mode'] ?? 'full');
    $state['pinned_core_tools'] = mcpNormalizePinnedTools($decoded['pinned_core_tools'] ?? null);
    $state['disabled_tools'] = array_values(array_unique(array_filter(
        is_array($state['disabled_tools']) ? array_map('strval', $state['disabled_tools']) : [],
        static fn(string $v): bool => $v !== ''
    )));
    $state['upstreams'] = is_array($state['upstreams']) ? array_values($state['upstreams']) : [];
    $state['cache_sources'] = is_array($state['cache_sources'] ?? null) ? array_values($state['cache_sources']) : mcpDefaultCacheSources();
    $state['installed_cache_mcps'] = is_array($state['installed_cache_mcps'] ?? null) ? array_values($state['installed_cache_mcps']) : [];
    $state['community_mcps'] = is_array($state['community_mcps'] ?? null) ? array_values($state['community_mcps']) : [];
    $state['blocklist'] = is_array($state['blocklist'] ?? null) ? array_values($state['blocklist']) : [];
    $state['onboarding'] = mcpNormalizeOnboarding($state['onboarding'] ?? null);
    $state['web_auth'] = mcpNormalizeWebAuth($state['web_auth'] ?? null);

    return $state;
}

function mcpSaveState(array $state): bool
{
    $state['version'] = 2;
    $state['updated_at'] = gmdate('c');
    $state['tool_exposure_mode'] = mcpNormalizeExposureMode($state['tool_exposure_mode'] ?? 'full');
    $state['pinned_core_tools'] = mcpNormalizePinnedTools($state['pinned_core_tools'] ?? null);
    $state['disabled_tools'] = array_values(array_unique(array_map('strval', $state['disabled_tools'] ?? [])));
    $state['upstreams'] = array_values(is_array($state['upstreams'] ?? null) ? $state['upstreams'] : []);
    $state['cache_sources'] = array_values(is_array($state['cache_sources'] ?? null) ? $state['cache_sources'] : []);
    $state['installed_cache_mcps'] = array_values(is_array($state['installed_cache_mcps'] ?? null) ? $state['installed_cache_mcps'] : []);
    $state['community_mcps'] = array_values(is_array($state['community_mcps'] ?? null) ? $state['community_mcps'] : []);
    $state['blocklist'] = array_values(is_array($state['blocklist'] ?? null) ? $state['blocklist'] : []);
    $state['onboarding'] = mcpNormalizeOnboarding($state['onboarding'] ?? null);
    $state['web_auth'] = mcpNormalizeWebAuth($state['web_auth'] ?? null);

    $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    $path = mcpStatePath();
    $tmp = $path . '.tmp.' . getmypid() . '.' . mt_rand(1000, 9999);
    if (@file_put_contents($tmp, $json . "\n", LOCK_EX) === false) {
        return false;
    }
    if (!@rename($tmp, $path)) {
        $ok = @file_put_contents($path, $json . "\n", LOCK_EX) !== false;
        @unlink($tmp);
        return $ok;
    }
    return true;
}

function mcpSanitizePrefix(string $prefix): string
{
    $prefix = strtolower(trim($prefix));
    $prefix = preg_replace('/[^a-z0-9_-]+/', '_', $prefix) ?? '';
    $prefix = trim($prefix, '_-');
    if (strlen($prefix) > 32) {
        $prefix = substr($prefix, 0, 32);
    }
    return $prefix;
}

function mcpValidateUpstreamUrl(string $url, ?string $selfHost = null): array
{
    $url = trim($url);
    if ($url === '') {
        return ['ok' => false, 'error' => 'Upstream URL is required.'];
    }
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
        return ['ok' => false, 'error' => 'Invalid URL. Must include http:// or https:// and a host.'];
    }
    $scheme = strtolower((string)$parts['scheme']);
    if (!in_array($scheme, ['http', 'https'], true)) {
        return ['ok' => false, 'error' => 'Only http:// and https:// upstream MCP URLs are supported.'];
    }

    if ($selfHost !== null && $selfHost !== '') {
        $selfParts = parse_url('http://' . $selfHost);
        $selfH = strtolower((string)($selfParts['host'] ?? ''));
        $selfP = (int)($selfParts['port'] ?? 80);
        $upH = strtolower((string)$parts['host']);
        $upP = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $loopbacks = ['127.0.0.1', 'localhost', '::1', '[::1]'];
        $sameHost = ($selfH === $upH) || (in_array($selfH, $loopbacks, true) && in_array($upH, $loopbacks, true));
        if ($sameHost && $selfP === $upP) {
            return ['ok' => false, 'error' => 'Cannot add this proxy\'s own address as an upstream MCP server (would cause a loop).'];
        }
    }

    return ['ok' => true, 'url' => $url];
}

function mcpGenerateUpstreamId(string $prefix = 'up_'): string
{
    try {
        return $prefix . bin2hex(random_bytes(5));
    } catch (Throwable $e) {
        return $prefix . substr(md5((string)microtime(true) . mt_rand()), 0, 10);
    }
}

function mcpIsSecretEnvKey(string $key): bool
{
    return preg_match('/(TOKEN|SECRET|PASSWORD|PASSWD|_PASS$|^PASS$|API_KEY|APIKEY|AUTH|PRIVATE_KEY|COOKIE|CREDENTIAL)/i', $key) === 1;
}

function mcpMergeStdioEnv(array $launchEnv, array $existingEnv): array
{
    $merged = array_merge($launchEnv, $existingEnv);
    if (isset($launchEnv['PYTHONPATH'])) {
        $merged['PYTHONPATH'] = $launchEnv['PYTHONPATH'];
    }
    return $merged;
}

function mcpFindServerWebUi(array $up): ?string
{
    if (($up['transport'] ?? 'http') !== 'stdio') {
        return null;
    }
    $cwd = trim((string)($up['cwd'] ?? ''));
    if ($cwd === '' || !is_dir($cwd)) {
        return null;
    }
    $realCwd = realpath($cwd);
    if ($realCwd === false) {
        return null;
    }
    foreach (['web_ui.php', 'web_ui.html'] as $candidate) {
        $full = $realCwd . DIRECTORY_SEPARATOR . $candidate;
        if (is_file($full)) {
            $realFull = realpath($full);
            if ($realFull !== false && strcasecmp(dirname($realFull), $realCwd) === 0) {
                return $realFull;
            }
        }
    }
    return null;
}

function mcpFormatUpstreamForUi(array $up): array
{
    $auth = (string)($up['auth_header'] ?? '');
    $transport = (string)($up['transport'] ?? 'http');
    $cmdList = is_array($up['command'] ?? null) ? $up['command'] : [];
    $rawEnv = is_array($up['env'] ?? null) ? $up['env'] : [];
    $envItems = [];
    foreach ($rawEnv as $k => $v) {
        $key = trim((string)$k);
        if ($key === '' || strcasecmp($key, 'PYTHONPATH') === 0) {
            continue;
        }
        $val = (string)$v;
        $isSecret = mcpIsSecretEnvKey($key);
        $envItems[] = [
            'key' => $key,
            'value' => $isSecret ? '' : $val,
            'is_secret' => $isSecret,
            'has_value' => $val !== '',
            'preview' => ($isSecret && $val !== '') ? (substr($val, 0, min(4, strlen($val))) . '••••') : $val,
        ];
    }
    return [
        'id' => (string)($up['id'] ?? ''),
        'name' => (string)($up['name'] ?? 'Upstream MCP'),
        'transport' => $transport,
        'url' => (string)($up['url'] ?? ''),
        'command' => $cmdList,
        'command_preview' => !empty($cmdList) ? implode(' ', $cmdList) : '',
        'cwd' => (string)($up['cwd'] ?? ''),
        'community_folder' => (string)($up['community_folder'] ?? ''),
        'cache_server_id' => (string)($up['cache_server_id'] ?? ''),
        'prefix' => (string)($up['prefix'] ?? ''),
        'enabled' => !empty($up['enabled']),
        'expose_in_public' => !empty($up['expose_in_public']),
        'has_auth' => $auth !== '',
        'auth_preview' => $auth !== '' ? (substr($auth, 0, 10) . '••••') : '',
        'has_web_ui' => mcpFindServerWebUi($up) !== null,
        'env_items' => $envItems,
        'env_count' => count($envItems),
        'notes' => (string)($up['notes'] ?? ''),
        'server_info' => is_array($up['server_info'] ?? null) ? $up['server_info'] : null,
        'cached_tools' => is_array($up['cached_tools'] ?? null) ? $up['cached_tools'] : [],
        'last_checked' => $up['last_checked'] ?? null,
        'last_status' => (string)($up['last_status'] ?? 'unchecked'),
        'last_error' => $up['last_error'] ?? null,
        'last_latency_ms' => $up['last_latency_ms'] ?? null,
    ];
}

/**
 * Resolves all active proxy-native tools (zero bundled MCP servers) and
 * proxied upstream / installed stdio MCP tools.
 */
function mcpResolveEffectiveTools(array $proxyTools, array $state, string $mode): array
{
    $disabledTools = array_flip($state['disabled_tools'] ?? []);
    $allowedBuiltin = [];
    $allExposed = [];
    $reservedNames = [];

    foreach ($proxyTools as $tool) {
        $name = (string)$tool['name'];
        $reservedNames[$name] = true;
        $isPublic = !empty($tool['public']);

        if ($mode === 'public' && !$isPublic) {
            continue;
        }
        if (isset($disabledTools[$name])) {
            continue;
        }

        $allowedBuiltin[$name] = $tool;
        $allExposed[$name] = [
            'name' => $name,
            'description' => $tool['description'],
            'inputSchema' => $tool['inputSchema'],
        ];
    }

    $allowedUpstream = [];
    $upstreams = is_array($state['upstreams'] ?? null) ? $state['upstreams'] : [];

    foreach ($upstreams as $up) {
        if (empty($up['enabled'])) {
            continue;
        }
        if ($mode === 'public' && empty($up['expose_in_public'])) {
            continue;
        }
        $prefix = mcpSanitizePrefix((string)($up['prefix'] ?? ''));
        $upName = (string)($up['name'] ?? $up['url'] ?? 'Upstream');
        $upId = (string)($up['id'] ?? 'upstream');
        $cachedTools = is_array($up['cached_tools'] ?? null) ? $up['cached_tools'] : [];

        foreach ($cachedTools as $remoteTool) {
            if (!is_array($remoteTool) || empty($remoteTool['name'])) {
                continue;
            }
            $remoteName = (string)$remoteTool['name'];
            $exposedName = $prefix !== '' ? ($prefix . '__' . $remoteName) : $remoteName;

            if (isset($reservedNames[$exposedName]) || isset($allExposed[$exposedName])) {
                $exposedName = $upId . '__' . $remoteName;
            }
            $reservedNames[$exposedName] = true;

            if (isset($disabledTools[$exposedName])) {
                continue;
            }

            $rawDesc = (string)($remoteTool['description'] ?? '');
            $prefixedDesc = '[' . $upName . '] ' . ($rawDesc !== '' ? $rawDesc : ('Proxied tool ' . $remoteName));
            $schema = $remoteTool['inputSchema'] ?? ['type' => 'object', 'properties' => new stdClass()];
            if (is_array($schema) && array_key_exists('properties', $schema) && is_array($schema['properties']) && empty($schema['properties'])) {
                $schema['properties'] = new stdClass();
            }

            $allowedUpstream[$exposedName] = [
                'upstream' => $up,
                'remote_name' => $remoteName,
                'exposed_name' => $exposedName,
                'tool' => [
                    'name' => $exposedName,
                    'description' => $prefixedDesc,
                    'inputSchema' => $schema,
                ],
            ];
            $allExposed[$exposedName] = $allowedUpstream[$exposedName]['tool'];
        }
    }

    return [
        'allowed_builtin' => $allowedBuiltin,
        'allowed_upstream' => $allowedUpstream,
        'all_exposed' => $allExposed,
    ];
}
