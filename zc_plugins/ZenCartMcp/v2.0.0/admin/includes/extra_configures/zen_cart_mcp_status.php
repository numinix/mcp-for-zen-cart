<?php
/**
 * Admin-side availability helper definitions for MCP for Zen Cart.
 *
 * Inside the encapsulated plugin the catalog copy is one tree over. When the
 * installer copies this shim into the real admin directory, the catalog copy
 * is under the store root's includes/extra_configures instead.
 */
$zenCartMcpStatusCandidates = [
    dirname(__DIR__, 3) . '/catalog/includes/extra_configures/zen_cart_mcp_status.php',
    dirname(__DIR__, 3) . '/includes/extra_configures/zen_cart_mcp_status.php',
];
foreach ($zenCartMcpStatusCandidates as $zenCartMcpStatusFile) {
    if (is_file($zenCartMcpStatusFile)) {
        require_once $zenCartMcpStatusFile;
        break;
    }
}
unset($zenCartMcpStatusCandidates, $zenCartMcpStatusFile);
