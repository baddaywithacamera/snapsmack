// SNAPSMACK_EOF_HEADER: last non-empty line is the canonical JavaScript EOF marker.
// Run with node --experimental-vm-modules. Both real frontends use a fake
// desktop bridge so no credentials, files outside the test, or network are used.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const tools = path.resolve(__dirname, '../..');
const vectors = JSON.parse(fs.readFileSync(path.join(__dirname, 'fixtures/site-addresses.json'), 'utf8'));
const keys = new Map(vectors.map(row => [row.address, row.site_key]));
const root = 'https://member.example.test/';
const alice = root + 'alice';
const bob = root + 'bob/';
const folder = '/fixture/shared_library/profiles';
const legacy = folder + '/member.example.test.json';
const keyRoot = keys.get(root);
const keyAlice = keys.get(alice);
const keyBob = keys.get(bob);

async function checkFrontend(directory) {
    const legacyBytes = JSON.stringify({schema: 2, site_url: alice, name: 'Alice', extras: {notes: 'Keep this'}});
    const files = new Map([[legacy, legacyBytes], ['/fixture/config_files/gyss/profiles/.migrated_to_shared', 'done']]);
    const vault = new Map([[keyRoot, 'fixture-old-key-with-no-proven-owner']]);
    const sharedVault = new Map();
    let rejectShared = false;
    let vaultWrite = 'accept';
    const actions = [];
    const context = vm.createContext({TextEncoder, TextDecoder, atob, btoa, console});

    async function invoke(command, args = {}) {
        switch (command) {
        case 'shared_home': return '/fixture';
        case 'site_storage_key': {
            assert(keys.has(args.siteUrl), args.siteUrl);
            return keys.get(args.siteUrl);
        }
        case 'list_dir': return [...files.keys()].filter(name => path.posix.dirname(name) === args.path);
        case 'read_file':
            if (!files.has(args.path)) throw new Error('not found');
            return files.get(args.path);
        case 'write_file': actions.push('file write'); files.set(args.path, args.content); return;
        case 'shared_site_credential': throw new Error('no discovered credential');
        case 'gyss_preserve_legacy_site_keys':
            actions.push('shared vault verification');
            if (rejectShared) throw new Error('shared vault unavailable');
            assert(keys.has(args.siteUrl));
            for (const [scope, secret] of [['primary', args.primary], ['local', args.local]]) {
                if (secret) sharedVault.set(`${keys.get(args.siteUrl)}:${scope}`, secret);
            }
            return;
        case 'gyss_vault_get':
            actions.push('vault read');
            if (directory.includes('linux')) assert.equal(keys.get(args.siteUrl), args.account);
            return vault.get(args.account) || '';
        case 'gyss_vault_set':
            actions.push('vault write');
            if (directory.includes('linux')) assert.equal(keys.get(args.siteUrl), args.account);
            if (vaultWrite === 'reject') throw new Error('vault unavailable');
            if (vaultWrite === 'accept') vault.set(args.account, args.secret);
            return;
        default: throw new Error(`Unexpected command: ${command}`);
        }
    }
    const imports = {
        '@tauri-apps/api/core': new vm.SyntheticModule(['invoke'], function () {
            this.setExport('invoke', invoke);
        }, {context}),
        '@tauri-apps/api/path': new vm.SyntheticModule(['join'], function () {
            this.setExport('join', async (...segments) => path.posix.join(...segments));
        }, {context}),
        './paths.js': new vm.SourceTextModule(fs.readFileSync(path.join(directory, 'paths.js'), 'utf8'), {context}),
    };
    const entry = new vm.SourceTextModule(fs.readFileSync(path.join(directory, 'profiles.js'), 'utf8'), {context});
    await entry.link(specifier => {
        assert(imports[specifier], specifier);
        return imports[specifier];
    });
    await entry.evaluate();
    const { loadProfile, listProfiles, profileInventory, saveProfile, touchProfile } = entry.namespace;

    await assert.rejects(loadProfile(legacy), /no GYSS key/);
    await touchProfile(legacy, '2027-01-01T00:00:00Z');
    assert.equal(files.get(legacy), legacyBytes);

    const alicePath = await saveProfile({site_url: alice, name: 'Alice', api_key: 'fixture-alice'});
    const bobPath = await saveProfile({site_url: bob, name: 'Bob', api_key: 'fixture-bob'});
    assert.equal(alicePath, `${folder}/${keyAlice}.json`);
    assert.equal(bobPath, `${folder}/${keyBob}.json`);
    assert.equal((await loadProfile(alicePath)).api_key, 'fixture-alice');
    assert.equal((await loadProfile(bobPath)).api_key, 'fixture-bob');
    assert.equal(Array.from(await listProfiles(), profile => profile.name).join(','), 'Alice,Bob');
    await assert.rejects(saveProfile({site_url: root, api_key: 'fixture-root'}), /legacy profile/);
    assert.equal(files.get(legacy), legacyBytes);
    assert.equal(vault.get(keyRoot), 'fixture-old-key-with-no-proven-owner');

    const oldRoot = {schema: 1, site_url: root, name: 'Root', api_key_enc: btoa('old-key'),
                     extras: {api_key_gyss: 'old-gyss', api_key_local: 'other-tool-key'}};
    const oldRootBytes = JSON.stringify(oldRoot);
    files.set(legacy, oldRootBytes);
    await saveProfile({site_url: root, name: 'Metadata only'});
    assert.equal(JSON.parse(files.get(legacy)).api_key_enc, oldRoot.api_key_enc);
    assert.deepEqual(JSON.parse(files.get(legacy)).extras, oldRoot.extras);
    files.set(legacy, oldRootBytes);

    const replacement = {site_url: root, name: 'Root', api_key: 'verified-new-key'};
    rejectShared = true;
    await assert.rejects(saveProfile(replacement), /shared vault unavailable/);
    assert.equal(files.get(legacy), oldRootBytes);
    rejectShared = false;
    vaultWrite = 'reject';
    await assert.rejects(saveProfile(replacement), /vault unavailable/);
    assert.equal(files.get(legacy), oldRootBytes);
    vaultWrite = 'ignore';
    await assert.rejects(saveProfile(replacement), /Could not verify/);
    assert.equal(files.get(legacy), oldRootBytes);

    vaultWrite = 'accept';
    actions.length = 0;
    await saveProfile(replacement);
    assert.deepEqual(actions, ['shared vault verification', 'vault write', 'vault read', 'file write']);
    assert.equal(JSON.parse(files.get(legacy)).api_key_enc, undefined);
    assert.equal(JSON.parse(files.get(legacy)).extras.api_key_local, undefined);
    assert.equal(sharedVault.get(`${keyRoot}:primary`), 'old-key');
    assert.equal(sharedVault.get(`${keyRoot}:local`), 'other-tool-key');

    // Opening an old profile preserves the distinct primary and scoped keys.
    files.set(legacy, oldRootBytes);
    vault.delete(keyRoot);
    rejectShared = true;
    await assert.rejects(loadProfile(legacy), /shared vault unavailable/);
    assert.equal(files.get(legacy), oldRootBytes);
    rejectShared = false;
    assert.equal((await loadProfile(legacy)).api_key, 'old-gyss');
    assert.equal(vault.get(keyRoot), 'old-gyss');
    assert.equal(sharedVault.get(`${keyRoot}:primary`), 'old-key');
    assert.equal(JSON.parse(files.get(legacy)).api_key_enc, undefined);
    assert.deepEqual(JSON.parse(files.get(legacy)).extras, {});

    files.set(bobPath, '{damaged');
    files.set(folder + '/bad-address.json', JSON.stringify({name: 'Bad address', site_url: 42}));
    const inventory = await profileInventory();
    assert.deepEqual(Array.from(inventory.skipped), [keyBob + '.json', 'Bad address']);
    assert.deepEqual(Array.from(inventory.profiles, profile => profile.name), ['Alice', 'Root']);
    await saveProfile({site_url: bob, name: 'Recovered', api_key: 'new-bob-key'});
    assert.equal(JSON.parse(files.get(bobPath)).name, 'Recovered');
}

(async () => {
    for (const directory of ['gyss/src/scripts', 'linux/gyss/web/scripts']) {
        await checkFrontend(path.join(tools, directory));
        console.log(`PASS ${directory}`);
    }
})().catch(error => { console.error(error); process.exitCode = 1; });

// ===== SNAPSMACK EOF =====
