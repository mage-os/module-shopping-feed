const assert = require('node:assert/strict');
const {mkdtempSync, writeFileSync, rmSync} = require('node:fs');
const {tmpdir} = require('node:os');
const {join, resolve} = require('node:path');
const {spawnSync} = require('node:child_process');
const {test} = require('node:test');

const check = resolve(__dirname, '../../../.github/scripts/check-audit-report.php');

function runWith(value, profile = 'test profile') {
    const directory = mkdtempSync(join(tmpdir(), 'shopping-feed-audit-'));
    const path = join(directory, 'audit.json');
    writeFileSync(path, typeof value === 'string' ? value : JSON.stringify(value));
    try {
        return spawnSync('php', [check, path, profile], {encoding: 'utf8'});
    } finally {
        rmSync(directory, {recursive: true});
    }
}

const clean = () => ({advisories: [], abandoned: {'laminas/laminas-loader': null}, filter: []});

test('a clean locked audit passes and still reports abandoned packages', () => {
    const result = runWith(clean());
    assert.equal(result.status, 0, result.stderr);
    assert.match(result.stdout, /no security advisories/);
    assert.match(result.stdout, /laminas\/laminas-loader/);
});

for (const [name, edit] of [
    ['any advisory', r => { r.advisories = {'vendor/package': [{advisoryId: 'PKSA-test'}]}; }],
    ['ignored advisories', r => { r['ignored-advisories'] = {'vendor/package': [{advisoryId: 'PKSA-test'}]}; }],
    ['filter-list matches', r => { r.filter = {'vendor/package': [{listName: 'malware'}]}; }],
    ['malware findings', r => { r.malware = {'vendor/package': [{}]}; }],
    ['unreachable repositories', r => { r['unreachable-repositories'] = ['https://repo.example']; }],
    ['a malformed advisory group', r => { r.advisories = {'vendor/package': 'invalid'}; }],
    ['an incomplete report', r => { delete r.advisories; }]
]) {
    test(`the audit check fails closed for ${name}`, () => {
        const fixture = clean();
        edit(fixture);
        assert.notEqual(runWith(fixture).status, 0);
    });
}

test('the audit check rejects a report that is not JSON', () => {
    assert.notEqual(runWith('Found 1 security vulnerability advisory').status, 0);
});

const magento248 = 'magento/project-community-edition:2.4.8-p5';
const jwtAdvisories = ['PKSA-nw7t-jkd4-nbqj', 'PKSA-v91r-5yvq-6fb3'];
const withJwt = () => ({
    ...clean(),
    advisories: {'web-token/jwt-framework': jwtAdvisories.map(advisoryId => ({advisoryId}))}
});

test('2.4.8-p5 passes with exactly its known jwt-framework advisories and names them', () => {
    const result = runWith(withJwt(), magento248);
    assert.equal(result.status, 0, result.stderr);
    for (const id of jwtAdvisories) {
        assert.match(result.stdout, new RegExp(id));
    }
});

for (const [name, edit, profile] of [
    ['another advisory next to the known ones', r => { r.advisories['vendor/package'] = [{advisoryId: 'PKSA-test'}]; }, magento248],
    ['another jwt-framework advisory', r => { r.advisories['web-token/jwt-framework'].push({advisoryId: 'PKSA-test'}); }, magento248],
    ['a duplicate advisory', r => { r.advisories['web-token/jwt-framework'].push({advisoryId: jwtAdvisories[0]}); }, magento248],
    ['a mismatched package name', r => { r.advisories['web-token/jwt-framework'][0].packageName = 'vendor/other'; }, magento248],
    ['a known ID on another package', r => {
        r.advisories = {'vendor/package': r.advisories['web-token/jwt-framework']};
    }, magento248],
    ['a resolved known advisory, so the exception is reviewed', r => { r.advisories['web-token/jwt-framework'].pop(); }, magento248],
    ['the same advisories on a different patch release', () => {}, 'magento/project-community-edition:2.4.8-p6'],
    ['the same advisories on a Mage-OS profile', () => {}, 'mage-os/project-community-edition:3.6.0']
]) {
    test(`the audit check fails for ${name}`, () => {
        const fixture = withJwt();
        edit(fixture);
        assert.notEqual(runWith(fixture, profile).status, 0);
    });
}

const predisAdvisories = [
    'PKSA-b567-hr8h-6y87',
    'PKSA-hqv4-17sz-1xjt',
    'PKSA-9dc3-9gw5-3ypy',
    'PKSA-b9nx-czcm-7mvn'
];
const withPredis = () => ({
    ...clean(),
    advisories: {'predis/predis': predisAdvisories.map(advisoryId => ({advisoryId}))}
});

for (const profile of [
    'magento/project-community-edition:2.4.9',
    'mage-os/project-community-edition:3.5.0',
    'mage-os/project-community-edition:3.6.0',
    'mage-os/project-community-edition:4.0.0',
    'mage-os/project-community-edition:4.1.0'
]) {
    test(`${profile} reports the Predis 2.x advisories`, () => {
        const result = runWith(withPredis(), profile);
        assert.equal(result.status, 0, result.stderr);
        for (const id of predisAdvisories) {
            assert.match(result.stdout, new RegExp(id));
        }
    });

    test(`${profile} rejects the Predis 3.x-only advisory`, () => {
        const fixture = withPredis();
        fixture.advisories['predis/predis'].push({advisoryId: 'PKSA-f9j7-4qg7-xnh7'});
        const result = runWith(fixture, profile);
        assert.notEqual(result.status, 0);
        assert.match(result.stderr, /unexpected advisory PKSA-f9j7-4qg7-xnh7/);
    });

    for (const missing of predisAdvisories) {
        test(`${profile} flags a missing Predis 2.x advisory ${missing}`, () => {
            const fixture = withPredis();
            fixture.advisories['predis/predis'] = fixture.advisories['predis/predis']
                .filter(({advisoryId}) => advisoryId !== missing);
            const result = runWith(fixture, profile);
            assert.notEqual(result.status, 0);
            assert.match(result.stderr, new RegExp(`expected advisory ${missing} for predis/predis is absent`));
        });
    }
}

test('Mage-OS 4.2.0 requires a clean audit, including Predis 3.x', () => {
    const profile = 'mage-os/project-community-edition:4.2.0';
    const result = runWith(clean(), profile);
    assert.equal(result.status, 0, result.stderr);
    assert.notEqual(runWith(withPredis(), profile).status, 0);
});

test('the Predis advisories fail on 2.4.8-p5, which does not list them', () => {
    const fixture = withJwt();
    Object.assign(fixture.advisories, withPredis().advisories);
    assert.notEqual(runWith(fixture, magento248).status, 0);
});

test('a profile with known advisories still fails on a clean report', () => {
    const result = runWith(clean(), magento248);
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /absent/);
});
