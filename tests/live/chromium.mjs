import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { createBrotliDecompress } from 'node:zlib';
import { pipeline } from 'node:stream/promises';
import { spawnSync } from 'node:child_process';

const require = createRequire(import.meta.url);
const tar = require('tar');
const Chromium = require('@sparticuz/chromium');

async function decompress(input, output) {
    if (fs.existsSync(output)) return;
    fs.mkdirSync(path.dirname(output), { recursive: true });
    const temporary = `${output}.${process.pid}.part`;
    try {
        await pipeline(fs.createReadStream(input), createBrotliDecompress(), fs.createWriteStream(temporary));
        fs.renameSync(temporary, output);
    } catch (error) {
        fs.rmSync(temporary, { force: true });
        throw error;
    }
}

async function extract(input, destination, marker) {
    if (fs.existsSync(marker)) return;
    fs.mkdirSync(destination, { recursive: true });
    const archive = path.join(destination, path.basename(input).replace(/\.br$/, ''));
    await decompress(input, archive);
    await tar.x({ file: archive, cwd: destination });
    fs.rmSync(archive, { force: true });
    fs.writeFileSync(marker, 'ready');
}

export async function prepareChromium(runtime) {
    if (process.env.CHROMIUM_PATH) return { executablePath: process.env.CHROMIUM_PATH, env: process.env };
    const packageDir = path.dirname(require.resolve('@sparticuz/chromium/package.json'));
    const bin = path.join(packageDir, 'bin');
    const directory = path.join(runtime, 'browser');
    const executable = path.join(directory, 'chromium');
    fs.mkdirSync(directory, { recursive: true });
    await decompress(path.join(bin, 'chromium.br'), executable);
    fs.chmodSync(executable, 0o755);
    await Promise.all([
        extract(path.join(bin, 'fonts.tar.br'), path.join(directory, 'fonts'), path.join(directory, 'fonts', '.ready')),
        extract(path.join(bin, 'swiftshader.tar.br'), directory, path.join(directory, '.swiftshader-ready')),
        extract(path.join(bin, 'al2023.tar.br'), path.join(directory, 'libs'), path.join(directory, 'libs', '.ready')),
    ]);
    const fonts = path.join(directory, 'fonts');
    const fontCache = path.join(directory, 'font-cache');
    fs.mkdirSync(fontCache, { recursive: true });
    fs.writeFileSync(path.join(fonts, 'fonts.conf'), `<?xml version="1.0"?>\n<!DOCTYPE fontconfig SYSTEM "fonts.dtd">\n<fontconfig><dir>${path.join(fonts, 'fonts')}</dir><dir>/usr/share/fonts</dir><dir>/usr/local/share/fonts</dir><cachedir>${fontCache}</cachedir></fontconfig>\n`);
    const libraries = path.join(directory, 'libs', 'lib');
    const linked = spawnSync('ldd', [executable], { encoding: 'utf8' });
    const needsBundled = linked.status !== 0 || /not found/.test(linked.stdout || '');
    return {
        executablePath: executable,
        env: {
            ...process.env,
            FONTCONFIG_PATH: fonts,
            VK_ICD_FILENAMES: path.join(directory, 'vk_swiftshader_icd.json'),
            LD_LIBRARY_PATH: [directory, ...(needsBundled ? [libraries] : []), process.env.LD_LIBRARY_PATH].filter(Boolean).join(path.delimiter),
        },
    };
}

export function chromiumArgs() {
    return Chromium.args
        .filter(argument => !['--single-process', '--no-zygote', '--disable-web-security', '--disable-site-isolation-trials', '--allow-running-insecure-content'].includes(argument))
        .map(argument => argument.startsWith('--disable-features=') ? argument.replace(',IsolateOrigins,site-per-process', '') : argument);
}
