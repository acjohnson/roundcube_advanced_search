'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');

const root = path.resolve(__dirname, '..');
const fork = 'https://github.com/acjohnson/roundcube_advanced_search';
const composer = JSON.parse(fs.readFileSync(path.join(root, 'composer.json'), 'utf8'));
const readme = fs.readFileSync(path.join(root, 'README.md'), 'utf8');

test('Composer identifies this fork and its maintainer', () => {
    assert.equal(composer.name, 'acjohnson/advanced_search');
    assert.ok(composer.description.includes("Aaron Johnson's fork"));
    assert.equal(composer.homepage, fork);
    assert.equal(composer.support.source, fork);
    assert.equal(composer.support.issues, `${fork}/issues`);
    assert.deepEqual(composer.authors[0], {
        name: 'Aaron Johnson',
        email: '1386238+acjohnson@users.noreply.github.com',
        homepage: 'https://github.com/acjohnson',
        role: 'Developer',
    });
});

test('Composer package suffix matches the Roundcube plugin directory and entry point', () => {
    assert.equal(composer.type, 'roundcube-plugin');
    const pluginName = composer.name.split('/')[1].replaceAll('-', '_');
    assert.equal(pluginName, 'advanced_search');
    assert.ok(fs.existsSync(path.join(root, `${pluginName}.php`)));
    assert.ok(readme.includes(`plugins/${pluginName}`));
    assert.ok(readme.includes(`$config['plugins']`));
});

test('README installs this fork while preserving upstream attribution', () => {
    const installation = readme.split('## Installation Instructions')[1].split('## Enable and configure')[0];
    assert.ok(installation.includes(`composer config repositories.roundcube-advanced-search vcs ${fork}.git`));
    assert.ok(installation.includes('composer require acjohnson/advanced_search:dev-master'));
    assert.ok(installation.includes(`git clone ${fork}.git advanced_search`));
    assert.ok(installation.includes('git archive --format=tar --prefix=advanced_search/ master'));
    assert.ok(!installation.includes('composer require texxasrulez/advanced_search'));
    assert.ok(!installation.includes('composer require acjohnson/roundcube_advanced_search'));
    assert.ok(readme.includes('https://github.com/texxasrulez/advanced_search'));
    assert.ok(readme.includes('donation links belong to the upstream maintainer'));
});

test('Git archives embed the deployed revision without hardcoding it', () => {
    const attributes = fs.readFileSync(path.join(root, '.gitattributes'), 'utf8');
    const archival = fs.readFileSync(path.join(root, '.git_archival.txt'), 'utf8');
    assert.match(attributes, /^\/\.git_archival\.txt export-subst$/m);
    assert.equal(archival.trim(), 'commit: $Format:%H$');
    assert.ok(readme.includes('Settings → About'));
    assert.ok(readme.includes('composer show acjohnson/advanced_search'));
});

test('subject search guidance distinguishes native sender and subject fields and explains phrases', () => {
    const labels = fs.readFileSync(path.join(root, 'localization/en_US.inc'), 'utf8');
    const config = fs.readFileSync(path.join(root, 'config.inc.php.dist'), 'utf8');
    assert.match(labels, /subject_search_hint.*Quick search fields \(default\).*Subject Contains searches only the subject.*Unquoted words must all occur.*quotes for an exact phrase.*From by default.*Subject or From/);
    assert.match(labels, /SUBJECT_OR_FROM.*Subject or From/);
    assert.match(labels, /QUICK_SEARCH.*Quick search fields/);
    assert.match(labels, /quick_search_fields.*Quick search fields:/);
    assert.match(config, /'prefered_criteria'.*'QUICK_SEARCH', 'SUBJECT', 'SUBJECT_OR_FROM'/);
    assert.match(config, /'default_criterion' => 'QUICK_SEARCH'/);
    assert.match(config, /'SUBJECT_OR_FROM' => 'Subject or From'/);
    assert.match(config, /'QUICK_SEARCH' => 'Quick search fields'/);
    assert.ok(readme.includes('**Quick search fields**'));
    assert.ok(readme.includes('**From** `ebay` **And** **Subject Contains** `order`'));
    assert.ok(readme.includes('**Subject or From**'));
    assert.ok(readme.includes('`"ebay order"`'));
    assert.ok(readme.includes('Subject and From'));
});

test('plugin docblocks use the fork URL without dropping original authors', () => {
    for (const file of ['advanced_search.php', 'advanced_search.js']) {
        const source = fs.readFileSync(path.join(root, file), 'utf8');
        assert.ok(source.includes(`@website ${fork}`), file);
        assert.ok(source.includes('@author  Aaron Johnson'), file);
        assert.ok(source.includes('@author  Gene Hawkins'), file);
    }
});

test('release version matches PHP, JavaScript, README and changelog', () => {
    const php = fs.readFileSync(path.join(root, 'advanced_search.php'), 'utf8');
    const js = fs.readFileSync(path.join(root, 'advanced_search.js'), 'utf8');
    const changelog = fs.readFileSync(path.join(root, 'CHANGELOG.md'), 'utf8');
    const version = php.match(/const PLUGIN_VERSION = '([^']+)'/)[1];
    assert.ok(php.includes(`@version ${version}`));
    assert.ok(js.includes(`@version ${version}`));
    assert.ok(readme.includes(`current source version is \`${version}\``));
    assert.ok(changelog.includes(`## [${version}] - `));
});
