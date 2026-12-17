<?php
/**
 * Public-facing entrypoint for the standalone PHP MCP Proxy.
 * Enforces MCP_PROXY_TOKEN (or SANTA_MCP_TOKEN) Bearer authentication and
 * restricts exposed tools to public-safe proxy tools and upstreams explicitly
 * marked "Expose in Public Mode".
 */

define('MCP_PROXY_MODE', 'public');
require __DIR__ . '/proxy.php';
