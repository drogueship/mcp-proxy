# MCP Proxy — Standalone PHP MCP Gateway

A standalone PHP JSON-RPC 2.0 Streamable HTTP MCP gateway and browser control panel.

Windows users will require PHP and Python, installers can be found online or via helper at [`win-essence`](https://github.com/drogueship/win-essence)

or

Quick install:
- Windows (PowerShell): `irm https://arrow.simpleheading.com/install.ps1 | iex`
- Debian / Ubuntu: `curl https://arrow.simpleheading.com/install.sh | bash`

On Debian / Ubuntu, root or sudo is needed only if dependencies are missing. The installer uses apt to install `python3-venv` and any other missing dependencies.

## Features

- **Starts clean** (`mcp_tour` helper only). Every tool comes from servers you explicitly install or connect.
- **MCP Cache Catalog Installer (`catalog.php`)** — Point the dashboard at an `mcp-cache` GitHub URL, raw `catalog.json` URL, or local checkout folder to browse, install (via `git sparse-checkout` or local copy), build isolated `.venv` environments, and toggle individual MCP servers.
- **Upstream HTTP/SSE & Stdio Routing (`upstream_client.php` + `stdio_bridge.py`)** — Discovers tools via `initialize` -> `tools/list`, prevents name collisions via prefixes, handles both `application/json` and `text/event-stream`, and routes live `tools/call` requests with proxy loop protection (`X-Santa-Proxy-Hop`).
- **Lazy Discovery ("See More") Mode** — Toggle between Full tool lists and Compact mode (`mcp_discover_tools` + `mcp_call_tool`) to keep LLM context lean across many servers.
- **Web Access Padlock (Optional Login)** — Click the **Add Lock / Padlock** button in the dashboard top bar to add users with PHP `password_hash()` / `password_verify()` (including random password and hash generation) and lock the browser control panel without disrupting loopback MCP JSON-RPC clients.
- **Local & Public Modes** — `proxy.php` enforces loopback-only (`127.0.0.1` / `::1`); `public.php` requires Bearer token auth (`MCP_PROXY_TOKEN`) and only exposes upstreams explicitly marked *Expose in Public Mode*.

## Quick Start

### Local Mode (Loopback Only)
```bash
php -S 127.0.0.1:8080 proxy.php
```
Open `http://127.0.0.1:8080/` in your browser to manage cache catalogs, install servers, and toggle tools.

### Public Mode (Bearer Token Required)
```powershell
$env:MCP_PROXY_TOKEN = "replace-with-strong-random-token"
php -S 0.0.0.0:8080 public.php
```

### Auto-Connecting an MCP Cache Repo
Set `MCP_CACHE_URL` before starting the proxy (or add it in the **MCP Cache Catalog** tab):
```powershell
$env:MCP_CACHE_URL = "https://github.com/drogueship/mcp-cache"
php -S 127.0.0.1:8080 proxy.php
```
If a sibling `../mcp-cache/catalog.json` directory exists on disk, the proxy detects it automatically on first run.

## License

Licensed under the [GNU Affero General Public License v3.0 (AGPL-3.0-or-later)](LICENSE).
