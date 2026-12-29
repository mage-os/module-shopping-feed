const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join, resolve} = require('node:path');
const {spawnSync} = require('node:child_process');
const {test} = require('node:test');

const root = resolve(__dirname, '../../..');
const script = join(root, '.github/scripts/check-pull-request-title.php');
const read = (path) => readFileSync(join(root, path), 'utf8');
const config = JSON.parse(read('release-please-config.json'));

function check(title) {
    return spawnSync('php', [script], {encoding: 'utf8', env: {...process.env, PR_TITLE: title}});
}

for (const title of [
    'fix: keep products without a category',
    'feat(xml): add a channel preset',
    'feat!: require PHP 8.2',
    'fix(feed)!: rename the output column',
    'chore(deps-dev): bump phpstan/phpstan from 2.4.0 to 2.4.1',
    config['pull-request-title-pattern'].replace('${version}', '1.3.1')
]) {
    test(`accepts "${title}"`, () => {
        const result = check(title);
        assert.equal(result.status, 0, result.stderr);
    });
}

for (const title of [
    '',
    'Keep products without a category',
    'fixed: keep products without a category',
    'Fix #57: keep products without a price index row',
    'fix:keep products',
    'fix: ',
    'fix (feed): keep products',
    'fix : keep products'
]) {
    test(`rejects "${title}"`, () => {
        const result = check(title);
        assert.equal(result.status, 1);
        assert.match(result.stderr, /Start it with one of: feat, fix/);
    });
}

test('a title is data, never a command or a format string', () => {
    const result = check('$(touch /tmp/x) %s %n');
    assert.equal(result.status, 1);
    assert.ok(result.stderr.includes('$(touch /tmp/x) %s %n'));
});

test('merchants see features and fixes, and not maintenance work', () => {
    const hidden = Object.fromEntries(config['changelog-sections'].map(({type, hidden}) => [type, hidden === true]));
    for (const type of ['feat', 'fix', 'perf', 'deps', 'revert']) {
        assert.equal(hidden[type], false, type);
    }
    for (const type of ['docs', 'refactor', 'test', 'ci', 'build', 'style', 'chore']) {
        assert.equal(hidden[type], true, type);
    }
});

test('the manifest names the newest released version in the changelog', () => {
    const [, version] = read('CHANGELOG.md').match(/^## \[?v?(\d+\.\d+\.\d+)/m);
    assert.equal(JSON.parse(read('.release-please-manifest.json'))['.'], version);
});

test('the release workflow is pinned and uses a token that starts CI', () => {
    const workflow = read('.github/workflows/release-please.yaml');
    assert.match(workflow, /release-please-action@[0-9a-f]{40} # v\d+\.\d+\.\d+/);
    assert.match(workflow, /token: \$\{\{ secrets\.MAGE_OS_CI_TOKEN \}\}/);
});
