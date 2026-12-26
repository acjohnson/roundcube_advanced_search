import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';
import { spawnSync } from 'node:child_process';
import { pipeline } from 'node:stream/promises';
import less from 'less';

const require = createRequire(import.meta.url);
const tar = require('tar');
const CleanCSS = require('less-plugin-clean-css');

export const liveDir = path.dirname(fileURLToPath(import.meta.url));
export const repoRoot = path.resolve(liveDir, '../..');
export const runtimeDir = path.join(liveDir, '.runtime');
export const cacheDir = path.join(runtimeDir, 'cache');
export const runDir = path.join(runtimeDir, 'run');
export const manifest = JSON.parse(fs.readFileSync(path.join(liveDir, 'dependencies.json'), 'utf8'));
export const fixtureRevision = '0123456789abcdef0123456789abcdef01234567';

function copy(source, destination) {
    fs.mkdirSync(path.dirname(destination), { recursive: true });
    fs.cpSync(source, destination, { recursive: true, dereference: true, filter: entry => path.basename(entry) !== '.ready' });
}

async function download(repository, commit, archive) {
    if (fs.existsSync(archive) && fs.statSync(archive).size > 0) return;
    fs.mkdirSync(path.dirname(archive), { recursive: true });
    const url = `https://codeload.github.com/${repository}/tar.gz/${commit}`;
    let lastError;
    for (let attempt = 1; attempt <= 3; attempt++) {
        const temporary = `${archive}.${process.pid}.${attempt}.part`;
        try {
            const response = await fetch(url, { headers: { 'User-Agent': 'roundcube-advanced-search-live-tests' }, signal: AbortSignal.timeout(45000) });
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            await pipeline(response.body, fs.createWriteStream(temporary));
            fs.renameSync(temporary, archive);
            return;
        } catch (error) {
            lastError = error;
            fs.rmSync(temporary, { force: true });
            if (attempt < 3) await new Promise(resolve => setTimeout(resolve, attempt * 500));
        }
    }
    const cause = lastError.cause?.code || lastError.cause?.message;
    throw new Error(`Could not download ${repository}@${commit}: ${lastError.message}${cause ? ` (${cause})` : ''}`);
}

async function source(entry) {
    const slug = entry.repository.replaceAll('/', '-');
    const destination = path.join(cacheDir, 'sources', `${slug}-${entry.commit}`);
    if (fs.existsSync(path.join(destination, '.ready'))) return destination;
    fs.rmSync(destination, { recursive: true, force: true });
    fs.mkdirSync(destination, { recursive: true });
    const archive = path.join(cacheDir, 'archives', `${slug}-${entry.commit}.tar.gz`);
    await download(entry.repository, entry.commit, archive);
    try {
        await tar.x({ file: archive, cwd: destination, strip: 1 });
        fs.writeFileSync(path.join(destination, '.ready'), entry.commit);
    } catch (error) {
        fs.rmSync(destination, { recursive: true, force: true });
        throw error;
    }
    return destination;
}

async function parallel(entries, concurrency = 6) {
    const results = [];
    for (let index = 0; index < entries.length; index += concurrency) {
        results.push(...await Promise.all(entries.slice(index, index + concurrency).map(source)));
    }
    return results;
}

function phpString(value) {
    return "'" + String(value).replaceAll('\\', '\\\\').replaceAll("'", "\\'") + "'";
}

function config(root, imapPort, smtpPort) {
    const database = path.join(root, 'db', 'roundcube.db');
    return `<?php
$config = [];
$config['db_dsnw'] = ${phpString('sqlite:///' + database + '?mode=0666')};
$config['imap_host'] = ${phpString('127.0.0.1:' + imapPort)};
$config['imap_auth_type'] = 'LOGIN';
$config['smtp_host'] = ${phpString('127.0.0.1:' + smtpPort)};
$config['smtp_user'] = '';
$config['smtp_pass'] = '';
$config['smtp_auth_type'] = null;
$config['product_name'] = 'Roundcube Advanced Search integration';
$config['des_key'] = 'live-test-24-byte-key!!!';
$config['plugins'] = ['advanced_search'];
$config['skin'] = 'elastic';
$config['mail_pagesize'] = 10;
$config['drafts_mbox'] = 'Drafts';
$config['sent_mbox'] = 'Sent';
$config['trash_mbox'] = 'Trash';
$config['enable_installer'] = false;
$config['auto_create_user'] = true;
$config['session_storage'] = 'db';
$config['session_lifetime'] = 60;
$config['session_path'] = '/';
$config['session_samesite'] = 'Lax';
$config['imap_debug'] = false;
$config['smtp_debug'] = false;
$config['debug_level'] = 4;
$config['log_driver'] = 'file';
$config['advanced_search_display_options'] = ['_show_message_label_header' => true, '_show_message_mbox_info' => true, 'target_menu' => 'messagemenu'];
`;
}

function database(python, root) {
    const database = path.join(root, 'db', 'roundcube.db');
    const sql = path.join(root, 'SQL', 'sqlite.initial.sql');
    const script = 'import sqlite3,sys; db=sqlite3.connect(sys.argv[1]); db.executescript(open(sys.argv[2], encoding="utf-8").read()); db.close()';
    const result = spawnSync(python, ['-c', script, database, sql], { encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`Could not initialize SQLite: ${result.stderr || result.error}`);
    fs.chmodSync(database, 0o666);
}

async function assets(root, publickey) {
    const modules = path.join(liveDir, 'node_modules');
    copy(path.join(modules, 'jquery', 'dist', 'jquery.min.js'), path.join(root, 'program', 'js', 'jquery.min.js'));
    copy(path.join(modules, 'bootstrap', 'dist', 'js', 'bootstrap.bundle.min.js'), path.join(root, 'skins', 'elastic', 'deps', 'bootstrap.bundle.min.js'));
    copy(path.join(modules, 'bootstrap', 'dist', 'css', 'bootstrap.min.css'), path.join(root, 'skins', 'elastic', 'deps', 'bootstrap.min.css'));
    copy(path.join(modules, 'tinymce'), path.join(root, 'program', 'js', 'tinymce'));
    copy(path.join(publickey, manifest.publickey.file), path.join(root, 'program', 'js', 'publickey.js'));

    const styles = path.join(root, 'skins', 'elastic', 'styles');
    for (const name of ['styles', 'print', 'embed']) {
        const input = path.join(styles, `${name}.less`);
        const output = await less.render(fs.readFileSync(input, 'utf8'), {
            filename: input,
            paths: [styles],
            plugins: [new CleanCSS({ advanced: true, keepSpecialComments: 1 })],
        });
        fs.writeFileSync(path.join(styles, `${name}.min.css`), output.css);
    }
}

export async function prepareRoundcube(python, imapPort, smtpPort) {
    fs.mkdirSync(cacheDir, { recursive: true });
    console.log(`Preparing Roundcube ${manifest.roundcube.ref} and pinned test dependencies...`);
    const [base, dependencies, publickey] = await Promise.all([
        source(manifest.roundcube),
        parallel(manifest.dependencies),
        source(manifest.publickey),
    ]);
    console.log('Pinned sources ready; assembling Roundcube and Elastic assets.');
    fs.rmSync(runDir, { recursive: true, force: true });
    const root = path.join(runDir, 'roundcube');
    copy(base, root);
    for (let index = 0; index < manifest.dependencies.length; index++) {
        copy(dependencies[index], path.join(root, 'vendor', manifest.dependencies[index].path));
    }
    copy(path.join(liveDir, 'autoload.php'), path.join(root, 'vendor', 'autoload.php'));
    for (const item of ['advanced_search.php', 'advanced_search.js', 'config.inc.php.dist', 'composer.json', 'LICENSE', '.git_archival.txt', 'localization', 'skins']) {
        copy(path.join(repoRoot, item), path.join(root, 'plugins', 'advanced_search', item));
    }
    if (fs.existsSync(path.join(repoRoot, 'images'))) copy(path.join(repoRoot, 'images'), path.join(root, 'plugins', 'advanced_search', 'images'));
    // The live fixture has no plugin .git directory; model a Composer dist install.
    fs.mkdirSync(path.join(root, 'vendor', 'composer'), { recursive: true });
    fs.writeFileSync(path.join(root, 'vendor', 'composer', 'installed.json'), JSON.stringify({ packages: [
        { name: 'acjohnson/advanced_search', 'installation-source': 'dist', dist: { reference: fixtureRevision } },
    ] }));
    for (const directory of ['db', 'logs', 'temp']) fs.mkdirSync(path.join(root, directory), { recursive: true });
    fs.writeFileSync(path.join(root, 'config', 'config.inc.php'), config(root, imapPort, smtpPort));
    await assets(root, publickey);
    database(python, root);
    return root;
}
