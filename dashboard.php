<?php
/**
 * Interactive Web Control Panel for the Standalone PHP MCP Proxy (Zero Bundled Servers).
 *
 * Served on GET / when a browser sends Accept: text/html.
 */

declare(strict_types=1);

function renderMcpDashboard(array $bootstrapState): void
{
    header('Content-Type: text/html; charset=utf-8');
    $isLocal = ($bootstrapState['mode'] ?? 'local') === 'local';
    $endpointUrl = (string)($bootstrapState['endpoint_url'] ?? 'http://127.0.0.1:8080/');
    $bootstrapJson = json_encode($bootstrapState, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MCP Proxy — Control Panel</title>
    <style>
        :root {
            --bg: #0b1120;
            --bg-elev: #111827;
            --bg-card: #161f32;
            --bg-hover: #1e293b;
            --border: #25324a;
            --text: #e2e8f0;
            --text-muted: #94a3b8;
            --text-dim: #64748b;
            --accent: #38bdf8;
            --accent-soft: rgba(56, 189, 248, 0.14);
            --green: #10b981;
            --green-soft: rgba(16, 185, 129, 0.14);
            --amber: #f59e0b;
            --amber-soft: rgba(245, 158, 11, 0.15);
            --red: #ef4444;
            --red-soft: rgba(239, 68, 68, 0.15);
            --purple: #a78bfa;
            --purple-soft: rgba(167, 139, 250, 0.14);
            --radius: 12px;
            --mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, sans-serif;
            background: radial-gradient(circle at top right, #172554 0%, var(--bg) 42%);
            color: var(--text);
            min-height: 100vh;
            line-height: 1.45;
        }
        .shell { max-width: 1280px; margin: 0 auto; padding: 20px 22px 60px; }
        .topbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 14px; padding-bottom: 18px; border-bottom: 1px solid var(--border); margin-bottom: 20px; }
        .brand { display: flex; align-items: center; gap: 14px; }
        .brand-logo { width: 46px; height: 46px; border-radius: 12px; background: linear-gradient(135deg, #0ea5e9, #6366f1); display: grid; place-items: center; font-size: 24px; }
        .brand h1 { margin: 0; font-size: 1.32rem; font-weight: 700; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
        .brand-sub { font-size: 0.84rem; color: var(--text-muted); margin-top: 3px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .endpoint-pill { font-family: var(--mono); font-size: 0.78rem; background: var(--bg-card); border: 1px solid var(--border); padding: 2px 8px; border-radius: 6px; color: var(--accent); }
        .badge { display: inline-flex; align-items: center; gap: 5px; font-size: 0.72rem; font-weight: 600; padding: 2px 9px; border-radius: 999px; }
        .badge-green { background: var(--green-soft); color: #6ee7b7; border: 1px solid rgba(16,185,129,0.35); }
        .badge-amber { background: var(--amber-soft); color: #fcd34d; border: 1px solid rgba(245,158,11,0.35); }
        .badge-red { background: var(--red-soft); color: #fca5a5; border: 1px solid rgba(239,68,68,0.35); }
        .badge-blue { background: var(--accent-soft); color: #7dd3fc; border: 1px solid rgba(56,189,248,0.35); }
        .badge-purple { background: var(--purple-soft); color: #c4b5fd; border: 1px solid rgba(167,139,250,0.35); }
        .badge-muted { background: rgba(148,163,184,0.12); color: var(--text-muted); border: 1px solid var(--border); }
        .top-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .btn { appearance: none; border: 1px solid var(--border); background: var(--bg-card); color: var(--text); font-size: 0.84rem; font-weight: 500; padding: 8px 13px; border-radius: 9px; cursor: pointer; display: inline-flex; align-items: center; gap: 6px; text-decoration: none; }
        .btn:hover:not(:disabled) { background: var(--bg-hover); border-color: #3b4f73; }
        .btn:disabled { opacity: 0.45; cursor: not-allowed; }
        .btn-primary { background: #0284c7; border-color: #0ea5e9; color: #fff; }
        .btn-primary:hover:not(:disabled) { background: #0369a1; }
        .btn-green { background: #059669; border-color: #10b981; color: #fff; }
        .btn-danger { background: rgba(239,68,68,0.14); border-color: rgba(239,68,68,0.4); color: #fca5a5; }
        .btn-sm { padding: 5px 10px; font-size: 0.78rem; border-radius: 7px; }
        .btn-ghost { background: transparent; border-color: transparent; color: var(--text-muted); }
        .kpi-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: 12px; margin-bottom: 20px; }
        .kpi { background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius); padding: 14px 16px; }
        .kpi-label { font-size: 0.75rem; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-muted); }
        .kpi-value { font-size: 1.55rem; font-weight: 700; margin-top: 4px; }
        .kpi-sub { font-size: 0.78rem; color: var(--text-dim); margin-top: 3px; }
        .tabs { display: flex; gap: 6px; border-bottom: 1px solid var(--border); margin-bottom: 20px; flex-wrap: wrap; }
        .tab-btn { appearance: none; background: transparent; border: none; border-bottom: 2px solid transparent; color: var(--text-muted); font-size: 0.9rem; font-weight: 600; padding: 10px 15px; cursor: pointer; display: inline-flex; align-items: center; gap: 8px; }
        .tab-btn:hover { color: var(--text); }
        .tab-btn.active { color: var(--accent); border-bottom-color: var(--accent); }
        .tab-count { font-size: 0.74rem; padding: 1px 7px; border-radius: 999px; background: var(--bg-card); border: 1px solid var(--border); color: var(--text-muted); }
        .tab-panel { display: none; }
        .tab-panel.active { display: block; }
        .split-layout { display: grid; grid-template-columns: minmax(300px, 380px) 1fr; gap: 18px; align-items: start; }
        @media (max-width: 900px) { .split-layout { grid-template-columns: 1fr; } }
        .panel-card { background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius); padding: 18px; }
        .panel-card h2 { margin: 0 0 6px; font-size: 1.04rem; }
        .hint { font-size: 0.82rem; color: var(--text-muted); margin: 0 0 14px; }
        .field { margin-bottom: 12px; }
        .field label { display: block; font-size: 0.8rem; font-weight: 600; color: var(--text-muted); margin-bottom: 5px; }
        .field input[type="text"], .field input[type="url"], .field input[type="password"], .field textarea { width: 100%; background: var(--bg); border: 1px solid var(--border); border-radius: 8px; padding: 9px 11px; color: var(--text); font-size: 0.86rem; outline: none; }
        .field input:focus, .field textarea:focus { border-color: var(--accent); }
        .sub-hint { font-size: 0.74rem; color: var(--text-dim); margin-top: 4px; }
        .check-row { display: flex; align-items: center; gap: 8px; font-size: 0.84rem; color: var(--text-muted); margin: 8px 0; cursor: pointer; }
        .card-list { display: flex; flex-direction: column; gap: 12px; }
        .item-card { background: var(--bg-card); border: 1px solid var(--border); border-radius: var(--radius); padding: 15px 17px; }
        .item-card.dimmed { opacity: 0.65; }
        .item-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
        .item-title { font-weight: 700; font-size: 0.98rem; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .item-url { font-family: var(--mono); font-size: 0.78rem; color: var(--accent); word-break: break-all; margin-top: 3px; }
        .item-desc { font-size: 0.83rem; color: var(--text-muted); margin-top: 5px; }
        .toolbar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; margin-bottom: 14px; }
        .search-input { width: 100%; max-width: 380px; background: var(--bg-card); border: 1px solid var(--border); border-radius: 9px; padding: 8px 12px; color: var(--text); font-size: 0.86rem; outline: none; }
        .switch { position: relative; display: inline-block; width: 42px; height: 24px; flex-shrink: 0; }
        .switch input { opacity: 0; width: 0; height: 0; }
        .slider { position: absolute; cursor: pointer; inset: 0; background: #334155; transition: .18s; border-radius: 999px; }
        .slider:before { position: absolute; content: ""; height: 18px; width: 18px; left: 3px; bottom: 3px; background: #fff; transition: .18s; border-radius: 50%; }
        .switch input:checked + .slider { background: var(--green); }
        .switch input:checked + .slider:before { transform: translateX(18px); }
        .tool-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 9px 4px; border-top: 1px solid rgba(37,50,74,0.65); }
        .tool-name { font-family: var(--mono); font-size: 0.84rem; font-weight: 600; color: #f8fafc; }
        .tool-desc { font-size: 0.79rem; color: var(--text-muted); margin-top: 2px; }
        .empty-box { text-align: center; padding: 36px 20px; color: var(--text-muted); background: var(--bg-card); border: 1px dashed var(--border); border-radius: var(--radius); }
        .code-box { position: relative; background: #070d19; border: 1px solid var(--border); border-radius: 9px; padding: 12px; margin-top: 8px; }
        .code-box pre { margin: 0; font-family: var(--mono); font-size: 0.78rem; color: #cbd5e1; overflow-x: auto; white-space: pre-wrap; word-break: break-word; }
        .copy-float { position: absolute; top: 8px; right: 8px; }
        .banner { padding: 11px 14px; border-radius: 10px; font-size: 0.84rem; margin-bottom: 16px; }
        .banner-amber { background: var(--amber-soft); border: 1px solid rgba(245,158,11,0.35); color: #fde68a; }
        .banner-blue { background: var(--accent-soft); border: 1px solid rgba(56,189,248,0.35); color: #bae6fd; }
        .modal-backdrop { position: fixed; inset: 0; background: rgba(2,6,23,0.75); display: none; align-items: center; justify-content: center; padding: 18px; z-index: 50; }
        .modal-backdrop.open { display: flex; }
        .modal { width: 100%; max-width: 720px; max-height: 88vh; overflow-y: auto; background: var(--bg-elev); border: 1px solid var(--border); border-radius: 14px; padding: 18px 20px; }
        .result-box { background: #070d19; border: 1px solid var(--border); border-radius: 8px; padding: 10px; font-family: var(--mono); font-size: 0.78rem; white-space: pre-wrap; max-height: 260px; overflow: auto; margin-top: 10px; }
        .toast-wrap { position: fixed; right: 18px; bottom: 18px; display: flex; flex-direction: column; gap: 8px; z-index: 100; }
        .toast { background: #0f172a; border: 1px solid var(--border); border-left: 4px solid var(--accent); padding: 10px 14px; border-radius: 9px; font-size: 0.84rem; max-width: 380px; }
        .toast.ok { border-left-color: var(--green); }
        .toast.err { border-left-color: var(--red); }
        .env-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 10px; margin-bottom: 16px; }
        .env-row { display: grid; grid-template-columns: minmax(140px, 1fr) minmax(180px, 1.4fr) auto auto; gap: 8px; align-items: center; margin-bottom: 8px; }
        .env-row input { width: 100%; background: var(--bg); border: 1px solid var(--border); border-radius: 8px; padding: 7px 10px; color: var(--text); font-family: var(--mono); font-size: 0.8rem; outline: none; }
        .env-row input:focus { border-color: var(--accent); }
        .chip-bar { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
        .chip { appearance: none; background: var(--bg-card); border: 1px solid var(--border); color: var(--accent); font-family: var(--mono); font-size: 0.74rem; padding: 3px 8px; border-radius: 999px; cursor: pointer; }
        .chip:hover { background: var(--bg-hover); border-color: var(--accent); }
        .chip.secret { color: #fcd34d; border-color: rgba(245,158,11,0.35); }
    </style>
</head>
<body>
<div class="shell">
    <header class="topbar">
        <div class="brand">
            <div class="brand-logo">🔌</div>
            <div>
                <h1>
                    <span>MCP Proxy</span>
                    <span class="badge badge-purple">0 Bundled Servers</span>
                    <span class="badge <?= $isLocal ? 'badge-green' : 'badge-amber' ?>">
                        <?= $isLocal ? 'LOCAL · Loopback Only' : 'PUBLIC · Read-Only' ?>
                    </span>
                </h1>
                <div class="brand-sub">
                    <span>Standalone PHP Streamable HTTP MCP Gateway</span>
                    <span class="endpoint-pill" id="endpointPill"><?= htmlspecialchars($endpointUrl, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
            </div>
        </div>
        <div class="top-actions">
            <button class="btn" id="btnCopyConfig" type="button">📋 Copy MCP Config</button>
            <button class="btn" id="btnSyncAll" type="button" <?= $isLocal ? '' : 'disabled' ?>>🔄 Sync Upstreams</button>
            <button class="btn" id="btnRefresh" type="button">↻ Refresh</button>
            <a class="btn btn-ghost" href="?format=json" target="_blank" rel="noopener">{ } JSON</a>
        </div>
    </header>

    <?php if (!$isLocal): ?>
    <div class="banner banner-amber">🔒 Running in <strong>Public Read-Only Mode</strong>. Server installation and toggles can only be changed in local mode (<code>proxy.php</code>).</div>
    <?php endif; ?>

    <section class="kpi-grid">
        <div class="kpi">
            <div class="kpi-label">Active Exposed Tools</div>
            <div class="kpi-value" id="kpiExposed">—</div>
            <div class="kpi-sub" id="kpiExposedSub">From connected servers</div>
        </div>
        <div class="kpi">
            <div class="kpi-label">Cache Catalog Servers</div>
            <div class="kpi-value" id="kpiCatalog">—</div>
            <div class="kpi-sub" id="kpiCatalogSub">Installable from mcp-cache</div>
        </div>
        <div class="kpi">
            <div class="kpi-label">Connected Upstreams</div>
            <div class="kpi-value" id="kpiUpstreams">—</div>
            <div class="kpi-sub" id="kpiUpstreamsSub">HTTP/SSE + stdio servers</div>
        </div>
        <div class="kpi">
            <div class="kpi-label">Runtime</div>
            <div class="kpi-value" style="font-size:1.15rem; padding-top:6px;" id="kpiRuntime">—</div>
            <div class="kpi-sub" id="kpiRuntimeSub">Zero bundled MCP servers</div>
        </div>
    </section>

    <nav class="tabs" role="tablist">
        <button class="tab-btn active" data-tab="catalog" type="button">📦 MCP Cache Catalog <span class="tab-count" id="tabCountCatalog">0</span></button>
        <button class="tab-btn" data-tab="upstreams" type="button">🔌 Upstreams &amp; Tools <span class="tab-count" id="tabCountUpstreams">0</span></button>
        <button class="tab-btn" data-tab="community" type="button">🌐 Custom Git MCPs <span class="tab-count" id="tabCountCommunity">0</span></button>
        <button class="tab-btn" data-tab="tour" type="button">🚀 First-Run Check</button>
        <button class="tab-btn" data-tab="setup" type="button">📖 Client Setup &amp; Mode</button>
    </nav>

    <!-- TAB 1: MCP Cache Catalog -->
    <section class="tab-panel active" id="tab-catalog">
        <div class="split-layout">
            <div class="panel-card">
                <h2>Add MCP Cache Source</h2>
                <p class="hint">Connect this proxy to an <code>mcp-cache</code> GitHub repository (or a local clone folder containing <code>catalog.json</code>) to install individual MCP servers on demand.</p>
                <form id="cacheSourceForm">
                    <div class="field">
                        <label for="cacheName">Display Name (optional)</label>
                        <input type="text" id="cacheName" placeholder="e.g. Official MCP Cache" <?= $isLocal ? '' : 'disabled' ?>>
                    </div>
                    <div class="field">
                        <label for="cacheLocation">GitHub Repo URL, catalog.json URL, or Local Folder</label>
                        <input type="text" id="cacheLocation" placeholder="https://github.com/owner/mcp-cache" required <?= $isLocal ? '' : 'disabled' ?>>
                        <div class="sub-hint">Examples: <code>https://github.com/owner/mcp-cache</code> or <code>../mcp-cache</code></div>
                    </div>
                    <div class="field">
                        <label for="cacheBranch">Git Branch</label>
                        <input type="text" id="cacheBranch" value="main" <?= $isLocal ? '' : 'disabled' ?>>
                    </div>
                    <button class="btn btn-primary" type="submit" id="cacheSubmitBtn" <?= $isLocal ? '' : 'disabled' ?>>➕ Connect Cache Catalog</button>
                </form>

                <div id="quickConnectWrap" style="margin-top:14px; padding-top:14px; border-top:1px solid var(--border); display:none;">
                    <div style="font-size:0.82rem; font-weight:600; color:var(--text-muted); margin-bottom:6px;">Quick Connect</div>
                    <div style="font-size:0.78rem; color:var(--text-dim); margin-bottom:9px;">Add the default community catalog (<code>drogueship/mcp-cache</code>) in one click. Nothing is installed until you choose a server.</div>
                    <button class="btn btn-green btn-sm" type="button" data-quick-cache="official" style="width:100%; justify-content:center;" <?= $isLocal ? '' : 'disabled' ?>>⚡ Connect Official MCP Cache</button>
                </div>

                <div style="margin-top:18px; padding-top:14px; border-top:1px solid var(--border);">
                    <div style="font-size:0.82rem; font-weight:600; color:var(--text-muted); margin-bottom:8px;">Connected Cache Sources</div>
                    <div id="cacheSourcesList"></div>
                </div>
            </div>

            <div>
                <div class="toolbar">
                    <input type="text" id="catalogSearch" class="search-input" placeholder="Search installable MCP servers by name, category, or tag...">
                    <span class="badge badge-blue" id="catalogCountBadge">0 available</span>
                </div>
                <div class="card-list" id="catalogList"></div>
            </div>
        </div>
    </section>

    <!-- TAB 2: Upstreams & Tools -->
    <section class="tab-panel" id="tab-upstreams">
        <div class="split-layout">
            <div class="panel-card">
                <h2 id="upFormTitle">Add HTTP / SSE Upstream MCP</h2>
                <p class="hint">Proxy any external Streamable HTTP / SSE MCP server through this single URL.</p>
                <form id="upstreamForm">
                    <input type="hidden" id="upEditId" value="">
                    <div class="field"><label for="upName">Display Name</label><input type="text" id="upName" placeholder="e.g. Docs MCP" required <?= $isLocal ? '' : 'disabled' ?>></div>
                    <div class="field"><label for="upUrl">MCP Endpoint URL</label><input type="url" id="upUrl" placeholder="http://127.0.0.1:8090/mcp" required <?= $isLocal ? '' : 'disabled' ?>></div>
                    <div class="field"><label for="upPrefix">Tool Name Prefix</label><input type="text" id="upPrefix" placeholder="e.g. docs" <?= $isLocal ? '' : 'disabled' ?>></div>
                    <div class="field"><label for="upAuth">Authorization Header (optional)</label><input type="password" id="upAuth" placeholder="Bearer token" autocomplete="off" <?= $isLocal ? '' : 'disabled' ?>></div>
                    <div class="field"><label for="upNotes">Notes (optional)</label><input type="text" id="upNotes" placeholder="What does this server do?" <?= $isLocal ? '' : 'disabled' ?>></div>
                    <label class="check-row"><input type="checkbox" id="upEnabled" checked <?= $isLocal ? '' : 'disabled' ?>><span>Enabled</span></label>
                    <label class="check-row"><input type="checkbox" id="upPublic" <?= $isLocal ? '' : 'disabled' ?>><span>Expose in Public Mode (<code>public.php</code>)</span></label>
                    <div style="display:flex; gap:8px; margin-top:12px;">
                        <button class="btn btn-primary" type="submit" id="upSubmitBtn" <?= $isLocal ? '' : 'disabled' ?>>➕ Add &amp; Discover Tools</button>
                        <button class="btn" type="button" id="upCancelEdit" style="display:none;">Cancel</button>
                    </div>
                </form>
            </div>
            <div>
                <div class="toolbar">
                    <div style="font-weight:600; color:var(--text-muted);">Active HTTP &amp; Installed Stdio MCP Servers</div>
                    <button class="btn btn-sm" id="btnSyncAll2" type="button" <?= $isLocal ? '' : 'disabled' ?>>🔄 Sync All</button>
                </div>
                <div class="card-list" id="upstreamsList"></div>
            </div>
        </div>
    </section>

    <!-- TAB 3: Custom Git MCPs -->
    <section class="tab-panel" id="tab-community">
        <div class="split-layout">
            <div class="panel-card">
                <h2>Clone Custom Git MCP Server</h2>
                <p class="hint">Clone any third-party Python or Node.js stdio MCP repository directly into <code>installed_mcps/</code>.</p>
                <form id="communityForm">
                    <div class="field"><label for="commGitUrl">Git Repository URL</label><input type="text" id="commGitUrl" placeholder="https://github.com/owner/some-mcp.git" required <?= $isLocal ? '' : 'disabled' ?>></div>
                    <div class="field"><label for="commFolder">Folder Name (optional)</label><input type="text" id="commFolder" placeholder="auto-derived" <?= $isLocal ? '' : 'disabled' ?>></div>
                    <div class="field"><label for="commNotes">Notes (optional)</label><input type="text" id="commNotes" placeholder="Purpose" <?= $isLocal ? '' : 'disabled' ?>></div>
                    <button class="btn btn-primary" type="submit" id="commSubmitBtn" <?= $isLocal ? '' : 'disabled' ?>>⬇ Git Clone &amp; Add</button>
                </form>
            </div>
            <div>
                <div class="card-list" id="communityList"></div>
                <div id="blocklistWrap" style="margin-top:18px; display:none;">
                    <div style="font-size:0.88rem; font-weight:600; color:#fca5a5; margin-bottom:8px;">Removed / Local Blocklist Log</div>
                    <div class="card-list" id="blocklistList"></div>
                </div>
            </div>
        </div>
    </section>

    <!-- TAB 4: First-Run Check -->
    <section class="tab-panel" id="tab-tour">
        <div class="toolbar">
            <div style="font-weight:600;">Proxy Runtime Readiness</div>
            <button class="btn btn-sm" id="btnTourRecheck" type="button">🔍 Re-check Runtimes</button>
        </div>
        <div class="env-grid" id="tourEnvGrid"></div>
        <div class="card-list" id="tourStepsList"></div>
    </section>

    <!-- TAB 5: Client Setup & Exposure Mode -->
    <section class="tab-panel" id="tab-setup">
        <div class="panel-card" style="margin-bottom:16px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
                <div>
                    <h2>Tool Exposure Mode (<code>tools/list</code>)</h2>
                    <p class="hint" style="margin-bottom:0;"><strong>Full</strong> lists every enabled tool upfront. <strong>Compact ("See More")</strong> lists only pinned tools plus <code>mcp_discover_tools</code> &amp; <code>mcp_call_tool</code>.</p>
                </div>
                <div style="display:flex; gap:8px;">
                    <button class="btn btn-sm" id="btnExposureFull" type="button" <?= $isLocal ? '' : 'disabled' ?>>📋 Full List</button>
                    <button class="btn btn-sm" id="btnExposureCompact" type="button" <?= $isLocal ? '' : 'disabled' ?>>🔎 Compact ("See More")</button>
                </div>
            </div>
        </div>
        <div class="split-layout">
            <div class="panel-card">
                <h2>MCP Client JSON Config</h2>
                <div class="code-box">
                    <button class="btn btn-sm copy-float" type="button" data-copy="snippetClient">Copy</button>
                    <pre id="snippetClient"></pre>
                </div>
            </div>
            <div class="panel-card">
                <h2>Quick JSON-RPC Test (PowerShell)</h2>
                <div class="code-box">
                    <button class="btn btn-sm copy-float" type="button" data-copy="snippetPs">Copy</button>
                    <pre id="snippetPs"></pre>
                </div>
            </div>
        </div>
    </section>
</div>

<!-- Tool Inspector Modal -->
<div class="modal-backdrop" id="toolModal">
    <div class="modal">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:10px;">
            <h3 id="modalToolName" style="margin:0; font-family:var(--mono);">tool</h3>
            <button class="btn btn-sm" id="modalClose" type="button">✕ Close</button>
        </div>
        <p id="modalDesc" class="hint"></p>
        <div class="field"><label>Input Schema</label><div class="code-box"><pre id="modalSchema"></pre></div></div>
        <div class="field"><label for="modalArgs">Test Arguments (JSON)</label><textarea id="modalArgs" rows="4" style="font-family:var(--mono);">{}</textarea></div>
        <button class="btn btn-green" id="modalRunBtn" type="button">▶ Run Tool via MCP</button>
        <div id="modalResult" class="result-box" style="display:none;"></div>
    </div>
</div>

<!-- Stdio Server Config & Env Modal -->
<div class="modal-backdrop" id="stdioConfigModal">
    <div class="modal">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
            <h3 id="stdioModalTitle" style="margin:0;">Configure Stdio Server</h3>
            <button class="btn btn-sm" id="stdioModalClose" type="button">✕ Close</button>
        </div>
        <div id="stdioModalCmd" class="item-url" style="margin-bottom:14px;"></div>
        <form id="stdioConfigForm">
            <input type="hidden" id="stdioEditId" value="">
            <div style="display:grid; grid-template-columns: 1fr 1fr; gap: 10px;">
                <div class="field"><label for="stdioEditName">Display Name</label><input type="text" id="stdioEditName" required></div>
                <div class="field"><label for="stdioEditPrefix">Tool Name Prefix</label><input type="text" id="stdioEditPrefix" placeholder="e.g. citadel"></div>
            </div>
            <label class="check-row"><input type="checkbox" id="stdioEditPublic"><span>Expose in Public Mode (<code>public.php</code>)</span></label>

            <div style="margin-top:14px; padding-top:12px; border-top:1px solid var(--border);">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:8px;">
                    <label style="font-size:0.84rem; font-weight:600; color:var(--text);">Environment Variables</label>
                    <button class="btn btn-sm" id="btnAddEnvRow" type="button">➕ Add Variable</button>
                </div>
                <div id="stdioEnvHintsWrap" style="display:none; margin-bottom:10px;">
                    <div style="font-size:0.75rem; color:var(--text-muted);">Detected in server code (click to add):</div>
                    <div class="chip-bar" id="stdioEnvHints"></div>
                </div>
                <div id="stdioEnvRows"></div>
                <div class="sub-hint">Secret values (<code>*_TOKEN</code>, <code>*_PASSWORD</code>, <code>*_KEY</code>, etc.) are masked in the UI. Leave a masked field blank to keep its saved value.</div>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:16px; padding-top:12px; border-top:1px solid var(--border);">
                <button class="btn" id="stdioModalCancel" type="button">Cancel</button>
                <button class="btn btn-primary" id="stdioSaveBtn" type="submit">💾 Save &amp; Sync</button>
            </div>
        </form>
    </div>
</div>

<div class="toast-wrap" id="toastWrap"></div>

<script>
(() => {
    let stateData = <?= $bootstrapJson ?>;
    let tourData = null;
    let catalogQuery = '';
    let inspectingTool = null;

    const $ = (id) => document.getElementById(id);
    const apiBase = window.location.pathname || '/';

    function toast(msg, type = 'ok') {
        const el = document.createElement('div');
        el.className = 'toast ' + type;
        el.textContent = msg;
        $('toastWrap').appendChild(el);
        setTimeout(() => el.remove(), 3600);
    }
    function esc(s) {
        return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    async function apiCall(action, payload = null) {
        const isPost = payload !== null;
        const opts = { method: isPost ? 'POST' : 'GET', headers: { 'Accept': 'application/json', 'X-Santa-Dashboard': '1' } };
        if (isPost) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(payload); }
        const res = await fetch(apiBase + '?ui_api=' + encodeURIComponent(action), opts);
        const data = await res.json().catch(() => ({ ok: false, error: 'Invalid JSON (' + res.status + ')' }));
        if (!res.ok || data.ok === false) throw new Error(data.error || ('HTTP ' + res.status));
        return data;
    }

    function renderAll() {
        const s = stateData.summary || {};
        const isLocal = stateData.mode === 'local';
        const expMode = stateData.tool_exposure_mode || 'full';

        $('kpiExposed').textContent = expMode === 'compact' ? `${s.listed_total} / ${s.exposed_total}` : String(s.exposed_total ?? 0);
        $('kpiExposedSub').textContent = expMode === 'compact' ? `Compact mode · ${s.upstream_tools_enabled} proxied tools` : `${s.upstream_tools_enabled} proxied + ${s.proxy_tools_enabled} proxy helper`;
        $('kpiCatalog').textContent = `${s.catalog_installed_total ?? 0} / ${s.catalog_servers_total ?? 0}`;
        $('kpiCatalogSub').textContent = `${s.catalog_sources_total ?? 0} cache catalog source(s)`;
        $('kpiUpstreams').textContent = `${s.upstreams_enabled ?? 0} / ${s.upstreams_total ?? 0}`;
        $('kpiUpstreamsSub').textContent = `${s.upstream_tools_enabled ?? 0} proxied tools enabled`;
        $('kpiRuntime').textContent = `PHP ${stateData.php_version}`;
        $('kpiRuntimeSub').textContent = `${stateData.os_family} · ${isLocal ? 'Loopback only' : 'Bearer auth'}`;

        $('tabCountCatalog').textContent = String(s.catalog_servers_total ?? 0);
        $('tabCountUpstreams').textContent = String(s.upstreams_total ?? 0);
        $('tabCountCommunity').textContent = String(s.community_total ?? 0);

        $('btnExposureFull').classList.toggle('btn-primary', expMode !== 'compact');
        $('btnExposureCompact').classList.toggle('btn-primary', expMode === 'compact');

        renderCatalog();
        renderUpstreams();
        renderCommunity();
        renderSetup();
        if (tourData) renderTour();
    }

    const OFFICIAL_CACHE_URL = 'https://github.com/drogueship/mcp-cache';

    function hasOfficialCache(sources) {
        return (sources || []).some((src) => {
            const norm = String(src.location || '').trim().toLowerCase().replace(/\.git$/i, '').replace(/\/+$/, '');
            return norm === 'https://github.com/drogueship/mcp-cache' || norm === 'https://www.github.com/drogueship/mcp-cache';
        });
    }

    function renderCatalog() {
        const isLocal = stateData.mode === 'local';
        const sources = stateData.catalog_sources || [];
        const servers = stateData.catalog_servers || [];
        const officialConnected = hasOfficialCache(sources);

        $('quickConnectWrap').style.display = (!officialConnected && isLocal) ? 'block' : 'none';
        const quickBtn = $('quickConnectWrap').querySelector('[data-quick-cache="official"]');
        if (quickBtn) {
            quickBtn.disabled = !isLocal;
            quickBtn.textContent = '⚡ Connect Official MCP Cache';
        }

        $('cacheSourcesList').innerHTML = sources.length === 0
            ? '<div style="font-size:0.8rem; color:var(--text-dim);">No cache sources connected yet. Use Quick Connect above or add any <code>mcp-cache</code> repo URL / local path.</div>'
            : sources.map((src) => `
                <div class="item-card" style="padding:10px 12px; margin-bottom:8px;">
                    <div class="item-top">
                        <div>
                            <div class="item-title" style="font-size:0.86rem;">
                                <span>${esc(src.name)}</span>
                                ${src.ok ? `<span class="badge badge-green">${src.count} servers</span>` : '<span class="badge badge-red">Error</span>'}
                            </div>
                            <div class="item-url">${esc(src.location)}</div>
                            ${src.error ? `<div style="color:#fca5a5; font-size:0.76rem; margin-top:4px;">${esc(src.error)}</div>` : ''}
                        </div>
                        <button class="btn btn-sm btn-danger" type="button" data-del-source="${esc(src.id)}" ${isLocal ? '' : 'disabled'}>✕</button>
                    </div>
                </div>
            `).join('');

        const q = catalogQuery.trim().toLowerCase();
        const filtered = servers.filter((srv) => {
            if (!q) return true;
            const hay = `${srv.id} ${srv.name} ${srv.category} ${srv.description} ${(srv.tags || []).join(' ')}`.toLowerCase();
            return hay.includes(q);
        });
        $('catalogCountBadge').textContent = `${filtered.length} available`;

        if (filtered.length === 0) {
            if (sources.length === 0) {
                $('catalogList').innerHTML = `
                    <div class="empty-box">
                        <div style="font-size:1.7rem; margin-bottom:6px;">📦</div>
                        <div style="font-weight:600; color:var(--text);">No MCP Cache connected yet</div>
                        <div style="font-size:0.84rem; margin-top:6px; max-width:520px; margin-left:auto; margin-right:auto;">This proxy starts clean with zero bundled servers. Connect the official <code>drogueship/mcp-cache</code> catalog in one click to browse installable MCP servers, or add your own repo/folder on the left.</div>
                        ${isLocal ? `<div style="margin-top:14px;"><button class="btn btn-primary" type="button" data-quick-cache="official">⚡ Connect Official MCP Cache (drogueship/mcp-cache)</button></div>` : ''}
                    </div>`;
            } else {
                $('catalogList').innerHTML = `
                    <div class="empty-box">
                        <div style="font-size:1.7rem; margin-bottom:6px;">📦</div>
                        <div style="font-weight:600; color:var(--text);">No matching MCP servers found</div>
                        <div style="font-size:0.84rem; margin-top:4px;">${q ? 'Try clearing your search filter.' : 'Connected cache source returned no servers.'}</div>
                    </div>`;
            }
            return;
        }

        $('catalogList').innerHTML = filtered.map((srv) => {
            const statusBadge = srv.loaded
                ? (srv.load_status === 'online' ? `<span class="badge badge-green">● Loaded (${srv.loaded_tools_count} tools)</span>` : '<span class="badge badge-red">● Load Error</span>')
                : (srv.installed ? '<span class="badge badge-blue">Installed</span>' : '<span class="badge badge-muted">Not Installed</span>');
            const modeBadge = srv.default_mode ? `<span class="badge badge-amber">default: ${esc(srv.default_mode)}</span>` : '';
            return `
            <div class="item-card">
                <div class="item-top">
                    <div style="flex:1; min-width:0;">
                        <div class="item-title">
                            <span>${esc(srv.icon || '📦')} ${esc(srv.name || srv.id)}</span>
                            ${statusBadge}
                            <span class="badge badge-purple">${esc(srv.category || 'mcp')}</span>
                            ${srv.version ? `<span class="badge badge-muted">v${esc(srv.version)}</span>` : ''}
                            ${modeBadge}
                        </div>
                        <div class="item-desc">${esc(srv.description || '')}</div>
                        <div class="item-url" style="margin-top:5px;">id: ${esc(srv.id)} · path: ${esc(srv.path)} ${srv.default_prefix ? '· prefix: ' + esc(srv.default_prefix) + '__' : ''}</div>
                        ${srv.load_error ? `<div style="color:#fca5a5; font-size:0.78rem; margin-top:5px;">${esc(srv.load_error)}</div>` : ''}
                    </div>
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        ${!srv.installed ? `
                            <button class="btn btn-sm btn-primary" type="button" data-install-srv="${esc(srv.id)}" data-source-id="${esc(srv.source_id)}" ${isLocal ? '' : 'disabled'}>⬇ Install &amp; Load</button>
                        ` : `
                            ${srv.upstream_id ? `<button class="btn btn-sm" type="button" data-config-stdio="${esc(srv.upstream_id)}" ${isLocal ? '' : 'disabled'}>⚙ Config / Env</button>` : ''}
                            <button class="btn btn-sm" type="button" data-setup-srv="${esc(srv.id)}" ${isLocal ? '' : 'disabled'}>⚙ Setup .venv</button>
                            <label class="switch" title="Load/Unload ${esc(srv.id)} into proxy">
                                <input type="checkbox" data-load-srv="${esc(srv.id)}" ${srv.loaded ? 'checked' : ''} ${isLocal ? '' : 'disabled'}>
                                <span class="slider"></span>
                            </label>
                            <button class="btn btn-sm btn-danger" type="button" data-uninstall-srv="${esc(srv.id)}" ${isLocal ? '' : 'disabled'}>Uninstall</button>
                        `}
                    </div>
                </div>
            </div>`;
        }).join('');
    }

    function renderUpstreams() {
        const isLocal = stateData.mode === 'local';
        const ups = stateData.upstreams || [];
        const disabledSet = new Set(stateData.disabled_tools || []);

        if (ups.length === 0) {
            $('upstreamsList').innerHTML = `
                <div class="empty-box">
                    <div style="font-size:1.7rem; margin-bottom:6px;">🔌</div>
                    <div style="font-weight:600; color:var(--text);">No MCP servers connected yet</div>
                    <div style="font-size:0.84rem; margin-top:4px;">Install a server from the <strong>MCP Cache Catalog</strong> tab, clone a Git MCP, or add an HTTP/SSE upstream on the left.</div>
                </div>`;
            return;
        }

        $('upstreamsList').innerHTML = ups.map((up) => {
            const tools = up.cached_tools || [];
            const statusBadge = up.last_status === 'online'
                ? `<span class="badge badge-green">● Online${up.last_latency_ms != null ? ' · ' + up.last_latency_ms + 'ms' : ''}</span>`
                : (up.last_status === 'error' ? '<span class="badge badge-red">● Error</span>' : '<span class="badge badge-muted">Unchecked</span>');

            return `
            <div class="item-card ${up.enabled ? '' : 'dimmed'}">
                <div class="item-top">
                    <div style="flex:1; min-width:0;">
                        <div class="item-title">
                            <span>${esc(up.name)}</span>
                            ${statusBadge}
                            <span class="badge ${up.transport === 'stdio' ? 'badge-amber' : 'badge-blue'}">${esc(up.transport || 'http')}</span>
                            ${up.prefix ? `<span class="badge badge-purple">${esc(up.prefix)}__</span>` : ''}
                            ${up.expose_in_public ? '<span class="badge badge-blue">Public</span>' : ''}
                        </div>
                        <div class="item-url">${esc(up.transport === 'stdio' ? (up.command_preview || up.url) : up.url)}</div>
                        ${up.last_error ? `<div style="color:#fca5a5; font-size:0.78rem; margin-top:5px;">${esc(up.last_error)}</div>` : ''}
                    </div>
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        <button class="btn btn-sm" type="button" data-sync-up="${esc(up.id)}" ${isLocal ? '' : 'disabled'}>🔄 Sync</button>
                        ${up.transport === 'stdio'
                            ? `<button class="btn btn-sm" type="button" data-config-stdio="${esc(up.id)}" ${isLocal ? '' : 'disabled'}>⚙ Config${up.env_count ? ` (${up.env_count} env)` : ''}</button>`
                            : `<button class="btn btn-sm" type="button" data-edit-up="${esc(up.id)}" ${isLocal ? '' : 'disabled'}>✎ Edit</button>`}
                        <button class="btn btn-sm btn-danger" type="button" data-del-up="${esc(up.id)}" ${isLocal ? '' : 'disabled'}>✕</button>
                        <label class="switch"><input type="checkbox" data-toggle-up="${esc(up.id)}" ${up.enabled ? 'checked' : ''} ${isLocal ? '' : 'disabled'}><span class="slider"></span></label>
                    </div>
                </div>
                <details style="margin-top:10px;" ${tools.length > 0 && tools.length <= 8 ? 'open' : ''}>
                    <summary style="cursor:pointer; font-size:0.82rem; color:var(--text-muted);">Tools (${tools.length})</summary>
                    <div style="margin-top:6px;">
                        ${tools.length === 0 ? '<div style="font-size:0.78rem; color:var(--text-dim);">No tools cached yet. Click Sync.</div>' : tools.map((rt) => {
                            const exposed = rt.exposed_name || rt.name;
                            const isOn = !disabledSet.has(exposed);
                            return `
                            <div class="tool-row">
                                <div style="min-width:0; flex:1;">
                                    <div class="tool-name">${esc(exposed)}</div>
                                    <div class="tool-desc">${esc(rt.description || '')}</div>
                                </div>
                                <div style="display:flex; align-items:center; gap:8px;">
                                    <button class="btn btn-sm" type="button" data-inspect-up="${esc(up.id)}" data-inspect-tool="${esc(exposed)}">Test</button>
                                    <label class="switch"><input type="checkbox" data-toggle-tool="${esc(exposed)}" ${isOn ? 'checked' : ''} ${(!isLocal || !up.enabled) ? 'disabled' : ''}><span class="slider"></span></label>
                                </div>
                            </div>`;
                        }).join('')}
                    </div>
                </details>
            </div>`;
        }).join('');
    }

    function renderCommunity() {
        const isLocal = stateData.mode === 'local';
        const repos = stateData.community_mcps || [];
        const blocked = stateData.blocklist || [];

        $('communityList').innerHTML = repos.length === 0
            ? '<div class="empty-box">No custom Git MCP repositories cloned in <code>installed_mcps/</code>.</div>'
            : repos.map((r) => `
                <div class="item-card">
                    <div class="item-top">
                        <div style="flex:1; min-width:0;">
                            <div class="item-title">
                                <span>🌐 ${esc(r.folder)}</span>
                                ${r.loaded ? `<span class="badge badge-green">● Loaded (${r.loaded_tools_count})</span>` : '<span class="badge badge-muted">Unloaded</span>'}
                                <span class="badge badge-purple">${esc(r.stack)}</span>
                            </div>
                            ${r.git_url ? `<div class="item-url">${esc(r.git_url)}</div>` : ''}
                            ${r.description ? `<div class="item-desc">${esc(r.description)}</div>` : ''}
                        </div>
                        <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                            ${r.stdio_supported ? `<label class="switch"><input type="checkbox" data-load-comm="${esc(r.folder)}" ${r.loaded ? 'checked' : ''} ${isLocal ? '' : 'disabled'}><span class="slider"></span></label>` : ''}
                            <button class="btn btn-sm" type="button" data-setup-comm="${esc(r.folder)}" ${isLocal ? '' : 'disabled'}>⚙ Setup</button>
                            ${r.has_git ? `<button class="btn btn-sm" type="button" data-pull-comm="${esc(r.folder)}" ${isLocal ? '' : 'disabled'}>⬇ Pull</button>` : ''}
                            <button class="btn btn-sm btn-danger" type="button" data-del-comm="${esc(r.folder)}" ${isLocal ? '' : 'disabled'}>Remove</button>
                        </div>
                    </div>
                </div>`).join('');

        $('blocklistWrap').style.display = blocked.length ? 'block' : 'none';
        $('blocklistList').innerHTML = blocked.map((b) => `
            <div class="item-card" style="padding:10px 14px;">
                <div class="item-title" style="font-size:0.86rem;"><span>${esc(b.folder)}</span><span class="badge badge-red">Removed</span></div>
                <div class="item-desc">${esc(b.reason || '')} ${b.git_url ? '· ' + esc(b.git_url) : ''}</div>
            </div>`).join('');
    }

    function renderTour() {
        const env = (tourData && tourData.environment) || {};
        const py = env.python || {};
        $('tourEnvGrid').innerHTML = `
            <div class="kpi"><div class="kpi-label">PHP</div><div class="kpi-value" style="font-size:1.1rem;">${esc(env.php ? env.php.version : stateData.php_version)}</div><div class="kpi-sub">${env.php && env.php.curl ? 'cURL OK' : 'Stream fallback'}</div></div>
            <div class="kpi"><div class="kpi-label">Python (stdio bridge)</div><div class="kpi-value" style="font-size:1.1rem;">${py.found ? ('Python ' + esc(py.version)) : 'Missing'}</div><div class="kpi-sub">${py.mcp_installed ? 'mcp package found' : 'per-server .venv supported'}</div></div>
            <div class="kpi"><div class="kpi-label">Git</div><div class="kpi-value" style="font-size:1.1rem;">${env.git && env.git.found ? 'Installed' : 'Missing'}</div><div class="kpi-sub">Needed for GitHub installs</div></div>
            <div class="kpi"><div class="kpi-label">Node.js</div><div class="kpi-value" style="font-size:1.1rem;">${env.node && env.node.found ? 'Installed' : 'Optional'}</div><div class="kpi-sub">For JS/TS stdio MCPs</div></div>
        `;
        $('tourStepsList').innerHTML = ((tourData && tourData.steps) || []).map((st) => `
            <div class="item-card">
                <div class="item-title"><span>${st.completed ? '✅' : '▸'} ${esc(st.number)}. ${esc(st.title)}</span></div>
                <div class="item-desc">${esc(st.summary)}</div>
            </div>`).join('');
    }

    function renderSetup() {
        const url = stateData.endpoint_url || window.location.origin + '/';
        $('snippetClient').textContent = JSON.stringify({
            mcpServers: { 'mcp-proxy': { type: 'http', url: url } }
        }, null, 2);
        $('snippetPs').textContent = `$body = '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'\nInvoke-RestMethod -Method Post -Uri "${url}" -ContentType "application/json" -Body $body`;
    }

    async function loadTour() {
        try {
            const res = await apiCall('first_run_check');
            tourData = res.tour;
            renderTour();
        } catch (err) {
            toast(err.message, 'err');
        }
    }

    // Tab switching
    document.querySelectorAll('.tab-btn').forEach((btn) => {
        btn.addEventListener('click', () => {
            const tab = btn.dataset.tab;
            document.querySelectorAll('.tab-btn').forEach((b) => b.classList.toggle('active', b === btn));
            document.querySelectorAll('.tab-panel').forEach((p) => p.classList.toggle('active', p.id === 'tab-' + tab));
            if (tab === 'tour' && !tourData) loadTour();
        });
    });

    $('catalogSearch').addEventListener('input', (e) => { catalogQuery = e.target.value; renderCatalog(); });
    $('btnRefresh').addEventListener('click', async () => { try { stateData = (await apiCall('state')).state; renderAll(); toast('Refreshed'); } catch (e) { toast(e.message, 'err'); } });
    $('btnCopyConfig').addEventListener('click', () => { navigator.clipboard.writeText($('snippetClient').textContent); toast('MCP config copied'); });
    $('btnTourRecheck').addEventListener('click', loadTour);

    async function syncAll() {
        try { const r = await apiCall('sync_all_upstreams', {}); stateData = r.state; renderAll(); toast(`Synced ${r.synced} upstream(s)`); }
        catch (e) { toast(e.message, 'err'); }
    }
    $('btnSyncAll').addEventListener('click', syncAll);
    $('btnSyncAll2').addEventListener('click', syncAll);

    $('btnExposureFull').addEventListener('click', async () => { try { stateData = (await apiCall('set_exposure_mode', { mode: 'full' })).state; renderAll(); toast('Switched to Full List mode'); } catch (e) { toast(e.message, 'err'); } });
    $('btnExposureCompact').addEventListener('click', async () => { try { stateData = (await apiCall('set_exposure_mode', { mode: 'compact' })).state; renderAll(); toast('Switched to Compact ("See More") mode'); } catch (e) { toast(e.message, 'err'); } });

    $('cacheSourceForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = $('cacheSubmitBtn');
        const prevText = btn.textContent;
        btn.disabled = true;
        btn.textContent = '⏳ Connecting...';
        try {
            const r = await apiCall('add_cache_source', {
                name: $('cacheName').value.trim(),
                location: $('cacheLocation').value.trim(),
                branch: $('cacheBranch').value.trim() || 'main',
            });
            stateData = r.state;
            $('cacheName').value = '';
            $('cacheLocation').value = '';
            renderAll();
            toast(`Connected cache source (${r.discovered} servers discovered)`);
        } catch (err) {
            toast(err.message, 'err');
        } finally {
            btn.disabled = stateData.mode !== 'local';
            btn.textContent = prevText;
        }
    });

    $('upstreamForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
            const r = await apiCall('save_upstream', {
                id: $('upEditId').value,
                name: $('upName').value.trim(),
                url: $('upUrl').value.trim(),
                prefix: $('upPrefix').value.trim(),
                auth_header: $('upAuth').value.trim(),
                notes: $('upNotes').value.trim(),
                enabled: $('upEnabled').checked,
                expose_in_public: $('upPublic').checked,
            });
            stateData = r.state;
            $('upstreamForm').reset();
            $('upEditId').value = '';
            $('upCancelEdit').style.display = 'none';
            renderAll();
            toast(r.probe && r.probe.ok ? `Upstream online (${r.probe.tools.length} tools)` : 'Saved upstream (check status)');
        } catch (err) { toast(err.message, 'err'); }
    });

    $('upCancelEdit').addEventListener('click', () => { $('upstreamForm').reset(); $('upEditId').value = ''; $('upCancelEdit').style.display = 'none'; });

    $('communityForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        try {
            const r = await apiCall('add_community_mcp', {
                git_url: $('commGitUrl').value.trim(),
                folder: $('commFolder').value.trim(),
                notes: $('commNotes').value.trim(),
                clone_now: true,
            });
            stateData = r.state;
            $('communityForm').reset();
            renderAll();
            toast('Cloned custom Git MCP repository');
        } catch (err) { toast(err.message, 'err'); }
    });

    // Delegated clicks & toggles
    document.body.addEventListener('click', async (e) => {
        const copyTarget = e.target.closest('[data-copy]');
        if (copyTarget) {
            navigator.clipboard.writeText($(copyTarget.dataset.copy).textContent);
            toast('Copied to clipboard');
            return;
        }
        const quickCache = e.target.closest('[data-quick-cache="official"]');
        if (quickCache) {
            const allBtns = document.querySelectorAll('[data-quick-cache="official"]');
            allBtns.forEach((b) => { b.disabled = true; b.textContent = '⏳ Connecting...'; });
            try {
                const r = await apiCall('add_cache_source', {
                    name: 'Official MCP Cache',
                    location: OFFICIAL_CACHE_URL,
                    branch: 'main',
                });
                stateData = r.state;
                renderAll();
                toast(`Connected Official MCP Cache (${r.discovered} servers discovered)`);
            } catch (err) {
                toast(err.message, 'err');
                renderAll();
            }
            return;
        }
        const delSrc = e.target.closest('[data-del-source]');
        if (delSrc) {
            try { stateData = (await apiCall('delete_cache_source', { id: delSrc.dataset.delSource })).state; renderAll(); toast('Removed cache source'); }
            catch (err) { toast(err.message, 'err'); }
            return;
        }
        const instBtn = e.target.closest('[data-install-srv]');
        if (instBtn) {
            instBtn.disabled = true;
            instBtn.textContent = '⏳ Installing...';
            try {
                const r = await apiCall('install_cache_server', {
                    id: instBtn.dataset.installSrv,
                    source_id: instBtn.dataset.sourceId || '',
                    auto_setup: false,
                    auto_load: true,
                });
                stateData = r.state;
                renderAll();
                toast(r.probe && r.probe.ok ? `Installed & loaded (${r.probe.tools.length} tools)` : 'Installed! Run Setup .venv if dependencies are needed.');
            } catch (err) { toast(err.message, 'err'); renderAll(); }
            return;
        }
        const setupSrv = e.target.closest('[data-setup-srv]');
        if (setupSrv) {
            setupSrv.disabled = true;
            setupSrv.textContent = '⏳ Building .venv...';
            try {
                const r = await apiCall('setup_cache_server', { id: setupSrv.dataset.setupSrv });
                stateData = r.state;
                renderAll();
                toast(r.setup && r.setup.step ? `Setup done: ${r.setup.step}` : 'Setup complete');
            } catch (err) { toast(err.message, 'err'); renderAll(); }
            return;
        }
        const uninstSrv = e.target.closest('[data-uninstall-srv]');
        if (uninstSrv) {
            if (!confirm(`Uninstall '${uninstSrv.dataset.uninstallSrv}' from installed_mcps/?`)) return;
            try { stateData = (await apiCall('uninstall_cache_server', { id: uninstSrv.dataset.uninstallSrv })).state; renderAll(); toast('Uninstalled server'); }
            catch (err) { toast(err.message, 'err'); }
            return;
        }
        const syncUp = e.target.closest('[data-sync-up]');
        if (syncUp) {
            try { const r = await apiCall('sync_upstream', { id: syncUp.dataset.syncUp }); stateData = r.state; renderAll(); toast(r.probe && r.probe.ok ? `Synced (${r.probe.tools.length} tools)` : (r.probe?.error || 'Sync failed'), r.probe?.ok ? 'ok' : 'err'); }
            catch (err) { toast(err.message, 'err'); }
            return;
        }
        const editUp = e.target.closest('[data-edit-up]');
        if (editUp) {
            const up = (stateData.upstreams || []).find((u) => u.id === editUp.dataset.editUp);
            if (up) {
                $('upEditId').value = up.id;
                $('upName').value = up.name || '';
                $('upUrl').value = up.url || '';
                $('upPrefix').value = up.prefix || '';
                $('upNotes').value = up.notes || '';
                $('upEnabled').checked = !!up.enabled;
                $('upPublic').checked = !!up.expose_in_public;
                $('upCancelEdit').style.display = 'inline-flex';
            }
            return;
        }
        const configStdio = e.target.closest('[data-config-stdio]');
        if (configStdio) {
            openStdioConfigModal(configStdio.dataset.configStdio);
            return;
        }
        const hintChip = e.target.closest('[data-add-env-hint]');
        if (hintChip) {
            const key = hintChip.dataset.addEnvHint;
            const isSec = hintChip.dataset.hintSecret === '1';
            const rows = Array.from($('stdioEnvRows').querySelectorAll('.env-row'));
            const existingRow = rows.find((r) => r.querySelector('input[data-env-key]')?.value.trim() === key);
            if (existingRow) {
                existingRow.querySelector('input[data-env-val]')?.focus();
            } else {
                const blankRow = rows.find((r) =>
                    r.querySelector('input[data-env-key]')?.value.trim() === ''
                    && r.querySelector('input[data-env-val]')?.value === ''
                    && r.dataset.keepExisting !== '1'
                );
                if (blankRow) {
                    blankRow.remove();
                }
                addStdioEnvRow({ key, value: '', is_secret: isSec, has_value: false, preview: '' }, true);
            }
            return;
        }
        const toggleSecretBtn = e.target.closest('[data-toggle-env-vis]');
        if (toggleSecretBtn) {
            const valInp = toggleSecretBtn.closest('.env-row')?.querySelector('input[data-env-val]');
            if (valInp) {
                valInp.type = valInp.type === 'password' ? 'text' : 'password';
                toggleSecretBtn.textContent = valInp.type === 'password' ? '👁' : '🙈';
            }
            return;
        }
        const removeEnvBtn = e.target.closest('[data-remove-env-row]');
        if (removeEnvBtn) {
            removeEnvBtn.closest('.env-row')?.remove();
            return;
        }
        const delUp = e.target.closest('[data-del-up]');
        if (delUp) {
            if (!confirm('Remove this upstream server from proxy config?')) return;
            try { stateData = (await apiCall('delete_upstream', { id: delUp.dataset.delUp })).state; renderAll(); toast('Removed upstream'); }
            catch (err) { toast(err.message, 'err'); }
            return;
        }
        const setupComm = e.target.closest('[data-setup-comm]');
        if (setupComm) {
            setupComm.disabled = true;
            try { const r = await apiCall('setup_community_mcp', { folder: setupComm.dataset.setupComm }); stateData = r.state; renderAll(); toast('Setup complete'); }
            catch (err) { toast(err.message, 'err'); renderAll(); }
            return;
        }
        const pullComm = e.target.closest('[data-pull-comm]');
        if (pullComm) {
            try { const r = await apiCall('pull_community_mcp', { folder: pullComm.dataset.pullComm }); stateData = r.state; renderAll(); toast('Pulled latest changes'); }
            catch (err) { toast(err.message, 'err'); }
            return;
        }
        const delComm = e.target.closest('[data-del-comm]');
        if (delComm) {
            const reason = prompt(`Remove '${delComm.dataset.delComm}' from installed_mcps/? Reason (optional):`, 'Removed via dashboard');
            if (reason === null) return;
            try { stateData = (await apiCall('delete_community_mcp', { folder: delComm.dataset.delComm, reason, delete_files: true })).state; renderAll(); toast('Removed custom MCP'); }
            catch (err) { toast(err.message, 'err'); }
            return;
        }
        const inspectBtn = e.target.closest('[data-inspect-tool]');
        if (inspectBtn) {
            const up = (stateData.upstreams || []).find((u) => u.id === inspectBtn.dataset.inspectUp);
            const tool = up && (up.cached_tools || []).find((t) => (t.exposed_name || t.name) === inspectBtn.dataset.inspectTool);
            if (tool) {
                inspectingTool = tool.exposed_name || tool.name;
                $('modalToolName').textContent = inspectingTool;
                $('modalDesc').textContent = tool.description || '';
                $('modalSchema').textContent = JSON.stringify(tool.inputSchema || {}, null, 2);
                $('modalArgs').value = '{}';
                $('modalResult').style.display = 'none';
                $('toolModal').classList.add('open');
            }
        }
    });

    document.body.addEventListener('change', async (e) => {
        const el = e.target;
        if (el.dataset.loadSrv) {
            try { const r = await apiCall('load_cache_server', { id: el.dataset.loadSrv, enabled: el.checked }); stateData = r.state; renderAll(); toast(el.checked ? 'Loaded server into proxy' : 'Unloaded server'); }
            catch (err) { toast(err.message, 'err'); renderAll(); }
        } else if (el.dataset.toggleUp) {
            try { stateData = (await apiCall('toggle_upstream', { id: el.dataset.toggleUp, enabled: el.checked })).state; renderAll(); }
            catch (err) { toast(err.message, 'err'); renderAll(); }
        } else if (el.dataset.toggleTool) {
            try { stateData = (await apiCall('toggle_tool', { tool: el.dataset.toggleTool, enabled: el.checked })).state; renderAll(); }
            catch (err) { toast(err.message, 'err'); renderAll(); }
        } else if (el.dataset.loadComm) {
            try { const r = await apiCall('load_community_mcp', { folder: el.dataset.loadComm, enabled: el.checked }); stateData = r.state; renderAll(); toast(el.checked ? 'Loaded custom MCP' : 'Unloaded custom MCP'); }
            catch (err) { toast(err.message, 'err'); renderAll(); }
        }
    });

    function isLikelySecretKey(key) {
        return /(TOKEN|SECRET|PASSWORD|PASSWD|_PASS$|^PASS$|API_KEY|APIKEY|AUTH|PRIVATE_KEY|COOKIE|CREDENTIAL)/i.test(String(key || ''));
    }

    function addStdioEnvRow(item = {}, focusVal = false) {
        const key = String(item.key || '');
        const isSecret = item.is_secret !== undefined ? !!item.is_secret : isLikelySecretKey(key);
        const hasValue = !!item.has_value;
        const row = document.createElement('div');
        row.className = 'env-row';
        row.dataset.keepExisting = (isSecret && hasValue) ? '1' : '0';
        const valPlaceholder = (isSecret && hasValue)
            ? `${item.preview || '••••'} (leave blank to keep)`
            : (isSecret ? 'Enter secret value...' : 'Value');
        row.innerHTML = `
            <input type="text" data-env-key placeholder="ENV_VAR_NAME" value="${esc(key)}" autocomplete="off">
            <input type="${isSecret ? 'password' : 'text'}" data-env-val placeholder="${esc(valPlaceholder)}" value="${esc(isSecret ? '' : (item.value || ''))}" autocomplete="off">
            <button class="btn btn-sm" type="button" data-toggle-env-vis title="Show/hide value" style="${isSecret ? '' : 'visibility:hidden;'}">👁</button>
            <button class="btn btn-sm btn-danger" type="button" data-remove-env-row title="Remove variable">✕</button>
        `;
        const keyInp = row.querySelector('input[data-env-key]');
        const valInp = row.querySelector('input[data-env-val]');
        const visBtn = row.querySelector('[data-toggle-env-vis]');
        keyInp.addEventListener('input', () => {
            const sec = isLikelySecretKey(keyInp.value.trim());
            if (sec && valInp.type === 'text' && visBtn.style.visibility === 'hidden') {
                valInp.type = 'password';
                visBtn.style.visibility = 'visible';
                visBtn.textContent = '👁';
            } else if (!sec && row.dataset.keepExisting !== '1') {
                valInp.type = 'text';
                visBtn.style.visibility = 'hidden';
            }
        });
        $('stdioEnvRows').appendChild(row);
        if (focusVal) {
            (key ? valInp : keyInp).focus();
        }
    }

    async function openStdioConfigModal(upId) {
        const up = (stateData.upstreams || []).find((u) => u.id === upId);
        if (!up) {
            toast('Stdio server not found', 'err');
            return;
        }
        $('stdioEditId').value = up.id;
        $('stdioModalTitle').textContent = `Configure: ${up.name || up.id}`;
        $('stdioModalCmd').textContent = up.command_preview || up.url || '';
        $('stdioEditName').value = up.name || '';
        $('stdioEditPrefix').value = up.prefix || '';
        $('stdioEditPublic').checked = !!up.expose_in_public;
        $('stdioEnvRows').innerHTML = '';
        $('stdioEnvHints').innerHTML = '';
        $('stdioEnvHintsWrap').style.display = 'none';

        const items = up.env_items || [];
        if (items.length > 0) {
            items.forEach((it) => addStdioEnvRow(it, false));
        } else {
            addStdioEnvRow({}, false);
        }

        $('stdioConfigModal').classList.add('open');

        try {
            const res = await fetch(apiBase + '?ui_api=get_stdio_env_hints&id=' + encodeURIComponent(up.id), {
                headers: { 'Accept': 'application/json', 'X-Santa-Dashboard': '1' },
            });
            const data = await res.json().catch(() => null);
            if (data && data.ok && Array.isArray(data.hints) && data.hints.length > 0) {
                $('stdioEnvHints').innerHTML = data.hints.map((h) =>
                    `<button class="chip ${h.is_secret ? 'secret' : ''}" type="button" data-add-env-hint="${esc(h.key)}" data-hint-secret="${h.is_secret ? '1' : '0'}">+ ${esc(h.key)}</button>`
                ).join('');
                $('stdioEnvHintsWrap').style.display = 'block';
            }
        } catch (_) {}
    }

    $('btnAddEnvRow').addEventListener('click', () => addStdioEnvRow({}, true));
    $('stdioModalClose').addEventListener('click', () => $('stdioConfigModal').classList.remove('open'));
    $('stdioModalCancel').addEventListener('click', () => $('stdioConfigModal').classList.remove('open'));
    $('stdioConfigForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = $('stdioSaveBtn');
        const prev = btn.textContent;
        btn.disabled = true;
        btn.textContent = '⏳ Saving & Syncing...';
        try {
            const envItems = [];
            $('stdioEnvRows').querySelectorAll('.env-row').forEach((row) => {
                const key = row.querySelector('input[data-env-key]').value.trim();
                const value = row.querySelector('input[data-env-val]').value;
                if (key !== '') {
                    envItems.push({
                        key,
                        value,
                        keep_existing: row.dataset.keepExisting === '1' && value === '',
                    });
                }
            });
            const r = await apiCall('save_stdio_config', {
                id: $('stdioEditId').value,
                name: $('stdioEditName').value.trim(),
                prefix: $('stdioEditPrefix').value.trim(),
                expose_in_public: $('stdioEditPublic').checked,
                env_items: envItems,
                resync: true,
            });
            stateData = r.state;
            renderAll();
            $('stdioConfigModal').classList.remove('open');
            toast(r.probe && r.probe.ok ? `Saved & online (${r.probe.tools.length} tools)` : (r.probe?.error ? `Saved (sync error: ${r.probe.error})` : 'Saved stdio config'), r.probe && !r.probe.ok ? 'err' : 'ok');
        } catch (err) {
            toast(err.message, 'err');
        } finally {
            btn.disabled = false;
            btn.textContent = prev;
        }
    });

    $('modalClose').addEventListener('click', () => $('toolModal').classList.remove('open'));
    $('modalRunBtn').addEventListener('click', async () => {
        if (!inspectingTool) return;
        let args = {};
        try { args = JSON.parse($('modalArgs').value || '{}'); } catch (e) { toast('Invalid JSON arguments', 'err'); return; }
        $('modalResult').style.display = 'block';
        $('modalResult').textContent = 'Running...';
        try {
            const res = await fetch(apiBase, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ jsonrpc: '2.0', id: Date.now(), method: 'tools/call', params: { name: inspectingTool, arguments: args } }),
            });
            const data = await res.json();
            $('modalResult').textContent = JSON.stringify(data, null, 2);
        } catch (err) {
            $('modalResult').textContent = 'Error: ' + err.message;
        }
    });

    renderAll();
})();
</script>
</body>
</html>
<?php
}
