<?php
$autoLoadConfig[60][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_zen_cart_mcp_well_known.php',
];

$autoLoadConfig[80][] = [
    'autoType' => 'init_script',
    'loadFile' => 'init_zen_cart_mcp.php',
];

$autoLoadConfig[200][] = [
    'autoType' => 'class',
    'loadFile' => 'observers/ZenCartMcpDiscoveryObserver.php',
    'classPath' => DIR_WS_CLASSES,
];

$autoLoadConfig[200][] = [
    'autoType' => 'classInstantiate',
    'className' => 'ZenCartMcpDiscoveryObserver',
    'objectName' => 'zenCartMcpDiscoveryObserver',
];

$autoLoadConfig[200][] = [
    'autoType' => 'class',
    'loadFile' => 'observers/ZenCartMcpShippingUpgradeObserver.php',
    'classPath' => DIR_WS_CLASSES,
];

$autoLoadConfig[200][] = [
    'autoType' => 'classInstantiate',
    'className' => 'ZenCartMcpShippingUpgradeObserver',
    'objectName' => 'zenCartMcpShippingUpgradeObserver',
];
