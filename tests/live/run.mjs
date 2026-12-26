import fs from 'node:fs';
import net from 'node:net';
import path from 'node:path';
import { spawn, spawnSync } from 'node:child_process';
import { liveDir, runtimeDir, prepareRoundcube } from './setup.mjs';
import { startRoundcube } from './server.mjs';
import { runBrowserSuite } from './browser.mjs';

const artifacts = path.join(liveDir, 'artifacts');
const services = [];
let server;
let phpLog;
let cleaning = false;

function pythonCommand() {
    const command = process.env.PYTHON || 'python3';
    const result = spawnSync(command, ['-c', 'import sys; print("%d.%d" % sys.version_info[:2])'], { encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`Python 3.11+ is required; could not run ${command}`);
    const [major, minor] = result.stdout.trim().split('.').map(Number);
    if (major < 3 || (major === 3 && minor < 11)) throw new Error(`Python 3.11+ is required; found ${result.stdout.trim()}`);
    return command;
}

function ensurePython(command) {
    const venv = path.join(runtimeDir, 'venv');
    const python = path.join(venv, process.platform === 'win32' ? 'Scripts/python.exe' : 'bin/python');
    if (!fs.existsSync(python)) {
        const result = spawnSync(command, ['-m', 'venv', venv], { encoding: 'utf8' });
        if (result.status !== 0) throw new Error(`Could not create Python venv: ${result.stderr || result.error}`);
    }
    const result = spawnSync(python, ['-m', 'pip', 'install', '--disable-pip-version-check', '-q', '-r', path.join(liveDir, 'requirements.txt')], { encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`Could not install Python fixtures: ${result.stderr || result.error}`);
    return python;
}

async function ports(count) {
    const listeners = [];
    try {
        for (let index = 0; index < count; index++) {
            const listener = net.createServer();
            await new Promise((resolve, reject) => { listener.once('error', reject); listener.listen(0, '127.0.0.1', resolve); });
            listeners.push(listener);
        }
        return listeners.map(listener => listener.address().port);
    } finally {
        await Promise.all(listeners.map(listener => new Promise(resolve => listener.close(resolve))));
    }
}

function service(name, command, args) {
    const log = fs.createWriteStream(path.join(artifacts, `${name}.log`));
    const child = spawn(command, args, { cwd: liveDir, stdio: ['ignore', 'pipe', 'pipe'] });
    child.stdout.pipe(log, { end: false });
    child.stderr.pipe(log, { end: false });
    const entry = { name, child, log };
    services.push(entry);
    child.once('error', error => log.write(String(error.stack || error)));
    child.once('exit', () => log.end());
    return entry;
}

async function waitTcp(port, entry, timeout = 15000) {
    const end = Date.now() + timeout;
    while (Date.now() < end) {
        if (entry.child.exitCode !== null) throw new Error(`${entry.name} exited ${entry.child.exitCode}`);
        const ready = await new Promise(resolve => {
            const socket = net.connect(port, '127.0.0.1');
            socket.setTimeout(500);
            socket.once('connect', () => { socket.destroy(); resolve(true); });
            socket.once('error', () => { socket.destroy(); resolve(false); });
            socket.once('timeout', () => { socket.destroy(); resolve(false); });
        });
        if (ready) return;
        await new Promise(resolve => setTimeout(resolve, 150));
    }
    throw new Error(`${entry.name} did not listen on ${port}`);
}

async function waitHttp(base) {
    const end = Date.now() + 15000;
    while (Date.now() < end) {
        try {
            const response = await fetch(base + '/', { signal: AbortSignal.timeout(2000) });
            if (response.status === 200 && (await response.text()).includes('id="login-form"')) return;
        } catch (_) {}
        await new Promise(resolve => setTimeout(resolve, 150));
    }
    throw new Error('Roundcube did not serve its login page');
}

async function stop(entry) {
    if (entry.child.exitCode !== null || entry.child.signalCode !== null) return;
    entry.child.kill('SIGTERM');
    await Promise.race([
        new Promise(resolve => entry.child.once('exit', resolve)),
        new Promise(resolve => setTimeout(resolve, 4000)),
    ]);
    if (entry.child.exitCode === null && entry.child.signalCode === null) entry.child.kill('SIGKILL');
}

async function cleanup() {
    if (cleaning) return;
    cleaning = true;
    if (server) await server.close().catch(() => {});
    if (phpLog) phpLog.end();
    await Promise.all(services.map(stop));
}

function printLogs() {
    for (const name of ['imap', 'smtp', 'php']) {
        const file = path.join(artifacts, `${name}.log`);
        if (fs.existsSync(file)) {
            const lines = fs.readFileSync(file, 'utf8').trim().split('\n').slice(-15);
            if (lines.length && lines[0]) console.error(`--- ${name} ---\n${lines.join('\n')}`);
        }
    }
}

async function main() {
    fs.rmSync(artifacts, { recursive: true, force: true });
    fs.mkdirSync(artifacts, { recursive: true });
    const systemPython = pythonCommand();
    const python = ensurePython(systemPython);
    console.log('Python fixture dependencies ready.');
    const [imapPort, smtpPort, httpPort] = await ports(3);
    const root = await prepareRoundcube(systemPython, imapPort, smtpPort);
    const imap = service('imap', python, ['-u', '-c', 'from pymap.main import main; main()', '--host', '127.0.0.1', '--port', String(imapPort), 'dict', '--demo-user', 'audit@example.test', '--demo-password', 'auditpass']);
    const smtp = service('smtp', python, ['-u', path.join(liveDir, 'smtp.py'), '--port', String(smtpPort), '--output', path.join(artifacts, 'smtp')]);
    await Promise.all([waitTcp(imapPort, imap), waitTcp(smtpPort, smtp)]);
    const seed = spawnSync(python, [path.join(liveDir, 'fixture.py'), 'seed', '--port', String(imapPort)], { encoding: 'utf8' });
    if (seed.status !== 0) throw new Error(`Could not seed IMAP: ${seed.stderr || seed.error}`);
    console.log(seed.stdout.trim());
    phpLog = fs.createWriteStream(path.join(artifacts, 'php.log'));
    server = await startRoundcube(root, httpPort, message => phpLog.write(message + '\n'));
    const base = `http://127.0.0.1:${httpPort}`;
    await waitHttp(base);
    const report = await runBrowserSuite({ base, imapPort, python, runtime: runtimeDir, artifacts });
    phpLog.end();
    console.log(`Live integration passed (${report.steps.length} steps).`);
}

process.once('SIGINT', () => cleanup().finally(() => process.exit(130)));
process.once('SIGTERM', () => cleanup().finally(() => process.exit(143)));
main().catch(error => {
    console.error(error.stack || error);
    let failure = String(error.stack || error);
    const report = path.join(artifacts, 'report.json');
    if (fs.existsSync(report)) {
        const diagnostics = JSON.parse(fs.readFileSync(report, 'utf8')).diagnostics;
        if (diagnostics) failure += '\nBrowser diagnostics: ' + JSON.stringify(diagnostics).slice(0, 2000);
    }
    fs.writeFileSync(path.join(artifacts, 'failure.txt'), failure);
    printLogs();
    process.exitCode = 1;
}).finally(cleanup);
