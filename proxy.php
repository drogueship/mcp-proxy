<?php
/**
 * Standalone PHP MCP Proxy & Control Panel (Zero Bundled MCP Servers).
 *
 * Modes (via MCP_PROXY_MODE constant or MCP_PROXY_MODE / SANTA_MCP_MODE env var):
 *   - "local"  (default): Loopback-only, full dashboard management + upstream/installed server routing.
 *   - "public" (via public.php): Requires Bearer token (MCP_PROXY_TOKEN or SANTA_MCP_TOKEN),
 *              read-only dashboard, and exposes only public-safe proxy tools + upstreams explicitly
 *              marked "Expose in Public Mode".
 *
 * Run local:
 *   php -S 127.0.0.1:8080 proxy.php
 * Run public:
 *   MCP_PROXY_TOKEN="your-secret" php -S 0.0.0.0:8080 public.php
 */

declare(strict_types=1);

@ini_set('display_errors', '0');
@ini_set('html_errors', '0');
if (function_exists('set_time_limit')) {
    @set_time_limit(120);
}

$mode = defined('MCP_PROXY_MODE')
    ? (string)MCP_PROXY_MODE
    : strtolower((string)(getenv('MCP_PROXY_MODE') ?: getenv('SANTA_MCP_MODE') ?: 'local'));
if (!in_array($mode, ['local', 'public'], true)) {
    $mode = 'local';
}

// -------------------------------------------------------------
// Security Gate: Loopback check (local) or Bearer auth (public)
// -------------------------------------------------------------
if ($mode === 'local') {
    $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    if (PHP_SAPI !== 'cli' && !in_array($remoteAddr, ['127.0.0.1', '::1'], true)) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Local MCP proxy mode only accepts loopback connections (127.0.0.1 / ::1).']);
        exit;
    }
} else {
    $expectedToken = (string)(getenv('MCP_PROXY_TOKEN') ?: getenv('SANTA_MCP_TOKEN') ?: '');
    if ($expectedToken === '') {
        http_response_code(503);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Public MCP mode requires MCP_PROXY_TOKEN (or SANTA_MCP_TOKEN) to be configured.']);
        exit;
    }
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
    if (!preg_match('/^Bearer\s+(.+)$/i', $authHeader, $matches) || !hash_equals($expectedToken, trim($matches[1]))) {
        http_response_code(401);
        header('WWW-Authenticate: Bearer');
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'Unauthorized: valid Bearer token required.']);
        exit;
    }
}

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/state.php';
require_once __DIR__ . '/onboarding.php';
require_once __DIR__ . '/community.php';
require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/upstream_client.php';
require_once __DIR__ . '/dashboard.php';

$proxyHop = (int)($_SERVER['HTTP_X_SANTA_PROXY_HOP'] ?? 0);
if ($proxyHop >= 3) {
    http_response_code(508);
    echo json_encode([
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => ['code' => -32000, 'message' => 'Proxy loop detected (X-Santa-Proxy-Hop limit exceeded).'],
    ]);
    exit;
}

const MCP_PROXY_VERSION = '3.0.0';

function schemaObject(array $properties = [], array $required = []): array
{
    $schema = [
        'type' => 'object',
        'properties' => empty($properties) ? new stdClass() : $properties,
    ];
    if (!empty($required)) {
        $schema['required'] = $required;
    }
    return $schema;
}

// Proxy-native tools ONLY — ZERO bundled MCP servers.
$proxyTools = [
    [
        'name' => 'mcp_tour',
        'group' => 'proxy',
        'description' => 'Inspect proxy runtime readiness (PHP, Python, Git, Node), connected MCP cache catalogs, installed servers, and onboarding progress.',
        'inputSchema' => schemaObject([
            'action' => [
                'type' => 'string',
                'enum' => ['overview', 'check', 'complete', 'reset'],
                'description' => 'Tour action (default: overview).',
            ],
        ]),
        'public' => true,
    ],
];

$proxyState = mcpLoadState();
$effective = mcpResolveEffectiveTools($proxyTools, $proxyState, $mode);
$allowedBuiltin = $effective['allowed_builtin'];
$allowedUpstream = $effective['allowed_upstream'];
$allExposedTools = $effective['all_exposed'];

// -------------------------------------------------------------
// Optional Web Interface Password Auth
// -------------------------------------------------------------
function mcpStartWebSession(): void
{
    if (PHP_SAPI === 'cli' || session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    @session_cache_limiter('nocache');
    @session_name('mcp_proxy_auth');
    if (PHP_VERSION_ID >= 70300) {
        @session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
    set_error_handler(static function (int $code): bool {
        if ($code === 2) {
            @session_abort();
            if (function_exists('session_create_id')) {
                @session_id(session_create_id());
            }
            @session_start();
            return true;
        }
        return false;
    });
    @session_start();
    restore_error_handler();

    if (empty($_SESSION['mcp_csrf'])) {
        try {
            $_SESSION['mcp_csrf'] = bin2hex(random_bytes(32));
        } catch (Throwable $e) {
            $_SESSION['mcp_csrf'] = bin2hex(openssl_random_pseudo_bytes(32));
        }
    }
}

$mcpLoggedInUser = null;

function mcpCurrentLoggedInUser(array $state): ?string
{
    global $mcpLoggedInUser;
    $auth = mcpNormalizeWebAuth($state['web_auth'] ?? null);
    if (!$auth['enabled'] || empty($auth['users'])) {
        return null;
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        $u = isset($_SESSION['mcp_proxy_logged']) ? (string)$_SESSION['mcp_proxy_logged'] : '';
        if ($u !== '' && isset($auth['users'][$u])) {
            $mcpLoggedInUser = $u;
            return $u;
        }
    }
    if ($mcpLoggedInUser !== null && isset($auth['users'][$mcpLoggedInUser])) {
        return $mcpLoggedInUser;
    }
    return null;
}

function mcpCleanSelfPath(): string
{
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '/');
    $path = parse_url($uri, PHP_URL_PATH);
    return is_string($path) && $path !== '' ? $path : '/';
}

if ($mode === 'local' && PHP_SAPI !== 'cli') {
    $webAuthCfg = mcpNormalizeWebAuth($proxyState['web_auth'] ?? null);
    $reqMethod = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $reqUiApi = isset($_GET['ui_api']) ? trim((string)$_GET['ui_api']) : '';
    $reqServerUi = isset($_GET['server_ui']) ? trim((string)$_GET['server_ui']) : '';
    $isLoginPost = ($reqMethod === 'POST' && isset($_POST['mcp_usr'], $_POST['mcp_pwd'], $_POST['mcp_token']));
    $isLogoutReq = isset($_GET['logout']);
    $isSseGet = ($reqMethod === 'GET' && stripos((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'text/event-stream') !== false);
    $isWebReq = $isLogoutReq || $isLoginPost || $reqUiApi !== '' || $reqServerUi !== '' || ($reqMethod === 'GET' && !$isSseGet);

    if ($isLogoutReq) {
        mcpStartWebSession();
        unset($_SESSION['mcp_proxy_logged'], $_SESSION['mcp_csrf']);
        @session_write_close();
        header('Location: ' . mcpCleanSelfPath());
        exit;
    }

    if ($webAuthCfg['enabled'] && !empty($webAuthCfg['users']) && $isWebReq) {
        mcpStartWebSession();
        $loggedUser = mcpCurrentLoggedInUser($proxyState);

        if ($loggedUser === null) {
            $loginError = null;
            if ($isLoginPost) {
                sleep(1);
                $usr = trim((string)($_POST['mcp_usr'] ?? ''));
                $pwd = (string)($_POST['mcp_pwd'] ?? '');
                $tok = (string)($_POST['mcp_token'] ?? '');
                $expectedCsrf = (string)($_SESSION['mcp_csrf'] ?? '');
                $validToken = $expectedCsrf !== '' && hash_equals($expectedCsrf, $tok);
                $storedHash = isset($webAuthCfg['users'][$usr]['hash']) ? (string)$webAuthCfg['users'][$usr]['hash'] : '';

                if ($validToken && $storedHash !== '' && password_verify($pwd, $storedHash)) {
                    @session_regenerate_id(true);
                    $_SESSION['mcp_proxy_logged'] = $usr;
                    @session_write_close();
                    $redirectTarget = $reqServerUi !== ''
                        ? (mcpCleanSelfPath() . '?server_ui=' . rawurlencode($reqServerUi))
                        : mcpCleanSelfPath();
                    header('Location: ' . $redirectTarget);
                    exit;
                }
                $loginError = 'Login failed. Invalid username or password.';
            }

            $csrfForForm = (string)($_SESSION['mcp_csrf'] ?? '');
            @session_write_close();

            if ($reqUiApi !== '' || ($reqServerUi !== '' && $reqMethod !== 'GET')) {
                http_response_code(401);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => 'Authentication required. Please log in.']);
                exit;
            }

            renderMcpLoginPage($csrfForForm, $loginError, buildEndpointUrl());
            exit;
        }
        // Release PHP session file lock immediately so long-running installs never block other requests
        @session_write_close();
    }
}

function buildEndpointUrl(): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['SERVER_PORT'] ?? '') === '443');
    $scheme = $https ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? '127.0.0.1:8080';
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    $path = parse_url($uri, PHP_URL_PATH) ?: '/';
    return $scheme . '://' . $host . $path;
}

function buildDashboardStatePayload(array $proxyTools, array $state, string $mode): array
{
    $installRoot = mcpInstalledRoot();
    $disabledTools = array_flip($state['disabled_tools'] ?? []);
    $eff = mcpResolveEffectiveTools($proxyTools, $state, $mode);
    $listedTools = mcpResolveListedTools($eff, $state);
    $exposureMode = mcpNormalizeExposureMode($state['tool_exposure_mode'] ?? 'full');
    $pinnedCore = mcpNormalizePinnedTools($state['pinned_core_tools'] ?? null);
    $pinnedSet = array_flip($pinnedCore);

    $proxyToolsUi = [];
    foreach ($proxyTools as $t) {
        $name = (string)$t['name'];
        $proxyToolsUi[] = [
            'name' => $name,
            'description' => (string)$t['description'],
            'inputSchema' => $t['inputSchema'],
            'public' => !empty($t['public']),
            'enabled' => !isset($disabledTools[$name]),
            'effective_enabled' => isset($eff['allowed_builtin'][$name]),
            'pinned' => isset($pinnedSet[$name]),
        ];
    }

    $upstreamsUi = [];
    $enabledUpstreams = 0;
    foreach ($state['upstreams'] ?? [] as $up) {
        if (!empty($up['enabled'])) {
            $enabledUpstreams++;
        }
        $formatted = mcpFormatUpstreamForUi($up);
        $prefix = mcpSanitizePrefix((string)($up['prefix'] ?? ''));
        $enrichedTools = [];
        foreach ($formatted['cached_tools'] as $rt) {
            if (!is_array($rt) || empty($rt['name'])) {
                continue;
            }
            $rName = (string)$rt['name'];
            $exposed = $prefix !== '' ? ($prefix . '__' . $rName) : $rName;
            $rt['exposed_name'] = $exposed;
            $rt['enabled'] = !isset($disabledTools[$exposed]);
            $rt['pinned'] = isset($pinnedSet[$exposed]);
            $enrichedTools[] = $rt;
        }
        $formatted['cached_tools'] = $enrichedTools;
        $upstreamsUi[] = $formatted;
    }

    $catalogData = mcpLoadAllCatalogs($state, $installRoot);
    $communityUi = mcpListCommunityMcps($state, $installRoot);

    return [
        'mode' => $mode,
        'version' => MCP_PROXY_VERSION,
        'bundled_servers' => 0,
        'php_version' => PHP_VERSION,
        'os_family' => PHP_OS_FAMILY,
        'platform' => mcpCurrentPlatform(),
        'is_windows' => PHP_OS_FAMILY === 'Windows',
        'can_shutdown' => ($mode === 'local' && PHP_SAPI === 'cli-server'),
        'endpoint_url' => buildEndpointUrl(),
        'install_dir' => $installRoot,
        'state_file' => mcpStatePath(),
        'updated_at' => $state['updated_at'] ?? gmdate('c'),
        'tool_exposure_mode' => $exposureMode,
        'pinned_core_tools' => $pinnedCore,
        'disabled_tools' => array_values($state['disabled_tools'] ?? []),
        'proxy_tools' => $proxyToolsUi,
        'upstreams' => $upstreamsUi,
        'catalog_sources' => $catalogData['sources'],
        'catalog_servers' => $catalogData['servers'],
        'community_mcps' => $communityUi,
        'blocklist' => array_values($state['blocklist'] ?? []),
        'onboarding' => mcpNormalizeOnboarding($state['onboarding'] ?? null),
        'web_auth' => mcpFormatWebAuthForUi($state, mcpCurrentLoggedInUser($state)),
        'summary' => [
            'listed_total' => count($listedTools),
            'exposed_total' => count($eff['all_exposed']),
            'proxy_tools_enabled' => count($eff['allowed_builtin']),
            'upstreams_total' => count($upstreamsUi),
            'upstreams_enabled' => $enabledUpstreams,
            'upstream_tools_enabled' => count($eff['allowed_upstream']),
            'catalog_sources_total' => count($catalogData['sources']),
            'catalog_servers_total' => count($catalogData['servers']),
            'catalog_installed_total' => count(array_filter($catalogData['servers'], static fn(array $s): bool => !empty($s['installed']))),
            'community_total' => count($communityUi),
        ],
    ];
}

// -------------------------------------------------------------
// Generic Installed Server Web UI Hook (?server_ui=<upstream_id>)
// -------------------------------------------------------------
$serverUiId = isset($_GET['server_ui']) ? trim((string)$_GET['server_ui']) : '';
if ($serverUiId !== '') {
    if ($mode !== 'local') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Installed server web UIs are only available in local mode.']);
        exit;
    }
    $uiMethod = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($uiMethod !== 'GET' && (($_SERVER['HTTP_X_SANTA_DASHBOARD'] ?? '') !== '1')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Missing dashboard CSRF header.']);
        exit;
    }
    $matchedUp = null;
    foreach ($proxyState['upstreams'] ?? [] as $u) {
        if (($u['id'] ?? '') === $serverUiId) {
            $matchedUp = $u;
            break;
        }
    }
    $uiFile = is_array($matchedUp) ? mcpFindServerWebUi($matchedUp) : null;
    if ($matchedUp === null || $uiFile === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Installed server web UI not found.']);
        exit;
    }
    if (strtolower(pathinfo($uiFile, PATHINFO_EXTENSION)) === 'html') {
        header('Content-Type: text/html; charset=utf-8');
        readfile($uiFile);
        exit;
    }
    $mcpServerUiContext = [
        'upstream' => $matchedUp,
        'proxy_hop' => $proxyHop,
        'method' => $uiMethod,
        'ui_url' => './?server_ui=' . rawurlencode($serverUiId),
    ];
    require $uiFile;
    exit;
}

// -------------------------------------------------------------
// Dashboard REST API (?ui_api=...)
// -------------------------------------------------------------
$uiAction = isset($_GET['ui_api']) ? trim((string)$_GET['ui_api']) : '';
if ($uiAction !== '') {
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    if ($uiAction === 'state') {
        echo json_encode([
            'ok' => true,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'first_run_check') {
        $envProbe = mcpProbeEnvironment(__DIR__);
        $tourPayload = mcpBuildTourPayload($envProbe, $proxyState, buildEndpointUrl(), $mode);
        echo json_encode(['ok' => true, 'tour' => $tourPayload], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'get_stdio_env_hints') {
        if ($mode !== 'local') {
            http_response_code(403);
            echo json_encode(['ok' => false, 'error' => 'Only available in local mode.']);
            exit;
        }
        $id = trim((string)($_GET['id'] ?? ''));
        $matchedUp = null;
        foreach ($proxyState['upstreams'] ?? [] as $u) {
            if (($u['id'] ?? '') === $id && ($u['transport'] ?? 'http') === 'stdio') {
                $matchedUp = $u;
                break;
            }
        }
        if ($matchedUp === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Stdio server not found.']);
            exit;
        }
        $hints = mcpDetectEnvVarHints((string)($matchedUp['cwd'] ?? ''));
        echo json_encode(['ok' => true, 'hints' => $hints], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($mode !== 'local') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Configuration changes are only allowed in local mode (proxy.php).']);
        exit;
    }
    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'error' => 'POST required for state mutations.']);
        exit;
    }
    if (($_SERVER['HTTP_X_SANTA_DASHBOARD'] ?? '') !== '1') {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Missing dashboard CSRF header.']);
        exit;
    }

    $body = json_decode((string)file_get_contents('php://input'), true);
    if (!is_array($body)) {
        $body = [];
    }

    $installRoot = mcpInstalledRoot();

    $refreshStdioEntry = static function (array $entry) use (&$proxyState, $installRoot): array {
        if (($entry['transport'] ?? 'http') !== 'stdio') {
            return $entry;
        }
        $cwd = (string)($entry['cwd'] ?? '');
        if ($cwd === '' || !is_dir($cwd)) {
            $folder = '';
            if (!empty($entry['cache_server_id'])) {
                $folder = mcpSanitizeRepoFolder((string)$entry['cache_server_id']);
            } elseif (!empty($entry['community_folder'])) {
                $folder = mcpSanitizeRepoFolder((string)$entry['community_folder']);
            }
            if ($folder !== '') {
                $cwd = $installRoot . DIRECTORY_SEPARATOR . $folder;
            }
        }
        if ($cwd === '' || !is_dir($cwd)) {
            return $entry;
        }
        $preferredEntrypoint = '';
        $extraEnv = [];
        if (!empty($entry['cache_server_id'])) {
            foreach ($proxyState['installed_cache_mcps'] ?? [] as $item) {
                if (($item['id'] ?? '') === $entry['cache_server_id']) {
                    $preferredEntrypoint = (string)($item['entrypoint'] ?? '');
                    $extraEnv = is_array($item['env'] ?? null) ? $item['env'] : [];
                    break;
                }
            }
        }
        $launch = mcpDetectStdioLaunch($cwd, $preferredEntrypoint, $extraEnv);
        if (!empty($launch['supported']) && !empty($launch['command'])) {
            $entry['command'] = $launch['command'];
            $entry['cwd'] = $launch['cwd'];
            $entry['env'] = mcpMergeStdioEnv($launch['env'], is_array($entry['env'] ?? null) ? $entry['env'] : []);
            $srcLabel = !empty($entry['cache_server_id'])
                ? 'Installed from MCP Cache'
                : ('Custom ' . strtoupper((string)$launch['runtime']) . ' MCP');
            $entry['notes'] = $srcLabel . ' (' . $launch['command_preview'] . ')';
        }
        return $entry;
    };

    $probeWithAutoVenv = static function (array &$entry, int $timeout = 20) use ($proxyHop, $refreshStdioEntry): array {
        $entry = $refreshStdioEntry($entry);
        $probe = mcpProbeUpstream($entry, $timeout, $proxyHop);
        if (
            empty($probe['ok'])
            && ($entry['transport'] ?? 'http') === 'stdio'
            && !empty($entry['cwd'])
            && is_dir((string)$entry['cwd'])
            && preg_match('/ModuleNotFoundError|No module named/i', (string)($probe['error'] ?? '')) === 1
        ) {
            if (function_exists('set_time_limit')) {
                @set_time_limit(300);
            }
            $setup = mcpSetupInstalledRepo((string)$entry['cwd']);
            if (!empty($setup['ok'])) {
                $entry = $refreshStdioEntry($entry);
                $probe = mcpProbeUpstream($entry, $timeout, $proxyHop);
            } else {
                $probe['error'] = ($probe['error'] ?? 'Missing Python dependency')
                    . "\nAuto .venv setup failed (" . ($setup['step'] ?? 'setup') . '): ' . ($setup['output'] ?? 'unknown error');
            }
        }
        $entry['last_checked'] = gmdate('c');
        $entry['last_latency_ms'] = $probe['latency_ms'] ?? null;
        if (!empty($probe['ok'])) {
            $entry['last_status'] = 'online';
            $entry['last_error'] = null;
            $entry['server_info'] = $probe['server_info'];
            $entry['cached_tools'] = $probe['tools'];
        } else {
            $entry['last_status'] = 'error';
            $entry['last_error'] = $probe['error'];
        }
        return $probe;
    };

    // --- Exposure Mode & Tool Toggles ---
    if ($uiAction === 'set_exposure_mode') {
        $proxyState['tool_exposure_mode'] = mcpNormalizeExposureMode($body['mode'] ?? 'full');
        mcpSaveState($proxyState);
        echo json_encode(['ok' => true, 'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode)], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'toggle_pin_tool') {
        $toolName = trim((string)($body['tool'] ?? ''));
        $resetDefault = !empty($body['reset_default']);
        if ($resetDefault) {
            $proxyState['pinned_core_tools'] = mcpDefaultPinnedCoreTools();
        } else {
            if ($toolName === '') {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Tool name is required.']);
                exit;
            }
            $pinned = mcpNormalizePinnedTools($proxyState['pinned_core_tools'] ?? null);
            $pinned = array_values(array_filter($pinned, static fn(string $t): bool => $t !== $toolName));
            if (!empty($body['pinned'])) {
                $pinned[] = $toolName;
            }
            $proxyState['pinned_core_tools'] = $pinned;
        }
        mcpSaveState($proxyState);
        echo json_encode(['ok' => true, 'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode)], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'toggle_tool') {
        $toolName = trim((string)($body['tool'] ?? ''));
        $enabled = !empty($body['enabled']);
        if ($toolName === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Tool name is required.']);
            exit;
        }
        $disabled = array_values(array_filter($proxyState['disabled_tools'], static fn(string $t): bool => $t !== $toolName));
        if (!$enabled) {
            $disabled[] = $toolName;
        }
        $proxyState['disabled_tools'] = $disabled;
        mcpSaveState($proxyState);
        echo json_encode(['ok' => true, 'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode)], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // --- MCP Cache Catalog Actions ---
    if ($uiAction === 'add_cache_source') {
        $name = trim((string)($body['name'] ?? ''));
        $location = trim((string)($body['location'] ?? ''));
        $branch = trim((string)($body['branch'] ?? 'main')) ?: 'main';
        if ($location === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Cache repo URL or local directory path is required.']);
            exit;
        }
        $normLoc = rtrim(strtolower(preg_replace('/\.git$/i', '', $location) ?? $location), '/\\');
        foreach ($proxyState['cache_sources'] ?? [] as $existingSrc) {
            $exLoc = trim((string)($existingSrc['location'] ?? ''));
            $exNorm = rtrim(strtolower(preg_replace('/\.git$/i', '', $exLoc) ?? $exLoc), '/\\');
            if ($exNorm === $normLoc) {
                http_response_code(409);
                echo json_encode(['ok' => false, 'error' => 'That MCP cache source is already connected.']);
                exit;
            }
        }
        $entry = [
            'id' => mcpGenerateUpstreamId('cache_'),
            'name' => $name !== '' ? $name : basename(rtrim($location, '/\\')),
            'location' => $location,
            'branch' => $branch,
            'added_at' => gmdate('c'),
        ];
        $check = mcpLoadCatalogFromSource($entry);
        if (empty($check['ok'])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $check['error'] ?? 'Could not load catalog.json from that source.']);
            exit;
        }
        if ($name === '' && !empty($check['name'])) {
            $entry['name'] = (string)$check['name'];
        }
        $proxyState['cache_sources'][] = $entry;
        mcpSaveState($proxyState);
        echo json_encode([
            'ok' => true,
            'discovered' => count($check['servers']),
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'delete_cache_source') {
        $id = trim((string)($body['id'] ?? ''));
        $proxyState['cache_sources'] = array_values(array_filter(
            $proxyState['cache_sources'] ?? [],
            static fn(array $s): bool => ($s['id'] ?? '') !== $id
        ));
        mcpSaveState($proxyState);
        echo json_encode(['ok' => true, 'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode)], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'install_cache_server') {
        $serverId = trim((string)($body['id'] ?? ''));
        $sourceId = trim((string)($body['source_id'] ?? ''));
        $autoSetup = !empty($body['auto_setup']);
        $autoLoad = !empty($body['auto_load']);

        $catalogData = mcpLoadAllCatalogs($proxyState, $installRoot);
        $matched = null;
        foreach ($catalogData['servers'] as $srv) {
            if (($srv['id'] ?? '') === $serverId && ($sourceId === '' || ($srv['source_id'] ?? '') === $sourceId)) {
                $matched = $srv;
                break;
            }
        }
        if ($matched === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => "Catalog server '{$serverId}' not found."]);
            exit;
        }

        $platCheck = mcpCheckServerPlatform($matched);
        if (!$platCheck['supported']) {
            http_response_code(400);
            echo json_encode([
                'ok' => false,
                'unsupported_platform' => true,
                'error' => (string)$platCheck['reason'],
            ], JSON_UNESCAPED_SLASHES);
            exit;
        }

        $inst = mcpInstallServerFromCatalog($matched, $installRoot);
        if (empty($inst['ok'])) {
            http_response_code(!empty($inst['unsupported_platform']) ? 400 : 500);
            echo json_encode([
                'ok' => false,
                'unsupported_platform' => !empty($inst['unsupported_platform']),
                'error' => $inst['error'] ?? 'Install failed.',
            ], JSON_UNESCAPED_SLASHES);
            exit;
        }

        $setupRes = null;
        if ($autoSetup) {
            if (function_exists('set_time_limit')) {
                @set_time_limit(300);
            }
            $setupRes = mcpSetupInstalledRepo($inst['path']);
        }

        $record = [
            'id' => $serverId,
            'folder' => $inst['folder'],
            'source_id' => (string)($matched['source_id'] ?? ''),
            'entrypoint' => (string)($matched['entrypoint'] ?? ''),
            'default_prefix' => (string)($matched['default_prefix'] ?? $serverId),
            'env' => is_array($matched['env'] ?? null) ? $matched['env'] : [],
            'name' => (string)($matched['name'] ?? $serverId),
            'version' => (string)($matched['version'] ?? ''),
            'installed_at' => gmdate('c'),
        ];

        $replaced = false;
        foreach ($proxyState['installed_cache_mcps'] as $idx => $existing) {
            if (($existing['id'] ?? '') === $serverId) {
                $proxyState['installed_cache_mcps'][$idx] = $record;
                $replaced = true;
                break;
            }
        }
        if (!$replaced) {
            $proxyState['installed_cache_mcps'][] = $record;
        }

        $probeRes = null;
        if ($autoLoad) {
            $launch = mcpDetectStdioLaunch($inst['path'], $record['entrypoint'], $record['env']);
            if (!empty($launch['supported']) && !empty($launch['command'])) {
                $existingIdx = null;
                foreach ($proxyState['upstreams'] as $idx => $u) {
                    if (($u['cache_server_id'] ?? '') === $serverId) {
                        $existingIdx = $idx;
                        break;
                    }
                }
                $prefix = mcpSanitizePrefix($record['default_prefix']);
                $upEntry = $existingIdx !== null ? $proxyState['upstreams'][$existingIdx] : [
                    'id' => mcpGenerateUpstreamId(),
                    'name' => $record['name'],
                    'prefix' => $prefix,
                    'auth_header' => '',
                    'expose_in_public' => false,
                    'server_info' => null,
                    'cached_tools' => [],
                ];
                $upEntry['transport'] = 'stdio';
                $upEntry['url'] = 'stdio://' . $inst['folder'];
                $upEntry['command'] = $launch['command'];
                $upEntry['cwd'] = $launch['cwd'];
                $upEntry['env'] = mcpMergeStdioEnv($launch['env'], is_array($upEntry['env'] ?? null) ? $upEntry['env'] : []);
                $upEntry['cache_server_id'] = $serverId;
                $upEntry['notes'] = 'Installed from MCP Cache (' . $launch['command_preview'] . ')';
                $upEntry['enabled'] = true;

                $probeRes = $probeWithAutoVenv($upEntry, 20);

                if ($existingIdx !== null) {
                    $proxyState['upstreams'][$existingIdx] = $upEntry;
                } else {
                    $proxyState['upstreams'][] = $upEntry;
                }
            }
        }

        mcpSaveState($proxyState);
        echo json_encode([
            'ok' => true,
            'install' => $inst,
            'setup' => $setupRes,
            'probe' => $probeRes,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'setup_cache_server') {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $serverId = trim((string)($body['id'] ?? ''));
        $folder = mcpSanitizeRepoFolder($serverId);
        $targetDir = $installRoot . DIRECTORY_SEPARATOR . $folder;
        if (!is_dir($targetDir)) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => "Installed server '{$serverId}' not found."]);
            exit;
        }
        $setup = mcpSetupInstalledRepo($targetDir);
        $probe = null;
        if (!empty($setup['ok'])) {
            foreach ($proxyState['upstreams'] as $idx => $u) {
                if (($u['cache_server_id'] ?? '') === $serverId) {
                    $entry = $refreshStdioEntry($u);
                    if (!empty($entry['enabled'])) {
                        $probe = mcpProbeUpstream($entry, 20, $proxyHop);
                        $entry['last_checked'] = gmdate('c');
                        $entry['last_latency_ms'] = $probe['latency_ms'] ?? null;
                        if (!empty($probe['ok'])) {
                            $entry['last_status'] = 'online';
                            $entry['last_error'] = null;
                            $entry['server_info'] = $probe['server_info'];
                            $entry['cached_tools'] = $probe['tools'];
                        } else {
                            $entry['last_status'] = 'error';
                            $entry['last_error'] = $probe['error'];
                        }
                    }
                    $proxyState['upstreams'][$idx] = $entry;
                    mcpSaveState($proxyState);
                    break;
                }
            }
        }
        echo json_encode([
            'ok' => !empty($setup['ok']),
            'error' => !empty($setup['ok']) ? null : ($setup['output'] ?? 'Setup failed'),
            'setup' => $setup,
            'probe' => $probe,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'load_cache_server') {
        $serverId = trim((string)($body['id'] ?? ''));
        $enabled = !empty($body['enabled']);
        $folder = mcpSanitizeRepoFolder($serverId);
        $targetDir = $installRoot . DIRECTORY_SEPARATOR . $folder;

        $existingIdx = null;
        foreach ($proxyState['upstreams'] as $idx => $u) {
            if (($u['cache_server_id'] ?? '') === $serverId) {
                $existingIdx = $idx;
                break;
            }
        }

        if (!$enabled) {
            if ($existingIdx !== null) {
                $proxyState['upstreams'][$existingIdx]['enabled'] = false;
                mcpSaveState($proxyState);
            }
            echo json_encode([
                'ok' => true,
                'loaded' => false,
                'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
            ], JSON_UNESCAPED_SLASHES);
            exit;
        }

        if (!is_dir($targetDir)) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => "Server '{$serverId}' is not installed yet."]);
            exit;
        }

        $meta = [];
        foreach ($proxyState['installed_cache_mcps'] ?? [] as $item) {
            if (($item['id'] ?? '') === $serverId) {
                $meta = $item;
                break;
            }
        }
        $launch = mcpDetectStdioLaunch(
            $targetDir,
            (string)($meta['entrypoint'] ?? ''),
            is_array($meta['env'] ?? null) ? $meta['env'] : []
        );
        if (empty($launch['supported']) || empty($launch['command'])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $launch['setup_hint'] ?: 'Could not detect stdio launch command.']);
            exit;
        }

        $prefix = mcpSanitizePrefix((string)($meta['default_prefix'] ?? $serverId));
        $entry = $existingIdx !== null ? $proxyState['upstreams'][$existingIdx] : [
            'id' => mcpGenerateUpstreamId(),
            'name' => (string)($meta['name'] ?? $serverId),
            'prefix' => $prefix,
            'auth_header' => '',
            'expose_in_public' => false,
            'server_info' => null,
            'cached_tools' => [],
        ];
        $entry['transport'] = 'stdio';
        $entry['url'] = 'stdio://' . $folder;
        $entry['command'] = $launch['command'];
        $entry['cwd'] = $launch['cwd'];
        $entry['env'] = mcpMergeStdioEnv($launch['env'], is_array($entry['env'] ?? null) ? $entry['env'] : []);
        $entry['cache_server_id'] = $serverId;
        $entry['notes'] = 'Installed from MCP Cache (' . $launch['command_preview'] . ')';
        $entry['enabled'] = true;

        $probe = $probeWithAutoVenv($entry, 20);

        if ($existingIdx !== null) {
            $proxyState['upstreams'][$existingIdx] = $entry;
        } else {
            $proxyState['upstreams'][] = $entry;
        }

        mcpSaveState($proxyState);
        echo json_encode([
            'ok' => true,
            'loaded' => true,
            'probe' => $probe,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'uninstall_cache_server') {
        $serverId = trim((string)($body['id'] ?? ''));
        $folder = mcpSanitizeRepoFolder($serverId);
        $targetDir = $installRoot . DIRECTORY_SEPARATOR . $folder;

        $proxyState['upstreams'] = array_values(array_filter(
            $proxyState['upstreams'],
            static fn(array $u): bool => ($u['cache_server_id'] ?? '') !== $serverId
        ));
        $proxyState['installed_cache_mcps'] = array_values(array_filter(
            $proxyState['installed_cache_mcps'],
            static fn(array $m): bool => ($m['id'] ?? '') !== $serverId
        ));

        $deleted = false;
        $delErr = null;
        if (is_dir($targetDir)) {
            $del = mcpSafeDeleteDirectory($targetDir, $installRoot);
            $deleted = !empty($del['ok']);
            $delErr = $del['error'] ?? null;
        }
        mcpSaveState($proxyState);
        echo json_encode([
            'ok' => true,
            'files_deleted' => $deleted,
            'delete_error' => $delErr,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // --- Upstream HTTP/SSE Actions ---
    if ($uiAction === 'toggle_upstream') {
        $id = trim((string)($body['id'] ?? ''));
        $enabled = !empty($body['enabled']);
        $found = false;
        foreach ($proxyState['upstreams'] as &$up) {
            if (($up['id'] ?? '') === $id) {
                $up['enabled'] = $enabled;
                $found = true;
                break;
            }
        }
        unset($up);
        if (!$found) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Upstream server not found.']);
            exit;
        }
        mcpSaveState($proxyState);
        echo json_encode(['ok' => true, 'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode)], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'save_upstream') {
        $editId = trim((string)($body['id'] ?? ''));
        $name = trim((string)($body['name'] ?? ''));
        $url = trim((string)($body['url'] ?? ''));
        $prefix = mcpSanitizePrefix((string)($body['prefix'] ?? ''));
        $authHeader = trim((string)($body['auth_header'] ?? ''));
        $notes = trim((string)($body['notes'] ?? ''));
        $enabled = array_key_exists('enabled', $body) ? !empty($body['enabled']) : true;
        $exposeInPublic = !empty($body['expose_in_public']);

        if ($name === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Display name is required.']);
            exit;
        }
        $val = mcpValidateUpstreamUrl($url, (string)($_SERVER['HTTP_HOST'] ?? ''));
        if (!$val['ok']) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $val['error']]);
            exit;
        }

        $targetIdx = null;
        if ($editId !== '') {
            foreach ($proxyState['upstreams'] as $idx => $u) {
                if (($u['id'] ?? '') === $editId) {
                    $targetIdx = $idx;
                    break;
                }
            }
        }

        if ($targetIdx !== null) {
            $existing = $proxyState['upstreams'][$targetIdx];
            $entry = array_merge($existing, [
                'name' => $name,
                'url' => $val['url'],
                'prefix' => $prefix,
                'notes' => $notes,
                'enabled' => $enabled,
                'expose_in_public' => $exposeInPublic,
            ]);
            if ($authHeader !== '') {
                $entry['auth_header'] = $authHeader;
            }
        } else {
            $entry = [
                'id' => mcpGenerateUpstreamId(),
                'transport' => 'http',
                'name' => $name,
                'url' => $val['url'],
                'prefix' => $prefix,
                'auth_header' => $authHeader,
                'notes' => $notes,
                'enabled' => $enabled,
                'expose_in_public' => $exposeInPublic,
                'server_info' => null,
                'cached_tools' => [],
                'last_checked' => null,
                'last_status' => 'unchecked',
                'last_error' => null,
                'last_latency_ms' => null,
            ];
        }

        $probe = mcpProbeUpstream($entry, 8, $proxyHop);
        $entry['last_checked'] = gmdate('c');
        $entry['last_latency_ms'] = $probe['latency_ms'] ?? null;
        if ($probe['ok']) {
            $entry['last_status'] = 'online';
            $entry['last_error'] = null;
            $entry['server_info'] = $probe['server_info'];
            $entry['cached_tools'] = $probe['tools'];
        } else {
            $entry['last_status'] = 'error';
            $entry['last_error'] = $probe['error'];
        }

        if ($targetIdx !== null) {
            $proxyState['upstreams'][$targetIdx] = $entry;
        } else {
            $proxyState['upstreams'][] = $entry;
        }

        mcpSaveState($proxyState);
        echo json_encode([
            'ok' => true,
            'probe' => $probe,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'save_stdio_config') {
        $id = trim((string)($body['id'] ?? ''));
        $targetIdx = null;
        foreach ($proxyState['upstreams'] as $idx => $u) {
            if (($u['id'] ?? '') === $id && ($u['transport'] ?? 'http') === 'stdio') {
                $targetIdx = $idx;
                break;
            }
        }
        if ($targetIdx === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Stdio server not found.']);
            exit;
        }

        $entry = $proxyState['upstreams'][$targetIdx];
        $name = trim((string)($body['name'] ?? ''));
        if ($name !== '') {
            $entry['name'] = $name;
        }
        if (array_key_exists('prefix', $body)) {
            $entry['prefix'] = mcpSanitizePrefix((string)$body['prefix']);
        }
        if (array_key_exists('expose_in_public', $body)) {
            $entry['expose_in_public'] = !empty($body['expose_in_public']);
        }
        if (array_key_exists('notes', $body)) {
            $entry['notes'] = trim((string)$body['notes']);
        }

        $oldEnv = is_array($entry['env'] ?? null) ? $entry['env'] : [];
        $newEnv = [];
        if (isset($oldEnv['PYTHONPATH'])) {
            $newEnv['PYTHONPATH'] = (string)$oldEnv['PYTHONPATH'];
        }

        $rawItems = is_array($body['env_items'] ?? null) ? $body['env_items'] : [];
        foreach ($rawItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $k = trim((string)($item['key'] ?? ''));
            if ($k === '') {
                continue;
            }
            if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $k)) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => "Invalid environment variable name '{$k}'. Use letters, digits, and underscores."]);
                exit;
            }
            $val = (string)($item['value'] ?? '');
            $keepExisting = !empty($item['keep_existing']);
            if ($keepExisting && $val === '' && array_key_exists($k, $oldEnv)) {
                $newEnv[$k] = (string)$oldEnv[$k];
            } else {
                $newEnv[$k] = $val;
            }
        }
        $entry['env'] = $newEnv;

        $probe = null;
        $resync = !array_key_exists('resync', $body) || !empty($body['resync']);
        if ($resync && !empty($entry['enabled'])) {
            $probe = $probeWithAutoVenv($entry, 20);
        }

        $proxyState['upstreams'][$targetIdx] = $entry;
        mcpSaveState($proxyState);
        echo json_encode([
            'ok' => true,
            'probe' => $probe,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'sync_upstream') {
        $id = trim((string)($body['id'] ?? ''));
        $targetIdx = null;
        foreach ($proxyState['upstreams'] as $idx => $u) {
            if (($u['id'] ?? '') === $id) {
                $targetIdx = $idx;
                break;
            }
        }
        if ($targetIdx === null) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Upstream server not found.']);
            exit;
        }
        $entry = $proxyState['upstreams'][$targetIdx];
        $probe = $probeWithAutoVenv($entry, 15);
        $proxyState['upstreams'][$targetIdx] = $entry;
        mcpSaveState($proxyState);
        echo json_encode([
            'ok' => true,
            'probe' => $probe,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'sync_all_upstreams') {
        $synced = 0;
        foreach ($proxyState['upstreams'] as $idx => $entry) {
            $probeWithAutoVenv($entry, 15);
            $proxyState['upstreams'][$idx] = $entry;
            $synced++;
        }
        mcpSaveState($proxyState);
        echo json_encode([
            'ok' => true,
            'synced' => $synced,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'delete_upstream') {
        $id = trim((string)($body['id'] ?? ''));
        $before = count($proxyState['upstreams']);
        $proxyState['upstreams'] = array_values(array_filter(
            $proxyState['upstreams'],
            static fn(array $u): bool => ($u['id'] ?? '') !== $id
        ));
        if (count($proxyState['upstreams']) === $before) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'Upstream server not found.']);
            exit;
        }
        mcpSaveState($proxyState);
        echo json_encode(['ok' => true, 'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode)], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // --- Custom Git MCP Actions ---
    if ($uiAction === 'add_community_mcp') {
        $gitUrl = trim((string)($body['git_url'] ?? ''));
        $customFolder = trim((string)($body['folder'] ?? ''));
        $notes = trim((string)($body['notes'] ?? ''));
        $cloneNow = array_key_exists('clone_now', $body) ? !empty($body['clone_now']) : true;

        $val = mcpValidateGitUrl($gitUrl);
        if (!$val['ok']) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $val['error']]);
            exit;
        }
        $folder = $customFolder !== '' ? mcpSanitizeRepoFolder($customFolder) : mcpDeriveFolderFromGitUrl($val['url']);
        if ($folder === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Could not determine a valid folder name from that Git URL.']);
            exit;
        }

        $destPath = $installRoot . DIRECTORY_SEPARATOR . $folder;
        $gitResult = ['ok' => true, 'output' => 'Adopted existing directory.'];

        if ($cloneNow && !is_dir($destPath)) {
            $gitResult = mcpRunGitCommand(['clone', '--depth', '1', $val['url'], $destPath], $installRoot);
            if (!$gitResult['ok']) {
                http_response_code(500);
                echo json_encode(['ok' => false, 'error' => 'git clone failed: ' . $gitResult['output']]);
                exit;
            }
        }

        $meta = is_dir($destPath) ? mcpDetectRepoMeta($destPath) : ['stack' => 'Registered (not cloned)', 'description' => '', 'version' => ''];
        $entry = [
            'folder' => $folder,
            'git_url' => $val['url'],
            'notes' => $notes !== '' ? $notes : $meta['description'],
            'stack' => $meta['stack'],
            'added_at' => gmdate('c'),
        ];

        $replaced = false;
        foreach ($proxyState['community_mcps'] as $idx => $existing) {
            if (($existing['folder'] ?? '') === $folder) {
                $proxyState['community_mcps'][$idx] = $entry;
                $replaced = true;
                break;
            }
        }
        if (!$replaced) {
            $proxyState['community_mcps'][] = $entry;
        }

        mcpSaveState($proxyState);
        echo json_encode([
            'ok' => true,
            'git' => $gitResult,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'setup_community_mcp') {
        if (function_exists('set_time_limit')) {
            @set_time_limit(300);
        }
        $folder = mcpSanitizeRepoFolder((string)($body['folder'] ?? ''));
        $targetDir = $installRoot . DIRECTORY_SEPARATOR . $folder;
        if ($folder === '' || !is_dir($targetDir)) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => "Folder '{$folder}' does not exist in installed_mcps/."]);
            exit;
        }
        $setup = mcpSetupInstalledRepo($targetDir);
        $probe = null;
        if (!empty($setup['ok'])) {
            foreach ($proxyState['upstreams'] as $idx => $u) {
                if (($u['community_folder'] ?? '') === $folder) {
                    $entry = $refreshStdioEntry($u);
                    if (!empty($entry['enabled'])) {
                        $probe = mcpProbeUpstream($entry, 20, $proxyHop);
                        $entry['last_checked'] = gmdate('c');
                        $entry['last_latency_ms'] = $probe['latency_ms'] ?? null;
                        if (!empty($probe['ok'])) {
                            $entry['last_status'] = 'online';
                            $entry['last_error'] = null;
                            $entry['server_info'] = $probe['server_info'];
                            $entry['cached_tools'] = $probe['tools'];
                        } else {
                            $entry['last_status'] = 'error';
                            $entry['last_error'] = $probe['error'];
                        }
                    }
                    $proxyState['upstreams'][$idx] = $entry;
                    mcpSaveState($proxyState);
                    break;
                }
            }
        }
        echo json_encode([
            'ok' => !empty($setup['ok']),
            'error' => !empty($setup['ok']) ? null : ($setup['output'] ?? 'Setup failed'),
            'setup' => $setup,
            'probe' => $probe,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'pull_community_mcp') {
        $folder = mcpSanitizeRepoFolder((string)($body['folder'] ?? ''));
        $targetDir = $installRoot . DIRECTORY_SEPARATOR . $folder;
        if ($folder === '' || !is_dir($targetDir . DIRECTORY_SEPARATOR . '.git')) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => "'{$folder}' is not a git repository."]);
            exit;
        }
        $gitResult = mcpRunGitCommand(['pull', '--ff-only'], $targetDir);
        echo json_encode([
            'ok' => $gitResult['ok'],
            'error' => $gitResult['ok'] ? null : $gitResult['output'],
            'git' => $gitResult,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'load_community_mcp') {
        $folder = mcpSanitizeRepoFolder((string)($body['folder'] ?? ''));
        $enabled = !empty($body['enabled']);
        $targetDir = $installRoot . DIRECTORY_SEPARATOR . $folder;
        if ($folder === '' || !is_dir($targetDir)) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => "Folder '{$folder}' does not exist."]);
            exit;
        }

        $existingIdx = null;
        foreach ($proxyState['upstreams'] as $idx => $u) {
            if (($u['community_folder'] ?? '') === $folder) {
                $existingIdx = $idx;
                break;
            }
        }

        if (!$enabled) {
            if ($existingIdx !== null) {
                $proxyState['upstreams'][$existingIdx]['enabled'] = false;
                mcpSaveState($proxyState);
            }
            echo json_encode(['ok' => true, 'loaded' => false, 'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode)], JSON_UNESCAPED_SLASHES);
            exit;
        }

        $launch = mcpDetectStdioLaunch($targetDir);
        if (empty($launch['supported']) || empty($launch['command'])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => $launch['setup_hint'] ?: "No Node.js or Python stdio entrypoint detected in '{$folder}'."]);
            exit;
        }

        $prefix = mcpSanitizePrefix(str_replace('-', '_', $folder));
        $entry = $existingIdx !== null ? $proxyState['upstreams'][$existingIdx] : [
            'id' => mcpGenerateUpstreamId(),
            'name' => $folder . ' (stdio)',
            'prefix' => $prefix,
            'auth_header' => '',
            'expose_in_public' => false,
            'server_info' => null,
            'cached_tools' => [],
        ];
        $entry['transport'] = 'stdio';
        $entry['url'] = 'stdio://' . $folder;
        $entry['command'] = $launch['command'];
        $entry['cwd'] = $launch['cwd'];
        $entry['env'] = mcpMergeStdioEnv($launch['env'], is_array($entry['env'] ?? null) ? $entry['env'] : []);
        $entry['community_folder'] = $folder;
        $entry['notes'] = 'Custom ' . strtoupper((string)$launch['runtime']) . ' MCP (' . $launch['command_preview'] . ')';
        $entry['enabled'] = true;

        $probe = $probeWithAutoVenv($entry, 20);

        if ($existingIdx !== null) {
            $proxyState['upstreams'][$existingIdx] = $entry;
        } else {
            $proxyState['upstreams'][] = $entry;
        }

        mcpSaveState($proxyState);
        echo json_encode([
            'ok' => true,
            'loaded' => true,
            'probe' => $probe,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'delete_community_mcp') {
        $folder = mcpSanitizeRepoFolder((string)($body['folder'] ?? ''));
        $reason = trim((string)($body['reason'] ?? 'Removed via proxy dashboard'));
        $deleteFiles = array_key_exists('delete_files', $body) ? !empty($body['delete_files']) : true;
        if ($folder === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Folder name is required.']);
            exit;
        }

        $targetDir = $installRoot . DIRECTORY_SEPARATOR . $folder;
        $gitUrl = is_dir($targetDir) ? mcpReadGitOriginUrl($targetDir) : '';
        foreach ($proxyState['community_mcps'] as $c) {
            if (($c['folder'] ?? '') === $folder && $gitUrl === '') {
                $gitUrl = (string)($c['git_url'] ?? '');
            }
        }

        $proxyState['upstreams'] = array_values(array_filter(
            $proxyState['upstreams'],
            static fn(array $u): bool => ($u['community_folder'] ?? '') !== $folder
        ));
        $proxyState['community_mcps'] = array_values(array_filter(
            $proxyState['community_mcps'],
            static fn(array $c): bool => ($c['folder'] ?? '') !== $folder
        ));

        $filesDeleted = false;
        $deleteError = null;
        if ($deleteFiles && is_dir($targetDir)) {
            $del = mcpSafeDeleteDirectory($targetDir, $installRoot);
            $filesDeleted = !empty($del['ok']);
            $deleteError = $del['error'] ?? null;
        }

        $proxyState['blocklist'][] = [
            'folder' => $folder,
            'git_url' => $gitUrl,
            'reason' => $reason !== '' ? $reason : 'Removed via proxy dashboard',
            'removed_at' => gmdate('c'),
            'files_deleted' => $filesDeleted,
        ];

        mcpSaveState($proxyState);
        echo json_encode([
            'ok' => true,
            'files_deleted' => $filesDeleted,
            'delete_error' => $deleteError,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'onboarding_update') {
        $op = trim((string)($body['op'] ?? ''));
        $onboarding = mcpNormalizeOnboarding($proxyState['onboarding'] ?? null);
        if ($op === 'complete') {
            $onboarding['first_run_completed'] = true;
            $onboarding['dismissed'] = false;
            $onboarding['completed_at'] = gmdate('c');
        } elseif ($op === 'dismiss') {
            $onboarding['dismissed'] = true;
        } elseif ($op === 'reset') {
            $onboarding = mcpDefaultOnboarding();
        }
        $proxyState['onboarding'] = $onboarding;
        mcpSaveState($proxyState);
        echo json_encode(['ok' => true, 'onboarding' => $onboarding, 'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode)], JSON_UNESCAPED_SLASHES);
        exit;
    }

    // --- Web Interface Auth ---
    if ($uiAction === 'generate_password_hash') {
        $pwd = (string)($body['password'] ?? '');
        if ($pwd === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Password is required to generate a hash.']);
            exit;
        }
        $hash = password_hash($pwd, PASSWORD_DEFAULT);
        if (!is_string($hash) || $hash === '') {
            http_response_code(500);
            echo json_encode(['ok' => false, 'error' => 'password_hash() failed on this PHP runtime.']);
            exit;
        }
        echo json_encode(['ok' => true, 'hash' => $hash], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'web_auth_save_user') {
        $username = trim((string)($body['username'] ?? ''));
        $password = (string)($body['password'] ?? '');
        $preHash = trim((string)($body['hash'] ?? ''));
        $enableNow = !array_key_exists('enable', $body) || !empty($body['enable']);

        if (!preg_match('/^[A-Za-z0-9._-]{1,48}$/', $username)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Username must be 1-48 characters (letters, digits, ., _, -).']);
            exit;
        }

        if ($password !== '') {
            $hash = password_hash($password, PASSWORD_DEFAULT);
        } elseif ($preHash !== '') {
            $info = password_get_info($preHash);
            if (empty($info['algo'])) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'Provided hash is not a valid PHP password_hash() value.']);
                exit;
            }
            $hash = $preHash;
        } else {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Enter a password or generate a password hash first.']);
            exit;
        }

        $webAuth = mcpNormalizeWebAuth($proxyState['web_auth'] ?? null);
        $webAuth['users'][$username] = [
            'hash' => $hash,
            'created_at' => gmdate('c'),
        ];
        if ($enableNow) {
            $webAuth['enabled'] = true;
        }
        $proxyState['web_auth'] = $webAuth;
        mcpSaveState($proxyState);

        if ($webAuth['enabled']) {
            mcpStartWebSession();
            $current = isset($_SESSION['mcp_proxy_logged']) ? (string)$_SESSION['mcp_proxy_logged'] : '';
            if ($current === '' || !isset($webAuth['users'][$current])) {
                @session_regenerate_id(true);
                $_SESSION['mcp_proxy_logged'] = $username;
                $mcpLoggedInUser = $username;
            }
            @session_write_close();
        }

        echo json_encode([
            'ok' => true,
            'hash' => $hash,
            'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode),
        ], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'web_auth_delete_user') {
        $username = trim((string)($body['username'] ?? ''));
        $webAuth = mcpNormalizeWebAuth($proxyState['web_auth'] ?? null);
        if (!isset($webAuth['users'][$username])) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => "User '{$username}' not found."]);
            exit;
        }
        unset($webAuth['users'][$username]);
        if (empty($webAuth['users'])) {
            $webAuth['enabled'] = false;
        }
        if (empty($webAuth['users']) || $mcpLoggedInUser === $username) {
            mcpStartWebSession();
            unset($_SESSION['mcp_proxy_logged']);
            $mcpLoggedInUser = null;
            @session_write_close();
        }
        $proxyState['web_auth'] = $webAuth;
        mcpSaveState($proxyState);
        echo json_encode(['ok' => true, 'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode)], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'web_auth_toggle') {
        $enabled = !empty($body['enabled']);
        $webAuth = mcpNormalizeWebAuth($proxyState['web_auth'] ?? null);
        if ($enabled && empty($webAuth['users'])) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Add at least one user before enabling password protection.']);
            exit;
        }
        $webAuth['enabled'] = $enabled;
        $proxyState['web_auth'] = $webAuth;
        mcpSaveState($proxyState);

        if ($enabled) {
            mcpStartWebSession();
            if (empty($_SESSION['mcp_proxy_logged']) || !isset($webAuth['users'][$_SESSION['mcp_proxy_logged']])) {
                @session_regenerate_id(true);
                $firstUser = (string)array_key_first($webAuth['users']);
                $_SESSION['mcp_proxy_logged'] = $firstUser;
                $mcpLoggedInUser = $firstUser;
            }
            @session_write_close();
        }
        echo json_encode(['ok' => true, 'state' => buildDashboardStatePayload($proxyTools, $proxyState, $mode)], JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($uiAction === 'shutdown_proxy') {
        if (PHP_SAPI !== 'cli-server') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Shutdown is only supported when running under PHP\'s standalone cli-server.']);
            exit;
        }

        $myPid = (int)getmypid();
        $targetPid = $myPid;

        if (PHP_OS_FAMILY !== 'Windows') {
            $ppid = 0;
            if (function_exists('posix_getppid')) {
                $ppid = (int)posix_getppid();
            } elseif (is_readable('/proc/self/status')) {
                $statusTxt = (string)@file_get_contents('/proc/self/status');
                if (preg_match('/^PPid:\s*(\d+)/m', $statusTxt, $m)) {
                    $ppid = (int)$m[1];
                }
            }
            if ($ppid > 1) {
                $parentIsPhp = false;
                if (is_readable("/proc/{$ppid}/comm")) {
                    $comm = strtolower(trim((string)@file_get_contents("/proc/{$ppid}/comm")));
                    $parentIsPhp = str_starts_with($comm, 'php');
                } elseif (PHP_OS_FAMILY === 'Darwin') {
                    $comm = strtolower(trim((string)@shell_exec('ps -o comm= -p ' . $ppid . ' 2>/dev/null')));
                    $parentIsPhp = str_contains(basename($comm), 'php');
                }
                if ($parentIsPhp) {
                    $targetPid = $ppid;
                }
            }
        }

        $payload = json_encode([
            'ok' => true,
            'message' => 'MCP Proxy is shutting down...',
            'pid' => $targetPid,
        ], JSON_UNESCAPED_SLASHES);

        header('Content-Type: application/json; charset=utf-8');
        header('Connection: close');
        header('Content-Length: ' . strlen($payload));
        echo $payload;
        if (function_exists('ob_get_level')) {
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
        }
        @flush();

        register_shutdown_function(static function () use ($targetPid): void {
            if ($targetPid <= 1) {
                return;
            }
            if (PHP_OS_FAMILY === 'Windows') {
                $cmd = 'start "" /B cmd /C "ping -n 2 127.0.0.1 >nul & taskkill /PID ' . $targetPid . ' /T /F >nul 2>&1"';
                @pclose(@popen($cmd, 'r'));
                return;
            }
            $shCmd = 'sleep 0.2; '
                . 'if command -v systemctl >/dev/null 2>&1 && [ "$(systemctl --user show -p MainPID --value mcp-proxy.service 2>/dev/null)" = "' . $targetPid . '" ]; then '
                . 'systemctl --user stop mcp-proxy.service >/dev/null 2>&1 || kill -TERM ' . $targetPid . ' 2>/dev/null; '
                . 'else '
                . 'kill -TERM ' . $targetPid . ' 2>/dev/null; '
                . 'fi';
            @exec('nohup sh -c ' . escapeshellarg($shCmd) . ' >/dev/null 2>&1 &');
        });
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => "Unknown dashboard API action '{$uiAction}'."]);
    exit;
}

// -------------------------------------------------------------
// Streamable HTTP Method Handling & JSON-RPC 2.0 Payload
// -------------------------------------------------------------
$httpMethod = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'POST'));
$acceptHeader = (string)($_SERVER['HTTP_ACCEPT'] ?? '');

if ($httpMethod === 'DELETE' || ($httpMethod === 'GET' && stripos($acceptHeader, 'text/event-stream') !== false)) {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

$rawInput = file_get_contents('php://input');
if ($httpMethod === 'GET' && empty($rawInput)) {
    $wantsJson = (($_GET['format'] ?? '') === 'json');
    $wantsHtml = !$wantsJson && (stripos($acceptHeader, 'text/html') !== false);
    if ($wantsHtml) {
        renderMcpDashboard(buildDashboardStatePayload($proxyTools, $proxyState, $mode));
        exit;
    }
}

if (empty($rawInput)) {
    $exposedNames = array_keys($allExposedTools);
    $listedTools = mcpResolveListedTools($effective, $proxyState);
    $listedNames = array_map(static fn(array $t): string => (string)$t['name'], $listedTools);
    echo json_encode([
        'proxy' => 'Standalone PHP MCP Proxy (No Bundled Servers)',
        'status' => 'online',
        'mode' => $mode,
        'bundled_servers' => 0,
        'tool_exposure_mode' => mcpNormalizeExposureMode($proxyState['tool_exposure_mode'] ?? 'full'),
        'version' => MCP_PROXY_VERSION,
        'dashboard_url' => buildEndpointUrl(),
        'listed_tools_count' => count($listedNames),
        'exposed_tools_count' => count($exposedNames),
        'upstream_servers_count' => count($proxyState['upstreams'] ?? []),
        'upstream_tools_count' => count($allowedUpstream),
        'listed_tools' => $listedNames,
        'exposed_tools' => $exposedNames,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

$request = json_decode($rawInput, true);
if (!is_array($request)) {
    http_response_code(400);
    echo json_encode([
        'jsonrpc' => '2.0',
        'id' => null,
        'error' => ['code' => -32700, 'message' => 'Parse error: invalid JSON'],
    ]);
    exit;
}

$hasId = array_key_exists('id', $request);
$id = $request['id'] ?? null;
$method = (string)($request['method'] ?? '');
$params = is_array($request['params'] ?? null) ? $request['params'] : [];

if (strpos($method, 'notifications/') === 0 || !$hasId) {
    http_response_code(202);
    exit;
}

if ($method === 'initialize') {
    $supportedVersions = ['2025-06-18', '2025-03-26', '2024-11-05'];
    $requestedVersion = (string)($params['protocolVersion'] ?? '');
    $negotiatedVersion = in_array($requestedVersion, $supportedVersions, true) ? $requestedVersion : '2025-03-26';
    $exposureMode = mcpNormalizeExposureMode($proxyState['tool_exposure_mode'] ?? 'full');
    $compactHint = $exposureMode === 'compact'
        ? ' Compact ("See More") mode is active: call mcp_discover_tools(group="list") or mcp_discover_tools(query="...") to inspect tools on demand, then invoke them with mcp_call_tool(name, arguments).'
        : '';
    $instructions = "Standalone PHP MCP Proxy ({$mode} mode, zero bundled MCP servers). Tools are dynamically exposed from installed MCP Cache servers, custom Git stdio MCPs, and configured HTTP/SSE upstreams. If any server reports a missing runtime/plugin/binary or connection refused, call that server's *_setup_guide tool (or obs_connect with action='setup_guide') for exact download links, CLI install commands, and launch commands.{$compactHint}";

    echo json_encode([
        'jsonrpc' => '2.0',
        'id' => $id,
        'result' => [
            'protocolVersion' => $negotiatedVersion,
            'capabilities' => ['tools' => new stdClass()],
            'serverInfo' => [
                'name' => $mode === 'public' ? 'MCP-Proxy-Public' : 'MCP-Proxy-Local',
                'version' => MCP_PROXY_VERSION,
            ],
            'instructions' => $instructions,
        ],
    ]);
    exit;
}

if ($method === 'ping') {
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => new stdClass()]);
    exit;
}

if ($method === 'tools/list') {
    $listedTools = mcpResolveListedTools($effective, $proxyState);
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => ['tools' => $listedTools]]);
    exit;
}

function mcpHandleDiscoverTools(array $args, array $allowedBuiltin, array $allowedUpstream, array $proxyState, string $mode): array
{
    $query = trim((string)($args['query'] ?? ''));
    $groupFilter = trim((string)($args['group'] ?? ''));
    $groupFilterLower = strtolower($groupFilter);
    $isListOnly = ($groupFilterLower === 'list');
    $hasFilter = ($query !== '') || ($groupFilter !== '' && !$isListOnly);
    $includeSchema = array_key_exists('include_schema', $args) ? !empty($args['include_schema']) : $hasFilter;
    $limit = max(1, min(50, (int)($args['limit'] ?? 15)));
    $offset = max(0, (int)($args['offset'] ?? 0));

    $upstreamCounts = [];
    foreach ($allowedUpstream as $entry) {
        $up = $entry['upstream'];
        $prefix = mcpSanitizePrefix((string)($up['prefix'] ?? ''));
        $upId = (string)($up['id'] ?? 'upstream');
        $key = $prefix !== '' ? $prefix : $upId;
        if (!isset($upstreamCounts[$key])) {
            $upstreamCounts[$key] = [
                'id' => $key,
                'source' => 'upstream',
                'label' => (string)($up['name'] ?? $key),
                'prefix' => $prefix,
                'transport' => (string)($up['transport'] ?? 'http'),
                'enabled_tools' => 0,
            ];
        }
        $upstreamCounts[$key]['enabled_tools']++;
    }

    $totalEnabled = count($allowedBuiltin) + count($allowedUpstream);
    if ($isListOnly) {
        return ['ok' => true, 'output' => json_encode([
            'mode' => $mode,
            'bundled_servers' => 0,
            'total_enabled_tools' => $totalEnabled,
            'servers' => array_values($upstreamCounts),
            'hint' => 'Call mcp_discover_tools with group="<id>" or query="<keyword>" to inspect tool schemas, then mcp_call_tool(name, arguments).',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)];
    }

    $tokens = $query !== '' ? (preg_split('/\s+/', strtolower($query)) ?: []) : [];
    $matches = [];

    foreach ($allowedBuiltin as $name => $tool) {
        if ($groupFilterLower !== '' && $groupFilterLower !== 'proxy') {
            continue;
        }
        if (!empty($tokens)) {
            $hay = strtolower($name . ' ' . (string)$tool['description'] . ' proxy');
            foreach ($tokens as $tok) {
                if ($tok !== '' && strpos($hay, $tok) === false) {
                    continue 2;
                }
            }
        }
        $item = ['name' => $name, 'source' => 'proxy', 'group' => 'proxy', 'description' => (string)$tool['description']];
        if ($includeSchema) {
            $item['inputSchema'] = $tool['inputSchema'];
        }
        $matches[] = $item;
    }

    foreach ($allowedUpstream as $exposedName => $entry) {
        $up = $entry['upstream'];
        $prefix = mcpSanitizePrefix((string)($up['prefix'] ?? ''));
        $upName = (string)($up['name'] ?? $prefix);
        $toolDef = $entry['tool'];
        if ($groupFilterLower !== '') {
            $prefLower = strtolower($prefix);
            $upNameLower = strtolower($upName);
            if ($groupFilterLower !== 'upstream' && $prefLower !== $groupFilterLower && strpos($prefLower, $groupFilterLower) === false && strpos($upNameLower, $groupFilterLower) === false) {
                continue;
            }
        }
        if (!empty($tokens)) {
            $hay = strtolower($exposedName . ' ' . (string)$entry['remote_name'] . ' ' . (string)$toolDef['description'] . ' ' . $prefix . ' ' . $upName);
            foreach ($tokens as $tok) {
                if ($tok !== '' && strpos($hay, $tok) === false) {
                    continue 2;
                }
            }
        }
        $item = [
            'name' => $exposedName,
            'source' => 'upstream',
            'group' => $prefix !== '' ? $prefix : (string)($up['id'] ?? 'upstream'),
            'upstream_name' => $upName,
            'description' => (string)$toolDef['description'],
        ];
        if ($includeSchema) {
            $item['inputSchema'] = $toolDef['inputSchema'];
        }
        $matches[] = $item;
    }

    $totalMatches = count($matches);
    $page = array_slice($matches, $offset, $limit);
    $hasMore = ($offset + count($page)) < $totalMatches;

    return ['ok' => true, 'output' => json_encode([
        'mode' => $mode,
        'total_enabled_tools' => $totalEnabled,
        'total_matches' => $totalMatches,
        'offset' => $offset,
        'limit' => $limit,
        'has_more' => $hasMore,
        'next_offset' => $hasMore ? ($offset + count($page)) : null,
        'tools' => $page,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)];
}

function mcpDispatchToolCall(
    string $toolName,
    array $args,
    array $allowedBuiltin,
    array $allowedUpstream,
    array &$proxyState,
    string $mode,
    int $proxyHop
): array {
    if ($toolName === 'mcp_discover_tools') {
        $res = mcpHandleDiscoverTools($args, $allowedBuiltin, $allowedUpstream, $proxyState, $mode);
        return ['isError' => !$res['ok'], 'content' => [['type' => 'text', 'text' => $res['output']]]];
    }

    if ($toolName === 'mcp_call_tool') {
        $targetName = trim((string)($args['name'] ?? ''));
        $targetArgs = is_array($args['arguments'] ?? null) ? $args['arguments'] : [];
        if ($targetName === '' || $targetName === 'mcp_call_tool') {
            return ['isError' => true, 'content' => [['type' => 'text', 'text' => 'Valid non-recursive target tool name is required.']]];
        }
        return mcpDispatchToolCall($targetName, $targetArgs, $allowedBuiltin, $allowedUpstream, $proxyState, $mode, $proxyHop);
    }

    if (isset($allowedUpstream[$toolName])) {
        $target = $allowedUpstream[$toolName];
        $upRes = mcpCallUpstreamTool($target['upstream'], $target['remote_name'], $args, 30, $proxyHop);
        return $upRes['result'];
    }

    if ($toolName === 'mcp_tour' && isset($allowedBuiltin['mcp_tour'])) {
        $action = strtolower(trim((string)($args['action'] ?? 'overview')));
        $onboarding = mcpNormalizeOnboarding($proxyState['onboarding'] ?? null);
        if (in_array($action, ['complete', 'reset'], true) && $mode === 'local') {
            $onboarding = $action === 'complete'
                ? array_merge($onboarding, ['first_run_completed' => true, 'completed_at' => gmdate('c')])
                : mcpDefaultOnboarding();
            $proxyState['onboarding'] = $onboarding;
            mcpSaveState($proxyState);
        }
        $env = mcpProbeEnvironment(__DIR__);
        $tour = mcpBuildTourPayload($env, $proxyState, buildEndpointUrl(), $mode);
        return ['isError' => false, 'content' => [['type' => 'text', 'text' => json_encode($tour, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)]]];
    }

    return [
        'isError' => true,
        'content' => [['type' => 'text', 'text' => "Unknown or disabled tool '{$toolName}'. Install/enable an MCP server in the dashboard first."]],
    ];
}

if ($method === 'tools/call') {
    $toolName = (string)($params['name'] ?? '');
    $args = is_array($params['arguments'] ?? null) ? $params['arguments'] : [];
    $callResult = mcpDispatchToolCall($toolName, $args, $allowedBuiltin, $allowedUpstream, $proxyState, $mode, $proxyHop);
    echo json_encode(['jsonrpc' => '2.0', 'id' => $id, 'result' => $callResult]);
    exit;
}

echo json_encode([
    'jsonrpc' => '2.0',
    'id' => $id,
    'error' => ['code' => -32601, 'message' => "Method {$method} not found"],
]);
