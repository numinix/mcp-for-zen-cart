<?php
/**
 * Runs after the MCP for Zen Cart core boot at priority 80. The init script
 * itself still checks the core-status API, so this extension remains safe when
 * the core is absent, disabled, or too old.
 */
$autoLoadConfig[90][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_example_mcp_extension.php',
];
