#!/usr/bin/env bash
# Oneshot installer and updater for drogueship/mcp-proxy on Linux (Debian/Ubuntu).
# Usage:
#   curl -fsSL https://raw.githubusercontent.com/drogueship/mcp-proxy/main/install.sh | bash
#   ./install.sh [--port 8080] [--branch main] [--update-only] [--no-launch]

set -euo pipefail

# ---------------------------------------------------------------------------
# Configuration & CLI Flags
# ---------------------------------------------------------------------------
REPO_OWNER="drogueship"
PROXY_REPO="mcp-proxy"
CACHE_REPO="mcp-cache"
BRANCH="${MCP_PROXY_BRANCH:-main}"
PORT="${MCP_PROXY_PORT:-8080}"
INSTALL_ROOT="${MCP_PROXY_DIR:-$HOME/.local/share/mcp-proxy}"
BIN_DIR="$HOME/.local/bin"
PROXY_HOST="127.0.0.1"
MCP_PATH="" # Root serves Streamable HTTP MCP (POST) and admin UI (GET)
SERVER_NAME="mcp-proxy"
UPDATE_ONLY=0
NO_LAUNCH=0

usage() {
    cat <<EOF
Usage: $(basename "$0") [options]
  --port <port>      Port to bind on 127.0.0.1 (default: 8080)
  --branch <branch>  GitHub branch to fetch (default: main)
  --dir <path>       Install directory (default: ~/.local/share/mcp-proxy)
  --update-only      Only update mcp-proxy app files in place
  --no-launch        Do not start proxy / open browser at the end
  -h, --help         Show this help
EOF
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --port)        PORT="$2"; shift 2 ;;
        --branch)      BRANCH="$2"; shift 2 ;;
        --dir)         INSTALL_ROOT="$2"; shift 2 ;;
        --update-only) UPDATE_ONLY=1; shift ;;
        --no-launch)   NO_LAUNCH=1; shift ;;
        -h|--help)     usage; exit 0 ;;
        *)             echo "Unknown option: $1" >&2; usage; exit 1 ;;
    esac
done

APP_DIR="$INSTALL_ROOT/mcp-proxy"
CACHE_DIR="$INSTALL_ROOT/mcp-cache"
UPDATE_SCRIPT="$INSTALL_ROOT/update.sh"
LAUNCHER_BIN="$BIN_DIR/mcp-proxy"
PROXY_TARBALL_URL="https://github.com/${REPO_OWNER}/${PROXY_REPO}/archive/refs/heads/${BRANCH}.tar.gz"
CACHE_TARBALL_URL="https://github.com/${REPO_OWNER}/${CACHE_REPO}/archive/refs/heads/${BRANCH}.tar.gz"
PROXY_URL="http://${PROXY_HOST}:${PORT}"
MCP_URL="${PROXY_URL}${MCP_PATH}"

# ---------------------------------------------------------------------------
# Helpers
# ---------------------------------------------------------------------------
step() { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
info() { printf '    %s\n' "$*"; }
ok()   { printf '    \033[1;32m[OK]\033[0m %s\n' "$*"; }
warn() { printf '    \033[1;33m[WARN]\033[0m %s\n' "$*"; }
err()  { printf '    \033[1;31m[ERROR]\033[0m %s\n' "$*" >&2; }

prompt_read() {
    local prompt_text="$1"
    local reply=""
    if [[ -t 0 ]]; then
        read -r -p "$prompt_text" reply || true
    elif [[ -r /dev/tty ]]; then
        read -r -p "$prompt_text" reply </dev/tty || true
    fi
    printf '%s' "$reply"
}

fetch_file() {
    local url="$1"
    local dest="$2"
    if command -v curl >/dev/null 2>&1; then
        curl -fsSL "$url" -o "$dest"
    elif command -v wget >/dev/null 2>&1; then
        wget -qO "$dest" "$url"
    else
        err "Neither curl nor wget is installed."
        exit 1
    fi
}

refresh_path() {
    local d
    for d in "$HOME/.local/bin" "$HOME/.codex/bin" "$HOME/.antigravity/bin" "$HOME/.npm-global/bin"; do
        if [[ -d "$d" && ":$PATH:" != *":$d:"* ]]; then
            export PATH="$d:$PATH"
        fi
    done
}

run_remote_sh() {
    local url="$1"
    local shell_bin="${2:-bash}"
    local tmp_script
    tmp_script="$(mktemp)"

    if command -v curl >/dev/null 2>&1; then
        if ! curl -fsSL "$url" -o "$tmp_script"; then
            rm -f "$tmp_script"
            return 1
        fi
    elif command -v wget >/dev/null 2>&1; then
        if ! wget -qO "$tmp_script" "$url"; then
            rm -f "$tmp_script"
            return 1
        fi
    else
        rm -f "$tmp_script"
        err "Neither curl nor wget is available to fetch $url"
        return 1
    fi

    # Run with stdout/stderr attached directly to the terminal so child output/progress
    # streams live, while keeping stdin safe when install.sh itself is piped via curl|bash.
    local rc=0
    if [[ -t 0 ]]; then
        "$shell_bin" "$tmp_script" || rc=$?
    elif [[ -r /dev/tty ]]; then
        "$shell_bin" "$tmp_script" </dev/tty || rc=$?
    else
        "$shell_bin" "$tmp_script" </dev/null || rc=$?
    fi
    rm -f "$tmp_script"
    return "$rc"
}

# Safe JSON merger using PHP (guaranteed installed) so jq/python packages aren't required
merge_json_mcp() {
    local config_path="$1"
    local root_key="$2"
    local server_name="$3"
    local entry_json="$4"

    mkdir -p "$(dirname "$config_path")"

    php -r '
        [$file, $rootKey, $name, $entryJson] = array_slice($argv, 1);
        $entry = json_decode($entryJson, true, 512, JSON_THROW_ON_ERROR);
        $data = [];
        if (file_exists($file)) {
            $raw = trim((string)file_get_contents($file));
            if ($raw !== "") {
                $decoded = json_decode($raw, true);
                if (!is_array($decoded)) {
                    $bak = $file . ".bak." . date("YmdHis");
                    copy($file, $bak);
                    fwrite(STDERR, "Could not parse JSON in $file (backed up to $bak).\n");
                    exit(2);
                }
                $data = $decoded;
            }
        }
        if (!isset($data[$rootKey]) || !is_array($data[$rootKey])) {
            $data[$rootKey] = [];
        }
        $data[$rootKey][$name] = $entry;
        file_put_contents($file, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    ' "$config_path" "$root_key" "$server_name" "$entry_json"
}

# ---------------------------------------------------------------------------
# 1. Check / Install PHP + Python 3 (Debian/Ubuntu via apt-get, else guide)
# ---------------------------------------------------------------------------
print_manual_install_instructions() {
    cat <<'EOF'

    This installer auto-installs dependencies on Debian/Ubuntu (apt) only.
    Please install PHP CLI and Python 3 (with pip and venv/ensurepip) using your OS package manager,
    then re-run this script:

      Debian / Ubuntu: sudo apt-get update && sudo apt-get install -y php-cli php-curl php-mbstring php-sqlite3 php-xml python3 python3-pip python3-venv
      Fedora / RHEL:   sudo dnf install php-cli php-mbstring php-xml python3 python3-pip
      Arch Linux:      sudo pacman -S php python python-pip
      macOS (Brew):    brew install php python3
      Alpine:          sudo apk add php php-curl php-mbstring python3 py3-pip

EOF
}

python_venv_works() {
    # Note: on Debian/Ubuntu, `python3 -m venv --help` exits 0 even when python3-venv
    # is NOT installed. Actually test creating a venv with working pip/ensurepip.
    if ! python3 -c 'import venv, ensurepip' >/dev/null 2>&1; then
        return 1
    fi
    local tmp_venv
    tmp_venv="$(mktemp -d)"
    if python3 -m venv "$tmp_venv/v" >/dev/null 2>&1 \
        && [[ -x "$tmp_venv/v/bin/python3" ]] \
        && "$tmp_venv/v/bin/python3" -m pip --version >/dev/null 2>&1; then
        rm -rf "$tmp_venv"
        return 0
    fi
    rm -rf "$tmp_venv"
    return 1
}

ensure_deps() {
    step "Checking PHP and Python 3..."

    local missing_pkgs=()
    local need_php=0
    local need_py=0
    local need_venv=0

    if command -v php >/dev/null 2>&1; then
        ok "Found PHP $(php -r 'echo PHP_VERSION;') ($(command -v php))"
    else
        need_php=1
        missing_pkgs+=(php-cli php-curl php-mbstring php-sqlite3 php-xml)
    fi

    if command -v python3 >/dev/null 2>&1; then
        ok "Found $(python3 --version) ($(command -v python3))"
        if ! python_venv_works; then
            need_venv=1
            missing_pkgs+=(python3-venv)
            local py_mm
            py_mm="$(python3 -c 'import sys; print(f"{sys.version_info.major}.{sys.version_info.minor}")' 2>/dev/null || true)"
            if [[ -n "$py_mm" ]] && command -v apt-cache >/dev/null 2>&1 && apt-cache show "python${py_mm}-venv" >/dev/null 2>&1; then
                missing_pkgs+=("python${py_mm}-venv")
            fi
        else
            ok "Verified Python 3 venv + pip support"
        fi
        if ! python3 -m pip --version >/dev/null 2>&1; then
            missing_pkgs+=(python3-pip)
        fi
    else
        need_py=1
        need_venv=1
        missing_pkgs+=(python3 python3-pip python3-venv)
    fi

    if ! command -v curl >/dev/null 2>&1 && ! command -v wget >/dev/null 2>&1; then
        missing_pkgs+=(curl)
    fi

    if [[ ${#missing_pkgs[@]} -eq 0 ]]; then
        return 0
    fi

    if ! command -v apt-get >/dev/null 2>&1; then
        if [[ $need_php -eq 1 || $need_py -eq 1 || $need_venv -eq 1 ]]; then
            err "Required runtime(s) missing (${missing_pkgs[*]}) and apt-get is not available."
            print_manual_install_instructions
            exit 1
        else
            warn "Optional Python tooling (${missing_pkgs[*]}) missing and apt-get is unavailable; continuing."
            return 0
        fi
    fi

    info "Installing missing Debian/Ubuntu packages: ${missing_pkgs[*]}"
    local sudo_cmd=()
    if [[ $EUID -ne 0 ]]; then
        if command -v sudo >/dev/null 2>&1; then
            sudo_cmd=(sudo)
        else
            err "Need root privileges (sudo not found) to run: apt-get install -y ${missing_pkgs[*]}"
            exit 1
        fi
    fi

    "${sudo_cmd[@]}" apt-get update -qq
    "${sudo_cmd[@]}" apt-get install -y "${missing_pkgs[@]}"
    ok "Installed: ${missing_pkgs[*]}"

    if ! python_venv_works; then
        err "Python venv creation still failed after installing ${missing_pkgs[*]}. Install the matching python3.X-venv package and re-run."
        exit 1
    fi
}

# ---------------------------------------------------------------------------
# 2. Download / Update drogueship/mcp-proxy & sibling drogueship/mcp-cache
# ---------------------------------------------------------------------------
install_github_tarball() {
    local url="$1"
    local dest_dir="$2"
    local clean_replace="${3:-0}"

    local tmp_dir
    tmp_dir="$(mktemp -d)"

    local tarball="$tmp_dir/src.tar.gz"
    if ! fetch_file "$url" "$tarball"; then
        rm -rf "$tmp_dir"
        return 1
    fi
    tar -xzf "$tarball" -C "$tmp_dir"

    local extracted
    extracted="$(find "$tmp_dir" -mindepth 1 -maxdepth 1 -type d | head -n 1)"
    if [[ -z "$extracted" ]]; then
        rm -rf "$tmp_dir"
        return 1
    fi

    if [[ "$clean_replace" == "1" && -d "$dest_dir" ]]; then
        rm -rf "$dest_dir"
    fi
    mkdir -p "$dest_dir"
    cp -a "$extracted"/. "$dest_dir"/
    rm -rf "$tmp_dir"
}

install_app() {
    step "Downloading ${REPO_OWNER}/${PROXY_REPO} (${BRANCH})..."
    # Overlay-copy preserves proxy_state.json and installed_mcps/
    if ! install_github_tarball "$PROXY_TARBALL_URL" "$APP_DIR" 0; then
        err "Failed to download ${PROXY_TARBALL_URL}"
        exit 1
    fi
    ok "Installed/updated proxy in $APP_DIR"

    step "Downloading sibling catalog ${REPO_OWNER}/${CACHE_REPO} (${BRANCH})..."
    # Placed at ../mcp-cache relative to mcp-proxy so state.php auto-detects catalog.json
    if install_github_tarball "$CACHE_TARBALL_URL" "$CACHE_DIR" 1; then
        ok "Installed/updated MCP catalog cache in $CACHE_DIR"
    else
        warn "Could not download ${REPO_OWNER}/${CACHE_REPO}. You can add a catalog URL in the dashboard later."
    fi
}

# ---------------------------------------------------------------------------
# 3. Create Launcher & Updater Scripts
# ---------------------------------------------------------------------------
install_scripts() {
    step "Creating launcher ($LAUNCHER_BIN) and updater ($UPDATE_SCRIPT)..."
    mkdir -p "$BIN_DIR" "$INSTALL_ROOT"

    cat > "$UPDATE_SCRIPT" <<EOF
#!/usr/bin/env bash
set -euo pipefail
BRANCH="\${1:-$BRANCH}"
APP_DIR="$APP_DIR"
CACHE_DIR="$CACHE_DIR"

update_repo() {
    local url="\$1"
    local dest="\$2"
    local clean="\$3"
    local tmp_dir
    tmp_dir="\$(mktemp -d)"
    curl -fsSL "\$url" -o "\$tmp_dir/src.tar.gz"
    tar -xzf "\$tmp_dir/src.tar.gz" -C "\$tmp_dir"
    local src
    src="\$(find "\$tmp_dir" -mindepth 1 -maxdepth 1 -type d | head -n 1)"
    if [[ "\$clean" == "1" && -d "\$dest" ]]; then
        rm -rf "\$dest"
    fi
    mkdir -p "\$dest"
    cp -a "\$src"/. "\$dest"/
    rm -rf "\$tmp_dir"
}

echo "Updating ${REPO_OWNER}/${PROXY_REPO} (\$BRANCH)..."
update_repo "https://github.com/${REPO_OWNER}/${PROXY_REPO}/archive/refs/heads/\${BRANCH}.tar.gz" "\$APP_DIR" 0
echo "[OK] Updated \$APP_DIR (proxy_state.json and installed_mcps preserved)"

echo "Updating ${REPO_OWNER}/${CACHE_REPO} (\$BRANCH)..."
update_repo "https://github.com/${REPO_OWNER}/${CACHE_REPO}/archive/refs/heads/\${BRANCH}.tar.gz" "\$CACHE_DIR" 1
echo "[OK] Updated \$CACHE_DIR"

if command -v systemctl >/dev/null 2>&1 && systemctl --user is-active --quiet mcp-proxy.service 2>/dev/null; then
    systemctl --user restart mcp-proxy.service
    echo "[OK] Restarted mcp-proxy.service"
fi
EOF
    chmod +x "$UPDATE_SCRIPT"

    cat > "$LAUNCHER_BIN" <<EOF
#!/usr/bin/env bash
set -euo pipefail
PORT="\${MCP_PROXY_PORT:-$PORT}"
APP_DIR="$APP_DIR"
INSTALL_ROOT="$INSTALL_ROOT"
URL="http://127.0.0.1:\${PORT}"

for d in "\$HOME/.local/bin" "\$HOME/.codex/bin" "\$HOME/.antigravity/bin" "\$HOME/.npm-global/bin"; do
    if [[ -d "\$d" && ":\$PATH:" != *":\$d:"* ]]; then
        export PATH="\$d:\$PATH"
    fi
done

is_listening() {
    php -r '
        \$fp = @fsockopen("127.0.0.1", (int)\$argv[1], \$e, \$s, 0.3);
        if (\$fp) { fclose(\$fp); exit(0); }
        exit(1);
    ' "\$PORT"
}

open_browser() {
    if [[ -n "\${DISPLAY:-}\${WAYLAND_DISPLAY:-}" ]]; then
        if command -v xdg-open >/dev/null 2>&1; then
            nohup xdg-open "\$URL" >/dev/null 2>&1 &
            return
        fi
    fi
    echo "Open in your browser: \$URL"
}

run_with_proxy() {
    local provider="\${1:-}"
    if [[ \$# -gt 0 ]]; then shift; fi
    local extra_args=("\$@")

    local cmd_name="" label=""
    local default_args=()
    if [[ -n "\$provider" ]]; then
        case "\$provider" in
            vscode)  cmd_name="code";    label="VS Code";            default_args=(-n --wait) ;;
            claude)  cmd_name="claude";  label="Claude Code" ;;
            copilot) cmd_name="copilot"; label="GitHub Copilot CLI" ;;
            agy)     cmd_name="agy";     label="Antigravity (agy)" ;;
            codex)   cmd_name="codex";   label="OpenAI Codex CLI" ;;
            *)       cmd_name="\$provider"; label="\$provider" ;;
        esac

        if ! command -v "\$cmd_name" >/dev/null 2>&1; then
            echo "[ERROR] \$label (\$cmd_name) was not found in PATH." >&2
            echo "Re-run the MCP Proxy installer or install \$label, then try again." >&2
            exit 1
        fi
    fi

    PROXY_PID=""
    cleanup() {
        if [[ -n "\${PROXY_PID:-}" ]] && kill -0 "\$PROXY_PID" 2>/dev/null; then
            printf '\nStopping MCP Proxy (PID %s)...\n' "\$PROXY_PID"
            if command -v pkill >/dev/null 2>&1; then
                pkill -P "\$PROXY_PID" 2>/dev/null || true
            fi
            kill "\$PROXY_PID" 2>/dev/null || true
            wait "\$PROXY_PID" 2>/dev/null || true
        fi
    }
    trap cleanup EXIT INT TERM

    if ! is_listening; then
        (
            cd "\$APP_DIR"
            PHP_CLI_SERVER_WORKERS=4 exec php -S "127.0.0.1:\${PORT}" proxy.php
        ) > "\$INSTALL_ROOT/proxy.log" 2>&1 &
        PROXY_PID=\$!

        local i
        for i in \$(seq 1 40); do
            if is_listening; then break; fi
            sleep 0.25
        done
        echo "MCP Proxy started at \$URL (PID \$PROXY_PID)"
    else
        echo "MCP Proxy already running at \$URL"
    fi

    if [[ -n "\$cmd_name" ]]; then
        local run_args=()
        if [[ \${#default_args[@]} -gt 0 ]]; then
            run_args+=("\${default_args[@]}")
        fi
        if [[ \${#extra_args[@]} -gt 0 ]]; then
            run_args+=("\${extra_args[@]}")
        elif [[ "\$provider" == "vscode" ]]; then
            run_args+=(".")
        fi

        echo "Launching \$label... (MCP Proxy will stop when \$label exits)"
        local rc=0
        if [[ \${#run_args[@]} -gt 0 ]]; then
            "\$cmd_name" "\${run_args[@]}" || rc=\$?
        else
            "\$cmd_name" || rc=\$?
        fi
        return "\$rc"
    else
        open_browser
        read -r -p "Press Enter (or Ctrl+C) to stop MCP Proxy and exit..." _ || true
    fi
}

case "\${1:-start}" in
    update)
        exec "$UPDATE_SCRIPT" "\${2:-$BRANCH}"
        ;;
    open)
        open_browser
        ;;
    run)
        shift
        run_with_proxy "\$@"
        ;;
    start)
        if ! is_listening; then
            echo "Starting MCP Proxy on \$URL ..."
            cd "\$APP_DIR"
            PHP_CLI_SERVER_WORKERS=4 exec php -S "127.0.0.1:\${PORT}" proxy.php
        else
            echo "MCP Proxy is already listening on \$URL"
            open_browser
        fi
        ;;
    *)
        echo "Usage: mcp-proxy [start|open|run [provider] [args...]|update]"
        exit 1
        ;;
esac
EOF
    chmod +x "$LAUNCHER_BIN"
    ok "Created $LAUNCHER_BIN and $UPDATE_SCRIPT"

    if [[ ":$PATH:" != *":$BIN_DIR:"* ]]; then
        warn "$BIN_DIR is not in your PATH. Add: export PATH=\"\$HOME/.local/bin:\$PATH\""
    fi
}

# ---------------------------------------------------------------------------
# 4. Optional User-Level systemd Service
# ---------------------------------------------------------------------------
SYSTEMD_ENABLED=0

setup_systemd() {
    if ! command -v systemctl >/dev/null 2>&1; then
        return 0
    fi
    if ! systemctl --user status >/dev/null 2>&1 && ! systemctl --user list-units >/dev/null 2>&1; then
        info "User systemd session not active (e.g. container/WSL without systemd); skipping service setup."
        return 0
    fi

    step "Systemd user service (optional)"
    local ans
    ans="$(prompt_read "    Install & enable ~/.config/systemd/user/mcp-proxy.service? [Y/n]: ")"
    if [[ "${ans,,}" == "n" || "${ans,,}" == "no" ]]; then
        info "Skipped systemd service."
        return 0
    fi

    local php_bin unit_dir unit_file
    php_bin="$(command -v php)"
    unit_dir="$HOME/.config/systemd/user"
    unit_file="$unit_dir/mcp-proxy.service"
    mkdir -p "$unit_dir"

    cat > "$unit_file" <<EOF
[Unit]
Description=MCP Proxy (${REPO_OWNER}/${PROXY_REPO})
After=network.target

[Service]
Type=simple
WorkingDirectory=${APP_DIR}
Environment=PHP_CLI_SERVER_WORKERS=4
ExecStart=${php_bin} -S ${PROXY_HOST}:${PORT} proxy.php
Restart=on-failure
RestartSec=3

[Install]
WantedBy=default.target
EOF

    systemctl --user daemon-reload
    systemctl --user enable --now mcp-proxy.service
    SYSTEMD_ENABLED=1
    ok "Enabled and started mcp-proxy.service (logs: journalctl --user -u mcp-proxy -f)"
}

# ---------------------------------------------------------------------------
# 5. Client Installation & MCP Registration
# ---------------------------------------------------------------------------
configure_vscode() {
    local cfg="$HOME/.config/Code/User/mcp.json"
    if merge_json_mcp "$cfg" "servers" "$SERVER_NAME" "{\"type\":\"http\",\"url\":\"${MCP_URL}\"}"; then
        ok "Updated $cfg"
    else
        warn "Add manually to $cfg under \"servers\": { \"$SERVER_NAME\": { \"type\": \"http\", \"url\": \"$MCP_URL\" } }"
    fi
}

configure_claude() {
    if ! command -v claude >/dev/null 2>&1; then
        info "Installing Claude Code (https://claude.ai/install.sh)..."
        run_remote_sh "https://claude.ai/install.sh" bash || warn "Claude Code install failed."
        refresh_path
    fi

    if command -v claude >/dev/null 2>&1; then
        claude mcp remove "$SERVER_NAME" >/dev/null 2>&1 || true
        if claude mcp add --transport http --scope user "$SERVER_NAME" "$MCP_URL"; then
            ok "Added $SERVER_NAME to Claude Code."
            return
        fi
    fi

    local cfg="$HOME/.claude.json"
    if merge_json_mcp "$cfg" "mcpServers" "$SERVER_NAME" "{\"type\":\"http\",\"url\":\"${MCP_URL}\"}"; then
        ok "Updated $cfg"
    fi
}

configure_copilot() {
    if ! command -v copilot >/dev/null 2>&1; then
        info "Installing GitHub Copilot CLI (https://gh.io/copilot-install)..."
        run_remote_sh "https://gh.io/copilot-install" bash || warn "Copilot CLI oneshot installer failed."
        refresh_path
        if ! command -v copilot >/dev/null 2>&1 && command -v npm >/dev/null 2>&1; then
            info "Trying fallback: npm install -g @github/copilot..."
            npm install -g @github/copilot || warn "npm install -g @github/copilot failed."
            refresh_path
        fi
    fi

    local cfg="$HOME/.copilot/mcp-config.json"
    if merge_json_mcp "$cfg" "mcpServers" "$SERVER_NAME" "{\"type\":\"http\",\"url\":\"${MCP_URL}\"}"; then
        ok "Updated $cfg"
    fi
}

configure_antigravity() {
    if ! command -v agy >/dev/null 2>&1; then
        info "Installing Antigravity CLI (https://antigravity.google/cli/install.sh)..."
        run_remote_sh "https://antigravity.google/cli/install.sh" bash || warn "Antigravity CLI install failed. You can also install from https://antigravity.google"
        refresh_path
    fi

    local cfg="$HOME/.gemini/config/mcp_config.json"
    if merge_json_mcp "$cfg" "mcpServers" "$SERVER_NAME" "{\"url\":\"${MCP_URL}\"}"; then
        ok "Updated $cfg"
    fi
}

configure_codex() {
    if ! command -v codex >/dev/null 2>&1; then
        info "Installing OpenAI Codex CLI (https://chatgpt.com/codex/install.sh)..."
        run_remote_sh "https://chatgpt.com/codex/install.sh" sh || warn "Codex oneshot installer failed; trying fallback..."
        refresh_path
        if ! command -v codex >/dev/null 2>&1; then
            if command -v npm >/dev/null 2>&1; then
                info "Installing OpenAI Codex CLI via npm (@openai/codex)..."
                npm install -g @openai/codex || warn "npm install -g @openai/codex failed."
                refresh_path
            else
                warn "Could not install OpenAI Codex CLI automatically. Writing ~/.codex/config.toml anyway."
            fi
        fi
    fi

    if command -v codex >/dev/null 2>&1; then
        codex mcp remove "$SERVER_NAME" >/dev/null 2>&1 || true
        if codex mcp add "$SERVER_NAME" --url "$MCP_URL"; then
            ok "Added $SERVER_NAME to Codex CLI."
            return
        fi
    fi

    local cfg="$HOME/.codex/config.toml"
    mkdir -p "$(dirname "$cfg")"
    php -r '
        [$file, $name, $url] = array_slice($argv, 1);
        $content = file_exists($file) ? (string)file_get_contents($file) : "";
        $header = "[mcp_servers." . $name . "]";
        $block = $header . "\nurl = \"" . $url . "\"\n";
        $pattern = "/^" . preg_quote($header, "/") . "\\R[^\\[]*/m";
        if (preg_match($pattern, $content)) {
            $content = preg_replace($pattern, $block . "\n", $content, 1);
        } else {
            if ($content !== "" && !str_ends_with($content, "\n")) {
                $content .= "\n";
            }
            $content .= "\n" . $block;
        }
        file_put_contents($file, $content);
    ' "$cfg" "$SERVER_NAME" "$MCP_URL"
    ok "Updated $cfg"
}

tag_bool() {
    if [[ "$1" == "1" ]]; then
        printf '(detected)'
    else
        printf '(not found - will install/preconfigure)'
    fi
}

SELECTED_PROVIDERS=()
CREATED_LAUNCHERS=()

configure_clients() {
    step "Configure AI clients / VS Code"

    local has_code=0 has_claude=0 has_copilot=0 has_agy=0 has_codex=0
    (command -v code >/dev/null 2>&1 || [[ -d "$HOME/.config/Code" ]]) && has_code=1
    command -v claude  >/dev/null 2>&1 && has_claude=1
    command -v copilot >/dev/null 2>&1 && has_copilot=1
    command -v agy     >/dev/null 2>&1 && has_agy=1
    command -v codex   >/dev/null 2>&1 && has_codex=1

    info "Select tools to configure for ${MCP_URL} (comma-separated, e.g. 1,2 or Enter to skip):"
    info "[1] VS Code            $(tag_bool "$has_code")"
    info "[2] Claude Code        $(tag_bool "$has_claude")"
    info "[3] GitHub Copilot CLI $(tag_bool "$has_copilot")"
    info "[4] Antigravity (agy)  $(tag_bool "$has_agy")"
    info "[5] OpenAI Codex CLI   $(tag_bool "$has_codex")"
    info "[0] Skip"

    local choice
    choice="$(prompt_read "    Selection: ")"
    choice="${choice// /}"
    if [[ -z "$choice" || "$choice" == "0" ]]; then
        info "Skipped client configuration."
        return 0
    fi

    IFS=',' read -ra picks <<< "$choice"
    for pick in "${picks[@]}"; do
        case "$pick" in
            1) configure_vscode;      SELECTED_PROVIDERS+=("vscode") ;;
            2) configure_claude;      SELECTED_PROVIDERS+=("claude") ;;
            3) configure_copilot;     SELECTED_PROVIDERS+=("copilot") ;;
            4) configure_antigravity; SELECTED_PROVIDERS+=("agy") ;;
            5) configure_codex;       SELECTED_PROVIDERS+=("codex") ;;
            *) warn "Unknown option: $pick" ;;
        esac
    done
}

install_desktop_launchers() {
    step "Creating Desktop start-proxy script(s)..."

    local desktop_dir=""
    if command -v xdg-user-dir >/dev/null 2>&1; then
        desktop_dir="$(xdg-user-dir DESKTOP 2>/dev/null || true)"
    fi
    if [[ -z "$desktop_dir" || "$desktop_dir" == "$HOME" ]]; then
        desktop_dir="$HOME/Desktop"
    fi

    local target_dir="$desktop_dir"
    if [[ ! -d "$target_dir" ]]; then
        target_dir="$INSTALL_ROOT"
    fi

    if [[ ${#SELECTED_PROVIDERS[@]} -eq 0 ]]; then
        local script_path="$target_dir/start-proxy.sh"
        cat > "$script_path" <<EOF
#!/usr/bin/env bash
exec "$LAUNCHER_BIN" run
EOF
        chmod +x "$script_path"
        CREATED_LAUNCHERS+=("$script_path")
        ok "Created launcher: $script_path"
        return 0
    fi

    local seen=""
    local prov
    for prov in "${SELECTED_PROVIDERS[@]}"; do
        if [[ " $seen " == *" $prov "* ]]; then continue; fi
        seen="$seen $prov"
        local script_path="$target_dir/start-proxy-${prov}.sh"
        cat > "$script_path" <<EOF
#!/usr/bin/env bash
exec "$LAUNCHER_BIN" run "$prov" "\$@"
EOF
        chmod +x "$script_path"
        CREATED_LAUNCHERS+=("$script_path")
        ok "Created launcher: $script_path"
    done
}

# ---------------------------------------------------------------------------
# Main
# ---------------------------------------------------------------------------
printf '\033[1;35m=== MCP Proxy Installer (Linux User-Space) ===\033[0m\n'
info "Install dir: $INSTALL_ROOT"
info "Proxy URL:   $PROXY_URL"

if [[ $UPDATE_ONLY -eq 1 ]]; then
    install_app
    if command -v systemctl >/dev/null 2>&1 && systemctl --user is-active --quiet mcp-proxy.service 2>/dev/null; then
        systemctl --user restart mcp-proxy.service
        ok "Restarted mcp-proxy.service"
    fi
    printf '\n\033[1;32mUpdate complete!\033[0m\n'
    exit 0
fi

ensure_deps
install_app
install_scripts
setup_systemd
configure_clients
install_desktop_launchers

printf '\n\033[1;32m=== Done! ===\033[0m\n'
info "Run manually:    $LAUNCHER_BIN"
for dl in "${CREATED_LAUNCHERS[@]}"; do
    info "Start + stop:    $dl (stops proxy on exit)"
done
info "Update anytime:  $LAUNCHER_BIN update"
info "Admin UI / MCPs: $PROXY_URL"

if [[ $NO_LAUNCH -eq 0 ]]; then
    if [[ $SYSTEMD_ENABLED -eq 1 ]]; then
        "$LAUNCHER_BIN" open || true
    else
        step "Starting MCP Proxy in background and opening $PROXY_URL..."
        nohup "$LAUNCHER_BIN" start > "$INSTALL_ROOT/proxy.log" 2>&1 &
        sleep 1
        "$LAUNCHER_BIN" open || true
        info "Proxy log: $INSTALL_ROOT/proxy.log"
    fi
fi
