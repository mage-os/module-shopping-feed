<?php
declare(strict_types=1);

// This changes only the disposable Magento project, never the extension manifest.
try {
    $path = $argv[1] ?? '';
    $project = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    if (($project['name'] ?? '') !== 'magento/project-community-edition'
        || ($project['require']['magento/product-community-edition'] ?? '') !== '2.4.7-p10'
    ) {
        throw new RuntimeException('The exception is restricted to the Magento 2.4.7-p10 test project.');
    }

    $ids = array_keys((require __DIR__ . '/platform-advisories.php')['magento/project-community-edition:2.4.7-p10']);
    $config = $project['config'] ?? [];
    $audit = $config['audit'] ?? [];
    $ignore = $audit['ignore'] ?? [];
    // Graycore may already have set blocking-only exceptions for these IDs.
    $blockingOnly = static fn ($rule): bool => is_array($rule) && ($rule['apply'] ?? '') === 'block';
    if (array_key_exists('policy', $config)
        || !is_array($audit)
        || !is_array($ignore)
        || ($audit['block-insecure'] ?? true) !== true
        || array_diff(array_keys($audit), ['ignore', 'block-insecure']) !== []
        || array_diff(array_keys($ignore), $ids) !== []
        || count(array_filter($ignore, $blockingOnly)) !== count($ignore)
    ) {
        throw new RuntimeException('Refusing to combine this exception with other audit overrides.');
    }

    $project['config']['audit'] = [
        'block-insecure' => true,
        'ignore' => array_fill_keys($ids, [
            'apply' => 'block',
            'reason' => 'Magento 2.4.7-p10 requires an affected version. Keep this finding visible in the CI audit.'
        ])
    ];
    $json = json_encode($project, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
    if (file_put_contents($path, $json) === false) {
        throw new RuntimeException('Unable to write the disposable project configuration.');
    }
    printf("Configured %d blocking-only exceptions for Magento 2.4.7-p10. Audit reporting remains enabled.\n", count($ids));
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
