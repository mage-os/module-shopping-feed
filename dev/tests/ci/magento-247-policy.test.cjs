const assert = require('node:assert/strict');
const {mkdtempSync, writeFileSync, readFileSync, rmSync} = require('node:fs');
const {tmpdir} = require('node:os');
const {join, resolve} = require('node:path');
const {spawnSync} = require('node:child_process');
const {test} = require('node:test');

const configure = resolve(__dirname, '../../../.github/scripts/configure-magento-247-compat.php');
const audit = resolve(__dirname, '../../../.github/scripts/check-audit-report.php');
const profile = 'magento/project-community-edition:2.4.7-p10';
const advisory = 'PKSA-w9tt-7782-78jx';
const jwtAdvisories = ['PKSA-nw7t-jkd4-nbqj', 'PKSA-v91r-5yvq-6fb3'];
const allAdvisories = [advisory, ...jwtAdvisories];

function withJson(value, callback) {
    const directory = mkdtempSync(join(tmpdir(), 'shopping-feed-247-policy-'));
    const path = join(directory, 'input.json');
    writeFileSync(path, JSON.stringify(value));
    try { callback(path); } finally { rmSync(directory, {recursive: true}); }
}

function run(script, path) {
    const args = script === audit ? [script, path, profile] : [script, path];
    return spawnSync('php', args, {encoding: 'utf8'});
}

const project = () => ({
    name: 'magento/project-community-edition',
    require: {'magento/product-community-edition': '2.4.7-p10'},
    config: {'allow-plugins': {'magento/magento-composer-installer': true}}
});
const report = () => ({
    advisories: {
        'league/flysystem': [{advisoryId: advisory}],
        'web-token/jwt-framework': jwtAdvisories.map(advisoryId => ({advisoryId}))
    },
    abandoned: {}
});
// What setup-magento writes before this job's own configuration step.
const setupMagentoIgnore = ids => Object.fromEntries(ids.map(id => [id, {apply: 'block', reason: 'upstream'}]));

test('only the exact disposable platform gets blocking-only exceptions', () => {
    withJson(project(), path => {
        const result = run(configure, path);
        assert.equal(result.status, 0, result.stderr);
        const config = JSON.parse(readFileSync(path));
        for (const id of allAdvisories) {
            assert.equal(config.config.audit.ignore[id].apply, 'block');
        }
        assert.deepEqual(Object.keys(config.config.audit.ignore).sort(), [...allAdvisories].sort());
        assert.equal(config.config.audit['block-insecure'], true);
        assert.equal(config.config['allow-plugins']['magento/magento-composer-installer'], true);
        assert.equal(run(configure, path).status, 0, 'configuration is idempotent');
    });
});

for (const [name, edit] of [
    ['another Magento version', p => { p.require['magento/product-community-edition'] = '2.4.8'; }],
    ['the distributed extension', p => { p.name = 'mage-os/module-shopping-feed'; }],
    ['broad audit bypass', p => { p.config.audit = {'block-insecure': false}; }],
    ['policy override', p => { p.config.policy = false; }],
    ['another advisory exception', p => { p.config.audit = {ignore: ['PKSA-unrelated']}; }],
    ['an unrelated advisory next to the known ones', p => {
        p.config.audit = {ignore: setupMagentoIgnore([...allAdvisories, 'PKSA-unrelated'])};
    }],
    ['a known advisory hidden from the audit', p => {
        p.config.audit = {ignore: {...setupMagentoIgnore(allAdvisories), [advisory]: {apply: 'all'}}};
    }],
    ['a known advisory ignored without a rule', p => { p.config.audit = {ignore: {[advisory]: 'reason'}}; }]
]) {
    test(`configuration rejects ${name} without changing the file`, () => {
        const fixture = project(); edit(fixture);
        withJson(fixture, path => {
            const before = readFileSync(path, 'utf8');
            assert.notEqual(run(configure, path).status, 0);
            assert.equal(readFileSync(path, 'utf8'), before);
        });
    });
}

test('setup-magento\'s own blocking-only exceptions for the same advisories are accepted', () => {
    for (const ids of [allAdvisories, jwtAdvisories]) {
        const fixture = project();
        fixture.config.audit = {ignore: setupMagentoIgnore(ids)};
        withJson(fixture, path => {
            const result = run(configure, path);
            assert.equal(result.status, 0, result.stderr);
            const config = JSON.parse(readFileSync(path));
            assert.deepEqual(Object.keys(config.config.audit.ignore).sort(), [...allAdvisories].sort());
        });
    }
});

test('audit retains and identifies the expected advisories', () => {
    withJson(report(), path => {
        const result = run(audit, path);
        assert.equal(result.status, 0, result.stderr);
        for (const id of allAdvisories) {
            assert.match(result.stdout, new RegExp(id));
        }
    });
});

for (const [name, edit] of [
    ['an additional advisory', r => { r.advisories['league/flysystem'].push({advisoryId: 'PKSA-unrelated'}); }],
    ['the known ID on another package', r => { r.advisories.other = r.advisories['league/flysystem']; delete r.advisories['league/flysystem']; }],
    ['a hidden or resolved advisory', r => { r.advisories = {}; }],
    ['one resolved jwt-framework advisory', r => { r.advisories['web-token/jwt-framework'].pop(); }],
    ['a PHP 8.1 tool advisory', r => { r.advisories['laminas/laminas-filter'] = [{advisoryId: 'PKSA-xn7j-m1zk-v6f1'}]; }],
    ['filter matches', r => { r.filter = ['bad']; }],
    ['unreachable repositories', r => { r['unreachable-repositories'] = ['offline']; }],
    ['ignored advisories', r => { r['ignored-advisories'] = {other: [{advisoryId: 'PKSA-unrelated'}]}; }],
    ['a malformed advisory group', r => { r.advisories.other = 'invalid'; }],
    ['an incomplete report', r => { delete r.advisories; }]
]) {
    test(`audit fails closed for ${name}`, () => {
        const fixture = report(); edit(fixture);
        withJson(fixture, path => assert.notEqual(run(audit, path).status, 0));
    });
}
