<?php
declare(strict_types=1);

// The 2.4.7-p10 job expects `composer audit` to exit non-zero, because its known platform advisories
// stay visible. Exactly those advisories must be present, and nothing else.
try {
    // check-development-audit.php sets the profile of the dependency set it includes this for.
    $profile = $platformAdvisoryProfile ?? 'magento/project-community-edition:2.4.7-p10';
    $expected = (require __DIR__ . '/platform-advisories.php')[$profile];
    $report = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    if (!isset($report['advisories']) || !is_array($report['advisories'])
        || !empty($report['ignored-advisories']) || !empty($report['malware'])
    ) {
        throw new RuntimeException('Invalid audit report or hidden advisories; refusing compatibility sign-off.');
    }
    $seen = [];
    foreach ($report['advisories'] as $package => $advisories) {
        if (!is_array($advisories)) {
            throw new RuntimeException('Malformed advisory group in the audit report.');
        }
        foreach ($advisories as $advisory) {
            $id = is_array($advisory) ? (string) ($advisory['advisoryId'] ?? '') : '';
            if (!in_array($id, $expected[$package] ?? [], true)) {
                throw new RuntimeException('An additional security advisory blocks the compatibility job.');
            }
            $seen[$package . ' ' . $id] = true;
        }
    }
    foreach ($expected as $package => $ids) {
        foreach ($ids as $id) {
            if (!isset($seen[$package . ' ' . $id])) {
                throw new RuntimeException(sprintf(
                    'The expected advisory %s for %s is absent. Review and remove the exception if resolved.',
                    $id,
                    $package
                ));
            }
        }
    }
    printf(
        "Known upstream %s visible: %s.\n",
        count($seen) === 1 ? 'advisory remains' : 'advisories remain',
        implode(', ', array_keys($seen))
    );
    echo "No additional advisories found. Compatibility testing is not platform security approval.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
