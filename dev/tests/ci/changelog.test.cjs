const assert = require('node:assert/strict');
const {existsSync, mkdirSync, mkdtempSync, readdirSync, readFileSync, rmSync, writeFileSync} = require('node:fs');
const {tmpdir} = require('node:os');
const {join, resolve} = require('node:path');
const {spawnSync} = require('node:child_process');
const {test} = require('node:test');

const tool = resolve(__dirname, '../../tools/changelog.php');
const repository = resolve(__dirname, '../../..');

const released = '## 1.3.0 - 2026-12-22\n\n### Fixed\n\n- Released entry.\n';
const changelog = `# Changelog\n\nAll notable changes to this project will be documented here.\n\n## Unreleased\n\n`
    + `### Fixed\n\n- Entry already in the changelog (#55).\n\n${released}`;

/**
 * Run the tool on a throwaway checkout and report what it left behind.
 */
function run(command, fragments, contents = changelog) {
    const root = mkdtempSync(join(tmpdir(), 'shopping-feed-changelog-'));
    try {
        mkdirSync(join(root, 'changelog.d'));
        writeFileSync(join(root, 'CHANGELOG.md'), contents);
        for (const [name, text] of Object.entries(fragments)) {
            writeFileSync(join(root, 'changelog.d', name), text);
        }
        const result = spawnSync('php', [tool, command, `--root=${root}`], {encoding: 'utf8'});

        return {
            status: result.status,
            stdout: result.stdout,
            stderr: result.stderr,
            changelog: readFileSync(join(root, 'CHANGELOG.md'), 'utf8'),
            files: readdirSync(join(root, 'changelog.d')).sort()
        };
    } finally {
        rmSync(root, {recursive: true});
    }
}

const fragments = {
    'README.md': '# Unreleased changelog entries\n\nNot a fragment.\n',
    '10-later.md': '### Fixed\n\n- Tenth (#10).\n',
    '9-earlier.md': '### Fixed\n\n- Ninth, first line\n  and its second line (#9).\n\n### Added\n\n- A new column (#9).\n',
    '61-ci.md': '### CI\n\n- Pin an action (#61).\n'
};

test('valid fragments pass the check and the README is not read as one', () => {
    const result = run('check', fragments);
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /3 files/);
});

test('the check passes when there are no fragments', () => {
    const result = run('check', {'README.md': fragments['README.md']});
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /0 files/);
});

for (const [name, fragment, message] of [
    ['an unknown category', {'1.md': '### Bugfixes\n\n- Entry.\n'}, /unknown category "Bugfixes"/],
    ['text before the first heading', {'1.md': 'Entry.\n\n### Fixed\n\n- Entry.\n'}, /text before the first/],
    ['a heading of another level', {'1.md': '## Fixed\n\n- Entry.\n'}, /text before the first/],
    ['a file without a heading', {'1.md': '- Entry.\n'}, /text before the first/],
    ['an empty file', {'1.md': ''}, /no "### Category" heading/],
    ['a category without an entry', {'1.md': '### Fixed\n\n### Added\n\n- Entry.\n'}, /"Fixed" has no list item/],
    ['a paragraph in place of a list item', {'1.md': '### Fixed\n\nEntry.\n'}, /not a list item/],
    ['a second paragraph that is not indented', {'1.md': '### Fixed\n\n- Entry.\nMore.\n'}, /not a list item/],
    ['a file name with a space or capitals', {'Fix 60.md': '### Fixed\n\n- Entry.\n'}, /file name may use only/]
]) {
    test(`the check rejects ${name}`, () => {
        const result = run('check', fragment);
        assert.equal(result.status, 1);
        assert.match(result.stderr, message);
    });

    test(`compile changes nothing when a fragment has ${name}`, () => {
        const result = run('compile', {...fragments, ...fragment});
        assert.equal(result.status, 1);
        assert.equal(result.changelog, changelog);
        assert.deepEqual(result.files, Object.keys({...fragments, ...fragment}).sort());
    });
}

const merged = '## Unreleased\n\n'
    + '### Added\n\n- A new column (#9).\n\n'
    + '### Fixed\n\n- Entry already in the changelog (#55).\n- Ninth, first line\n  and its second line (#9).\n- Tenth (#10).\n\n'
    + '### CI\n\n- Pin an action (#61).\n';

test('compile keeps existing entries first, then fragments by number, in release category order', () => {
    const result = run('compile', fragments);
    assert.equal(result.status, 0, result.stderr);
    assert.equal(
        result.changelog,
        `# Changelog\n\nAll notable changes to this project will be documented here.\n\n${merged}\n${released}`
    );
    assert.match(result.stdout, /Merged 3 fragments/);
});

test('compile deletes the fragments and keeps the README', () => {
    assert.deepEqual(run('compile', fragments).files, ['README.md']);
});

test('preview prints the merged section and changes nothing', () => {
    const result = run('preview', fragments);
    assert.equal(result.status, 0, result.stderr);
    assert.equal(result.stdout, merged);
    assert.equal(result.changelog, changelog);
    assert.deepEqual(result.files, Object.keys(fragments).sort());
});

test('compile leaves the changelog alone when there is nothing to merge', () => {
    const untidy = changelog.replace('## Unreleased\n\n', '## Unreleased\n\n\n');
    const result = run('compile', {'README.md': fragments['README.md']}, untidy);
    assert.equal(result.status, 0, result.stderr);
    assert.equal(result.changelog, untidy);
});

test('compile adds the Unreleased section above the newest release when it is missing', () => {
    const result = run('compile', {'61-ci.md': fragments['61-ci.md']}, `# Changelog\n\nIntro.\n\n${released}`);
    assert.equal(result.status, 0, result.stderr);
    assert.equal(
        result.changelog,
        `# Changelog\n\nIntro.\n\n## Unreleased\n\n### CI\n\n- Pin an action (#61).\n\n${released}`
    );
});

test('compile keeps a note and a heading it does not know in the Unreleased section', () => {
    const custom = `# Changelog\n\n## Unreleased\n\nUpgrade note.\n\n### Performance\n\n- Faster.\n\n${released}`;
    const result = run('compile', {'61-ci.md': fragments['61-ci.md']}, custom);
    assert.equal(result.status, 0, result.stderr);
    assert.equal(
        result.changelog,
        '# Changelog\n\n## Unreleased\n\nUpgrade note.\n\n### CI\n\n- Pin an action (#61).\n\n'
            + `### Performance\n\n- Faster.\n\n${released}`
    );
});

test('compile refuses a changelog with two Unreleased sections', () => {
    const twice = changelog.replace(released, `## Unreleased\n\n${released}`);
    const result = run('compile', fragments, twice);
    assert.equal(result.status, 1);
    assert.match(result.stderr, /more than one/);
    assert.equal(result.changelog, twice);
    assert.deepEqual(result.files, Object.keys(fragments).sort());
});

test('an unknown command prints the usage', () => {
    const result = run('release', fragments);
    assert.equal(result.status, 2);
    assert.match(result.stderr, /Usage:/);
});

test('the repository changelog is unchanged outside its Unreleased section', () => {
    const current = readFileSync(join(repository, 'CHANGELOG.md'), 'utf8');
    const result = run('compile', {'61-ci.md': fragments['61-ci.md']}, current);
    assert.equal(result.status, 0, result.stderr);
    const start = current.indexOf('\n## Unreleased\n');
    const end = current.indexOf('\n## ', start + 1);
    assert.ok(start > 0 && end > start, 'the repository changelog has an Unreleased section above a release');
    assert.equal(result.changelog.slice(0, start), current.slice(0, start));
    assert.equal(result.changelog.slice(result.changelog.indexOf('\n## ', start + 1)), current.slice(end));
    for (const line of current.slice(start, end).split('\n').filter((entry) => entry.startsWith('- '))) {
        assert.ok(result.changelog.includes(`${line}\n`), `kept: ${line.slice(0, 60)}`);
    }
});

test('the fragments in this repository are valid', () => {
    assert.ok(existsSync(join(repository, 'changelog.d', 'README.md')));
    const result = spawnSync('php', [tool, 'check'], {encoding: 'utf8'});
    assert.equal(result.status, 0, result.stderr);
});
