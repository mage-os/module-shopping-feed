<?php
declare(strict_types=1);

// Strict sign-off for a `composer audit --locked --format=json --abandoned=report` report.
// Any advisory, ignored advisory, filter-list match, or unreachable repository fails, except an
// advisory platform-advisories.php lists for this exact profile, which must still be present.
try {
    $label = $argv[2] ?? 'dependency audit';
    $report = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($report) || !isset($report['advisories']) || !is_array($report['advisories'])) {
        throw new RuntimeException('Invalid audit report; refusing dependency sign-off.');
    }
    $expected = (require __DIR__ . '/platform-advisories.php')[$label] ?? [];

    $findings = [];
    $known = [];
    foreach ($report['advisories'] as $package => $advisories) {
        if (!is_array($advisories) || $advisories === []) {
            $findings[] = sprintf('malformed advisory group for %s', $package);
            continue;
        }
        foreach ($advisories as $advisory) {
            $id = is_array($advisory) ? (string) ($advisory['advisoryId'] ?? 'unknown') : 'unknown';
            if (in_array($id, $expected[$package] ?? [], true)) {
                $known[$package . ' ' . $id] = true;
                continue;
            }
            $findings[] = sprintf('advisory %s for %s', $id, $package);
        }
    }
    foreach ($expected as $package => $ids) {
        foreach ($ids as $id) {
            if (!isset($known[$package . ' ' . $id])) {
                $findings[] = sprintf(
                    'expected platform advisory %s for %s is absent; review and remove it from platform-advisories.php',
                    $id,
                    $package
                );
            }
        }
    }
    foreach (['ignored-advisories', 'malware', 'filter', 'unreachable-repositories'] as $key) {
        if (!empty($report[$key])) {
            $findings[] = sprintf('non-empty "%s" section', $key);
        }
    }
    if ($findings !== []) {
        throw new RuntimeException(sprintf("%s failed:\n- %s", $label, implode("\n- ", $findings)));
    }

    $abandoned = is_array($report['abandoned'] ?? null) ? array_keys($report['abandoned']) : [];
    if ($known === []) {
        printf("%s: no security advisories, ignored advisories, or filter-list matches.\n", $label);
    } else {
        printf(
            "%s: only the known platform advisories without a fixed release remain: %s.\n",
            $label,
            implode(', ', array_keys($known))
        );
        echo "Compatibility testing is not platform security approval.\n";
    }
    printf("Abandoned packages reported for review (%d): %s\n", count($abandoned), implode(', ', $abandoned) ?: 'none');
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
