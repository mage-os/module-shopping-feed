<?php
declare(strict_types=1);

// Advisories against a platform's own dependency that have no fixed release inside the version the
// platform requires. CI reports each one and fails on every other advisory. An entry that stops
// appearing fails too, so it is removed as soon as the platform or the package is fixed.
// Keyed by the exact matrix profile; the module's own dependencies never belong here.
$jwtFramework = ['PKSA-nw7t-jkd4-nbqj', 'PKSA-v91r-5yvq-6fb3'];
// Magento 2.4.9 and Mage-OS require predis/predis ^2.0; the fixes are only in 3.6.1 and 3.7.1.
$predis = ['PKSA-b567-hr8h-6y87', 'PKSA-f9j7-4qg7-xnh7'];

return [
    'magento/project-community-edition:2.4.7-p10' => [
        // Magento requires league/flysystem ^2.4; the fix is only in 3.x.
        'league/flysystem' => ['PKSA-w9tt-7782-78jx'],
        // Magento requires web-token/jwt-framework ^3.1; the fixes are only in 4.2.10 and 4.3.1.
        'web-token/jwt-framework' => $jwtFramework,
    ],
    // The module's own PHP 8.1 tool graph resolves Magento's 2.4.7-p10 base and framework packages,
    // which bring Flysystem 2.x but not jwt-framework. check-development-audit.php selects it.
    'php-8.1-tools:magento/magento2-base:2.4.7-p10' => [
        'league/flysystem' => ['PKSA-w9tt-7782-78jx'],
    ],
    'magento/project-community-edition:2.4.8-p5' => [
        // Magento requires web-token/jwt-framework ^3.4; the fixes are only in 4.2.10 and 4.3.1.
        'web-token/jwt-framework' => $jwtFramework,
    ],
    'magento/project-community-edition:2.4.9' => [
        'predis/predis' => $predis,
    ],
    'mage-os/project-community-edition:3.5.0' => [
        'predis/predis' => $predis,
    ],
    'mage-os/project-community-edition:3.6.0' => [
        'predis/predis' => $predis,
    ],
];
