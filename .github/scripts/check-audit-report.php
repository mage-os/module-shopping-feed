<?php
declare(strict_types=1);

// Strict sign-off for a `composer audit --locked --format=json --abandoned=report` report.
// Each compatibility profile must report exactly its known package/advisory pairs.
try {
    $label = $argv[2] ?? 'dependency audit';
    $report = json_decode((string) file_get_contents($argv[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($report) || !isset($report['advisories']) || !is_array($report['advisories'])) {
        throw new RuntimeException('Invalid audit report; refusing dependency sign-off.');
    }

    $remaining = (require __DIR__ . '/platform-advisories.php')[$label] ?? [];
    $findings = [];
    foreach ($report['advisories'] as $package => $advisories) {
        if (!is_array($advisories) || $advisories === []) {
            $findings[] = sprintf('malformed advisory group for %s', $package);
            continue;
        }
        foreach ($advisories as $advisory) {
            $id = $advisory['advisoryId'] ?? null;
            if (!is_string($id) || ($advisory['packageName'] ?? $package) !== $package) {
                $findings[] = sprintf('malformed advisory for %s', $package);
                continue;
            }
            if (($remaining[$id] ?? null) !== $package) {
                $findings[] = sprintf('unexpected advisory %s for %s', $id, $package);
                continue;
            }
            printf("%s retains upstream advisory %s for %s.\n", $label, $id, $package);
            unset($remaining[$id]);
        }
    }
    foreach ($remaining as $id => $package) {
        $findings[] = sprintf('expected advisory %s for %s is absent. Review the exception.', $id, $package);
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
    if ($report['advisories'] === []) {
        printf("%s: no security advisories, ignored advisories, or filter-list matches.\n", $label);
    } else {
        echo "Only expected advisories remain. Compatibility testing does not establish platform security.\n";
    }
    printf("Abandoned packages reported for review (%d): %s\n", count($abandoned), implode(', ', $abandoned) ?: 'none');
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(1);
}
