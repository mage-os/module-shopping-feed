<?php
declare(strict_types=1);

// Only list upstream findings that cannot be resolved within a tested profile.
// The audit checks both the ID and the package, and fails when an entry becomes stale.
$flysystem = ['PKSA-w9tt-7782-78jx' => 'league/flysystem'];
$jwtFramework = [
    'PKSA-nw7t-jkd4-nbqj' => 'web-token/jwt-framework',
    'PKSA-v91r-5yvq-6fb3' => 'web-token/jwt-framework',
];
$predis = [
    'PKSA-b567-hr8h-6y87' => 'predis/predis',
    'PKSA-hqv4-17sz-1xjt' => 'predis/predis',
    'PKSA-9dc3-9gw5-3ypy' => 'predis/predis',
    'PKSA-b9nx-czcm-7mvn' => 'predis/predis',
];

return [
    // Magento requires Flysystem 2.x on 2.4.7 and jwt-framework 3.x on both older branches.
    'magento/project-community-edition:2.4.7-p10' => $flysystem + $jwtFramework,
    'magento/project-community-edition:2.4.8-p5' => $jwtFramework,
    // These platforms require Predis 2.x. The fixes are in 3.7.1, 3.8.2 and 3.9.0 only.
    'magento/project-community-edition:2.4.9' => $predis,
    'mage-os/project-community-edition:3.5.0' => $predis,
    'mage-os/project-community-edition:3.6.0' => $predis,
    'mage-os/project-community-edition:4.0.0' => $predis,
    'mage-os/project-community-edition:4.1.0' => $predis,
    // The fixed Laminas releases require PHP 8.2 or newer. Check the lock in check-development-audit.php.
    'php-8.1-tools:magento/magento2-base:2.4.7-p10' => $flysystem + [
        'PKSA-zmjp-cr5p-m9p4' => 'laminas/laminas-db',
        'PKSA-nv2f-trh5-8mb7' => 'laminas/laminas-db',
        'PKSA-xn7j-m1zk-v6f1' => 'laminas/laminas-filter',
        'PKSA-1hv9-tg79-ww3r' => 'laminas/laminas-session',
    ],
];
