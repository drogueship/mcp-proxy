"""
Cross-platform stdio MCP JSON-RPC 2.0 bridge helper for Santa's PHP MCP Proxy.

Spawns any Node.js or Python stdio MCP server cleanly (Windows + Linux safe,
non-blocking reader threads so stdout/stderr pipes never deadlock), performs
the MCP handshake (initialize -> notifications/initialized), and runs either:
  - mode="probe": tools/list -> returns discovered tools, serverInfo, latency
  - mode="call":  tools/call -> returns the tool's MCP result payload

Invoked by mcp_proxy/upstream_client.php with a base64-encoded JSON argument.
"""

import base64
import json
import os
import queue
import subprocess
import sys
import threading
import time
from typing import Any, Dict, List, Optional


def _reader_thread(stream, out_queue: "queue.Queue[Optional[str]]") -> None:
    try:
        for line in iter(stream.readline, ""):
            out_queue.put(line)
    except Exception:
        pass
    finally:
        out_queue.put(None)


def _send_json(proc: subprocess.Popen, payload: Dict[str, Any]) -> None:
    assert proc.stdin is not None
    raw = json.dumps(payload, separators=(",", ":")) + "\n"
    proc.stdin.write(raw)
    proc.stdin.flush()


def _wait_rpc_response(
    stdout_q: "queue.Queue[Optional[str]]",
    expected_id: int,
    deadline: float,
) -> Optional[Dict[str, Any]]:
    while True:
        remaining = deadline - time.monotonic()
        if remaining <= 0:
            return None
        try:
            line = stdout_q.get(timeout=min(remaining, 0.5))
        except queue.Empty:
            continue
        if line is None:
            return None
        stripped = line.strip()
        if not stripped or not stripped.startswith("{"):
            # Skip non-JSON startup log lines printed to stdout
            continue
        try:
            msg = json.loads(stripped)
        except json.JSONDecodeError:
            continue
        if isinstance(msg, dict) and msg.get("id") == expected_id:
            return msg


def run_stdio_mcp(cfg: Dict[str, Any]) -> Dict[str, Any]:
    t0 = time.monotonic()
    command: List[str] = [str(x) for x in (cfg.get("command") or [])]
    cwd: Optional[str] = cfg.get("cwd") or None
    env_extra: Dict[str, str] = {str(k): str(v) for k, v in (cfg.get("env") or {}).items()}
    mode: str = str(cfg.get("mode") or "probe")
    timeout: float = float(cfg.get("timeout") or 20.0)

    if not command:
        return {"ok": False, "error": "Empty stdio command."}

    env = os.environ.copy()
    env.update(env_extra)
    env.setdefault("PYTHONUNBUFFERED", "1")
    env.setdefault("PYTHONIOENCODING", "utf-8")
    env.setdefault("NO_COLOR", "1")

    try:
        proc = subprocess.Popen(
            command,
            cwd=cwd,
            env=env,
            stdin=subprocess.PIPE,
            stdout=subprocess.PIPE,
            stderr=subprocess.PIPE,
            text=True,
            encoding="utf-8",
            errors="replace",
            bufsize=1,
        )
    except FileNotFoundError as exc:
        return {"ok": False, "error": f"Executable not found ({command[0]}): {exc}", "latency_ms": 0}
    except Exception as exc:
        return {"ok": False, "error": f"Failed to launch stdio MCP server: {exc}", "latency_ms": 0}

    stdout_q: "queue.Queue[Optional[str]]" = queue.Queue()
    stderr_lines: List[str] = []

    def _stderr_reader() -> None:
        assert proc.stderr is not None
        try:
            for line in iter(proc.stderr.readline, ""):
                if len(stderr_lines) < 40:
                    stderr_lines.append(line.rstrip("\r\n"))
        except Exception:
            pass

    t_out = threading.Thread(target=_reader_thread, args=(proc.stdout, stdout_q), daemon=True)
    t_err = threading.Thread(target=_stderr_reader, daemon=True)
    t_out.start()
    t_err.start()

    deadline = time.monotonic() + timeout

    def _stderr_tail() -> str:
        return "\n".join(stderr_lines[-8:]).strip()

    try:
        # 1. Initialize handshake
        _send_json(proc, {
            "jsonrpc": "2.0",
            "id": 1,
            "method": "initialize",
            "params": {
                "protocolVersion": "2025-03-26",
                "capabilities": {},
                "clientInfo": {"name": "Santa-MCP-Proxy-Stdio", "version": "2.2.0"},
            },
        })
        init_resp = _wait_rpc_response(stdout_q, 1, deadline)
        if not init_resp:
            err = _stderr_tail()
            return {
                "ok": False,
                "error": "Timed out or exited during MCP initialize." + (f" Stderr: {err}" if err else ""),
                "latency_ms": int(round((time.monotonic() - t0) * 1000)),
            }
        if "error" in init_resp and init_resp["error"]:
            return {
                "ok": False,
                "error": f"MCP initialize error: {init_resp['error']}",
                "latency_ms": int(round((time.monotonic() - t0) * 1000)),
            }

        init_result = init_resp.get("result") or {}
        server_info = init_result.get("serverInfo") if isinstance(init_result.get("serverInfo"), dict) else None

        # 2. Send notifications/initialized
        _send_json(proc, {"jsonrpc": "2.0", "method": "notifications/initialized"})

        if mode == "probe":
            _send_json(proc, {"jsonrpc": "2.0", "id": 2, "method": "tools/list", "params": {}})
            list_resp = _wait_rpc_response(stdout_q, 2, deadline)
            latency = int(round((time.monotonic() - t0) * 1000))
            if not list_resp:
                err = _stderr_tail()
                return {
                    "ok": False,
                    "error": "Timed out waiting for tools/list." + (f" Stderr: {err}" if err else ""),
                    "latency_ms": latency,
                    "server_info": server_info,
                    "tools": [],
                }
            if "error" in list_resp and list_resp["error"]:
                return {
                    "ok": False,
                    "error": f"tools/list error: {list_resp['error']}",
                    "latency_ms": latency,
                    "server_info": server_info,
                    "tools": [],
                }
            raw_tools = (list_resp.get("result") or {}).get("tools") or []
            clean_tools = []
            for t in raw_tools:
                if isinstance(t, dict) and t.get("name"):
                    clean_tools.append({
                        "name": str(t["name"]),
                        "description": str(t.get("description") or ""),
                        "inputSchema": t.get("inputSchema") if isinstance(t.get("inputSchema"), dict) else {"type": "object", "properties": {}},
                    })
            return {
                "ok": True,
                "error": None,
                "latency_ms": latency,
                "server_info": server_info,
                "tools": clean_tools,
            }

        # mode == "call"
        tool_name = str(cfg.get("tool_name") or "")
        arguments = cfg.get("arguments") if isinstance(cfg.get("arguments"), dict) else {}
        _send_json(proc, {
            "jsonrpc": "2.0",
            "id": 2,
            "method": "tools/call",
            "params": {"name": tool_name, "arguments": arguments},
        })
        call_resp = _wait_rpc_response(stdout_q, 2, deadline)
        latency = int(round((time.monotonic() - t0) * 1000))
        if not call_resp:
            err = _stderr_tail()
            return {
                "ok": False,
                "error": f"Timed out waiting for tools/call '{tool_name}'." + (f" Stderr: {err}" if err else ""),
                "latency_ms": latency,
            }
        if "error" in call_resp and call_resp["error"]:
            return {
                "ok": False,
                "error": f"Upstream stdio JSON-RPC error: {call_resp['error']}",
                "latency_ms": latency,
            }
        return {
            "ok": True,
            "result": call_resp.get("result"),
            "latency_ms": latency,
        }
    finally:
        try:
            if proc.stdin:
                proc.stdin.close()
        except Exception:
            pass
        try:
            proc.terminate()
            proc.wait(timeout=2.0)
        except Exception:
            try:
                proc.kill()
            except Exception:
                pass


if __name__ == "__main__":
    if len(sys.argv) < 2:
        print(json.dumps({"ok": False, "error": "Missing base64 payload argument."}))
        sys.exit(1)
    payload = json.loads(base64.b64decode(sys.argv[1]).decode("utf-8"))
    print(json.dumps(run_stdio_mcp(payload)))
