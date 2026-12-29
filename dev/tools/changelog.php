<?php
declare(strict_types=1);

/**
 * Keep unreleased changelog entries in one file per pull request and merge them at release time.
 *
 * Usage:
 *   php dev/tools/changelog.php check     Validate every fragment in changelog.d/
 *   php dev/tools/changelog.php preview   Print the Unreleased section as a release would write it
 *   php dev/tools/changelog.php compile   Merge the fragments into CHANGELOG.md and delete them
 *
 * --root=DIR works on another checkout; the tests use it.
 *
 * A fragment is a piece of the Unreleased section: one or more "### Category" headings, each
 * followed by list items. Two pull requests that append to the same list in CHANGELOG.md always
 * conflict; two that add different files never do. See changelog.d/README.md.
 */

/** Section order in a compiled release. Fragments may use only these headings. */
const CHANGELOG_CATEGORIES = [
    'Added',
    'Changed',
    'Deprecated',
    'Removed',
    'Fixed',
    'Security',
    'Compatibility',
    'CI',
    'Documentation',
    'Known issues',
];

const CHANGELOG_FRAGMENT_NAME = '/^[a-z0-9][a-z0-9._-]*\.md$/';

/**
 * @return list<string>
 */
function changelogLines(string $text): array
{
    return preg_split('/\R/', $text) ?: [];
}

/**
 * @param list<string> $lines
 * @return list<string>
 */
function changelogTrimBlankLines(array $lines): array
{
    while ($lines !== [] && trim($lines[0]) === '') {
        array_shift($lines);
    }
    while ($lines !== [] && trim($lines[count($lines) - 1]) === '') {
        array_pop($lines);
    }

    return $lines;
}

/**
 * Split text at its "### Heading" lines.
 *
 * @param list<string> $lines
 * @return array{preamble: list<string>, sections: array<string, list<string>>}
 */
function changelogSplitSections(array $lines): array
{
    $preamble = [];
    $sections = [];
    $heading = null;
    foreach ($lines as $line) {
        if (preg_match('/^### (.+?)\s*$/', $line, $match) === 1) {
            $heading = $match[1];
            $sections[$heading] ??= [];
            continue;
        }
        if ($heading === null) {
            $preamble[] = $line;
            continue;
        }
        $sections[$heading][] = $line;
    }

    return [
        'preamble' => changelogTrimBlankLines($preamble),
        'sections' => array_map('changelogTrimBlankLines', $sections),
    ];
}

/**
 * @return list<string> Paths in natural file-name order, so 9-x.md comes before 10-x.md
 */
function changelogFragmentPaths(string $directory): array
{
    $paths = [];
    foreach (glob($directory . '/*.md') ?: [] as $path) {
        if (basename($path) !== 'README.md') {
            $paths[] = $path;
        }
    }
    usort($paths, static fn (string $a, string $b): int => strnatcmp(basename($a), basename($b)));

    return $paths;
}

/**
 * @param array<string, list<string>> $sections
 * @return list<string> Problems found in one fragment
 */
function changelogFragmentProblems(string $name, string $contents, array &$sections): array
{
    $problems = [];
    if (preg_match(CHANGELOG_FRAGMENT_NAME, $name) !== 1) {
        $problems[] = 'the file name may use only lowercase letters, digits, dots, hyphens and underscores';
    }

    $parsed = changelogSplitSections(changelogLines($contents));
    $sections = [];
    if ($parsed['preamble'] !== []) {
        $problems[] = 'text before the first "### Category" heading: ' . $parsed['preamble'][0];
    }
    if ($parsed['sections'] === []) {
        $problems[] = 'no "### Category" heading; use one of ' . implode(', ', CHANGELOG_CATEGORIES);
    }

    foreach ($parsed['sections'] as $heading => $lines) {
        if (!in_array($heading, CHANGELOG_CATEGORIES, true)) {
            $problems[] = sprintf(
                'unknown category "%s"; use one of %s',
                $heading,
                implode(', ', CHANGELOG_CATEGORIES)
            );
        }
        $items = 0;
        $entries = [];
        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }
            if (str_starts_with($line, '- ')) {
                $items++;
            } elseif ($items === 0 || preg_match('/^\s+\S/', $line) !== 1) {
                $problems[] = sprintf('under "%s", not a list item or an indented continuation: %s', $heading, $line);
                continue;
            }
            $entries[] = rtrim($line);
        }
        if ($items === 0) {
            $problems[] = sprintf('"%s" has no list item', $heading);
        }
        $sections[$heading] = $entries;
    }

    return $problems;
}

/**
 * @return array{sections: array<string, list<string>>, problems: list<string>, files: list<string>}
 */
function changelogReadFragments(string $directory): array
{
    $merged = [];
    $problems = [];
    $files = changelogFragmentPaths($directory);
    foreach ($files as $path) {
        $name = basename($path);
        $contents = file_get_contents($path);
        if ($contents === false) {
            $problems[] = $name . ': cannot be read';
            continue;
        }
        $sections = [];
        foreach (changelogFragmentProblems($name, $contents, $sections) as $problem) {
            $problems[] = $name . ': ' . $problem;
        }
        foreach ($sections as $heading => $entries) {
            $merged[$heading] = array_merge($merged[$heading] ?? [], $entries);
        }
    }

    return ['sections' => $merged, 'problems' => $problems, 'files' => $files];
}

/**
 * Locate the Unreleased section. Without one, it belongs above the newest release.
 *
 * @param list<string> $lines
 * @return array{before: list<string>, body: list<string>, after: list<string>}|null Null for two sections
 */
function changelogLocateUnreleased(array $lines): ?array
{
    $starts = array_keys(preg_grep('/^## Unreleased\s*$/', $lines) ?: []);
    if (count($starts) > 1) {
        return null;
    }

    $releases = array_keys(preg_grep('/^## /', $lines) ?: []);
    if ($starts === []) {
        $insertAt = $releases[0] ?? count($lines);

        return [
            'before' => array_slice($lines, 0, $insertAt),
            'body' => [],
            'after' => array_slice($lines, $insertAt),
        ];
    }

    $start = $starts[0];
    $end = count($lines);
    foreach ($releases as $index) {
        if ($index > $start) {
            $end = $index;
            break;
        }
    }

    return [
        'before' => array_slice($lines, 0, $start),
        'body' => array_slice($lines, $start + 1, $end - $start - 1),
        'after' => array_slice($lines, $end),
    ];
}

/**
 * Entries already under Unreleased come first, then the fragments in file-name order.
 *
 * @param list<string> $body Lines of the current Unreleased section, without its heading
 * @param array<string, list<string>> $fragmentSections
 * @return list<string> The whole section, heading included
 */
function changelogRenderUnreleased(array $body, array $fragmentSections): array
{
    $current = changelogSplitSections($body);
    $headings = array_merge(
        CHANGELOG_CATEGORIES,
        array_values(array_diff(array_keys($current['sections']), CHANGELOG_CATEGORIES))
    );

    $rendered = ['## Unreleased'];
    if ($current['preamble'] !== []) {
        array_push($rendered, '', ...$current['preamble']);
    }
    foreach ($headings as $heading) {
        $entries = array_merge($current['sections'][$heading] ?? [], $fragmentSections[$heading] ?? []);
        if ($entries === []) {
            continue;
        }
        array_push($rendered, '', '### ' . $heading, '', ...$entries);
    }

    return $rendered;
}

/**
 * @param list<string> $arguments
 */
function changelogMain(array $arguments): int
{
    $root = dirname(__DIR__, 2);
    $command = null;
    foreach ($arguments as $argument) {
        if (str_starts_with($argument, '--root=')) {
            $root = substr($argument, 7);
        } elseif ($command === null && in_array($argument, ['check', 'preview', 'compile'], true)) {
            $command = $argument;
        } else {
            $command = null;
            break;
        }
    }
    if ($command === null) {
        fwrite(STDERR, "Usage: php dev/tools/changelog.php check|preview|compile [--root=DIR]\n");

        return 2;
    }

    $fragments = changelogReadFragments($root . '/changelog.d');
    if ($fragments['problems'] !== []) {
        fwrite(STDERR, "Changelog fragments need fixing:\n- " . implode("\n- ", $fragments['problems']) . "\n");

        return 1;
    }
    $count = count($fragments['files']);
    if ($command === 'check') {
        echo sprintf("Changelog fragments are valid: %d %s.\n", $count, $count === 1 ? 'file' : 'files');

        return 0;
    }

    $changelogPath = $root . '/CHANGELOG.md';
    $changelog = is_file($changelogPath) ? file_get_contents($changelogPath) : false;
    if ($changelog === false) {
        fwrite(STDERR, "CHANGELOG.md cannot be read.\n");

        return 1;
    }
    $located = changelogLocateUnreleased(changelogLines($changelog));
    if ($located === null) {
        fwrite(STDERR, "CHANGELOG.md has more than one \"## Unreleased\" section.\n");

        return 1;
    }
    $section = changelogRenderUnreleased($located['body'], $fragments['sections']);

    if ($command === 'preview') {
        echo implode("\n", $section) . "\n";

        return 0;
    }
    if ($count === 0) {
        echo "No changelog fragments to merge.\n";

        return 0;
    }

    $parts = array_filter(
        [changelogTrimBlankLines($located['before']), $section, changelogTrimBlankLines($located['after'])],
        static fn (array $part): bool => $part !== []
    );
    $contents = implode("\n\n", array_map(static fn (array $part): string => implode("\n", $part), $parts)) . "\n";
    if (file_put_contents($changelogPath, $contents) === false) {
        fwrite(STDERR, "CHANGELOG.md cannot be written.\n");

        return 1;
    }
    foreach ($fragments['files'] as $path) {
        unlink($path);
    }
    echo sprintf(
        "Merged %d %s into CHANGELOG.md and deleted %s.\n",
        $count,
        $count === 1 ? 'fragment' : 'fragments',
        $count === 1 ? 'it' : 'them'
    );

    return 0;
}

/** @var list<string> $arguments */
$arguments = array_slice($_SERVER['argv'] ?? [], 1);
exit(changelogMain($arguments));
