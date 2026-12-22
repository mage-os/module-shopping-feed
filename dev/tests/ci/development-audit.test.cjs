const assert = require('node:assert/strict');
const {mkdtempSync, writeFileSync, rmSync} = require('node:fs');
const {tmpdir} = require('node:os');
const {join, resolve} = require('node:path');
const {spawnSync} = require('node:child_process');
const {test} = require('node:test');

const script = resolve(__dirname, '../../../.github/scripts/check-development-audit.php');
const legacyLock = () => ({packages: [], 'packages-dev': [
    {name: 'magento/magento2-base', version: '2.4.7-p10'},
    {name: 'magento/framework', version: '103.0.7-p10'},
    {name: 'league/flysystem', version: '2.5.0'},
    {name: 'laminas/laminas-db', version: '2.21.0'},
    {name: 'laminas/laminas-filter', version: '2.41.0'},
    {name: 'laminas/laminas-session', version: '2.25.1'}
]});
const advisory = () => ({advisories: {
    'league/flysystem': [{advisoryId: 'PKSA-w9tt-7782-78jx'}],
    'laminas/laminas-db': [{advisoryId: 'PKSA-zmjp-cr5p-m9p4'}, {advisoryId: 'PKSA-nv2f-trh5-8mb7'}],
    'laminas/laminas-filter': [{advisoryId: 'PKSA-xn7j-m1zk-v6f1'}],
    'laminas/laminas-session': [{advisoryId: 'PKSA-1hv9-tg79-ww3r'}]
}});

function run(report, lock = legacyLock(), profile = '8.1') {
    const directory = mkdtempSync(join(tmpdir(), 'shopping-feed-development-audit-'));
    const reportPath = join(directory, 'audit.json');
    const lockPath = join(directory, 'composer.lock');
    writeFileSync(reportPath, JSON.stringify(report));
    writeFileSync(lockPath, JSON.stringify(lock));
    try {
        return spawnSync('php', [script, reportPath, lockPath, profile], {encoding: 'utf8'});
    } finally {
        rmSync(directory, {recursive: true});
    }
}

test('the exact PHP 8.1 legacy tool graph retains its known advisories', () => {
    const result = run(advisory());
    assert.equal(result.status, 0, result.stderr);
    for (const [name, findings] of Object.entries(advisory().advisories)) {
        for (const finding of findings) {
            assert.ok(result.stdout.includes(`${finding.advisoryId} for ${name}`));
        }
    }
});

for (const {name: packageName} of legacyLock()['packages-dev']) {
    for (const change of ['version', 'missing', 'duplicate']) {
        test(`the exception rejects ${change} ${packageName}`, () => {
            const lock = legacyLock();
            const index = lock['packages-dev'].findIndex(p => p.name === packageName);
            if (change === 'version') lock['packages-dev'][index].version = '99.0.0';
            if (change === 'missing') lock['packages-dev'].splice(index, 1);
            if (change === 'duplicate') lock.packages.push({...lock['packages-dev'][index]});
            assert.notEqual(run(advisory(), lock).status, 0);
        });
    }
}

test('another PHP profile retains strict auditing', () => {
    assert.notEqual(run(advisory(), legacyLock(), '8.5').status, 0);
    assert.equal(run({advisories: {}}, {packages: []}, '8.5').status, 0);
});

for (const [name, edit] of [
    ['another advisory', r => {r.advisories.other = [{advisoryId: 'PKSA-unrelated'}];}],
    ['hidden advisories', r => {r['ignored-advisories'] = {other: ['hidden']};}],
    ['malware', r => {r.malware = ['bad'];}],
    ['filter matches', r => {r.filter = ['bad'];}],
    ['unreachable repositories', r => {r['unreachable-repositories'] = ['offline'];}],
    ['a malformed advisory group', r => {r.advisories.other = 'invalid';}],
    ['an absent advisory', r => {delete r.advisories['laminas/laminas-filter'];}],
    ['a missing second Laminas DB advisory', r => {r.advisories['laminas/laminas-db'].pop();}],
    ['an additional Laminas DB advisory', r => {
        r.advisories['laminas/laminas-db'].push({advisoryId: 'PKSA-unrelated'});
    }],
    ['a platform-only advisory', r => {
        r.advisories['web-token/jwt-framework'] = [{advisoryId: 'PKSA-nw7t-jkd4-nbqj'}];
    }]
]) {
    test(`the legacy profile fails closed for ${name}`, () => {
        const report = advisory(); edit(report);
        assert.notEqual(run(report).status, 0);
    });
}
