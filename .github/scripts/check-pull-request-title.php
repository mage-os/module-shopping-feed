<?php
declare(strict_types=1);

/**
 * Fail when a pull request title is not a Conventional Commits message that Release Please can read.
 *
 * Usage: PR_TITLE='fix: keep products without a category' php .github/scripts/check-pull-request-title.php
 *
 * The accepted types are the ones in release-please-config.json, so the two cannot disagree.
 */

$title = (string) getenv('PR_TITLE');
$config = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/release-please-config.json'), true);
$sections = is_array($config) && is_array($config['changelog-sections'] ?? null) ? $config['changelog-sections'] : [];
$types = array_filter(array_column($sections, 'type'), 'is_string');
if ($types === []) {
    fwrite(STDERR, "release-please-config.json lists no commit types.\n");
    exit(1);
}

$pattern = '/^(?:' . implode('|', array_map('preg_quote', $types)) . ')(?:\([a-z0-9][a-z0-9._\/-]*\))?!?: \S/D';
if (preg_match($pattern, $title) !== 1) {
    fwrite(STDERR, sprintf(
        "The title \"%s\" is not in the form \"fix: what changed\".\nStart it with one of: %s.\n"
        . "Add an exclamation mark before the colon for a breaking change, as in \"feat!: what changed\".\n",
        $title,
        implode(', ', $types)
    ));
    exit(1);
}

echo "The pull request title is valid.\n";
