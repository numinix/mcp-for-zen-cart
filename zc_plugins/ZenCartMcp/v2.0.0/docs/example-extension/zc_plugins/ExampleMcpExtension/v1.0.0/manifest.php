<?php
/**
 * Example MCP extension for MCP for Zen Cart.
 */
return [
    'pluginVersion' => 'v1.0.0',
    'pluginName' => 'Example MCP Extension',
    'pluginDescription' => 'Reference extension for MCP for Zen Cart. Adds one read-only tool, one confirmed mutation, and one shopper-safe chatbot tool. The MCP tools are disabled automatically when the core plugin is missing or inactive.',
    'pluginAuthor' => 'Numinix',
    'pluginId' => 0,
    'zcVersions' => ['v201', 'v210', 'v211', 'v221', 'v222', 'v223'],
    // Informational in Zen Cart 2.x: Plugin Manager does not enforce this.
    // The init file therefore checks the supported core-status API itself.
    'requiresPlugins' => ['ZenCartMcp'],
    'changelog' => 'v1.0.0: Reference extension for the MCP for Zen Cart developer guide.',
    'github_repo' => 'https://github.com/numinix/mcp-for-zen-cart',
    'pluginGroups' => [],
];
