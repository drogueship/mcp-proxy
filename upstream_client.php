<?php
/**
 * Upstream MCP Streamable HTTP JSON-RPC 2.0 Client.
 *
 * Connects to external HTTP/HTTPS MCP servers to:
 *  - Probe & discover tools (initialize -> notifications/initialized -> tools/list)
 *  - Proxy live tools/call invocations
 *
 * Handles both application/json and text/event-stream (SSE) responses,
 * Mcp-Session-Id propagation, proxy loop prevention, and automatic Python
 * urllib.request fallback when PHP lacks curl/openssl for HTTPS.
 */

declare(strict_types=1);

function mcpParseSseJsonRpc(string $body, $expectedId = null): ?array
{
    $lines = preg_split('/\r\n|\r|\n/', $body) ?: [];
    $dataBuf = [];
    $candidates = [];

    $flush = static function () use (&$dataBuf, &$candidates): void {
        if (empty($dataBuf)) {
            return;
        }
        $payload = trim(implode("\n", $dataBuf));
        $dataBuf = [];
        if ($payload === '' || $payload === '[DONE]') {
            return;
        }
        $decoded = json_decode($payload, true);
        if (is_array($decoded) && (isset($decoded['result']) || isset($decoded['error']))) {
            $candidates[] = $decoded;
        }
    };

    foreach ($lines as $line) {
        if ($line === '') {
            $flush();
            continue;
        }
        if (stripos($line, 'data:') === 0) {
            $dataBuf[] = ltrim(substr($line, 5));
        }
    }
    $flush();

    if (empty($candidates)) {
        return null;
    }

    if ($expectedId !== null) {
        foreach ($candidates as $cand) {
            if (array_key_exists('id', $cand) && $cand['id'] === $expectedId) {
                return $cand;
            }
        }
    }
    return end($candidates) ?: null;
}

function mcpHttpPostViaCurl(string $url, array $headers, string $body, int $timeout): array
{
    $ch = curl_init($url);
    $respHeaders = [];
    $headerLines = [];
    foreach ($headers as $k => $v) {
        $headerLines[] = $k . ': ' . $v;
    }

    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headerLines,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 3,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => min($timeout, 8),
        CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$respHeaders): int {
            $len = strlen($line);
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
            }
            return $len;
        },
    ]);

    $respBody = curl_exec($ch);
    $errNo = curl_errno($ch);
    $errMsg = curl_error($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($errNo !== 0 || $respBody === false) {
        return ['ok' => false, 'status' => $status, 'headers' => $respHeaders, 'body' => '', 'error' => $errMsg ?: 'cURL request failed'];
    }
    return ['ok' => true, 'status' => $status, 'headers' => $respHeaders, 'body' => (string)$respBody, 'error' => null];
}

function mcpHttpPostViaPhpStream(string $url, array $headers, string $body, int $timeout): array
{
    $headerLines = [];
    foreach ($headers as $k => $v) {
        $headerLines[] = $k . ': ' . $v;
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headerLines) . "\r\n",
            'content' => $body,
            'timeout' => $timeout,
            'ignore_errors' => true,
        ],
    ]);

    $errStr = '';
    set_error_handler(static function (int $errno, string $msg) use (&$errStr): bool {
        $errStr = $msg;
        return true;
    });
    $respBody = file_get_contents($url, false, $context);
    restore_error_handler();

    $rawHeaders = $http_response_header ?? [];
    $status = 0;
    $respHeaders = [];
    foreach ($rawHeaders as $line) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $line, $m)) {
            $status = (int)$m[1];
        } elseif (strpos($line, ':') !== false) {
            [$hk, $hv] = explode(':', $line, 2);
            $respHeaders[strtolower(trim($hk))] = trim($hv);
        }
    }

    if ($respBody === false) {
        return [
            'ok' => false,
            'status' => $status,
            'headers' => $respHeaders,
            'body' => '',
            'error' => $errStr !== '' ? $errStr : 'Failed to connect to upstream URL.',
        ];
    }

    return [
        'ok' => true,
        'status' => $status,
        'headers' => $respHeaders,
        'body' => (string)$respBody,
        'error' => null,
    ];
}

function mcpHttpPostViaPython(string $url, array $headers, string $body, int $timeout): array
{
    $pythonBin = getenv('SANTA_PYTHON_BIN') ?: (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3');
    $payload = [
        'url' => $url,
        'headers' => $headers,
        'body' => $body,
        'timeout' => $timeout,
    ];
    $payloadB64 = base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES));

    $py = <<<'PY'
import base64, json, sys, urllib.request, urllib.error
d = json.loads(base64.b64decode(sys.argv[1]))
req = urllib.request.Request(
    d["url"],
    data=d["body"].encode("utf-8"),
    headers=d["headers"],
    method="POST",
)
try:
    with urllib.request.urlopen(req, timeout=float(d["timeout"])) as resp:
        hdrs = {k.lower(): v for k, v in resp.headers.items()}
        body = resp.read().decode("utf-8", errors="replace")
        print(json.dumps({"ok": True, "status": resp.status, "headers": hdrs, "body": body, "error": None}))
except urllib.error.HTTPError as e:
    hdrs = {k.lower(): v for k, v in e.headers.items()} if e.headers else {}
    body = e.read().decode("utf-8", errors="replace") if hasattr(e, "read") else ""
    print(json.dumps({"ok": True, "status": e.code, "headers": hdrs, "body": body, "error": None}))
except Exception as e:
    print(json.dumps({"ok": False, "status": 0, "headers": {}, "body": "", "error": str(e)}))
PY;

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = proc_open([$pythonBin, '-X', 'utf8', '-c', $py, $payloadB64], $descriptors, $pipes, __DIR__);
    if (!is_resource($proc)) {
        return ['ok' => false, 'status' => 0, 'headers' => [], 'body' => '', 'error' => 'Failed to start Python HTTP helper.'];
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
            'headers' => [],
            'body' => '',
            'error' => trim((string)$stderr) ?: 'Python HTTP helper returned invalid response.',
        ];
    }
    return $decoded;
}

function mcpHttpPost(string $url, array $headers, string $body, int $timeout = 12): array
{
    if (function_exists('curl_init')) {
        return mcpHttpPostViaCurl($url, $headers, $body, $timeout);
    }

    $scheme = strtolower((string)parse_url($url, PHP_URL_SCHEME));
    $wrappers = stream_get_wrappers();
    if ($scheme === 'http' || ($scheme === 'https' && in_array('https', $wrappers, true))) {
        return mcpHttpPostViaPhpStream($url, $headers, $body, $timeout);
    }

    return mcpHttpPostViaPython($url, $headers, $body, $timeout);
}

function mcpUpstreamJsonRpc(
    string $url,
    array $rpcPayload,
    string $authHeader = '',
    ?string $sessionId = null,
    int $timeout = 12,
    int $currentHop = 0
): array {
    $headers = [
        'Content-Type' => 'application/json',
        'Accept' => 'application/json, text/event-stream',
        'User-Agent' => 'Santa-MCP-Proxy/2.2.0',
        'X-Santa-Proxy-Hop' => (string)($currentHop + 1),
    ];
    if ($authHeader !== '') {
        $headers['Authorization'] = $authHeader;
    }
    if ($sessionId !== null && $sessionId !== '') {
        $headers['Mcp-Session-Id'] = $sessionId;
    }

    $encoded = json_encode($rpcPayload, JSON_UNESCAPED_SLASHES);
    if ($encoded === false) {
        return ['ok' => false, 'error' => 'Failed to encode JSON-RPC payload.'];
    }

    $resp = mcpHttpPost($url, $headers, $encoded, $timeout);
    if (!$resp['ok']) {
        return ['ok' => false, 'error' => (string)($resp['error'] ?? 'Connection failed')];
    }

    $status = (int)($resp['status'] ?? 0);
    $respHeaders = is_array($resp['headers'] ?? null) ? $resp['headers'] : [];
    $respBody = (string)($resp['body'] ?? '');
    $newSessionId = $respHeaders['mcp-session-id'] ?? $sessionId;

    if ($status === 202 || $status === 204) {
        return ['ok' => true, 'status' => $status, 'session_id' => $newSessionId, 'rpc' => null];
    }

    if ($status >= 400) {
        $snippet = trim(substr($respBody, 0, 240));
        return [
            'ok' => false,
            'status' => $status,
            'session_id' => $newSessionId,
            'error' => "Upstream HTTP {$status}" . ($snippet !== '' ? ": {$snippet}" : ''),
        ];
    }

    $contentType = strtolower((string)($respHeaders['content-type'] ?? ''));
    $expectedId = $rpcPayload['id'] ?? null;
    $parsed = null;

    if (strpos($contentType, 'text/event-stream') !== false) {
        $parsed = mcpParseSseJsonRpc($respBody, $expectedId);
    } else {
        $decoded = json_decode($respBody, true);
        if (is_array($decoded)) {
            $parsed = $decoded;
        } elseif (stripos($respBody, 'data:') !== false) {
            $parsed = mcpParseSseJsonRpc($respBody, $expectedId);
        }
    }

    if (!is_array($parsed)) {
        return [
            'ok' => false,
            'status' => $status,
            'session_id' => $newSessionId,
            'error' => 'Upstream did not return a valid JSON-RPC 2.0 response.',
        ];
    }

    if (isset($parsed['error'])) {
        $errMsg = is_array($parsed['error'])
            ? (string)($parsed['error']['message'] ?? json_encode($parsed['error']))
            : (string)$parsed['error'];
        return [
            'ok' => false,
            'status' => $status,
            'session_id' => $newSessionId,
            'rpc' => $parsed,
            'error' => 'Upstream JSON-RPC error: ' . $errMsg,
        ];
    }

    return [
        'ok' => true,
        'status' => $status,
        'session_id' => $newSessionId,
        'rpc' => $parsed,
    ];
}

function mcpUpstreamInitialize(array $upstream, int $timeout = 10, int $currentHop = 0): array
{
    $url = (string)($upstream['url'] ?? '');
    $auth = (string)($upstream['auth_header'] ?? '');

    $initRes = mcpUpstreamJsonRpc($url, [
        'jsonrpc' => '2.0',
        'id' => 1,
        'method' => 'initialize',
        'params' => [
            'protocolVersion' => '2025-03-26',
            'capabilities' => new stdClass(),
            'clientInfo' => [
                'name' => 'Santa-MCP-Proxy',
                'version' => '2.2.0',
            ],
        ],
    ], $auth, null, $timeout, $currentHop);

    if (!$initRes['ok']) {
        return $initRes;
    }

    $sessionId = $initRes['session_id'] ?? null;

    // Best-effort notifications/initialized (required by strict MCP servers)
    mcpUpstreamJsonRpc($url, [
        'jsonrpc' => '2.0',
        'method' => 'notifications/initialized',
    ], $auth, $sessionId, min($timeout, 5), $currentHop);

    $result = is_array($initRes['rpc']['result'] ?? null) ? $initRes['rpc']['result'] : [];
    return [
        'ok' => true,
        'session_id' => $sessionId,
        'server_info' => is_array($result['serverInfo'] ?? null) ? $result['serverInfo'] : null,
        'protocol_version' => (string)($result['protocolVersion'] ?? ''),
    ];
}

function mcpRunStdioBridge(array $payload): array
{
    $pythonBin = getenv('SANTA_PYTHON_BIN') ?: (PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3');
    $bridgeScript = __DIR__ . DIRECTORY_SEPARATOR . 'stdio_bridge.py';
    $payloadB64 = base64_encode(json_encode($payload, JSON_UNESCAPED_SLASHES));

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open([$pythonBin, '-X', 'utf8', $bridgeScript, $payloadB64], $descriptors, $pipes, __DIR__);
    if (!is_resource($proc)) {
        return ['ok' => false, 'error' => 'Failed to start stdio_bridge.py helper.'];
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
            'error' => trim((string)$stderr) ?: 'stdio_bridge.py returned an invalid response.',
        ];
    }
    return $decoded;
}

function mcpProbeUpstream(array $upstream, int $timeout = 10, int $currentHop = 0): array
{
    if (($upstream['transport'] ?? 'http') === 'stdio') {
        $res = mcpRunStdioBridge([
            'mode' => 'probe',
            'command' => is_array($upstream['command'] ?? null) ? $upstream['command'] : [],
            'cwd' => (string)($upstream['cwd'] ?? ''),
            'env' => is_array($upstream['env'] ?? null) ? $upstream['env'] : [],
            'timeout' => max($timeout, 15),
        ]);
        return [
            'ok' => !empty($res['ok']),
            'error' => $res['error'] ?? null,
            'latency_ms' => $res['latency_ms'] ?? 0,
            'server_info' => is_array($res['server_info'] ?? null) ? $res['server_info'] : null,
            'tools' => is_array($res['tools'] ?? null) ? $res['tools'] : [],
        ];
    }

    $t0 = microtime(true);
    $url = (string)($upstream['url'] ?? '');
    $auth = (string)($upstream['auth_header'] ?? '');

    $init = mcpUpstreamInitialize($upstream, $timeout, $currentHop);
    if (!$init['ok']) {
        return [
            'ok' => false,
            'error' => (string)($init['error'] ?? 'Initialize failed'),
            'latency_ms' => (int)round((microtime(true) - $t0) * 1000),
            'server_info' => null,
            'tools' => [],
        ];
    }

    $listRes = mcpUpstreamJsonRpc($url, [
        'jsonrpc' => '2.0',
        'id' => 2,
        'method' => 'tools/list',
        'params' => new stdClass(),
    ], $auth, $init['session_id'], $timeout, $currentHop);

    $latency = (int)round((microtime(true) - $t0) * 1000);

    if (!$listRes['ok']) {
        return [
            'ok' => false,
            'error' => (string)($listRes['error'] ?? 'tools/list failed'),
            'latency_ms' => $latency,
            'server_info' => $init['server_info'],
            'tools' => [],
        ];
    }

    $rawTools = $listRes['rpc']['result']['tools'] ?? [];
    $cleanTools = [];
    if (is_array($rawTools)) {
        foreach ($rawTools as $t) {
            if (!is_array($t) || empty($t['name'])) {
                continue;
            }
            $cleanTools[] = [
                'name' => (string)$t['name'],
                'description' => (string)($t['description'] ?? ''),
                'inputSchema' => is_array($t['inputSchema'] ?? null)
                    ? $t['inputSchema']
                    : ['type' => 'object', 'properties' => new stdClass()],
            ];
        }
    }

    return [
        'ok' => true,
        'error' => null,
        'latency_ms' => $latency,
        'server_info' => $init['server_info'],
        'protocol_version' => $init['protocol_version'],
        'tools' => $cleanTools,
    ];
}

function mcpCallUpstreamTool(array $upstream, string $remoteToolName, array $arguments, int $timeout = 30, int $currentHop = 0): array
{
    if (($upstream['transport'] ?? 'http') === 'stdio') {
        $res = mcpRunStdioBridge([
            'mode' => 'call',
            'command' => is_array($upstream['command'] ?? null) ? $upstream['command'] : [],
            'cwd' => (string)($upstream['cwd'] ?? ''),
            'env' => is_array($upstream['env'] ?? null) ? $upstream['env'] : [],
            'tool_name' => $remoteToolName,
            'arguments' => $arguments,
            'timeout' => $timeout,
        ]);
        if (empty($res['ok'])) {
            return [
                'ok' => false,
                'result' => [
                    'isError' => true,
                    'content' => [[
                        'type' => 'text',
                        'text' => 'Upstream stdio tool call failed (' . ($upstream['name'] ?? 'stdio') . '/' . $remoteToolName . '): ' . ($res['error'] ?? 'Unknown error'),
                    ]],
                ],
            ];
        }
        $rpcResult = $res['result'] ?? null;
        if (is_array($rpcResult) && isset($rpcResult['content'])) {
            return ['ok' => empty($rpcResult['isError']), 'result' => $rpcResult];
        }
        return [
            'ok' => true,
            'result' => [
                'isError' => false,
                'content' => [[
                    'type' => 'text',
                    'text' => json_encode($rpcResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '(empty stdio response)',
                ]],
            ],
        ];
    }

    $url = (string)($upstream['url'] ?? '');
    $auth = (string)($upstream['auth_header'] ?? '');

    $init = mcpUpstreamInitialize($upstream, min($timeout, 10), $currentHop);
    if (!$init['ok']) {
        return [
            'ok' => false,
            'result' => [
                'isError' => true,
                'content' => [[
                    'type' => 'text',
                    'text' => 'Upstream MCP connection failed (' . ($upstream['name'] ?? $url) . '): ' . ($init['error'] ?? 'Unknown error'),
                ]],
            ],
        ];
    }

    $callRes = mcpUpstreamJsonRpc($url, [
        'jsonrpc' => '2.0',
        'id' => 3,
        'method' => 'tools/call',
        'params' => [
            'name' => $remoteToolName,
            'arguments' => empty($arguments) ? new stdClass() : $arguments,
        ],
    ], $auth, $init['session_id'], $timeout, $currentHop);

    if (!$callRes['ok']) {
        return [
            'ok' => false,
            'result' => [
                'isError' => true,
                'content' => [[
                    'type' => 'text',
                    'text' => 'Upstream tool call failed (' . ($upstream['name'] ?? $url) . '/' . $remoteToolName . '): ' . ($callRes['error'] ?? 'Unknown error'),
                ]],
            ],
        ];
    }

    $rpcResult = $callRes['rpc']['result'] ?? null;
    if (is_array($rpcResult) && isset($rpcResult['content'])) {
        return ['ok' => empty($rpcResult['isError']), 'result' => $rpcResult];
    }

    return [
        'ok' => true,
        'result' => [
            'isError' => false,
            'content' => [[
                'type' => 'text',
                'text' => json_encode($rpcResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '(empty upstream response)',
            ]],
        ],
    ];
}
