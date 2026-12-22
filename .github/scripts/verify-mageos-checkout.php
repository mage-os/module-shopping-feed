<?php
declare(strict_types=1);

use Composer\InstalledVersions;
use Magento\Framework\Component\ComponentRegistrar;
use MageOS\ShoppingFeed\Model\ProductSelection\Selection;

// Check the installed application, before the unit bootstrap can prepend its own autoloader.
$root = $argv[1] ?? '';
$version = $argv[2] ?? '';
require $root . '/app/bootstrap.php';

$module = 'mage-os/module-shopping-feed';
$checkout = dirname(__DIR__, 2);
$registered = (new ComponentRegistrar())->getPath(ComponentRegistrar::MODULE, 'MageOS_ShoppingFeed');
if (InstalledVersions::getPrettyVersion('mage-os/product-community-edition') !== $version
    || InstalledVersions::getPrettyVersion($module) !== 'dev-ci'
    || realpath((string) InstalledVersions::getInstallPath($module)) !== $checkout
    || realpath((string) $registered) !== $checkout
    || (new ReflectionClass(Selection::class))->getFileName() !== $checkout . '/Model/ProductSelection/Selection.php'
) {
    throw new RuntimeException("Mage-OS $version must load Shopping Feed from the CI checkout.");
}
printf("Mage-OS %s loads %s from %s\n", $version, $module, $checkout);
