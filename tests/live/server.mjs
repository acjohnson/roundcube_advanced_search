import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { PHP } from '@php-wasm/universal';
import { loadNodeRuntime, useHostFilesystem } from '@php-wasm/node';

const mime = {
    '.css': 'text/css', '.gif': 'image/gif', '.html': 'text/html', '.ico': 'image/x-icon',
    '.jpeg': 'image/jpeg', '.jpg': 'image/jpeg', '.js': 'text/javascript', '.json': 'application/json',
    '.less': 'text/less', '.png': 'image/png', '.svg': 'image/svg+xml', '.ttf': 'font/ttf',
    '.woff': 'font/woff', '.woff2': 'font/woff2',
};

function staticFile(root, pathname) {
    let relative = pathname.startsWith('/static.php/') ? pathname.slice('/static.php/'.length) : pathname.slice(1);
    if (relative === 'favicon.ico') relative = 'skins/elastic/images/favicon.ico';
    if (!/^(skins|program|plugins|installer)\//.test(relative)) return null;
    if (relative.includes('..') || /\.(php|inc)$/.test(relative)) return null;
    let file = path.resolve(root, relative);
    if (!file.startsWith(root + path.sep)) return null;
    if (/^skins\/elastic\/styles\/(styles|print|embed)\.css$/.test(relative) && !fs.existsSync(file)) {
        file = file.replace(/\.css$/, '.min.css');
    }
    return file;
}

export async function startRoundcube(root, port, log) {
    const php = new PHP(await loadNodeRuntime('8.2', {
        emscriptenOptions: { processId: process.pid },
        extensions: ['intl'],
    }));
    await php.setSapiName('cli-server');
    useHostFilesystem(php);
    php.chdir(path.join(root, 'public_html'));
    let queue = Promise.resolve();

    function run(options) {
        const next = queue.then(() => php.run(options), () => php.run(options));
        queue = next.catch(() => {});
        return next;
    }

    const server = http.createServer(async (request, response) => {
        try {
            const parsed = new URL(request.url, `http://${request.headers.host || '127.0.0.1:' + port}`);
            const pathname = decodeURIComponent(parsed.pathname);
            const file = staticFile(root, pathname);
            if (file) {
                if (!fs.existsSync(file) || !fs.statSync(file).isFile()) {
                    response.writeHead(404);
                    response.end('Not found');
                    return;
                }
                response.writeHead(200, { 'Content-Type': mime[path.extname(file)] || 'application/octet-stream', 'Content-Length': fs.statSync(file).size });
                if (request.method === 'HEAD') response.end();
                else fs.createReadStream(file).pipe(response);
                return;
            }
            if (pathname !== '/' && pathname !== '/index.php') {
                response.writeHead(404);
                response.end('Not found');
                return;
            }

            const chunks = [];
            for await (const chunk of request) chunks.push(chunk);
            const body = Buffer.concat(chunks);
            const headers = { ...request.headers, host: request.headers.host || '127.0.0.1:' + port };
            if (body.length) headers['content-length'] = String(body.length);
            const forwarded = request.headers['x-forwarded-proto'];
            const protocol = forwarded ? String(forwarded).split(',')[0].trim().toLowerCase() : 'http';
            const result = await run({
                scriptPath: path.join(root, 'public_html', 'index.php'),
                relativeUri: request.url,
                method: request.method,
                protocol,
                headers,
                body,
                $_SERVER: {
                    REQUEST_URI: request.url,
                    SCRIPT_NAME: '/index.php',
                    SCRIPT_FILENAME: path.join(root, 'public_html', 'index.php'),
                    PHP_SELF: '/index.php',
                    DOCUMENT_ROOT: path.join(root, 'public_html'),
                    REMOTE_ADDR: '127.0.0.1',
                    SERVER_SOFTWARE: 'Roundcube-live-tests',
                    HTTPS: protocol === 'https' ? 'on' : '',
                },
            });
            if (result.errors) log(String(result.errors));
            if (result.exitCode !== 0) throw new Error(`PHP exited ${result.exitCode} for ${request.url}`);
            for (const [key, values] of Object.entries(result.headers || {})) {
                if (['content-length', 'status'].includes(key.toLowerCase())) continue;
                response.setHeader(key, values);
            }
            response.statusCode = result.httpStatusCode || 200;
            response.end(Buffer.from(result.bytes));
        } catch (error) {
            log(String(error.stack || error));
            if (!response.headersSent) response.writeHead(500);
            response.end(String(error));
        }
    });

    await new Promise((resolve, reject) => {
        server.once('error', reject);
        server.listen(port, '127.0.0.1', resolve);
    });

    return {
        async close() {
            if (server.closeAllConnections) server.closeAllConnections();
            await new Promise(resolve => server.close(resolve));
            try { php.exit(); } catch (error) { log(String(error)); }
        },
    };
}
