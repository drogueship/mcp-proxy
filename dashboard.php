<?php
/**
 * Interactive Web Control Panel for the Standalone PHP MCP Proxy (Zero Bundled Servers).
 *
 * Served on GET / when a browser sends Accept: text/html.
 */

declare(strict_types=1);

function renderMcpLoginPage(string $csrfToken, ?string $error, string $endpointUrl): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Expires: Sat, 26 Jul 1997 05:00:00 GMT');
    header('Cache-Control: no-store, no-cache, must-revalidate, post-check=0, pre-check=0');
    header('Pragma: no-cache');
    $safeUrl = htmlspecialchars($endpointUrl, ENT_QUOTES, 'UTF-8');
    $safeToken = htmlspecialchars($csrfToken, ENT_QUOTES, 'UTF-8');
    $safeErr = $error !== null && $error !== '' ? htmlspecialchars($error, ENT_QUOTES, 'UTF-8') : '';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>MCP Proxy — Sign In</title>
    <style>
        :root {
            --bg: #0b0f14;
            --bg-card: #121821;
            --bg-input: #090d12;
            --border: #2e3d52;
            --border-hi: #4b6485;
            --shadow: #020509;
            --text: #e6edf5;
            --text-muted: #93a4ba;
            --accent: #38bdf8;
            --green: #10b981;
            --red: #ef4444;
            --mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        }
        * { box-sizing: border-box; border-radius: 0 !important; }
        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: 20px;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, sans-serif;
            background-color: var(--bg);
            background-image:
                linear-gradient(rgba(56, 189, 248, 0.04) 1px, transparent 1px),
                linear-gradient(90deg, rgba(56, 189, 248, 0.04) 1px, transparent 1px);
            background-size: 24px 24px;
            color: var(--text);
        }
        .login-card {
            width: 100%;
            max-width: 420px;
            background:
                linear-gradient(135deg, var(--accent) 0 8px, transparent 8px) top left / 16px 16px no-repeat,
                linear-gradient(-45deg, var(--border-hi) 0 8px, transparent 8px) bottom right / 16px 16px no-repeat,
                var(--bg-card);
            border: 2px solid var(--border-hi);
            box-shadow: 8px 8px 0 0 var(--shadow);
            padding: 26px 24px 24px;
        }
        .stripe {
            height: 6px;
            margin: -26px -24px 20px;
            background: repeating-linear-gradient(-45deg, var(--accent) 0 10px, #0f172a 10px 20px);
            border-bottom: 2px solid var(--border);
        }
        .lock-head {
            display: flex;
            align-items: center;
            gap: 14px;
            margin-bottom: 18px;
        }
        .lock-emblem {
            width: 46px;
            height: 46px;
            display: grid;
            place-items: center;
            background: #0d2233;
            border: 2px solid var(--accent);
            clip-path: polygon(8px 0, 100% 0, 100% calc(100% - 8px), calc(100% - 8px) 100%, 0 100%, 0 8px);
            font-size: 22px;
        }
        h1 { margin: 0; font-size: 1.2rem; letter-spacing: 0.03em; text-transform: uppercase; }
        .sub { font-size: 0.78rem; color: var(--text-muted); font-family: var(--mono); margin-top: 3px; word-break: break-all; }
        .field { margin-bottom: 14px; }
        label { display: block; font-size: 0.76rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.06em; color: var(--text-muted); margin-bottom: 6px; }
        input[type="text"], input[type="password"] {
            width: 100%;
            background: var(--bg-input);
            border: 2px solid var(--border);
            padding: 10px 12px;
            color: var(--text);
            font-size: 0.9rem;
            outline: none;
            box-shadow: 3px 3px 0 0 var(--shadow);
        }
        input:focus { border-color: var(--accent); }
        .err-box {
            background: rgba(239, 68, 68, 0.14);
            border: 2px solid var(--red);
            color: #fecaca;
            padding: 9px 11px;
            font-size: 0.82rem;
            margin-bottom: 14px;
            box-shadow: 3px 3px 0 0 var(--shadow);
        }
        .btn-login {
            width: 100%;
            appearance: none;
            border: 2px solid var(--accent);
            background: #0369a1;
            color: #fff;
            font-size: 0.88rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            padding: 11px 16px;
            cursor: pointer;
            box-shadow: 4px 4px 0 0 var(--shadow);
            transition: transform 0.08s ease, box-shadow 0.08s ease;
        }
        .btn-login:hover { transform: translate(-1px, -1px); box-shadow: 5px 5px 0 0 var(--shadow); background: #0284c7; }
        .btn-login:active { transform: translate(2px, 2px); box-shadow: 2px 2px 0 0 var(--shadow); }
        .foot { margin-top: 14px; font-size: 0.74rem; color: var(--text-muted); text-align: center; }
    </style>
</head>
<body>
    <main class="login-card">
        <div class="stripe"></div>
        <div class="lock-head">
            <div class="lock-emblem">🔒</div>
            <div>
                <h1>MCP Proxy Auth</h1>
                <div class="sub"><?= $safeUrl ?></div>
            </div>
        </div>
        <?php if ($safeErr !== ''): ?>
            <div class="err-box"><?= $safeErr ?></div>
        <?php endif; ?>
        <form method="post" action="" autocomplete="off">
            <div class="field">
                <label for="mcp_usr">Username</label>
                <input type="text" id="mcp_usr" name="mcp_usr" required autofocus>
            </div>
            <div class="field">
                <label for="mcp_pwd">Password</label>
                <input type="password" id="mcp_pwd" name="mcp_pwd" required>
            </div>
            <input type="hidden" name="mcp_token" value="<?= $safeToken ?>">
            <button class="btn-login" type="submit">Unlock Control Panel</button>
        </form>
        <div class="foot">Protected by local PHP <code>password_verify()</code> session auth.</div>
    </main>
</body>
</html>
<?php
}

function renderMcpDashboard(array $bootstrapState): void
{
    header('Content-Type: text/html; charset=utf-8');
    $isLocal = ($bootstrapState['mode'] ?? 'local') === 'local';
    $canShutdown = !empty($bootstrapState['can_shutdown']);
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
            --bg: #0b0f14;
            --bg-elev: #151c26;
            --bg-card: #121821;
            --bg-hover: #1b2432;
            --bg-input: #090d12;
            --border: #2c3b4f;
            --border-hi: #4b6485;
            --shadow: #020509;
            --text: #e6edf5;
            --text-muted: #94a6bc;
            --text-dim: #667890;
            --accent: #38bdf8;
            --accent-soft: rgba(56, 189, 248, 0.14);
            --green: #10b981;
            --green-soft: rgba(16, 185, 129, 0.14);
            --amber: #f59e0b;
            --amber-soft: rgba(245, 158, 11, 0.15);
            --red: #ef4444;
            --red-soft: rgba(239, 68, 68, 0.15);
            --purple: #94a3b8;
            --purple-soft: rgba(148, 163, 184, 0.14);
            --mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        }
        * { box-sizing: border-box; border-radius: 0 !important; }
        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, sans-serif;
            background-color: var(--bg);
            background-image:
                linear-gradient(rgba(56, 189, 248, 0.035) 1px, transparent 1px),
                linear-gradient(90deg, rgba(56, 189, 248, 0.035) 1px, transparent 1px);
            background-size: 24px 24px;
            color: var(--text);
            min-height: 100vh;
            line-height: 1.45;
        }
        .shell { max-width: 1300px; margin: 0 auto; padding: 20px 22px 64px; }

        /* Topbar / Main Menu */
        .topbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 14px;
            padding: 16px 18px;
            margin-bottom: 22px;
            background:
                linear-gradient(135deg, var(--accent) 0 8px, transparent 8px) top left / 16px 16px no-repeat,
                linear-gradient(-45deg, var(--border-hi) 0 8px, transparent 8px) bottom right / 16px 16px no-repeat,
                var(--bg-card);
            border: 2px solid var(--border);
            box-shadow: 6px 6px 0 0 var(--shadow);
            position: relative;
        }
        .topbar::before {
            content: "";
            position: absolute;
            top: 0;
            left: 16px;
            right: 0;
            height: 3px;
            background: repeating-linear-gradient(-45deg, var(--accent) 0 8px, transparent 8px 16px);
            opacity: 0.65;
        }
        .brand { display: flex; align-items: center; gap: 14px; }
        .brand-logo {
            width: 46px;
            height: 46px;
            background: #0d2233;
            border: 2px solid var(--accent);
            clip-path: polygon(8px 0, 100% 0, 100% calc(100% - 8px), calc(100% - 8px) 100%, 0 100%, 0 8px);
            display: grid;
            place-items: center;
            font-size: 22px;
        }
        .brand h1 { margin: 0; font-size: 1.26rem; font-weight: 800; letter-spacing: 0.03em; text-transform: uppercase; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .brand-sub { font-size: 0.82rem; color: var(--text-muted); margin-top: 4px; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .endpoint-pill {
            font-family: var(--mono);
            font-size: 0.76rem;
            background: var(--bg-input);
            border: 1px solid var(--border-hi);
            padding: 2px 8px;
            color: var(--accent);
        }

        /* Sharp Angled Badges */
        .badge {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            font-size: 0.7rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            padding: 2px 9px;
            clip-path: polygon(5px 0, 100% 0, 100% calc(100% - 5px), calc(100% - 5px) 100%, 0 100%, 0 5px);
        }
        .badge-green { background: var(--green-soft); color: #6ee7b7; border: 1px solid rgba(16,185,129,0.55); }
        .badge-amber { background: var(--amber-soft); color: #fcd34d; border: 1px solid rgba(245,158,11,0.55); }
        .badge-red { background: var(--red-soft); color: #fca5a5; border: 1px solid rgba(239,68,68,0.55); }
        .badge-blue { background: var(--accent-soft); color: #7dd3fc; border: 1px solid rgba(56,189,248,0.55); }
        .badge-purple { background: var(--purple-soft); color: #cbd5e1; border: 1px solid var(--border-hi); }
        .badge-muted { background: rgba(148,163,184,0.1); color: var(--text-muted); border: 1px solid var(--border); }

        /* Buttons with Angled Corner Accents & 45-degree Shadows */
        .top-actions { display: flex; align-items: center; gap: 9px; flex-wrap: wrap; }
        .btn {
            appearance: none;
            border: 2px solid var(--border);
            background:
                linear-gradient(135deg, var(--border-hi) 0 4px, transparent 4px) top left / 8px 8px no-repeat,
                var(--bg-card);
            color: var(--text);
            font-size: 0.8rem;
            font-weight: 700;
            letter-spacing: 0.02em;
            padding: 8px 12px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            text-decoration: none;
            box-shadow: 3px 3px 0 0 var(--shadow);
            transition: transform 0.08s ease, box-shadow 0.08s ease, border-color 0.12s ease;
        }
        .btn:hover:not(:disabled) {
            background-color: var(--bg-hover);
            border-color: var(--border-hi);
            transform: translate(-1px, -1px);
            box-shadow: 4px 4px 0 0 var(--shadow);
        }
        .btn:active:not(:disabled) {
            transform: translate(2px, 2px);
            box-shadow: 1px 1px 0 0 var(--shadow);
        }
        .btn:disabled { opacity: 0.42; cursor: not-allowed; box-shadow: none; }
        .btn-primary {
            background:
                linear-gradient(135deg, #bae6fd 0 5px, transparent 5px) top left / 10px 10px no-repeat,
                #0369a1;
            border-color: var(--accent);
            color: #fff;
        }
        .btn-primary:hover:not(:disabled) { background-color: #0284c7; border-color: #7dd3fc; }
        .btn-plus {
            font-size: 0.92rem;
            padding: 8px 14px;
            text-transform: uppercase;
            letter-spacing: 0.04em;
        }
        .btn-green {
            background:
                linear-gradient(135deg, #a7f3d0 0 5px, transparent 5px) top left / 10px 10px no-repeat,
                #047857;
            border-color: var(--green);
            color: #fff;
        }
        .btn-green:hover:not(:disabled) { background-color: #059669; }
        .btn-amber {
            background:
                linear-gradient(135deg, #fde68a 0 5px, transparent 5px) top left / 10px 10px no-repeat,
                rgba(245, 158, 11, 0.2);
            border-color: var(--amber);
            color: #fde68a;
        }
        .btn-amber:hover:not(:disabled) { background-color: rgba(245, 158, 11, 0.3); }
        .btn-danger {
            background: rgba(239, 68, 68, 0.14);
            border-color: rgba(239, 68, 68, 0.65);
            color: #fca5a5;
        }
        .btn-danger:hover:not(:disabled) { background: rgba(239, 68, 68, 0.26); border-color: var(--red); }
        .btn-sm { padding: 5px 10px; font-size: 0.75rem; box-shadow: 2px 2px 0 0 var(--shadow); }
        .btn-sm:hover:not(:disabled) { box-shadow: 3px 3px 0 0 var(--shadow); }
        .btn-ghost { background: var(--bg-input); border-color: var(--border); color: var(--text-muted); }

        /* Environment cards (used inside First-Run Check tab) */
        .kpi {
            background:
                linear-gradient(135deg, var(--accent) 0 6px, transparent 6px) top left / 12px 12px no-repeat,
                linear-gradient(-45deg, var(--border-hi) 0 6px, transparent 6px) bottom right / 12px 12px no-repeat,
                var(--bg-card);
            border: 2px solid var(--border);
            box-shadow: 5px 5px 0 0 var(--shadow);
            padding: 14px 16px;
        }
        .kpi-label { font-size: 0.72rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.08em; color: var(--text-muted); }
        .kpi-value { font-size: 1.55rem; font-weight: 800; font-family: var(--mono); margin-top: 4px; }
        .kpi-sub { font-size: 0.77rem; color: var(--text-dim); margin-top: 3px; }

        /* Attached Folder-Style Tab Interface */
        .tab-frame { position: relative; }
        .tabs {
            display: flex;
            align-items: flex-end;
            gap: 3px;
            flex-wrap: wrap;
            position: relative;
            z-index: 2;
            margin-bottom: -2px;
        }
        .tab-btn {
            appearance: none;
            position: relative;
            background:
                linear-gradient(135deg, var(--border) 0 5px, transparent 5px) top left / 10px 10px no-repeat,
                #0d1219;
            border: 2px solid var(--border);
            border-bottom: 2px solid var(--border-hi);
            color: var(--text-muted);
            font-size: 0.8rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            padding: 8px 14px 7px;
            margin-top: 5px;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 7px;
            white-space: nowrap;
            transition: background-color 0.1s ease, color 0.1s ease, border-color 0.1s ease;
        }
        .tab-btn:hover:not(.active) {
            color: var(--text);
            background-color: var(--bg-hover);
            border-color: var(--border-hi);
        }
        .tab-btn.active {
            margin-top: 0;
            padding: 11px 16px 10px;
            color: #fff;
            border: 2px solid var(--border-hi);
            border-top: 3px solid var(--accent);
            border-bottom: 2px solid var(--bg-elev);
            background:
                linear-gradient(135deg, var(--accent) 0 6px, transparent 6px) top left / 12px 12px no-repeat,
                var(--bg-elev);
            box-shadow: 4px 0 0 0 var(--shadow);
            z-index: 3;
        }
        .tab-count {
            font-size: 0.72rem;
            font-family: var(--mono);
            padding: 1px 6px;
            background: var(--bg-input);
            border: 1px solid var(--border);
            color: var(--text-muted);
        }
        .tab-btn.active .tab-count {
            background: #0d2233;
            border-color: var(--accent);
            color: var(--accent);
        }
        .tab-stage {
            position: relative;
            z-index: 1;
            background:
                linear-gradient(-45deg, var(--border-hi) 0 8px, transparent 8px) bottom right / 16px 16px no-repeat,
                var(--bg-elev);
            border: 2px solid var(--border-hi);
            box-shadow: 6px 6px 0 0 var(--shadow);
            padding: 18px 20px 22px;
        }
        .tab-panel { display: none; }
        .tab-panel.active { display: block; }

        /* Panels & Cards */
        .split-layout { display: grid; grid-template-columns: repeat(auto-fit, minmax(320px, 1fr)); gap: 18px; align-items: start; }
        .panel-card {
            background:
                linear-gradient(135deg, var(--accent) 0 7px, transparent 7px) top left / 14px 14px no-repeat,
                linear-gradient(-45deg, var(--border-hi) 0 7px, transparent 7px) bottom right / 14px 14px no-repeat,
                var(--bg-card);
            border: 2px solid var(--border);
            box-shadow: 5px 5px 0 0 var(--shadow);
            padding: 18px;
        }
        .panel-card h2 { margin: 0 0 6px; font-size: 1rem; text-transform: uppercase; letter-spacing: 0.04em; }
        .hint { font-size: 0.82rem; color: var(--text-muted); margin: 0 0 14px; }
        .field { margin-bottom: 12px; }
        .field label { display: block; font-size: 0.75rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.05em; color: var(--text-muted); margin-bottom: 5px; }
        .field input[type="text"], .field input[type="url"], .field input[type="password"], .field textarea {
            width: 100%;
            background: var(--bg-input);
            border: 2px solid var(--border);
            padding: 9px 11px;
            color: var(--text);
            font-size: 0.86rem;
            outline: none;
            box-shadow: 3px 3px 0 0 var(--shadow);
        }
        .field input:focus, .field textarea:focus { border-color: var(--accent); }
        .sub-hint { font-size: 0.74rem; color: var(--text-dim); margin-top: 5px; }
        .check-row { display: flex; align-items: center; gap: 8px; font-size: 0.84rem; color: var(--text-muted); margin: 8px 0; cursor: pointer; }
        .card-list { display: flex; flex-direction: column; gap: 14px; }
        .item-card {
            background:
                linear-gradient(135deg, var(--border-hi) 0 6px, transparent 6px) top left / 12px 12px no-repeat,
                linear-gradient(-45deg, var(--border) 0 6px, transparent 6px) bottom right / 12px 12px no-repeat,
                var(--bg-card);
            border: 2px solid var(--border);
            box-shadow: 5px 5px 0 0 var(--shadow);
            padding: 15px 17px;
        }
        .item-card.dimmed { opacity: 0.62; }
        .item-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; flex-wrap: wrap; }
        .item-title { font-weight: 700; font-size: 0.96rem; display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
        .item-url { font-family: var(--mono); font-size: 0.77rem; color: var(--accent); word-break: break-all; margin-top: 4px; }
        .item-desc { font-size: 0.83rem; color: var(--text-muted); margin-top: 5px; }

        /* Connected Sources Strip (Catalog Tab) */
        .sources-strip {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 10px;
            padding: 12px 14px;
            margin-bottom: 16px;
            background: var(--bg-elev);
            border: 2px solid var(--border);
            box-shadow: 4px 4px 0 0 var(--shadow);
        }
        .source-chip {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            background: var(--bg-card);
            border: 2px solid var(--border-hi);
            padding: 5px 10px;
            font-size: 0.78rem;
            box-shadow: 2px 2px 0 0 var(--shadow);
        }

        .toolbar { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; justify-content: space-between; margin-bottom: 14px; }
        .search-input {
            width: 100%;
            max-width: 440px;
            background: var(--bg-input);
            border: 2px solid var(--border);
            padding: 8px 12px;
            color: var(--text);
            font-size: 0.86rem;
            outline: none;
            box-shadow: 3px 3px 0 0 var(--shadow);
        }
        .search-input:focus { border-color: var(--accent); }

        /* Square Mechanical Rocker Switch */
        .switch { position: relative; display: inline-block; width: 44px; height: 24px; flex-shrink: 0; }
        .switch input { opacity: 0; width: 0; height: 0; }
        .slider {
            position: absolute;
            cursor: pointer;
            inset: 0;
            background: #1e293b;
            border: 2px solid var(--border-hi);
            transition: .14s;
            box-shadow: 2px 2px 0 0 var(--shadow);
        }
        .slider:before {
            position: absolute;
            content: "";
            height: 14px;
            width: 14px;
            left: 3px;
            bottom: 3px;
            background: #cbd5e1;
            transition: .14s;
        }
        .switch input:checked + .slider { background: #064e3b; border-color: var(--green); }
        .switch input:checked + .slider:before { transform: translateX(20px); background: var(--green); }

        .tool-row { display: flex; justify-content: space-between; align-items: center; gap: 12px; padding: 9px 4px; border-top: 1px solid var(--border); }
        .tool-name { font-family: var(--mono); font-size: 0.84rem; font-weight: 700; color: #f8fafc; }
        .tool-desc { font-size: 0.79rem; color: var(--text-muted); margin-top: 2px; }
        .empty-box {
            text-align: center;
            padding: 36px 20px;
            color: var(--text-muted);
            background: var(--bg-card);
            border: 2px dashed var(--border-hi);
            box-shadow: 5px 5px 0 0 var(--shadow);
        }
        .code-box { position: relative; background: #070b10; border: 2px solid var(--border); padding: 12px; margin-top: 8px; box-shadow: 3px 3px 0 0 var(--shadow); }
        .code-box pre { margin: 0; font-family: var(--mono); font-size: 0.78rem; color: #cbd5e1; overflow-x: auto; white-space: pre-wrap; word-break: break-word; }
        .copy-float { position: absolute; top: 8px; right: 8px; }
        .banner { padding: 11px 14px; font-size: 0.84rem; margin-bottom: 16px; border: 2px solid var(--border); box-shadow: 4px 4px 0 0 var(--shadow); }
        .banner-amber { background: var(--amber-soft); border-color: var(--amber); color: #fde68a; }

        /* Modals with Angled Corners & 45-degree Shadows */
        .modal-backdrop { position: fixed; inset: 0; background: rgba(2, 5, 9, 0.82); display: none; align-items: center; justify-content: center; padding: 18px; z-index: 50; }
        .modal-backdrop.open { display: flex; }
        .modal {
            width: 100%;
            max-width: 720px;
            max-height: 90vh;
            overflow-y: auto;
            background:
                linear-gradient(135deg, var(--accent) 0 8px, transparent 8px) top left / 16px 16px no-repeat,
                linear-gradient(-45deg, var(--border-hi) 0 8px, transparent 8px) bottom right / 16px 16px no-repeat,
                var(--bg-elev);
            border: 2px solid var(--border-hi);
            box-shadow: 8px 8px 0 0 var(--shadow);
            padding: 20px 22px;
        }
        .modal-stripe {
            height: 5px;
            margin: -20px -22px 16px;
            background: repeating-linear-gradient(-45deg, var(--accent) 0 10px, #0f172a 10px 20px);
            border-bottom: 2px solid var(--border);
        }

        /* Wizard Stepper & Source Cards */
        .wizard-steps {
            display: flex;
            align-items: center;
            gap: 10px;
            margin-bottom: 18px;
            padding-bottom: 12px;
            border-bottom: 2px solid var(--border);
            font-size: 0.75rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: var(--text-dim);
        }
        .wizard-step-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 10px;
            border: 2px solid var(--border);
            background: var(--bg-card);
        }
        .wizard-step-pill.active {
            border-color: var(--accent);
            color: var(--accent);
            background: #0d2233;
            box-shadow: 2px 2px 0 0 var(--shadow);
        }
        .wizard-step-pill.done {
            border-color: var(--green);
            color: #6ee7b7;
        }
        .step-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(195px, 1fr)); gap: 14px; }
        .step-choice {
            text-align: left;
            cursor: pointer;
            padding: 16px;
            color: var(--text);
            border: 2px solid var(--border);
            background:
                linear-gradient(135deg, var(--accent) 0 7px, transparent 7px) top left / 14px 14px no-repeat,
                var(--bg-card);
            box-shadow: 5px 5px 0 0 var(--shadow);
            transition: transform 0.08s ease, box-shadow 0.08s ease, border-color 0.12s ease;
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .step-choice:hover {
            border-color: var(--accent);
            background-color: var(--bg-hover);
            transform: translate(-2px, -2px);
            box-shadow: 7px 7px 0 0 var(--shadow);
        }
        .step-num {
            display: inline-grid;
            place-items: center;
            width: 30px;
            height: 26px;
            font-family: var(--mono);
            font-size: 0.74rem;
            font-weight: 800;
            background: #0d2233;
            border: 1px solid var(--accent);
            color: var(--accent);
            clip-path: polygon(5px 0, 100% 0, 100% calc(100% - 5px), calc(100% - 5px) 100%, 0 100%, 0 5px);
        }
        .step-choice-title { font-size: 0.92rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.03em; }
        .step-choice-desc { font-size: 0.79rem; color: var(--text-muted); line-height: 1.4; }

        .result-box { background: #070b10; border: 2px solid var(--border); padding: 10px; font-family: var(--mono); font-size: 0.78rem; white-space: pre-wrap; max-height: 260px; overflow: auto; margin-top: 10px; }
        .toast-wrap { position: fixed; right: 18px; bottom: 18px; display: flex; flex-direction: column; gap: 8px; z-index: 100; }
        .toast { background: #0f172a; border: 2px solid var(--border-hi); border-left: 5px solid var(--accent); padding: 10px 14px; font-size: 0.83rem; font-weight: 600; max-width: 380px; box-shadow: 4px 4px 0 0 var(--shadow); }
        .toast.ok { border-left-color: var(--green); }
        .toast.err { border-left-color: var(--red); }
        .env-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(200px, 1fr)); gap: 12px; margin-bottom: 16px; }
        .env-row { display: grid; grid-template-columns: minmax(140px, 1fr) minmax(180px, 1.4fr) auto auto; gap: 8px; align-items: center; margin-bottom: 8px; }
        .env-row input { width: 100%; background: var(--bg-input); border: 2px solid var(--border); padding: 7px 10px; color: var(--text); font-family: var(--mono); font-size: 0.8rem; outline: none; }
        .env-row input:focus { border-color: var(--accent); }
        .chip-bar { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 6px; }
        .chip { appearance: none; background: var(--bg-card); border: 1px solid var(--border-hi); color: var(--accent); font-family: var(--mono); font-size: 0.74rem; padding: 3px 8px; cursor: pointer; box-shadow: 2px 2px 0 0 var(--shadow); }
        .chip:hover { background: var(--bg-hover); border-color: var(--accent); }
        .chip.secret { color: #fcd34d; border-color: rgba(245,158,11,0.55); }
        .inline-group { display: flex; gap: 8px; align-items: stretch; }
        .inline-group input { flex: 1; }
        .tab-label { display: inline-flex; align-items: center; gap: 6px; min-width: 0; }

        /* Portrait / Mobile Responsive Layout */
        @media (max-width: 900px) {
            .shell { padding: 14px 12px 48px; }
            .topbar { padding: 14px; margin-bottom: 16px; gap: 12px; }
            .top-actions { width: 100%; }
            .tabs {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 8px;
                margin-bottom: 12px;
                align-items: stretch;
            }
            .tab-btn {
                width: 100%;
                margin-top: 0;
                padding: 10px 12px;
                justify-content: space-between;
                text-align: left;
                white-space: normal;
                line-height: 1.25;
                border: 2px solid var(--border);
                box-shadow: 3px 3px 0 0 var(--shadow);
            }
            .tab-btn.active {
                margin-top: 0;
                padding: 10px 12px;
                border: 2px solid var(--border-hi);
                border-top: 3px solid var(--accent);
                border-bottom: 2px solid var(--border-hi);
                box-shadow: 4px 4px 0 0 var(--shadow);
            }
            .tab-count { margin-left: auto; flex-shrink: 0; }
            .tab-stage { padding: 14px 12px 18px; }
            .split-layout { grid-template-columns: 1fr; }
            .search-input { max-width: none; }
        }
        @media (max-width: 520px) {
            .brand h1 { font-size: 1.08rem; }
            .top-actions .btn { flex: 1 1 calc(50% - 6px); justify-content: center; }
            .tab-btn { font-size: 0.72rem; letter-spacing: 0.02em; padding: 9px 10px; gap: 6px; }
            .env-row { grid-template-columns: 1fr; }
            .toast-wrap { left: 12px; right: 12px; bottom: 12px; }
            .toast { max-width: none; }
        }
    </style>
</head>
<body>
<div class="shell">
    <header class="topbar">
        <div class="brand">
            <div class="brand-logo">🔌</div>
            <div>
                <h1><span>MCP Proxy</span></h1>
                <div class="brand-sub">
                    <span>Standalone PHP Streamable HTTP MCP Gateway</span>
                </div>
            </div>
        </div>
        <div class="top-actions">
            <button class="btn btn-primary btn-plus" id="btnOpenAddWizard" type="button" title="Add MCP Cache, HTTP Upstream, or Git MCP" <?= $isLocal ? '' : 'disabled' ?>>＋ Add</button>
            <button class="btn" id="btnToggleSeeMore" type="button" title="Toggle Compact ('See More') vs Full Tool Exposure Mode" <?= $isLocal ? '' : 'disabled' ?>>🔎 See More: OFF</button>
            <button class="btn" id="btnOpenAuthModal" type="button" title="Manage Web UI User/Password Padlock" <?= $isLocal ? '' : 'disabled' ?>>🔓 Auth Off</button>
            <a class="btn btn-danger" id="btnLogout" href="?logout=1" style="display:none;" title="Sign out of Web Control Panel">🚪 Logout</a>
            <button class="btn btn-danger" id="btnShutdownProxy" type="button" style="<?= $canShutdown ? '' : 'display:none;' ?>" title="Shut down local MCP Proxy server">⏻ Shutdown</button>
        </div>
    </header>

    <?php if (!$isLocal): ?>
    <div class="banner banner-amber">🔒 Running in <strong>Public Read-Only Mode</strong>. Server installation and toggles can only be changed in local mode (<code>proxy.php</code>).</div>
    <?php endif; ?>

    <div class="tab-frame">
    <nav class="tabs" role="tablist">
        <button class="tab-btn active" role="tab" aria-selected="true" data-tab="catalog" type="button"><span class="tab-label">📦 MCP Cache Catalog</span><span class="tab-count" id="tabCountCatalog">0</span></button>
        <button class="tab-btn" role="tab" aria-selected="false" data-tab="upstreams" type="button"><span class="tab-label">🔌 Upstreams &amp; Tools</span><span class="tab-count" id="tabCountUpstreams">0</span></button>
        <button class="tab-btn" role="tab" aria-selected="false" data-tab="community" type="button"><span class="tab-label">🌐 Custom Git MCPs</span><span class="tab-count" id="tabCountCommunity">0</span></button>
        <button class="tab-btn" role="tab" aria-selected="false" data-tab="setup" type="button"><span class="tab-label">📖 Client Setup &amp; Mode</span></button>
    </nav>

    <div class="tab-stage">
    <!-- TAB 1: MCP Cache Catalog (Full Width — Add via + Wizard) -->
    <section class="tab-panel active" role="tabpanel" id="tab-catalog">
        <div class="sources-strip">
            <span style="font-size:0.74rem; font-weight:800; text-transform:uppercase; letter-spacing:0.06em; color:var(--text-muted);">Cache Sources</span>
            <div id="cacheSourcesList" style="display:flex; flex-wrap:wrap; gap:8px; flex:1; align-items:center;"></div>
            <button class="btn btn-sm btn-green" id="quickConnectBarBtn" type="button" data-quick-cache="official" style="display:none;" <?= $isLocal ? '' : 'disabled' ?>>⚡ Quick Connect Official Cache</button>
            <button class="btn btn-sm btn-primary" type="button" data-open-wizard="cache" <?= $isLocal ? '' : 'disabled' ?>>＋ Cache</button>
        </div>
        <div class="toolbar">
            <input type="text" id="catalogSearch" class="search-input" placeholder="Search installable MCP servers by name, category, or tag...">
            <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                <button class="btn btn-sm btn-green" id="btnInstallLoadAll" type="button" style="display:none;" <?= $isLocal ? '' : 'disabled' ?>>⬇ Install &amp; Load All</button>
                <span class="badge badge-blue" id="catalogCountBadge">0 available</span>
            </div>
        </div>
        <div class="card-list" id="catalogList"></div>
    </section>

    <!-- TAB 2: Upstreams & Tools (Full Width — Add via + Wizard) -->
    <section class="tab-panel" id="tab-upstreams">
        <div class="toolbar">
            <div style="font-weight:700; text-transform:uppercase; letter-spacing:0.04em; font-size:0.84rem; color:var(--text-muted);">Active HTTP &amp; Installed Stdio MCP Servers</div>
            <div style="display:flex; gap:8px; flex-wrap:wrap;">
                <button class="btn btn-sm btn-primary" type="button" data-open-wizard="upstream" <?= $isLocal ? '' : 'disabled' ?>>＋ HTTP / SSE Upstream</button>
                <button class="btn btn-sm" id="btnSyncAll2" type="button" <?= $isLocal ? '' : 'disabled' ?>>🔄 Sync All</button>
            </div>
        </div>
        <div class="card-list" id="upstreamsList"></div>
    </section>

    <!-- TAB 3: Custom Git MCPs (Full Width — Add via + Wizard) -->
    <section class="tab-panel" id="tab-community">
        <div class="toolbar">
            <div style="font-weight:700; text-transform:uppercase; letter-spacing:0.04em; font-size:0.84rem; color:var(--text-muted);">Cloned Git Repositories in <code>installed_mcps/</code></div>
            <button class="btn btn-sm btn-primary" type="button" data-open-wizard="community" <?= $isLocal ? '' : 'disabled' ?>>＋ Clone Git MCP</button>
        </div>
        <div class="card-list" id="communityList"></div>
        <div id="blocklistWrap" style="margin-top:18px; display:none;">
            <div style="font-size:0.82rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:#fca5a5; margin-bottom:8px;">Removed / Local Blocklist Log</div>
            <div class="card-list" id="blocklistList"></div>
        </div>
    </section>

    <!-- TAB 4: Client Setup & Exposure Mode -->
    <section class="tab-panel" role="tabpanel" id="tab-setup">
        <div class="panel-card" style="margin-bottom:16px;">
            <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:12px;">
                <div>
                    <h2 style="display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:6px;">
                        <span>Proxy Endpoint &amp; Controls</span>
                        <span class="badge badge-purple">0 Bundled</span>
                        <span class="badge <?= $isLocal ? 'badge-green' : 'badge-amber' ?>">
                            <?= $isLocal ? 'LOCAL · Loopback' : 'PUBLIC · Read-Only' ?>
                        </span>
                    </h2>
                    <span class="endpoint-pill" id="endpointPill"><?= htmlspecialchars($endpointUrl, ENT_QUOTES, 'UTF-8') ?></span>
                </div>
                <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                    <button class="btn btn-sm" id="btnCopyConfig" type="button">📋 Copy Config</button>
                    <button class="btn btn-sm" id="btnSyncAll" type="button" <?= $isLocal ? '' : 'disabled' ?>>🔄 Sync</button>
                    <button class="btn btn-sm" id="btnRefresh" type="button">↻ Refresh</button>
                    <a class="btn btn-sm btn-ghost" href="?format=json" target="_blank" rel="noopener">{ } JSON</a>
                </div>
            </div>
        </div>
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
    </div>
</div>

<!-- + Step-by-Step Add Source Wizard Modal -->
<div class="modal-backdrop" id="addWizardModal">
    <div class="modal">
        <div class="modal-stripe"></div>
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
            <h3 id="wizardModalTitle" style="margin:0; text-transform:uppercase; letter-spacing:0.04em;">＋ Add MCP Source</h3>
            <button class="btn btn-sm" id="wizardModalClose" type="button">✕ Close</button>
        </div>

        <div class="wizard-steps">
            <span class="wizard-step-pill active" id="wizStepInd1">01 · Choose Type</span>
            <span>▸</span>
            <span class="wizard-step-pill" id="wizStepInd2">02 · Configure &amp; Connect</span>
        </div>

        <!-- Step 1: Choose Source Type -->
        <div id="wizardStep1">
            <div class="step-grid">
                <button class="step-choice" type="button" data-wizard-pick="cache">
                    <span class="step-num">01</span>
                    <span class="step-choice-title">📦 Connect MCP Cache</span>
                    <span class="step-choice-desc">Link a GitHub <code>mcp-cache</code> repository or local <code>catalog.json</code> folder to browse and install servers on demand.</span>
                </button>
                <button class="step-choice" type="button" data-wizard-pick="upstream">
                    <span class="step-num">02</span>
                    <span class="step-choice-title">🔌 HTTP / SSE Upstream</span>
                    <span class="step-choice-desc">Proxy any external Streamable HTTP or SSE MCP endpoint through this single gateway URL.</span>
                </button>
                <button class="step-choice" type="button" data-wizard-pick="community">
                    <span class="step-num">03</span>
                    <span class="step-choice-title">🌐 Clone Custom Git MCP</span>
                    <span class="step-choice-desc">Git-clone any third-party Python or Node.js stdio MCP repository directly into <code>installed_mcps/</code>.</span>
                </button>
            </div>
            <div id="wizardQuickCacheBox" style="margin-top:16px; padding-top:14px; border-top:2px solid var(--border); display:none; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
                <div style="font-size:0.8rem; color:var(--text-muted);">Shortcut: Connect the official community catalog (<code>drogueship/mcp-cache</code>) in one click.</div>
                <button class="btn btn-sm btn-green" type="button" data-quick-cache="official">⚡ Quick Connect Official Cache</button>
            </div>
        </div>

        <!-- Step 2A: Connect MCP Cache Form -->
        <div id="wizardPaneCache" style="display:none;">
            <p class="hint">Connect this proxy to an <code>mcp-cache</code> GitHub repository, raw <code>catalog.json</code> URL, or local folder.</p>
            <form id="cacheSourceForm">
                <div class="field">
                    <label for="cacheName">Display Name (optional)</label>
                    <input type="text" id="cacheName" placeholder="e.g. Official MCP Cache">
                </div>
                <div class="field">
                    <label for="cacheLocation">GitHub Repo URL, catalog.json URL, or Local Folder</label>
                    <input type="text" id="cacheLocation" placeholder="https://github.com/owner/mcp-cache" required>
                    <div class="sub-hint">Examples: <code>https://github.com/owner/mcp-cache</code> or <code>../mcp-cache</code></div>
                </div>
                <div class="field">
                    <label for="cacheBranch">Git Branch</label>
                    <input type="text" id="cacheBranch" value="main">
                </div>
                <div style="display:flex; justify-content:space-between; gap:8px; margin-top:16px; padding-top:12px; border-top:2px solid var(--border);">
                    <button class="btn" type="button" data-wizard-back>← Back</button>
                    <button class="btn btn-primary" type="submit" id="cacheSubmitBtn">＋ Connect Cache Catalog</button>
                </div>
            </form>
        </div>

        <!-- Step 2B: Add / Edit HTTP / SSE Upstream Form -->
        <div id="wizardPaneUpstream" style="display:none;">
            <p class="hint">Proxy any external Streamable HTTP / SSE MCP server through this single URL.</p>
            <form id="upstreamForm">
                <input type="hidden" id="upEditId" value="">
                <div style="display:grid; grid-template-columns: 1fr 1fr; gap:10px;">
                    <div class="field"><label for="upName">Display Name</label><input type="text" id="upName" placeholder="e.g. Docs MCP" required></div>
                    <div class="field"><label for="upPrefix">Tool Name Prefix</label><input type="text" id="upPrefix" placeholder="e.g. docs"></div>
                </div>
                <div class="field"><label for="upUrl">MCP Endpoint URL</label><input type="url" id="upUrl" placeholder="http://127.0.0.1:8090/mcp" required></div>
                <div class="field"><label for="upAuth">Authorization Header (optional)</label><input type="password" id="upAuth" placeholder="Bearer token" autocomplete="off"></div>
                <div class="field"><label for="upNotes">Notes (optional)</label><input type="text" id="upNotes" placeholder="What does this server do?"></div>
                <label class="check-row"><input type="checkbox" id="upEnabled" checked><span>Enabled</span></label>
                <label class="check-row"><input type="checkbox" id="upPublic"><span>Expose in Public Mode (<code>public.php</code>)</span></label>
                <div style="display:flex; justify-content:space-between; gap:8px; margin-top:16px; padding-top:12px; border-top:2px solid var(--border);">
                    <button class="btn" type="button" data-wizard-back id="upBackBtn">← Back</button>
                    <button class="btn btn-primary" type="submit" id="upSubmitBtn">＋ Add &amp; Discover Tools</button>
                </div>
            </form>
        </div>

        <!-- Step 2C: Clone Custom Git MCP Form -->
        <div id="wizardPaneCommunity" style="display:none;">
            <p class="hint">Clone any third-party Python or Node.js stdio MCP repository directly into <code>installed_mcps/</code>.</p>
            <form id="communityForm">
                <div class="field"><label for="commGitUrl">Git Repository URL</label><input type="text" id="commGitUrl" placeholder="https://github.com/owner/some-mcp.git" required></div>
                <div class="field"><label for="commFolder">Folder Name (optional)</label><input type="text" id="commFolder" placeholder="auto-derived"></div>
                <div class="field"><label for="commNotes">Notes (optional)</label><input type="text" id="commNotes" placeholder="Purpose"></div>
                <div style="display:flex; justify-content:space-between; gap:8px; margin-top:16px; padding-top:12px; border-top:2px solid var(--border);">
                    <button class="btn" type="button" data-wizard-back>← Back</button>
                    <button class="btn btn-primary" type="submit" id="commSubmitBtn">⬇ Git Clone &amp; Add</button>
                </div>
            </form>
        </div>
    </div>
</div>

<!-- User / Password Padlock Modal (TinyFileManager + pwd.html style) -->
<div class="modal-backdrop" id="authModal">
    <div class="modal">
        <div class="modal-stripe"></div>
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px;">
            <h3 style="margin:0; text-transform:uppercase; letter-spacing:0.04em;">🔒 Web Interface Auth &amp; Password Hash</h3>
            <button class="btn btn-sm" id="authModalClose" type="button">✕ Close</button>
        </div>
        <p class="hint">Protect this web control panel with PHP <code>password_hash()</code> / <code>password_verify()</code> session login (TinyFileManager-style). Local JSON-RPC MCP clients on loopback remain unaffected.</p>

        <div class="sources-strip" style="justify-content:space-between; margin-bottom:16px;">
            <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
                <span class="badge badge-muted" id="authStatusBadge">UNLOCKED</span>
                <span style="font-size:0.82rem; color:var(--text-muted);" id="authStatusText">No login required</span>
            </div>
            <div style="display:flex; align-items:center; gap:10px;">
                <label style="display:inline-flex; align-items:center; gap:8px; font-size:0.78rem; font-weight:700; text-transform:uppercase; color:var(--text-muted); cursor:pointer;">
                    <span>Require Login</span>
                    <span class="switch">
                        <input type="checkbox" id="authEnabledSwitch" <?= $isLocal ? '' : 'disabled' ?>>
                        <span class="slider"></span>
                    </span>
                </label>
                <a class="btn btn-sm btn-danger" id="authModalLogout" href="?logout=1" style="display:none;">⏻ Logout</a>
            </div>
        </div>

        <form id="authUserForm">
            <div class="field">
                <label for="authUsername">Username</label>
                <input type="text" id="authUsername" placeholder="e.g. admin" required autocomplete="off">
            </div>
            <div class="field">
                <label for="authPassword">Password</label>
                <div class="inline-group">
                    <input type="password" id="authPassword" placeholder="Enter password or click Random" autocomplete="new-password">
                    <button class="btn btn-sm" id="btnAuthToggleVis" type="button" title="Show / hide password">👁</button>
                    <button class="btn btn-sm" id="btnAuthGenRandom" type="button" title="Generate random strong password">🎲 Random</button>
                    <button class="btn btn-sm" id="btnAuthGenHash" type="button" title="Generate PHP password_hash() preview">🔑 Hash</button>
                </div>
            </div>
            <div class="field" id="authHashWrap" style="display:none;">
                <label for="authHashOutput">Generated PHP <code>password_hash()</code></label>
                <div class="inline-group">
                    <input type="text" id="authHashOutput" readonly style="font-family:var(--mono); font-size:0.78rem;">
                    <button class="btn btn-sm" id="btnAuthCopyHash" type="button">📋 Copy Hash</button>
                </div>
                <div class="sub-hint">Generated locally with PHP <code>PASSWORD_DEFAULT</code> (verifiable via <code>password_verify()</code>).</div>
            </div>
            <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:12px;">
                <button class="btn btn-green" id="authSaveUserBtn" type="submit">🔒 Save User &amp; Enable Lock</button>
            </div>
        </form>

        <div style="margin-top:18px; padding-top:14px; border-top:2px solid var(--border);">
            <div style="font-size:0.78rem; font-weight:700; text-transform:uppercase; letter-spacing:0.06em; color:var(--text-muted); margin-bottom:10px;">Configured Web Users</div>
            <div id="authUsersList"></div>
        </div>
    </div>
</div>

<!-- Tool Inspector Modal -->
<div class="modal-backdrop" id="toolModal">
    <div class="modal">
        <div class="modal-stripe"></div>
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
        <div class="modal-stripe"></div>
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:8px;">
            <h3 id="stdioModalTitle" style="margin:0; text-transform:uppercase; letter-spacing:0.04em;">Configure Stdio Server</h3>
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

            <div style="margin-top:14px; padding-top:12px; border-top:2px solid var(--border);">
                <div style="display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:8px;">
                    <label style="font-size:0.8rem; font-weight:700; text-transform:uppercase; letter-spacing:0.05em; color:var(--text);">Environment Variables</label>
                    <button class="btn btn-sm" id="btnAddEnvRow" type="button">＋ Add Variable</button>
                </div>
                <div id="stdioEnvHintsWrap" style="display:none; margin-bottom:10px;">
                    <div style="font-size:0.75rem; color:var(--text-muted);">Detected in server code (click to add):</div>
                    <div class="chip-bar" id="stdioEnvHints"></div>
                </div>
                <div id="stdioEnvRows"></div>
                <div class="sub-hint">Secret values (<code>*_TOKEN</code>, <code>*_PASSWORD</code>, <code>*_KEY</code>, etc.) are masked in the UI. Leave a masked field blank to keep its saved value.</div>
            </div>

            <div style="display:flex; justify-content:flex-end; gap:8px; margin-top:16px; padding-top:12px; border-top:2px solid var(--border);">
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
    let catalogQuery = '';
    let inspectingTool = null;
    let batchInstalling = false;

    const $ = (id) => document.getElementById(id);
    const apiBase = window.location.pathname || '/';
    const OFFICIAL_CACHE_URL = 'https://github.com/drogueship/mcp-cache';

    function toast(msg, type = 'ok') {
        const el = document.createElement('div');
        el.className = 'toast ' + type;
        el.textContent = msg;
        $('toastWrap').appendChild(el);
        setTimeout(() => el.remove(), 4200);
    }
    function esc(s) {
        return String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    async function apiCall(action, payload = null, timeoutMs = 180000) {
        const isPost = payload !== null;
        const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;
        const timer = controller ? setTimeout(() => controller.abort(), timeoutMs) : null;
        const opts = {
            method: isPost ? 'POST' : 'GET',
            headers: { 'Accept': 'application/json', 'X-Santa-Dashboard': '1' },
        };
        if (controller) opts.signal = controller.signal;
        if (isPost) { opts.headers['Content-Type'] = 'application/json'; opts.body = JSON.stringify(payload); }
        try {
            const res = await fetch(apiBase + '?ui_api=' + encodeURIComponent(action), opts);
            if (res.status === 401) {
                window.location.reload();
                throw new Error('Authentication required');
            }
            const data = await res.json().catch(() => ({ ok: false, error: 'Invalid JSON (' + res.status + ')' }));
            if (!res.ok || data.ok === false) throw new Error(data.error || ('HTTP ' + res.status));
            return data;
        } catch (err) {
            if (err && err.name === 'AbortError') {
                throw new Error(`Request '${action}' timed out after ${Math.round(timeoutMs / 1000)}s`);
            }
            throw err;
        } finally {
            if (timer) clearTimeout(timer);
        }
    }

    function switchTab(tabName) {
        document.querySelectorAll('.tab-btn').forEach((b) => {
            const isActive = b.dataset.tab === tabName;
            b.classList.toggle('active', isActive);
            b.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });
        document.querySelectorAll('.tab-panel').forEach((p) => p.classList.toggle('active', p.id === 'tab-' + tabName));
    }

    // Random password generator (from pwd.html)
    function generateRandomPassword(len = 12) {
        const chars = 'abcdefghijknopqrstuvwxyzACDEFGHJKLMNPQRSTUVWXYZ12345679';
        const specials = '!@#$+-*_';
        const specialPos = Math.floor(Math.random() * len);
        let out = '';
        for (let i = 0; i < len; i++) {
            if (i === specialPos) {
                out += specials.charAt(Math.floor(Math.random() * specials.length));
            } else {
                out += chars.charAt(Math.floor(Math.random() * chars.length));
            }
        }
        return out;
    }

    function hasOfficialCache(sources) {
        return (sources || []).some((src) => {
            const norm = String(src.location || '').trim().toLowerCase().replace(/\.git$/i, '').replace(/\/+$/, '');
            return norm === 'https://github.com/drogueship/mcp-cache' || norm === 'https://www.github.com/drogueship/mcp-cache';
        });
    }

    // ---------------------------------------------------------
    // Step-by-step + Add Wizard
    // ---------------------------------------------------------
    function openAddWizard(stepType = null, editUpstream = null) {
        const officialConnected = hasOfficialCache(stateData.catalog_sources || []);
        $('wizardQuickCacheBox').style.display = (!officialConnected && stateData.mode === 'local') ? 'flex' : 'none';

        $('wizardStep1').style.display = 'none';
        $('wizardPaneCache').style.display = 'none';
        $('wizardPaneUpstream').style.display = 'none';
        $('wizardPaneCommunity').style.display = 'none';

        if (!stepType) {
            $('wizardModalTitle').textContent = '＋ Add MCP Source';
            $('wizStepInd1').className = 'wizard-step-pill active';
            $('wizStepInd2').className = 'wizard-step-pill';
            $('wizardStep1').style.display = 'block';
        } else {
            $('wizStepInd1').className = 'wizard-step-pill done';
            $('wizStepInd2').className = 'wizard-step-pill active';
            if (stepType === 'cache') {
                $('wizardModalTitle').textContent = '📦 Connect MCP Cache';
                $('wizardPaneCache').style.display = 'block';
                setTimeout(() => $('cacheLocation').focus(), 20);
            } else if (stepType === 'upstream') {
                if (editUpstream) {
                    $('wizardModalTitle').textContent = `✎ Edit Upstream: ${editUpstream.name || editUpstream.id}`;
                    $('upEditId').value = editUpstream.id || '';
                    $('upName').value = editUpstream.name || '';
                    $('upUrl').value = editUpstream.url || '';
                    $('upPrefix').value = editUpstream.prefix || '';
                    $('upAuth').value = '';
                    $('upNotes').value = editUpstream.notes || '';
                    $('upEnabled').checked = !!editUpstream.enabled;
                    $('upPublic').checked = !!editUpstream.expose_in_public;
                    $('upSubmitBtn').textContent = '💾 Save Upstream';
                    $('upBackBtn').style.display = 'none';
                } else {
                    $('wizardModalTitle').textContent = '🔌 Add HTTP / SSE Upstream';
                    $('upstreamForm').reset();
                    $('upEditId').value = '';
                    $('upEnabled').checked = true;
                    $('upSubmitBtn').textContent = '＋ Add & Discover Tools';
                    $('upBackBtn').style.display = 'inline-flex';
                }
                $('wizardPaneUpstream').style.display = 'block';
                setTimeout(() => $('upName').focus(), 20);
            } else if (stepType === 'community') {
                $('wizardModalTitle').textContent = '🌐 Clone Custom Git MCP';
                $('wizardPaneCommunity').style.display = 'block';
                setTimeout(() => $('commGitUrl').focus(), 20);
            }
        }
        $('addWizardModal').classList.add('open');
    }

    function closeAddWizard() {
        $('addWizardModal').classList.remove('open');
    }

    // ---------------------------------------------------------
    // Render All Sections
    // ---------------------------------------------------------
    function renderAll() {
        const s = stateData.summary || {};
        const expMode = stateData.tool_exposure_mode || 'full';
        const isCompact = expMode === 'compact';

        $('tabCountCatalog').textContent = String(s.catalog_servers_total ?? 0);
        $('tabCountUpstreams').textContent = String(s.upstreams_total ?? 0);
        $('tabCountCommunity').textContent = String(s.community_total ?? 0);

        // Main menu "See More" toggle button + Setup tab buttons
        const seeMoreBtn = $('btnToggleSeeMore');
        seeMoreBtn.textContent = isCompact ? '🔎 See More: ON' : '🔎 See More: OFF';
        seeMoreBtn.classList.toggle('btn-amber', isCompact);
        $('btnExposureFull').classList.toggle('btn-primary', !isCompact);
        $('btnExposureCompact').classList.toggle('btn-primary', isCompact);

        renderAuthUi();
        renderCatalog();
        renderUpstreams();
        renderCommunity();
        renderSetup();
    }

    function renderAuthUi() {
        const isLocal = stateData.mode === 'local';
        const auth = stateData.web_auth || { enabled: false, user_count: 0, logged_in_user: null, users: [] };
        const padlockBtn = $('btnOpenAuthModal');
        const logoutBtn = $('btnLogout');
        const modalLogout = $('authModalLogout');

        if (auth.enabled) {
            padlockBtn.textContent = auth.logged_in_user ? `🔒 ${auth.logged_in_user}` : '🔒 Locked';
            padlockBtn.classList.add('btn-green');
        } else {
            padlockBtn.textContent = auth.user_count > 0 ? `🔓 Auth Off (${auth.user_count})` : '🔓 Auth Off';
            padlockBtn.classList.remove('btn-green');
        }

        const showLogout = isLocal && auth.enabled && !!auth.logged_in_user;
        logoutBtn.style.display = showLogout ? 'inline-flex' : 'none';
        modalLogout.style.display = showLogout ? 'inline-flex' : 'none';

        $('authStatusBadge').textContent = auth.enabled ? 'LOCKED' : 'UNLOCKED';
        $('authStatusBadge').className = 'badge ' + (auth.enabled ? 'badge-green' : 'badge-muted');
        $('authStatusText').textContent = auth.enabled
            ? `Signed in as ${auth.logged_in_user || 'user'} · ${auth.user_count} user(s)`
            : (auth.user_count > 0 ? `${auth.user_count} user(s) saved · Toggle on to require login` : 'No users configured yet');
        $('authEnabledSwitch').checked = !!auth.enabled;
        $('authEnabledSwitch').disabled = !isLocal || (!auth.enabled && auth.user_count === 0);

        const users = auth.users || [];
        $('authUsersList').innerHTML = users.length === 0
            ? '<div style="font-size:0.8rem; color:var(--text-dim);">No web users configured. Add a username &amp; password above to lock the dashboard.</div>'
            : users.map((u) => `
                <div class="item-card" style="padding:10px 12px; margin-bottom:8px;">
                    <div class="item-top" style="align-items:center;">
                        <div>
                            <div class="item-title" style="font-size:0.86rem;">
                                <span>👤 ${esc(u.username)}</span>
                                ${auth.logged_in_user === u.username ? '<span class="badge badge-green">Current Session</span>' : ''}
                            </div>
                            <div class="item-url" style="font-size:0.74rem;">hash: ${esc(u.hash_preview)}${u.created_at ? ' · updated ' + esc(u.created_at) : ''}</div>
                        </div>
                        <button class="btn btn-sm btn-danger" type="button" data-del-auth-user="${esc(u.username)}" ${isLocal ? '' : 'disabled'}>Remove</button>
                    </div>
                </div>
            `).join('');
    }

    function renderCatalog() {
        const isLocal = stateData.mode === 'local';
        const sources = stateData.catalog_sources || [];
        const servers = stateData.catalog_servers || [];
        const officialConnected = hasOfficialCache(sources);

        const quickBarBtn = $('quickConnectBarBtn');
        quickBarBtn.style.display = (!officialConnected && isLocal) ? 'inline-flex' : 'none';
        quickBarBtn.disabled = !isLocal;
        quickBarBtn.textContent = '⚡ Quick Connect Official Cache';

        $('cacheSourcesList').innerHTML = sources.length === 0
            ? '<span style="font-size:0.8rem; color:var(--text-dim);">None connected yet.</span>'
            : sources.map((src) => `
                <span class="source-chip" title="${esc(src.location)}${src.error ? ' — ' + esc(src.error) : ''}">
                    <strong>${esc(src.name)}</strong>
                    ${src.ok ? `<span class="badge badge-green">${src.count}</span>` : '<span class="badge badge-red">ERR</span>'}
                    <button class="btn btn-sm btn-danger" style="padding:1px 6px;" type="button" data-del-source="${esc(src.id)}" ${isLocal ? '' : 'disabled'}>✕</button>
                </span>
            `).join('');

        const q = catalogQuery.trim().toLowerCase();
        const filtered = servers.filter((srv) => {
            if (!q) return true;
            const hay = `${srv.id} ${srv.name} ${srv.category} ${srv.description} ${(srv.tags || []).join(' ')}`.toLowerCase();
            return hay.includes(q);
        });
        $('catalogCountBadge').textContent = `${filtered.length} available`;

        const installAllBtn = $('btnInstallLoadAll');
        const pendingAll = filtered.filter((srv) => srv.platform_supported !== false && (!srv.installed || !srv.loaded));
        if (!batchInstalling) {
            if (isLocal && pendingAll.length > 0) {
                installAllBtn.style.display = 'inline-flex';
                installAllBtn.disabled = false;
                installAllBtn.textContent = `⬇ Install & Load All (${pendingAll.length})`;
            } else {
                installAllBtn.style.display = 'none';
            }
        }

        if (filtered.length === 0) {
            if (sources.length === 0) {
                $('catalogList').innerHTML = `
                    <div class="empty-box">
                        <div style="font-size:1.7rem; margin-bottom:6px;">📦</div>
                        <div style="font-weight:700; color:var(--text);">No MCP Cache connected yet</div>
                        <div style="font-size:0.84rem; margin-top:6px; max-width:540px; margin-left:auto; margin-right:auto;">This proxy starts clean with zero bundled servers. Click <strong>＋ Add</strong> in the top menu or connect the official <code>drogueship/mcp-cache</code> catalog below.</div>
                        ${isLocal ? `<div style="margin-top:14px; display:flex; justify-content:center; gap:10px; flex-wrap:wrap;"><button class="btn btn-green" type="button" data-quick-cache="official">⚡ Connect Official MCP Cache</button><button class="btn btn-primary" type="button" data-open-wizard="cache">＋ Custom Cache Source</button></div>` : ''}
                    </div>`;
            } else {
                $('catalogList').innerHTML = `
                    <div class="empty-box">
                        <div style="font-size:1.7rem; margin-bottom:6px;">📦</div>
                        <div style="font-weight:700; color:var(--text);">No matching MCP servers found</div>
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
            const unsupportedPlatform = srv.platform_supported === false;
            const platformBadge = unsupportedPlatform
                ? `<span class="badge badge-red">⚠ ${esc((srv.platforms || []).join('/'))} only</span>`
                : '';
            return `
            <div class="item-card">
                <div class="item-top">
                    <div style="flex:1; min-width:0;">
                        <div class="item-title">
                            <span>${esc(srv.icon || '📦')} ${esc(srv.name || srv.id)}</span>
                            ${statusBadge}
                            ${platformBadge}
                            <span class="badge badge-purple">${esc(srv.category || 'mcp')}</span>
                            ${srv.version ? `<span class="badge badge-muted">v${esc(srv.version)}</span>` : ''}
                            ${modeBadge}
                        </div>
                        <div class="item-desc">${esc(srv.description || '')}</div>
                        <div class="item-url" style="margin-top:5px;">id: ${esc(srv.id)} · path: ${esc(srv.path)} ${srv.default_prefix ? '· prefix: ' + esc(srv.default_prefix) + '__' : ''}</div>
                        ${unsupportedPlatform && srv.platform_reason ? `<div style="color:#fbbf24; font-size:0.78rem; margin-top:5px;">${esc(srv.platform_reason)}</div>` : ''}
                        ${srv.load_error ? `<div style="color:#fca5a5; font-size:0.78rem; margin-top:5px;">${esc(srv.load_error)}</div>` : ''}
                    </div>
                    <div style="display:flex; align-items:center; gap:8px; flex-wrap:wrap;">
                        ${!srv.installed ? `
                            <button class="btn btn-sm ${unsupportedPlatform ? 'btn-amber' : 'btn-primary'}" type="button" data-install-srv="${esc(srv.id)}" data-source-id="${esc(srv.source_id)}" ${unsupportedPlatform && srv.platform_reason ? `title="${esc(srv.platform_reason)}"` : ''} ${isLocal ? '' : 'disabled'}>⬇ Install &amp; Load</button>
                        ` : `
                            ${(isLocal && srv.upstream_id && srv.has_web_ui) ? `<a class="btn btn-sm btn-green" href="?server_ui=${encodeURIComponent(srv.upstream_id)}" target="_blank" rel="noopener">🌐 Open UI</a>` : ''}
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
                    <div style="font-weight:700; color:var(--text);">No MCP servers connected yet</div>
                    <div style="font-size:0.84rem; margin-top:4px;">Install a server from the <strong>MCP Cache Catalog</strong> tab or click <strong>＋ Add</strong> to connect an HTTP/SSE or Git MCP server.</div>
                    ${isLocal ? `<div style="margin-top:14px;"><button class="btn btn-primary" type="button" data-open-wizard="upstream">＋ Add HTTP / SSE Upstream</button></div>` : ''}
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
                        ${(isLocal && up.has_web_ui)
                            ? `<a class="btn btn-sm btn-green" href="?server_ui=${encodeURIComponent(up.id)}" target="_blank" rel="noopener">🌐 Open UI</a>`
                            : ''}
                        ${up.transport === 'stdio'
                            ? `<button class="btn btn-sm" type="button" data-config-stdio="${esc(up.id)}" ${isLocal ? '' : 'disabled'}>⚙ Config${up.env_count ? ` (${up.env_count} env)` : ''}</button>`
                            : `<button class="btn btn-sm" type="button" data-edit-up="${esc(up.id)}" ${isLocal ? '' : 'disabled'}>✎ Edit</button>`}
                        <button class="btn btn-sm btn-danger" type="button" data-del-up="${esc(up.id)}" ${isLocal ? '' : 'disabled'}>✕</button>
                        <label class="switch"><input type="checkbox" data-toggle-up="${esc(up.id)}" ${up.enabled ? 'checked' : ''} ${isLocal ? '' : 'disabled'}><span class="slider"></span></label>
                    </div>
                </div>
                <details style="margin-top:10px;" ${tools.length > 0 && tools.length <= 8 ? 'open' : ''}>
                    <summary style="cursor:pointer; font-size:0.82rem; font-weight:600; color:var(--text-muted);">Tools (${tools.length})</summary>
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
            ? `<div class="empty-box">
                    <div style="font-size:1.7rem; margin-bottom:6px;">🌐</div>
                    <div style="font-weight:700; color:var(--text);">No custom Git MCP repositories cloned</div>
                    <div style="font-size:0.84rem; margin-top:4px;">Clone any third-party Python or Node.js stdio MCP repository into <code>installed_mcps/</code>.</div>
                    ${isLocal ? `<div style="margin-top:14px;"><button class="btn btn-primary" type="button" data-open-wizard="community">＋ Clone Custom Git MCP</button></div>` : ''}
               </div>`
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

    function renderSetup() {
        const url = stateData.endpoint_url || window.location.origin + '/';
        $('snippetClient').textContent = JSON.stringify({
            mcpServers: { 'mcp-proxy': { type: 'http', url: url } }
        }, null, 2);
        $('snippetPs').textContent = `$body = '{"jsonrpc":"2.0","id":1,"method":"tools/list","params":{}}'\nInvoke-RestMethod -Method Post -Uri "${url}" -ContentType "application/json" -Body $body`;
    }

    // ---------------------------------------------------------
    // Main Menu & Tab Controls
    // ---------------------------------------------------------
    document.querySelectorAll('.tab-btn').forEach((btn) => {
        btn.addEventListener('click', () => switchTab(btn.dataset.tab));
    });

    $('btnOpenAddWizard').addEventListener('click', () => openAddWizard(null));
    $('wizardModalClose').addEventListener('click', closeAddWizard);
    $('addWizardModal').addEventListener('click', (e) => { if (e.target === $('addWizardModal')) closeAddWizard(); });

    $('btnToggleSeeMore').addEventListener('click', async () => {
        const nextMode = (stateData.tool_exposure_mode || 'full') === 'compact' ? 'full' : 'compact';
        try {
            stateData = (await apiCall('set_exposure_mode', { mode: nextMode }, 15000)).state;
            renderAll();
            toast(nextMode === 'compact' ? 'See More (Compact) mode enabled' : 'Full tool list mode enabled');
        } catch (e) { toast(e.message, 'err'); }
    });

    $('btnOpenAuthModal').addEventListener('click', () => {
        renderAuthUi();
        $('authModal').classList.add('open');
        setTimeout(() => $('authUsername').focus(), 20);
    });
    $('authModalClose').addEventListener('click', () => $('authModal').classList.remove('open'));
    $('authModal').addEventListener('click', (e) => { if (e.target === $('authModal')) $('authModal').classList.remove('open'); });

    $('btnAuthToggleVis').addEventListener('click', () => {
        const inp = $('authPassword');
        inp.type = inp.type === 'password' ? 'text' : 'password';
        $('btnAuthToggleVis').textContent = inp.type === 'password' ? '👁' : '🙈';
    });

    $('btnAuthGenRandom').addEventListener('click', () => {
        const pwd = generateRandomPassword(12);
        const inp = $('authPassword');
        inp.type = 'text';
        inp.value = pwd;
        $('btnAuthToggleVis').textContent = '🙈';
        $('authHashOutput').value = '';
        $('authHashWrap').style.display = 'none';
        toast('Generated random password');
    });

    $('btnAuthGenHash').addEventListener('click', async () => {
        const pwd = $('authPassword').value;
        if (!pwd) {
            toast('Enter or generate a password first', 'err');
            $('authPassword').focus();
            return;
        }
        try {
            const r = await apiCall('generate_password_hash', { password: pwd }, 15000);
            $('authHashOutput').value = r.hash || '';
            $('authHashWrap').style.display = 'block';
            toast('Generated PHP password_hash()');
        } catch (err) { toast(err.message, 'err'); }
    });

    $('btnAuthCopyHash').addEventListener('click', () => {
        const h = $('authHashOutput').value;
        if (h) {
            navigator.clipboard.writeText(h);
            toast('Password hash copied');
        }
    });

    $('authUserForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const username = $('authUsername').value.trim();
        const password = $('authPassword').value;
        const preHash = $('authHashOutput').value.trim();
        if (!username) { toast('Username is required', 'err'); return; }
        if (!password && !preHash) { toast('Enter a password or generate a hash first', 'err'); return; }

        const btn = $('authSaveUserBtn');
        const prev = btn.textContent;
        btn.disabled = true;
        btn.textContent = '⏳ Saving...';
        try {
            const r = await apiCall('web_auth_save_user', { username, password, hash: preHash, enable: true }, 15000);
            stateData = r.state;
            if (r.hash) {
                $('authHashOutput').value = r.hash;
                $('authHashWrap').style.display = 'block';
            }
            $('authPassword').value = '';
            renderAll();
            toast(`Saved user '${username}' and enabled Web Auth`);
        } catch (err) {
            toast(err.message, 'err');
        } finally {
            btn.disabled = false;
            btn.textContent = prev;
        }
    });

    $('authEnabledSwitch').addEventListener('change', async (e) => {
        try {
            stateData = (await apiCall('web_auth_toggle', { enabled: e.target.checked }, 15000)).state;
            renderAll();
            toast(e.target.checked ? 'Web Auth locked' : 'Web Auth unlocked');
        } catch (err) {
            toast(err.message, 'err');
            renderAuthUi();
        }
    });

    const shutdownBtn = $('btnShutdownProxy');
    if (shutdownBtn) {
        shutdownBtn.addEventListener('click', async () => {
            if (!stateData.can_shutdown) return;
            if (!confirm('Shut down the local MCP Proxy server? Connected MCP clients will disconnect until you start it again.')) return;
            shutdownBtn.disabled = true;
            shutdownBtn.textContent = '⏳ Stopping...';
            try {
                await apiCall('shutdown_proxy', {}, 8000);
            } catch (err) {
                // Connection reset during shutdown is expected; only surface explicit HTTP/API errors
                if (err && err.message && /HTTP (4|5)\d\d|only supported|Authentication/i.test(err.message)) {
                    toast(err.message, 'err');
                    shutdownBtn.disabled = false;
                    shutdownBtn.textContent = '⏻ Shutdown';
                    return;
                }
            }
            const banner = document.createElement('div');
            banner.className = 'banner banner-amber';
            banner.innerHTML = '⏻ <strong>MCP Proxy has shut down.</strong> You can close this tab or start the proxy again from your launcher.';
            const shell = document.querySelector('.shell');
            const tabFrame = document.querySelector('.tab-frame');
            if (shell && tabFrame) shell.insertBefore(banner, tabFrame);
            document.querySelectorAll('button, input, select, textarea').forEach((el) => { el.disabled = true; });
            shutdownBtn.textContent = '⏻ Stopped';
            toast('MCP Proxy shut down');
        });
    }

    $('catalogSearch').addEventListener('input', (e) => { catalogQuery = e.target.value; renderCatalog(); });

    $('btnInstallLoadAll').addEventListener('click', async () => {
        if (batchInstalling || stateData.mode !== 'local') return;
        const q = catalogQuery.trim().toLowerCase();
        const matchingPending = (stateData.catalog_servers || []).filter((srv) => {
            if (srv.installed && srv.loaded) return false;
            if (!q) return true;
            const hay = `${srv.id} ${srv.name} ${srv.category} ${srv.description} ${(srv.tags || []).join(' ')}`.toLowerCase();
            return hay.includes(q);
        });
        const skippedUnsupported = matchingPending.filter((srv) => srv.platform_supported === false);
        const queue = matchingPending.filter((srv) => srv.platform_supported !== false);
        if (queue.length === 0) {
            if (skippedUnsupported.length > 0) {
                toast(`Skipped unsupported on ${stateData.platform || stateData.os_family || 'this platform'}: ${skippedUnsupported.map((s) => s.id).join(', ')}`, 'err');
            } else {
                toast('All matching catalog servers are already installed and loaded');
            }
            return;
        }
        batchInstalling = true;
        const btn = $('btnInstallLoadAll');
        btn.disabled = true;
        let okCount = 0;
        let failCount = 0;
        try {
            for (let i = 0; i < queue.length; i++) {
                const srv = queue[i];
                btn.textContent = `⏳ ${i + 1}/${queue.length}: ${srv.id}...`;
                try {
                    const r = srv.installed
                        ? await apiCall('load_cache_server', { id: srv.id, enabled: true }, 240000)
                        : await apiCall('install_cache_server', {
                            id: srv.id,
                            source_id: srv.source_id || '',
                            auto_setup: false,
                            auto_load: true,
                        }, 240000);
                    stateData = r.state;
                    if (r.probe && r.probe.ok) okCount++;
                    else failCount++;
                    renderAll();
                } catch (err) {
                    failCount++;
                    toast(`${srv.id}: ${err.message}`, 'err');
                }
            }
            const skipSuffix = skippedUnsupported.length > 0
                ? ` (skipped ${skippedUnsupported.length} unsupported on ${stateData.platform || stateData.os_family || 'this platform'}: ${skippedUnsupported.map((s) => s.id).join(', ')})`
                : '';
            toast(
                failCount === 0
                    ? `Installed & loaded all ${okCount} server(s)${skipSuffix}`
                    : `Finished: ${okCount} online, ${failCount} failed${skipSuffix}`,
                failCount === 0 ? 'ok' : 'err'
            );
        } finally {
            batchInstalling = false;
            renderAll();
        }
    });
    $('btnRefresh').addEventListener('click', async () => { try { stateData = (await apiCall('state', null, 15000)).state; renderAll(); toast('Refreshed'); } catch (e) { toast(e.message, 'err'); } });
    $('btnCopyConfig').addEventListener('click', () => { navigator.clipboard.writeText($('snippetClient').textContent); toast('MCP config copied'); });

    async function syncAll() {
        const b1 = $('btnSyncAll');
        const b2 = $('btnSyncAll2');
        b1.disabled = true;
        if (b2) b2.disabled = true;
        try { const r = await apiCall('sync_all_upstreams', {}, 240000); stateData = r.state; renderAll(); toast(`Synced ${r.synced} upstream(s)`); }
        catch (e) { toast(e.message, 'err'); }
        finally {
            b1.disabled = stateData.mode !== 'local';
            if (b2) b2.disabled = stateData.mode !== 'local';
        }
    }
    $('btnSyncAll').addEventListener('click', syncAll);
    $('btnSyncAll2').addEventListener('click', syncAll);

    $('btnExposureFull').addEventListener('click', async () => { try { stateData = (await apiCall('set_exposure_mode', { mode: 'full' }, 15000)).state; renderAll(); toast('Switched to Full List mode'); } catch (e) { toast(e.message, 'err'); } });
    $('btnExposureCompact').addEventListener('click', async () => { try { stateData = (await apiCall('set_exposure_mode', { mode: 'compact' }, 15000)).state; renderAll(); toast('Switched to Compact ("See More") mode'); } catch (e) { toast(e.message, 'err'); } });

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
            }, 30000);
            stateData = r.state;
            $('cacheName').value = '';
            $('cacheLocation').value = '';
            closeAddWizard();
            switchTab('catalog');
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
        const btn = $('upSubmitBtn');
        const prev = btn.textContent;
        btn.disabled = true;
        btn.textContent = '⏳ Connecting...';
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
            }, 30000);
            stateData = r.state;
            $('upstreamForm').reset();
            $('upEditId').value = '';
            closeAddWizard();
            switchTab('upstreams');
            renderAll();
            toast(r.probe && r.probe.ok ? `Upstream online (${r.probe.tools.length} tools)` : 'Saved upstream (check status)');
        } catch (err) {
            toast(err.message, 'err');
        } finally {
            btn.disabled = false;
            btn.textContent = prev;
        }
    });

    $('communityForm').addEventListener('submit', async (e) => {
        e.preventDefault();
        const btn = $('commSubmitBtn');
        const prev = btn.textContent;
        btn.disabled = true;
        btn.textContent = '⏳ Cloning...';
        try {
            const r = await apiCall('add_community_mcp', {
                git_url: $('commGitUrl').value.trim(),
                folder: $('commFolder').value.trim(),
                notes: $('commNotes').value.trim(),
                clone_now: true,
            }, 120000);
            stateData = r.state;
            $('communityForm').reset();
            closeAddWizard();
            switchTab('community');
            renderAll();
            toast('Cloned custom Git MCP repository');
        } catch (err) {
            toast(err.message, 'err');
        } finally {
            btn.disabled = false;
            btn.textContent = prev;
        }
    });

    // Delegated clicks & toggles
    document.body.addEventListener('click', async (e) => {
        const openWiz = e.target.closest('[data-open-wizard]');
        if (openWiz) {
            openAddWizard(openWiz.dataset.openWizard || null);
            return;
        }
        const wizPick = e.target.closest('[data-wizard-pick]');
        if (wizPick) {
            openAddWizard(wizPick.dataset.wizardPick);
            return;
        }
        if (e.target.closest('[data-wizard-back]')) {
            openAddWizard(null);
            return;
        }
        const delAuthUser = e.target.closest('[data-del-auth-user]');
        if (delAuthUser) {
            const u = delAuthUser.dataset.delAuthUser;
            if (!confirm(`Remove web user '${u}'?`)) return;
            try {
                stateData = (await apiCall('web_auth_delete_user', { username: u }, 15000)).state;
                renderAll();
                toast(`Removed user '${u}'`);
                if (stateData.web_auth && stateData.web_auth.enabled && !stateData.web_auth.logged_in_user) {
                    window.location.reload();
                }
            } catch (err) { toast(err.message, 'err'); }
            return;
        }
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
                }, 30000);
                stateData = r.state;
                closeAddWizard();
                switchTab('catalog');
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
            try { stateData = (await apiCall('delete_cache_source', { id: delSrc.dataset.delSource }, 15000)).state; renderAll(); toast('Removed cache source'); }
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
                }, 240000);
                stateData = r.state;
                renderAll();
                toast(r.probe && r.probe.ok ? `Installed & loaded (${r.probe.tools.length} tools)` : (r.probe?.error || 'Installed! Run Setup .venv if dependencies are needed.'), r.probe && !r.probe.ok ? 'err' : 'ok');
            } catch (err) { toast(err.message, 'err'); renderAll(); }
            return;
        }
        const setupSrv = e.target.closest('[data-setup-srv]');
        if (setupSrv) {
            setupSrv.disabled = true;
            setupSrv.textContent = '⏳ Building .venv...';
            try {
                const r = await apiCall('setup_cache_server', { id: setupSrv.dataset.setupSrv }, 240000);
                stateData = r.state;
                renderAll();
                if (r.probe && r.probe.ok) {
                    toast(`Setup done & online (${r.probe.tools.length} tools)`);
                } else {
                    toast(r.setup && r.setup.step ? `Setup done: ${r.setup.step}` : 'Setup complete');
                }
            } catch (err) { toast(err.message, 'err'); renderAll(); }
            return;
        }
        const uninstSrv = e.target.closest('[data-uninstall-srv]');
        if (uninstSrv) {
            if (!confirm(`Uninstall '${uninstSrv.dataset.uninstallSrv}' from installed_mcps/?`)) return;
            try { stateData = (await apiCall('uninstall_cache_server', { id: uninstSrv.dataset.uninstallSrv }, 30000)).state; renderAll(); toast('Uninstalled server'); }
            catch (err) { toast(err.message, 'err'); }
            return;
        }
        const syncUp = e.target.closest('[data-sync-up]');
        if (syncUp) {
            syncUp.disabled = true;
            try { const r = await apiCall('sync_upstream', { id: syncUp.dataset.syncUp }, 240000); stateData = r.state; renderAll(); toast(r.probe && r.probe.ok ? `Synced (${r.probe.tools.length} tools)` : (r.probe?.error || 'Sync failed'), r.probe?.ok ? 'ok' : 'err'); }
            catch (err) { toast(err.message, 'err'); renderAll(); }
            return;
        }
        const editUp = e.target.closest('[data-edit-up]');
        if (editUp) {
            const up = (stateData.upstreams || []).find((u) => u.id === editUp.dataset.editUp);
            if (up) {
                openAddWizard('upstream', up);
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
            try { stateData = (await apiCall('delete_upstream', { id: delUp.dataset.delUp }, 15000)).state; renderAll(); toast('Removed upstream'); }
            catch (err) { toast(err.message, 'err'); }
            return;
        }
        const setupComm = e.target.closest('[data-setup-comm]');
        if (setupComm) {
            setupComm.disabled = true;
            try { const r = await apiCall('setup_community_mcp', { folder: setupComm.dataset.setupComm }, 240000); stateData = r.state; renderAll(); toast('Setup complete'); }
            catch (err) { toast(err.message, 'err'); renderAll(); }
            return;
        }
        const pullComm = e.target.closest('[data-pull-comm]');
        if (pullComm) {
            try { const r = await apiCall('pull_community_mcp', { folder: pullComm.dataset.pullComm }, 90000); stateData = r.state; renderAll(); toast('Pulled latest changes'); }
            catch (err) { toast(err.message, 'err'); }
            return;
        }
        const delComm = e.target.closest('[data-del-comm]');
        if (delComm) {
            const reason = prompt(`Remove '${delComm.dataset.delComm}' from installed_mcps/? Reason (optional):`, 'Removed via dashboard');
            if (reason === null) return;
            try { stateData = (await apiCall('delete_community_mcp', { folder: delComm.dataset.delComm, reason, delete_files: true }, 30000)).state; renderAll(); toast('Removed custom MCP'); }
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
            try { const r = await apiCall('load_cache_server', { id: el.dataset.loadSrv, enabled: el.checked }, 240000); stateData = r.state; renderAll(); toast(el.checked ? 'Loaded server into proxy' : 'Unloaded server'); }
            catch (err) { toast(err.message, 'err'); renderAll(); }
        } else if (el.dataset.toggleUp) {
            try { stateData = (await apiCall('toggle_upstream', { id: el.dataset.toggleUp, enabled: el.checked }, 15000)).state; renderAll(); }
            catch (err) { toast(err.message, 'err'); renderAll(); }
        } else if (el.dataset.toggleTool) {
            try { stateData = (await apiCall('toggle_tool', { tool: el.dataset.toggleTool, enabled: el.checked }, 15000)).state; renderAll(); }
            catch (err) { toast(err.message, 'err'); renderAll(); }
        } else if (el.dataset.loadComm) {
            try { const r = await apiCall('load_community_mcp', { folder: el.dataset.loadComm, enabled: el.checked }, 240000); stateData = r.state; renderAll(); toast(el.checked ? 'Loaded custom MCP' : 'Unloaded custom MCP'); }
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
    $('stdioConfigModal').addEventListener('click', (e) => { if (e.target === $('stdioConfigModal')) $('stdioConfigModal').classList.remove('open'); });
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
            }, 240000);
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
    $('toolModal').addEventListener('click', (e) => { if (e.target === $('toolModal')) $('toolModal').classList.remove('open'); });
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

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            ['addWizardModal', 'authModal', 'toolModal', 'stdioConfigModal'].forEach((id) => $(id).classList.remove('open'));
        }
    });

    renderAll();
})();
</script>
</body>
</html>
<?php
}
