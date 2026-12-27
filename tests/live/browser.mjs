import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright-core';
import { chromiumArgs, prepareChromium } from './chromium.mjs';
import { fixtureRevision } from './setup.mjs';

const liveDir = path.dirname(fileURLToPath(import.meta.url));
const maliciousFolder = 'Audit <img src=x onerror=window.auditFolderXss=1>';
const maliciousSaved = '<img src=x onerror=window.auditXss=1>';

function inspect(python, port) {
    const result = spawnSync(python, [path.join(liveDir, 'fixture.py'), 'inspect', '--port', String(port)], { encoding: 'utf8' });
    if (result.status !== 0) throw new Error(`IMAP inspection failed: ${result.stderr || result.error}`);
    return JSON.parse(result.stdout);
}

function bulk(python, port, command, suffix) {
    const args = [path.join(liveDir, 'fixture.py'), command, '--port', String(port)];
    if (suffix) args.push('--suffix', suffix);
    const result = spawnSync(python, args, { encoding: 'utf8', timeout: 180000 });
    if (result.status !== 0) throw new Error(`Bulk fixture ${command} failed: ${result.stderr || result.error}`);
    return JSON.parse(result.stdout);
}

async function waitFor(check, message, timeout = 12000) {
    const end = Date.now() + timeout;
    while (Date.now() < end) {
        const value = await check();
        if (value) return value;
        await new Promise(resolve => setTimeout(resolve, 150));
    }
    throw new Error(message);
}

function uidOf(row) {
    const match = String(row.uid).match(/^(?:rcmrow)?(\d+)/i);
    return match ? Number(match[1]) : null;
}

function expandUids(value) {
    return (value || '').split(',').flatMap(part => {
        const [start, end = start] = part.split(':').map(Number);
        return Array.from({ length: end - start + 1 }, (_, index) => start + index);
    });
}

function smtpFiles(directory) {
    return fs.existsSync(directory) ? fs.readdirSync(directory).filter(file => file.endsWith('.eml')).map(file => ({ file, text: fs.readFileSync(path.join(directory, file), 'utf8') })) : [];
}

export async function runBrowserSuite({ base, imapPort, python, runtime, artifacts }) {
    const browserConfig = await prepareChromium(runtime);
    const browser = await chromium.launch({ executablePath: browserConfig.executablePath, args: chromiumArgs(), env: browserConfig.env, headless: true });
    const context = await browser.newContext({ viewport: { width: 1440, height: 950 }, locale: 'en-US' });
    const page = await context.newPage();
    const report = { base, steps: [], consoleErrors: [], httpErrors: [] };
    const smtp = path.join(artifacts, 'smtp');
    fs.mkdirSync(smtp, { recursive: true });
    page.on('console', message => { if (message.type() === 'error') report.consoleErrors.push(message.text()); });
    page.on('pageerror', error => report.consoleErrors.push(error.message));
    page.on('response', response => { if (response.status() >= 400) report.httpErrors.push([response.status(), response.url()]); });
    page.on('request', request => {
        if (/_action=(move|copy|delete|mark|compose)/.test(request.url())) {
            report.nativeRequests = report.nativeRequests || [];
            report.nativeRequests.push({ action: new URL(request.url()).searchParams.get('_action'), method: request.method(), post: request.postData() });
        }
    });

    async function step(name, callback) {
        try {
            const value = await callback();
            report.steps.push({ name, status: 'passed' });
            console.log(`PASS ${name}`);
            return value;
        } catch (error) {
            report.steps.push({ name, status: 'failed', error: String(error.stack || error) });
            throw error;
        }
    }

    const shot = name => page.screenshot({ path: path.join(artifacts, `${name}.png`), animations: 'disabled' });
    const rows = () => page.locator('#messagelist tr.message').evaluateAll(elements => elements.map(element => ({
        uid: element.uid || element.id,
        subject: (element.querySelector('td.subject span.subject a span') || element.querySelector('td.subject a span') || element.querySelector('td.subject'))?.innerText.trim(),
        folder: (element.querySelector('td.folder') || element.querySelector('span.folder'))?.innerText.trim(),
        header: element.previousElementSibling?.classList.contains('aslabel_mbox') ? element.previousElementSibling.innerText.trim() : null,
    })));
    const env = () => page.evaluate(() => ({
        search: rcmail.env.search_request, count: rcmail.env.messagecount, page: rcmail.env.current_page,
        pages: rcmail.env.pagecount, sort: rcmail.env.sort_col, order: rcmail.env.sort_order,
        multifolder: rcmail.env.multifolder_listing, folders: rcmail.env.advanced_search_folders,
        showFolder: rcmail.env.advanced_search_show_folder, scope: rcmail.env.advanced_search_scope,
    }));
    const waitRows = count => page.waitForFunction(expected => document.querySelectorAll('#messagelist tr.message').length === expected, count, { timeout: 15000 });

    async function openDialog() {
        if (!(await page.locator('#adsearch-popup').isVisible())) await page.locator('a.advanced_search').evaluate(element => element.click());
        await page.locator('#adsearch-popup').waitFor({ state: 'visible', timeout: 15000 });
    }

    async function quickSearch(value, count, headers) {
        const response = page.waitForResponse(response => {
            const url = new URL(response.url());
            return url.searchParams.get('_action') === 'search' && url.searchParams.get('_q') === value;
        });
        await page.locator('#mailsearchform').fill(value);
        await page.locator('#mailsearchform').press('Enter');
        const native = await response;
        assert.equal(native.status(), 200);
        const params = new URL(native.url()).searchParams;
        assert.equal(params.get('_scope'), 'base');
        assert.deepEqual((params.get('_headers') || '').split(',').sort(), headers.slice().sort());
        await page.waitForFunction(count => !rcmail.busy && rcmail.env.messagecount === count && document.querySelectorAll('#messagelist tr.message').length === count, count);
        return (await rows()).map(row => row.subject).sort();
    }

    async function advancedCriteria(folder, criteria, count) {
        await openDialog();
        await page.locator('#adsearch-popup select[name=folder]').selectOption(folder);
        const criteriaRows = page.locator('#adsearch-popup tr.adv-search-criteria');
        while (await criteriaRows.count() > criteria.length) await criteriaRows.nth(criteria.length).locator('button[name=delete]').click();
        for (let index = 0; index < criteria.length; index++) {
            if (await criteriaRows.count() <= index) await criteriaRows.last().locator('button[name=add]').click();
            const row = criteriaRows.nth(index);
            const criterion = criteria[index];
            await row.locator('select[name=filter]').selectOption(criterion.filter);
            if (criterion.value !== undefined && !(await row.locator('input[name=filter-val]').isDisabled())) {
                if (['DATE_RANGE', 'SENT_DATE_RANGE'].includes(criterion.filter) && criterion.value.includes('..')) {
                    const [start, end] = criterion.value.split('..');
                    await row.locator('input[name=filter-val]').fill(start);
                    await row.locator('input[name=date-to]').fill(end);
                } else { await row.locator('input[name=filter-val]').fill(criterion.value); }
            }
            if (index > 0) await row.locator('select[name=method]').selectOption(criterion.method || 'and');
            await row.locator('[name=not]').setChecked(!!criterion.not);
            await row.locator('[name=filter-exclude]').setChecked(!!criterion.excluded);
        }
        const [advanced] = await Promise.all([
            page.waitForResponse(response => response.url().includes('_action=plugin.trigger_search') && response.request().method() === 'POST'),
            page.locator('#adsearch-popup input[name=search]').first().click(),
        ]);
        assert.equal(advanced.status(), 200);
        const data = new URLSearchParams(advanced.request().postData());
        assert.equal(data.get('folder'), folder);
        assert.equal(data.get('sub_folders'), 'false');
        for (let index = 0; index < criteria.length; index++) {
            const criterion = criteria[index];
            assert.equal(data.get(`search[${index}][filter]`), criterion.filter);
            assert.equal(data.get(`search[${index}][filter-val]`), criterion.value || '');
            if (index > 0) assert.equal(data.get(`search[${index}][method]`), criterion.method || 'and');
            assert.equal(data.get(`search[${index}][not]`), criterion.not ? 'true' : 'false');
            assert.equal(data.get(`search[${index}][excluded]`), criterion.excluded ? 'true' : 'false');
        }
        await page.waitForFunction(count => rcmail.env.search_request?.startsWith('advanced_search_active') && !rcmail.env.advanced_search_incomplete && !rcmail.busy && rcmail.env.messagecount === count && document.querySelectorAll('#messagelist tr.message').length === count, count);
        return { subjects: (await rows()).map(row => row.subject).sort(), response: await advanced.text(), headers: data.get('quick_headers') };
    }

    function advancedSearch(folder, firstFilter, secondFilter, count) {
        return advancedCriteria(folder, [{ filter: firstFilter, value: 'ebay' }, { filter: secondFilter, value: 'order' }], count);
    }

    async function search(folder, value, count = 1) {
        await openDialog();
        await page.locator('#adsearch-popup select[name=folder]').selectOption(folder);
        await page.locator('#adsearch-popup select[name=filter]').selectOption('SUBJECT');
        await page.locator('#adsearch-popup input[name=filter-val]').fill(value);
        const response = page.waitForResponse(value => value.url().includes('_action=plugin.trigger_search') && value.request().method() === 'POST');
        await page.locator('#adsearch-popup input[name=search]').first().click();
        assert.equal((await response).status(), 200);
        await page.waitForFunction(({ count, value }) => {
            const row = document.querySelector('#messagelist tr.message');
            const subject = row?.querySelector('td.subject span.subject a span') || row?.querySelector('td.subject a span') || row?.querySelector('td.subject');
            return rcmail.env.search_request && !rcmail.env.advanced_search_incomplete && !rcmail.busy && document.querySelectorAll('#messagelist tr.message').length === count && subject?.innerText.toLowerCase().includes(value.toLowerCase());
        }, { count, value }, { timeout: 15000 });
    }

    async function selectOnlyRow(subject) {
        const candidates = page.locator('#messagelist tr.message');
        const row = subject ? candidates.filter({ has: page.getByText(subject, { exact: true }) }) : candidates;
        await row.first().click({ modifiers: ['Control'] });
        await page.waitForFunction(() => rcmail.message_list.get_selection().length === 1, null, { timeout: 10000 });
        await page.waitForFunction(() => !rcmail.busy, null, { timeout: 10000 });
    }

    async function smtpMessage(subject) {
        return waitFor(() => smtpFiles(smtp).find(message => message.text.includes(`Subject: ${subject}`)), `SMTP did not capture ${subject}`);
    }

    try {
        await step('login and desktop Elastic dialog', async () => {
            await page.goto(base + '/', { waitUntil: 'networkidle' });
            await page.locator('input[name=_user]').fill('audit@example.test');
            await page.locator('input[name=_pass]').fill('auditpass');
            await page.locator('button[type=submit]').click();
            await page.waitForURL('**/*_task=mail*', { timeout: 15000 });
            await waitRows(10);
            report.login = { url: page.url(), rows: (await rows()).length, token: await page.evaluate(() => !!rcmail.env.request_token) };
            assert.equal(report.login.token, true);
            await openDialog();
            const dialog = await page.locator('.advanced_search_dialog').evaluate(element => {
                const rect = selector => {
                    const bounds = element.querySelector(selector).getBoundingClientRect();
                    return { x: bounds.x, y: bounds.y, right: bounds.right, bottom: bounds.bottom, width: bounds.width };
                };
                return {
                    x: element.getBoundingClientRect().x, y: element.getBoundingClientRect().y,
                    width: element.getBoundingClientRect().width, height: element.getBoundingClientRect().height,
                    styled: element.querySelector('input[name=search]').classList.contains('btn'),
                    focusedValue: document.activeElement === element.querySelector('input[name=filter-val]'),
                    searchCount: element.querySelectorAll('input[name=search]').length,
                    topAction: !!element.querySelector('.adv-search-top-action'),
                    saved: rect('.saved_searches'), savedField: rect('.saved-search-field'), savedActions: rect('.saved-search-actions'),
                    folder: rect('select[name=folder]'), field: rect('select[name=filter]'), value: rect('input[name=filter-val]'),
                    where: rect('.adv-search-where'), exclusions: rect('.adv-search-folder-exclusions'),
                    not: rect('[name=not]'), exclude: rect('[name=filter-exclude]'), add: rect('button[name=add]'),
                    search: rect('input[name=search]'),
                };
            });
            const folders = await page.locator('#adsearch-popup select[name=folder] option').evaluateAll(elements => elements.map(element => [element.value, element.text]));
            report.dialog = { ...dialog, folders };
            assert.equal(dialog.styled, true);
            assert.equal(dialog.focusedValue, true);
            assert.equal(dialog.searchCount, 1);
            assert.equal(dialog.topAction, false);
            assert.ok(dialog.y >= 0 && dialog.y + dialog.height <= 950);
            assert.ok(folders.some(([value]) => value === 'Archive'));
            assert.ok(Math.abs(dialog.folder.x - dialog.field.x) <= 2, 'folder and field selectors should align');
            assert.ok(dialog.saved.bottom <= dialog.folder.y && dialog.savedField.right <= dialog.savedActions.x, 'saved controls should precede and not overlap the form');
            assert.ok(dialog.exclusions.bottom <= dialog.where.y && dialog.where.bottom <= dialog.field.y, 'Where should start its own criteria section');
            assert.ok(dialog.field.right <= dialog.value.x && dialog.value.right <= dialog.not.x, 'Not should follow, not interrupt, the field/value pair');
            assert.ok(Math.abs(dialog.not.y - dialog.exclude.y) <= 2 && dialog.not.right <= dialog.exclude.x, 'criterion options should align');
            assert.ok(dialog.exclude.right <= dialog.add.x && dialog.add.bottom <= dialog.search.y, 'Add field and Search should occupy separate, orderly action areas');
            await shot('dialog');
            const dark = await page.evaluate(() => document.documentElement.classList.contains('dark-mode'));
            try {
                await page.evaluate(() => document.documentElement.classList.add('dark-mode'));
                await shot('dialog-dark');
            } finally {
                await page.evaluate(value => document.documentElement.classList.toggle('dark-mode', value), dark);
            }
        });

        await step('Chrome autocomplete preserves Elastic search input colors', async () => {
            const initialDark = await page.evaluate(() => document.documentElement.classList.contains('dark-mode'));
            const cdp = await context.newCDPSession(page);
            await cdp.send('DOM.enable');
            await cdp.send('CSS.enable');
            const { root } = await cdp.send('DOM.getDocument');
            const fields = page.locator('#adsearch-popup input[name="filter-val"]');
            await page.locator('#adsearch-popup button[name=add]').first().click();
            const { nodeIds } = await cdp.send('DOM.querySelectorAll', { nodeId: root.nodeId, selector: '#adsearch-popup input[name="filter-val"]' });
            assert.equal(nodeIds.length, 2);
            assert.equal(await fields.first().getAttribute('autocomplete'), null);
            assert.equal(await fields.nth(1).getAttribute('autocomplete'), null);
            report.autofill = [];

            async function capture(index, value, dark, focused) {
                const field = fields.nth(index);
                const label = `${dark ? 'dark' : 'light'}-${focused ? 'focused' : 'blurred'}-${index + 1}`;
                await field.fill(value);
                if (focused) await field.focus();
                else await page.locator('#adsearch-popup select[name=folder]').focus();
                await page.waitForTimeout(180);
                const styles = () => field.evaluate(element => {
                    const style = getComputedStyle(element);
                    return { background: style.backgroundColor, color: style.color, fill: style.webkitTextFillColor,
                        caret: style.caretColor, shadow: style.boxShadow, outline: style.outlineColor, appearance: style.appearance };
                });
                const rect = await field.boundingBox();
                const clip = { x: Math.ceil(rect.x + 4), y: Math.ceil(rect.y + 4), width: Math.floor(rect.width - 8), height: Math.floor(rect.height - 8) };
                const baselineState = focused ? ['focus-visible'] : [];
                await cdp.send('CSS.forcePseudoState', { nodeId: nodeIds[index], forcedPseudoClasses: baselineState });
                const normal = await styles();
                const before = await page.screenshot({ animations: 'disabled', caret: 'hide', clip, path: path.join(artifacts, `autofill-${label}-before.png`) });
                await cdp.send('CSS.forcePseudoState', { nodeId: nodeIds[index], forcedPseudoClasses: [...baselineState, 'autofill'] });
                assert.equal(await field.evaluate(element => element.matches(':autofill')), true);
                const autofill = await styles();
                const after = await page.screenshot({ animations: 'disabled', caret: 'hide', clip, path: path.join(artifacts, `autofill-${label}-after.png`) });
                report.autofill.push({ label, normal, autofill, identical: before.equals(after) });
                assert.ok(autofill.shadow.includes(normal.background), `${label}: autofill should cover Chrome's background with the theme color`);
                assert.equal(autofill.fill, normal.color, `${label}: autofill text should retain the theme color`);
                assert.equal(autofill.caret, normal.color, `${label}: autofill caret should retain the theme color`);
                assert.equal(autofill.outline, normal.outline, `${label}: autofill should not change the focus outline color`);
                assert.equal(autofill.appearance, normal.appearance, `${label}: autofill should not change the native field appearance`);
                if (focused) assert.ok(autofill.shadow.includes('rgba(55, 190, 255, 0.25)'), `${label}: the native focus ring should remain visible`);
                assert.ok(before.equals(after), `${label}: Chrome autofill visibly changed the search input`);
                await cdp.send('CSS.forcePseudoState', { nodeId: nodeIds[index], forcedPseudoClasses: [] });
            }

            try {
                for (const dark of [false, true]) {
                    await page.evaluate(value => document.documentElement.classList.toggle('dark-mode', value), dark);
                    await capture(0, 'ebay', dark, true);
                    await capture(1, 'order', dark, false);
                }
            } finally {
                await page.evaluate(value => document.documentElement.classList.toggle('dark-mode', value), initialDark);
                await cdp.detach();
            }
            await page.locator('#adsearch-popup input[name=reset]').click();
        });

        await step('Elastic alignment and subject-only parity with native quick search', async () => {
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();
            await page.evaluate(() => rcmail.set_searchscope('base'));
            const nativeDefault = await quickSearch('ebay order', 4, ['subject', 'from']);
            assert.deepEqual(nativeDefault, ['Order received', 'Order reference', 'Order update from eBay', 'eBay: order confirmation'].sort());
            await page.evaluate(() => rcmail.set_searchmods({ subject: 1 }));
            const nativeSubjects = await quickSearch('ebay order', 3, ['subject']);
            assert.deepEqual(nativeSubjects, ['Order reference', 'Order update from eBay', 'eBay: order confirmation'].sort());

            await openDialog();
            assert.match(await page.locator('#adsearch-popup .adv-search-hint').innerText(), /Subject Contains searches only the subject.*Unquoted words must all occur.*quotes for an exact phrase.*From by default.*Subject or From/);
            await page.locator('#adsearch-popup select[name=folder]').selectOption('INBOX');
            const first = page.locator('#adsearch-popup tr.adv-search-criteria').first();
            await first.locator('select[name=filter]').selectOption('SUBJECT');
            await first.locator('input[name=filter-val]').fill('ebay');
            await first.locator('button[name=add]').click();
            const second = page.locator('#adsearch-popup tr.adv-search-criteria').nth(1);
            await second.locator('select[name=filter]').selectOption('SUBJECT');
            await second.locator('input[name=filter-val]').fill('order');
            await second.locator('select[name=method]').selectOption('and');
            const geometry = await second.evaluate(row => {
                const method = row.querySelector('[name=method]').getBoundingClientRect();
                const field = row.querySelector('[name=filter]').getBoundingClientRect();
                const remove = row.querySelector('[name=delete]').getBoundingClientRect();
                return { methodTop: method.top, fieldTop: field.top, methodRight: method.right, fieldLeft: field.left, deleteTop: remove.top,
                    methodAlign: getComputedStyle(row.querySelector('[name=method]').closest('td')).verticalAlign };
            });
            report.subjectSearch = { nativeDefault, nativeSubjectOnly: nativeSubjects, geometry };
            await shot('subject-search');

            const advanced = await advancedSearch('INBOX', 'SUBJECT', 'SUBJECT', 3);
            report.subjectSearch.advanced = advanced.subjects;
            assert.deepEqual(advanced.subjects, nativeSubjects);
            assert.ok(!advanced.subjects.includes('Order received'), 'sender-only match must not satisfy two Subject Contains criteria');
            assert.ok(!advanced.subjects.includes('Order confirmation'), 'subject with order alone must not satisfy two Subject Contains criteria');
            assert.equal(geometry.methodAlign, 'top');
            assert.ok(Math.abs(geometry.methodTop - geometry.fieldTop) <= 2, `And/Or control is ${geometry.methodTop - geometry.fieldTop}px below the field dropdown`);
            assert.ok(geometry.methodRight <= geometry.fieldLeft, 'And/Or control should sit beside the field dropdown');

            await openDialog();
            await second.locator('select[name=method]').selectOption('or');
            const orResponse = page.waitForResponse(response => response.url().includes('_action=plugin.trigger_search') && response.request().method() === 'POST');
            await page.locator('#adsearch-popup input[name=search]').first().click();
            assert.equal((await orResponse).status(), 200);
            await page.waitForFunction(() => rcmail.env.search_request?.startsWith('advanced_search_active') && !rcmail.busy && rcmail.env.messagecount === 6 && document.querySelectorAll('#messagelist tr.message').length === 6);
            const orSubjects = (await rows()).map(row => row.subject).sort();
            report.subjectSearch.or = orSubjects;
            assert.deepEqual(orSubjects, ['Order confirmation', 'Order received', 'Order reference', 'Order update from eBay', 'eBay: order confirmation', 'eBay shipment'].sort());
            const from = await advancedSearch('INBOX', 'HEADER FROM', 'SUBJECT', 1);
            report.subjectSearch.fromAndSubject = from.subjects;
            assert.deepEqual(from.subjects, ['Order received']);
            const inbox = inspect(python, imapPort).INBOX;
            report.subjectSearch.senders = Object.fromEntries(inbox.filter(message => ['Order received', 'Order confirmation'].includes(message.subject)).map(message => [message.subject, message.from]));
            assert.equal(report.subjectSearch.senders['Order received'], 'eBay <orders@ebay.com>');
            assert.ok(!report.subjectSearch.senders['Order confirmation'].toLowerCase().includes('ebay'));
            await openDialog();
            await page.locator('#adsearch-popup input[name=reset]').click();
            assert.equal(await page.locator('#adsearch-popup .adv-search-hint').isVisible(), true);
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();
            await page.evaluate(() => rcmail.set_searchmods({ subject: 1, from: 1 }));
            await quickSearch('ebay order', 4, ['subject', 'from']);
        });

        await step('Inbox single multiword Subject Contains and explicit native Subject or From', async () => {
            await page.evaluate(() => rcmail.clear_messages());
            const single = await advancedCriteria('INBOX', [{ filter: 'SUBJECT', value: 'ebay order' }], 3);
            assert.deepEqual(single.subjects, report.subjectSearch.nativeSubjectOnly);
            assert.deepEqual(single.subjects, report.subjectSearch.advanced);
            assert.ok(single.subjects.includes('eBay: order confirmation'), 'unquoted terms must match even with punctuation between them');
            assert.ok(single.subjects.includes('Order update from eBay'), 'unquoted terms must match in reverse order');
            assert.ok(!single.subjects.includes('Order received'), 'Subject Contains must not silently include From');
            report.subjectSearch.single = single.subjects;
            await openDialog();
            assert.equal(await page.locator('#adsearch-popup tr.adv-search-criteria').count(), 1);
            assert.equal(await page.locator('#adsearch-popup input[name=filter-val]').inputValue(), 'ebay order');
            await shot('subject-single-search');
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();

            await page.evaluate(() => rcmail.set_searchmods({ subject: 1 }));
            const nativePhrase = await quickSearch('"ebay order"', 0, ['subject']);
            const phrase = await advancedCriteria('INBOX', [{ filter: 'SUBJECT', value: '"ebay order"' }], 0);
            assert.deepEqual(phrase.subjects, nativePhrase);
            assert.match(phrase.response, /searchnomatch|Search returned no matches/);
            report.subjectSearch.quoted = { native: nativePhrase, advanced: phrase.subjects };
            await openDialog();
            await shot('subject-quoted-search');
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();

            const nativePositivePhrase = await quickSearch('"order confirmation"', 2, ['subject']);
            const positivePhrase = await advancedCriteria('INBOX', [{ filter: 'SUBJECT', value: '"order confirmation"' }], 2);
            assert.deepEqual(nativePositivePhrase, ['Order confirmation', 'eBay: order confirmation'].sort());
            assert.deepEqual(positivePhrase.subjects, nativePositivePhrase);
            report.subjectSearch.positiveQuoted = positivePhrase.subjects;

            await openDialog();
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();
            await page.evaluate(() => rcmail.set_searchmods({ subject: 1, from: 1 }));
            const nativeDefault = await quickSearch('ebay order', 4, ['subject', 'from']);
            const combined = await advancedCriteria('INBOX', [{ filter: 'SUBJECT_OR_FROM', value: 'ebay order' }], 4);
            assert.deepEqual(combined.subjects, nativeDefault);
            assert.deepEqual(combined.subjects, report.subjectSearch.nativeDefault);
            assert.ok(combined.subjects.includes('Order received'), 'native-equivalent criterion must include sender-only matches');
            report.subjectSearch.subjectOrFrom = combined.subjects;
            await openDialog();
            assert.equal(await page.locator('#adsearch-popup select[name=filter] option[value=SUBJECT_OR_FROM]').textContent(), 'Subject or From');
            await shot('subject-or-from');
            await page.locator('#adsearch-popup input[name=reset]').click();
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();
        });

        await step('Quick search fields follows native Inbox and folder-specific options', async () => {
            await page.evaluate(() => rcmail.clear_messages());
            await openDialog();
            assert.equal(await page.locator('#adsearch-popup select[name=filter]').first().inputValue(), 'QUICK_SEARCH');
            assert.equal(await page.locator('#adsearch-popup .adv-search-native-fields').innerText(), 'Quick search fields: Subject, From');
            await page.locator('#adsearch-popup select[name=folder]').selectOption('Sent');
            assert.equal(await page.locator('#adsearch-popup .adv-search-native-fields').innerText(), 'Quick search fields: Subject, To');
            await page.locator('#adsearch-popup select[name=folder]').selectOption('INBOX');
            await shot('quick-search-fields');
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();

            const nativeDefault = await quickSearch('ebay order', 4, ['subject', 'from']);
            const quickDefault = await advancedCriteria('INBOX', [{ filter: 'QUICK_SEARCH', value: 'ebay order' }], 4);
            assert.deepEqual(quickDefault.subjects, nativeDefault);
            assert.equal(quickDefault.headers, 'subject,from');
            assert.ok(quickDefault.subjects.includes('Order received'));
            await openDialog();
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();

            await page.evaluate(() => rcmail.set_searchmods({ subject: 1 }));
            const nativeSubject = await quickSearch('ebay order', 3, ['subject']);
            const quickSubject = await advancedCriteria('INBOX', [{ filter: 'QUICK_SEARCH', value: 'ebay order' }], 3);
            assert.deepEqual(quickSubject.subjects, nativeSubject);
            assert.equal(quickSubject.headers, 'subject');
            assert.ok(!quickSubject.subjects.includes('Order received'));
            await openDialog();
            assert.equal(await page.locator('#adsearch-popup .adv-search-native-fields').innerText(), 'Quick search fields: Subject');
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();

            await page.evaluate(() => rcmail.set_searchmods({ body: 1 }));
            const nativeBody = await quickSearch('"occur only in the body"', 1, ['body']);
            const quickBody = await advancedCriteria('INBOX', [{ filter: 'QUICK_SEARCH', value: '"occur only in the body"' }], 1);
            assert.deepEqual(nativeBody, ['Body only probe']);
            assert.deepEqual(quickBody.subjects, nativeBody);
            assert.equal(quickBody.headers, 'body');
            await openDialog();
            assert.equal(await page.locator('#adsearch-popup .adv-search-native-fields').innerText(), 'Quick search fields: Body');
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();

            await page.evaluate(() => rcmail.set_searchmods({ subject: 1, from: 1 }));
            await quickSearch('ebay order', 4, ['subject', 'from']);
            report.quickFields = { default: quickDefault.subjects, subject: quickSubject.subjects, body: quickBody.subjects };
        });

        await step('sender-only eBay order reproduces zero subject matches and explicit native matching', async () => {
            await page.goto(base + '/?_task=mail&_mbox=Archive', { waitUntil: 'networkidle' });
            const native = await quickSearch('ebay order', 1, ['subject', 'from']);
            assert.deepEqual(native, ['Order confirmed']);
            await page.evaluate(() => rcmail.clear_messages());
            await openDialog();
            await page.locator('#adsearch-popup select[name=folder]').selectOption('Archive');
            await page.locator('#adsearch-popup button[name=add]').first().click();
            const subject = await advancedSearch('Archive', 'SUBJECT', 'SUBJECT', 0);
            assert.deepEqual(subject.subjects, []);
            assert.match(subject.response, /searchnomatch|Search returned no matches/);
            await openDialog();
            await shot('sender-subject-zero');
            await page.evaluate(() => rcmail.clear_messages());
            const combined = await advancedCriteria('Archive', [{ filter: 'SUBJECT_OR_FROM', value: 'ebay order' }], 1);
            assert.deepEqual(combined.subjects, native);
            await openDialog();
            await page.evaluate(() => rcmail.clear_messages());
            const from = await advancedSearch('Archive', 'HEADER FROM', 'SUBJECT', 1);
            assert.deepEqual(from.subjects, native);
            report.senderOnly = { folder: 'Archive', native, subjectOnly: subject.subjects, subjectOrFrom: combined.subjects, fromAndSubject: from.subjects,
                sender: inspect(python, imapPort).Archive.find(message => message.subject === 'Order confirmed')?.from };
            assert.equal(report.senderOnly.sender, 'eBay <orders@ebay.com>');
            await openDialog();
            await shot('sender-subject-search');
            await page.goto(base + '/?_task=mail&_mbox=INBOX', { waitUntil: 'networkidle' });
        });

        await step('Search within results narrows native and Advanced results without rebuilding them', async () => {
            await page.evaluate(() => rcmail.set_searchmods({ subject: 1, from: 1 }));
            const native = await quickSearch('ebay order', 4, ['subject', 'from']);
            const nativeUids = (await rows()).map(uidOf);
            assert.equal(nativeUids.filter(Boolean).length, 4);
            const nativeToken = (await env()).search;
            await page.locator('.advanced-search-within').first().waitFor({ state: 'visible' });
            await page.locator('.advanced-search-within').first().click();
            await page.locator('#adsearch-popup').waitFor({ state: 'visible' });
            assert.equal(await page.locator('#adsearch-popup input[name=filter-val]').first().inputValue(), '');
            assert.equal(await page.locator('#adsearch-popup .adv-search-refinement').isVisible(), true);
            await page.locator('#adsearch-popup select[name=filter]').first().selectOption('SUBJECT');
            await page.locator('#adsearch-popup input[name=filter-val]').first().fill('confirmation');
            const firstResponse = page.waitForResponse(response => response.url().includes('_action=plugin.trigger_search') && response.request().method() === 'POST');
            await page.locator('#adsearch-popup input[name=search]').first().click();
            const first = await firstResponse;
            assert.equal(first.status(), 200);
            const payload = new URLSearchParams(first.request().postData());
            assert.equal(payload.get('within_results'), 'true');
            assert.equal(payload.get('_search'), nativeToken);
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 1 && document.querySelectorAll('#messagelist tr.message').length === 1);
            const narrowed = await rows();
            assert.deepEqual(narrowed.map(row => row.subject), ['eBay: order confirmation']);
            const narrowedUid = uidOf(narrowed[0]);
            assert.ok(nativeUids.includes(narrowedUid));
            const refinedToken = (await env()).search;
            assert.notEqual(refinedToken, nativeToken);
            await openDialog();
            await page.locator('#save_the_search').click();
            await page.locator('.advanced-search-save input').fill('eBay refinement');
            await page.locator('.saveTheSearch .ui-dialog-buttonpane button').first().click();
            await page.waitForFunction(() => [...document.querySelectorAll('#select_saved_search option')].some(option => option.value === 'eBay refinement'));
            await page.locator('.advanced-search-within').first().click();
            await page.locator('#adsearch-popup select[name=filter]').first().selectOption('SUBJECT');
            await page.locator('#adsearch-popup input[name=filter-val]').first().fill('missing');
            const secondResponse = page.waitForResponse(response => response.url().includes('_action=plugin.trigger_search') && response.request().method() === 'POST');
            await page.locator('#adsearch-popup input[name=search]').first().click();
            const second = await secondResponse;
            assert.equal(second.status(), 200);
            assert.equal(new URLSearchParams(second.request().postData()).get('_search'), refinedToken);
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 0 && document.querySelectorAll('#messagelist tr.message').length === 0);
            const log = path.join(runtime, 'run', 'roundcube', 'logs', 'imap.log');
            const commands = await waitFor(() => {
                if (!fs.existsSync(log)) return false;
                const lines = fs.readFileSync(log, 'utf8').split('\n').filter(line => /C: A\d+ (?:UID )?(?:SEARCH|SORT) .*HEADER SUBJECT (?:confirmation|missing)/i.test(line));
                return lines.length >= 2 && lines;
            }, 'IMAP did not log both refinement searches');
            const firstCommand = commands.find(line => /HEADER SUBJECT confirmation/i.test(line));
            const secondCommand = commands.find(line => /HEADER SUBJECT missing/i.test(line));
            const firstUids = expandUids(firstCommand.match(/\bUID ([0-9,:]+)/i)?.[1]);
            const secondUids = expandUids(secondCommand.match(/\bUID ([0-9,:]+)/i)?.[1]);
            assert.deepEqual(firstUids.sort((a, b) => a - b), nativeUids.slice().sort((a, b) => a - b));
            assert.deepEqual(secondUids, [narrowedUid]);
            await openDialog();
            await page.locator('#adsearch-popup input[name=reset]').click();
            await page.locator('#select_saved_search').selectOption('eBay refinement');
            await page.waitForFunction(() => document.querySelector('#adsearch-popup input[name=filter-val]').value === 'confirmation');
            assert.match(await page.locator('#adsearch-popup .adv-search-refinement').innerText(), /Includes the previous search/);
            assert.equal(await page.locator('#adsearch-popup .adv-search-folder').isVisible(), false);
            await shot('refinement-dialog');
            await page.locator('.saved-search-run').click();
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 1 && document.querySelector('#messagelist tr.message td.subject')?.innerText.includes('eBay: order confirmation'));
            await openDialog();
            await page.locator('#adsearch-popup input[name=filter-val]').first().fill('order');
            const [edited] = await Promise.all([
                page.waitForResponse(response => response.url().includes('_action=plugin.trigger_search') && response.request().method() === 'POST'),
                page.locator('#adsearch-popup input[name=search]').first().click(),
            ]);
            assert.equal(new URLSearchParams(edited.request().postData()).get('saved_name'), 'eBay refinement');
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 4 && document.querySelectorAll('#messagelist tr.message').length === 4);
            assert.deepEqual((await rows()).map(row => row.subject).sort(), native.slice().sort());
            report.refinement = { native, nativeToken, refinedToken, narrowed: 'eBay: order confirmation', second: 0, nativeUids, narrowedUid, imap: [firstCommand, secondCommand], savedRun: 1, savedEdit: 4 };
            await openDialog();
            await page.locator('#adsearch-popup input.delete_search').click();
            await page.locator('.ui-dialog-buttonpane').getByRole('button', { name: 'Delete', exact: true }).click();
            await page.waitForFunction(() => ![...document.querySelectorAll('#select_saved_search option')].some(option => option.value === 'eBay refinement'));
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();
        });

        await step('attachment presence and no attachment use native Roundcube semantics', async () => {
            const withAttachment = await advancedCriteria('INBOX', [{ filter: 'SUBJECT', value: 'Feature' }, { filter: 'HAS_ATTACHMENT' }], 1);
            assert.deepEqual(withAttachment.subjects, ['Feature attachment']);
            const withoutAttachment = await advancedCriteria('INBOX', [{ filter: 'SUBJECT', value: 'Feature' }, { filter: 'NO_ATTACHMENT' }], 1);
            assert.deepEqual(withoutAttachment.subjects, ['Feature plain']);
            report.attachments = { with: withAttachment.subjects, without: withoutAttachment.subjects };
        });

        await step('fixed and rolling date ranges preserve saved presets and one-click saved actions', async () => {
            const day = new Date(Date.now() - 3 * 86400000).toISOString().slice(0, 10);
            const fixed = await advancedCriteria('INBOX', [{ filter: 'SUBJECT', value: 'Feature' }, { filter: 'DATE_RANGE', value: `${day}..${day}` }], 1);
            assert.deepEqual(fixed.subjects, ['Feature attachment']);
            await openDialog();
            const dateRow = page.locator('#adsearch-popup tr.adv-search-criteria').last();
            await dateRow.locator('[name=date-preset]').selectOption('last30');
            const rollingResponse = page.waitForResponse(response => response.url().includes('_action=plugin.trigger_search') && response.request().method() === 'POST');
            await page.locator('#adsearch-popup input[name=search]').first().click();
            const rolling = await rollingResponse;
            assert.equal(rolling.status(), 200);
            assert.equal(new URLSearchParams(rolling.request().postData()).get('search[1][filter-val]'), 'last30');
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 2 && document.querySelectorAll('#messagelist tr.message').length === 2);
            await openDialog();
            await page.locator('#save_the_search').click();
            await page.locator('.advanced-search-save input').fill('Feature rolling');
            await page.locator('.saveTheSearch .ui-dialog-buttonpane button').first().click();
            await page.waitForFunction(() => [...document.querySelectorAll('#select_saved_search option')].some(option => option.value === 'Feature rolling'));
            await page.locator('.saved-search-favorite').click();
            await page.waitForFunction(() => document.querySelector('.saved-search-favorite').getAttribute('aria-pressed') === 'true');
            await page.locator('.saved-search-rename').click();
            await page.locator('.renameTheSearch input').fill('Feature favorite');
            await page.locator('.renameTheSearch .ui-dialog-buttonpane button').first().click();
            await page.waitForFunction(() => document.querySelector('#select_saved_search').value === 'Feature favorite');
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();
            await page.goto(base + '/?_task=mail&_mbox=INBOX', { waitUntil: 'networkidle' });
            await openDialog();
            await page.locator('#select_saved_search').selectOption('Feature favorite');
            await page.waitForFunction(() => document.querySelectorAll('#adsearch-popup tr.adv-search-criteria')[1]?.querySelector('[name=date-preset]').value === 'last30');
            assert.equal(await page.locator('#select_saved_search option').nth(1).textContent(), '★ Feature favorite');
            const runResponse = page.waitForResponse(response => response.url().includes('_action=plugin.run_saved_search') && response.request().method() === 'POST');
            await page.locator('.saved-search-run').click();
            assert.equal((await runResponse).status(), 200);
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 2 && document.querySelectorAll('#messagelist tr.message').length === 2);
            await openDialog();
            await page.locator('#adsearch-popup tr.adv-search-criteria').first().locator('[name=filter-val]').fill('Feature plain');
            await page.locator('.saved-search-overwrite').click();
            await page.locator('.saveTheSearch .ui-dialog-buttonpane button').first().click();
            await page.waitForFunction(() => document.querySelector('.saveTheSearch') === null);
            await page.locator('.saved-search-run').click();
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 1 && document.querySelector('#messagelist tr.message td.subject')?.innerText.includes('Feature plain'));
            report.rolling = { fixed: fixed.subjects, saved: 'Feature favorite', favorite: true, overwritten: (await rows()).map(row => row.subject) };
            await openDialog();
            await page.locator('#adsearch-popup input.delete_search').click();
            await page.locator('.ui-dialog-buttonpane').getByRole('button', { name: 'Delete', exact: true }).click();
            await page.waitForFunction(() => ![...document.querySelectorAll('#select_saved_search option')].some(option => option.value === 'Feature favorite'));
        });

        await step('multiple folders and Trash/Spam exclusions preserve folder scope', async () => {
            const all = await advancedCriteria('all', [{ filter: 'SUBJECT', value: 'Scope probe' }], 5);
            assert.deepEqual(all.subjects, ['Scope probe', 'Scope probe', 'Scope probe', 'Scope probe', 'Scope probe']);
            await openDialog();
            await page.locator('#adsearch-popup [name=exclude_trash]').evaluate(element => { element.checked = true; element.dispatchEvent(new Event('change', { bubbles: true })); });
            await page.locator('#adsearch-popup [name=exclude_spam]').evaluate(element => { element.checked = true; element.dispatchEvent(new Event('change', { bubbles: true })); });
            let response = page.waitForResponse(response => response.url().includes('_action=plugin.trigger_search') && response.request().method() === 'POST');
            await page.locator('#adsearch-popup input[name=search]').first().click();
            assert.equal((await response).status(), 200);
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 2 && document.querySelectorAll('#messagelist tr.message').length === 2);
            assert.deepEqual((await rows()).map(row => row.folder.toLowerCase()).sort(), ['archive', 'inbox']);
            await openDialog();
            await page.locator('#adsearch-popup [name=folder]').selectOption('INBOX');
            await page.locator('#adsearch-popup [name=multiple_folders]').evaluate(element => { element.checked = true; element.dispatchEvent(new Event('change', { bubbles: true })); });
            await page.locator('#adsearch-popup [name="folders[]"]').selectOption(['INBOX', 'Archive']);
            const scope = await page.locator('.advanced_search_dialog').evaluate(element => {
                const list = element.querySelector('[name="folders[]"]').getBoundingClientRect();
                const exclusions = element.querySelector('.adv-search-folder-exclusions').getBoundingClientRect();
                return { visible: list.width > 0 && list.height > 0, separate: list.bottom <= exclusions.y, scroll: element.scrollWidth, width: element.getBoundingClientRect().width };
            });
            assert.ok(scope.visible && scope.separate && scope.scroll <= scope.width + 1, 'expanded folder selection should not overlap exclusions or overflow');
            await shot('multifolder-dialog');
            response = page.waitForResponse(response => response.url().includes('_action=plugin.trigger_search') && response.request().method() === 'POST');
            await page.locator('#adsearch-popup input[name=search]').first().click();
            const selected = await response;
            assert.equal(selected.status(), 200);
            assert.deepEqual(new URLSearchParams(selected.request().postData()).getAll('folders[]'), ['INBOX', 'Archive']);
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 2 && document.querySelectorAll('#messagelist tr.message').length === 2);
            report.folders = { all: 5, excluded: 2, selected: ['INBOX', 'Archive'] };
            await openDialog();
            await page.locator('#adsearch-popup input[name=reset]').click();
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();
        });

        await step('nested criteria groups have a readable preview and preserve boolean grouping', async () => {
            await openDialog();
            await page.locator('#adsearch-popup [name=folder]').selectOption('INBOX');
            const root = page.locator('#adsearch-popup tr.adv-search-criteria').first();
            await root.locator('[name=filter]').selectOption('SUBJECT');
            await root.locator('[name=filter-val]').fill('Feature');
            await page.locator('#adsearch-popup [name=add_group]').click();
            const group = page.locator('#adsearch-popup tr.adv-search-group').first();
            await group.locator('[name=group-method]').first().selectOption('and');
            const first = group.locator('tr.adv-search-criteria').first();
            await first.locator('[name=filter]').selectOption('SUBJECT');
            await first.locator('[name=filter-val]').fill('attachment');
            await group.locator('[name=group_add]').first().click();
            const second = group.locator('tr.adv-search-criteria').nth(1);
            await second.locator('[name=filter]').selectOption('SUBJECT');
            await second.locator('[name=filter-val]').fill('plain');
            await second.locator('[name=method]').selectOption('or');
            assert.match(await page.locator('#adsearch-popup .adv-search-preview').innerText(), /Feature.*And.*\(.*attachment.*Or.*plain/i);
            const groupLayout = await page.locator('.advanced_search_dialog').evaluate(element => {
                const box = element.querySelector('.adv-search-group-box').getBoundingClientRect();
                const controls = element.querySelector('.adv-search-group-header').getBoundingClientRect();
                return { contained: controls.left >= box.left && controls.right <= box.right, scroll: element.scrollWidth, width: element.getBoundingClientRect().width };
            });
            assert.ok(groupLayout.contained && groupLayout.scroll <= groupLayout.width + 1, 'group controls should stay inside the dialog');
            await shot('group-dialog');
            const response = page.waitForResponse(response => response.url().includes('_action=plugin.trigger_search') && response.request().method() === 'POST');
            await page.locator('#adsearch-popup input[name=search]').first().click();
            assert.equal((await response).status(), 200);
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 2 && document.querySelectorAll('#messagelist tr.message').length === 2);
            assert.deepEqual((await rows()).map(row => row.subject).sort(), ['Feature attachment', 'Feature plain']);
            report.groups = (await rows()).map(row => row.subject).sort();
            await openDialog();
            await page.locator('#adsearch-popup input[name=reset]').click();
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();
        });

        await step('multifolder search, folder headers and native pagination', async () => {
            await search('all', 'auditmail', 10);
            const first = await rows();
            const state = await env();
            report.search = { env: state, rows: first };
            assert.equal(state.count, 26);
            assert.equal(state.pages, 3);
            assert.equal(state.multifolder, true);
            assert.equal(first.length, 10);
            assert.ok(first.every(row => row.folder));
            assert.ok(first.some(row => row.header));
            assert.ok(state.folders.some(folder => folder.folder === 'Archive'));
            await shot('search');
            await page.locator('a.nextpage').click();
            await page.waitForFunction(() => rcmail.env.current_page === 2 && document.querySelectorAll('#messagelist tr.message').length === 10);
            const second = await rows();
            report.page2 = { env: await env(), rows: second };
            assert.equal(second.length, 10);
            assert.ok(second.every(row => !first.some(previous => previous.uid === row.uid)));
            await shot('page2');
            await page.locator('a.lastpage').click();
            await page.waitForFunction(() => rcmail.env.current_page === 3 && document.querySelectorAll('#messagelist tr.message').length === 6);
            const last = await rows();
            report.page3 = { env: await env(), rows: last };
            assert.equal(last.length, 6);
            assert.ok(last.every(row => !first.concat(second).some(previous => previous.uid === row.uid)));
            await page.locator('a.firstpage').click();
            await page.waitForFunction(() => rcmail.env.current_page === 1 && document.querySelectorAll('#messagelist tr.message').length === 10);
        });

        await step('native subject sorting and sorted pagination', async () => {
            await page.locator('#listmenulink').click();
            await page.locator('#listoptions-sortcol-clone').selectOption('subject');
            await page.locator('#listoptions-sortord-clone').selectOption('ASC');
            await page.locator('.ui-dialog-buttonset button.mainaction').click();
            await page.waitForFunction(() => rcmail.env.sort_col === 'subject' && rcmail.env.sort_order === 'ASC' && document.querySelectorAll('#messagelist tr.message').length === 10 && document.querySelector('#messagelist tr.message td.subject span.subject a span')?.innerText.startsWith('Alpha'));
            const ascending = await rows();
            report.sort = { env: await env(), rows: ascending };
            assert.ok(ascending[0].subject.startsWith('Alpha'));
            await page.locator('#listmenulink').click();
            await page.locator('#listoptions-sortord-clone').selectOption('DESC');
            await page.locator('.ui-dialog-buttonset button.mainaction').click();
            await page.waitForFunction(() => rcmail.env.sort_order === 'DESC' && document.querySelectorAll('#messagelist tr.message').length === 10 && document.querySelector('#messagelist tr.message td.subject span.subject a span')?.innerText.startsWith('Zulu'));
            const descending = await rows();
            report.sortReversed = { env: await env(), rows: descending };
            assert.ok(descending[0].subject.startsWith('Zulu'));
            await page.locator('a.nextpage').click();
            await page.waitForFunction(() => rcmail.env.current_page === 2 && document.querySelectorAll('#messagelist tr.message').length === 10);
            const second = await rows();
            report.sortPage2 = { env: await env(), rows: second };
            assert.ok(second.every(row => !descending.some(previous => previous.uid === row.uid)));
        });

        await step('saved-search persistence and HTML-safe names', async () => {
            await openDialog();
            await page.locator('#adsearch-popup select[name=folder]').selectOption('all');
            await page.locator('#adsearch-popup input[name=filter-val]').fill('auditmail');
            await page.locator('#save_the_search').click();
            await page.locator('.advanced-search-save input').fill(maliciousSaved);
            await page.locator('.saveTheSearch button').filter({ hasText: 'Save' }).click();
            await page.waitForFunction(name => [...document.querySelectorAll('#select_saved_search option')].some(option => option.value === name), maliciousSaved);
            const saved = await page.locator('#select_saved_search option').evaluateAll(elements => elements.map(option => [option.value, option.text]));
            report.saved = { options: saved, xss: await page.evaluate(() => window.auditXss || false), html: await page.locator('#messagestack').innerHTML().catch(() => '') };
            assert.ok(saved.some(([value, text]) => value === maliciousSaved && text === maliciousSaved));
            assert.equal(report.saved.xss, false);
            assert.equal(await page.locator('#messagestack img').count(), 0);
            await page.locator('#select_saved_search').selectOption(maliciousSaved);
            await page.waitForFunction(() => document.querySelector('#adsearch-popup input[name=filter-val]').value === 'auditmail');
            await page.locator('#adsearch-popup input.delete_search').click();
            await page.locator('.ui-dialog-buttonpane').getByRole('button', { name: 'Delete', exact: true }).click();
            await page.waitForFunction(name => ![...document.querySelectorAll('#select_saved_search option')].some(option => option.value === name), maliciousSaved);
        });

        await step('CSRF, method checks, IMAP injection and preference paths', async () => {
            const token = await page.evaluate(() => rcmail.env.request_token);
            const headers = { 'X-Roundcube-Request': token };
            const noToken = await context.request.post(base + '/?_task=mail&_action=plugin.save_search', { form: { search_name: 'csrf-probe' } });
            assert.equal(noToken.status(), 403);
            const getSave = await context.request.get(base + '/?_task=mail&_action=plugin.save_search&search_name=csrf-get', { headers });
            const getDelete = await context.request.get(base + '/?_task=mail&_action=plugin.delete_search&search_name=csrf-get', { headers });
            assert.match(await getSave.text(), /searchnameempty|Search name/);
            assert.match(await getDelete.text(), /searchnameempty|Search name/);
            const invalid = await context.request.post(base + '/?_task=mail&_action=plugin.trigger_search', { headers, form: { 'search[0][filter]': 'SUBJECT', 'search[0][filter-val]': 'x'.repeat(4097) } });
            assert.match(await invalid.text(), /invalidcriteria|Invalid criteria/);
            const badContinuation = await context.request.post(base + '/?_task=mail&_action=plugin.trigger_search_pagination', { headers, form: { _search: 'advanced_search_active_wrong' } });
            assert.match(await badContinuation.text(), /searchexpired|Search expired|search result is not available/);
            const predicate = await context.request.post(base + '/?_task=mail&_action=plugin.trigger_search', { headers, form: { 'search[0][filter]': 'SUBJECT', 'search[0][filter-val]': 'x" OR ALL OR SUBJECT "y', folder: 'INBOX' } });
            const command = await context.request.post(base + '/?_task=mail&_action=plugin.trigger_search', { headers, form: { 'search[0][filter]': 'SUBJECT', 'search[0][filter-val]': 'x"\r\nZ999 UID STORE 1:* +FLAGS (\\Deleted)\r\nZ998 SUBJECT "y', folder: 'INBOX' } });
            const folder = await context.request.post(base + '/?_task=mail&_action=plugin.trigger_search', { headers, form: { 'search[0][filter]': 'SUBJECT', 'search[0][filter-val]': 'auditmail', folder: 'INBOX\r\nZ999 UID STORE 1:* +FLAGS (\\Deleted)' } });
            assert.match(await predicate.text(), /searchnomatch|Search returned no matches/);
            assert.match(await command.text(), /searchnomatch|Search returned no matches/);
            assert.match(await folder.text(), /invalidcriteria|Invalid criteria/);
            assert.ok(inspect(python, imapPort).INBOX.every(message => !message.flags.includes('\\Deleted')));
            const anonymous = await fetch(base + '/?_task=mail&_action=plugin.save_search', { method: 'POST', headers, body: new URLSearchParams({ search_name: 'anonymous-probe' }) });
            const anonymousBody = await anonymous.text();
            assert.ok(!anonymousBody.includes('plugin.saved_search_saved'));
            assert.ok(anonymous.status === 403 || /login|session/i.test(anonymousBody));
            const name = '../../audit-path';
            const save = await context.request.post(base + '/?_task=mail&_action=plugin.save_search', { headers, form: { search_name: name, 'search[0][filter]': 'SUBJECT', 'search[0][filter-val]': 'auditmail', folder: 'INBOX' } });
            const load = await context.request.get(base + '/?_task=mail&_action=plugin.get_saved_search&search_name=' + encodeURIComponent(name), { headers });
            const remove = await context.request.post(base + '/?_task=mail&_action=plugin.delete_search', { headers, form: { search_name: name } });
            const loaded = (await load.text()).replaceAll('\\/', '/');
            assert.match(await save.text(), /plugin.saved_search_saved/);
            assert.match(loaded, /plugin.load_saved_search/);
            assert.ok(loaded.includes(name));
            assert.match(await remove.text(), /plugin.saved_search_deleted/);
            report.security = { csrf: noToken.status(), getMutationsRejected: true, injectionRejected: true, anonymousRejected: true, preferencePath: name };
        });

        await step('folder-name HTML is rendered literally', async () => {
            await search(maliciousFolder, 'folderprobe');
            const result = await page.evaluate(() => ({
                xss: window.auditFolderXss || false,
                headers: [...document.querySelectorAll('.aslabel_mbox')].map(element => [element.innerText, element.innerHTML]),
                images: document.querySelectorAll('#messagelist img').length,
                rows: [...document.querySelectorAll('#messagelist tr.message')].map(element => element.innerText),
            }));
            report.folderSecurity = result;
            assert.equal(result.xss, false);
            assert.equal(result.images, 0);
            assert.ok(result.headers.some(([text, html]) => text.includes(maliciousFolder) && html.includes('&lt;img')));
            assert.equal(result.rows.length, 1);
            await shot('folder-security');
        });

        await step('Drafts compose and SMTP send use native qualified UIDs', async () => {
            await search('all', 'Draft Alpha auditmail');
            const drafts = await rows();
            assert.equal(drafts.length, 1);
            assert.equal(drafts[0].folder, 'Drafts');
            assert.match(String(drafts[0].uid), /^\d+-Drafts$/);
            await page.locator('#messagelist tr.message').dblclick();
            await page.waitForURL('**/*_action=compose*', { timeout: 15000 });
            await page.locator('#compose-subject').waitFor({ timeout: 15000 });
            const compose = await page.evaluate(() => ({ action: rcmail.env.action, draft: rcmail.env.draft_id, subject: document.querySelector('#compose-subject')?.value, to: document.querySelector('#_to')?.value }));
            report.drafts = { rows: drafts, compose };
            assert.equal(compose.subject, 'Draft Alpha auditmail');
            assert.ok(compose.draft && !String(compose.draft).includes('Drafts'));
            await shot('draft');
            await page.locator('#_to + ul.recipient-input li.recipient a.remove').click();
            const recipient = page.locator('#_to + ul.recipient-input li.input input');
            await recipient.fill('recipient@example.test');
            await recipient.press('Enter');
            assert.equal((await page.locator('#_to').inputValue()).trim(), 'recipient@example.test,');
            const subject = 'Live audit Draft Alpha sent';
            await page.locator('#compose-subject').fill(subject);
            await page.locator('#composebody').fill('Disposable live SMTP delivery from the Drafts result.');
            await page.locator('.formbuttons .send').click();
            const message = await smtpMessage(subject);
            assert.ok(message.text.includes('Disposable live SMTP delivery from the Drafts result.'));
            assert.ok(message.text.includes('recipient@example.test'));
            assert.ok(inspect(python, imapPort).Drafts.some(item => item.subject === 'Draft Bravo auditmail'));
            report.drafts.smtp = message.file;
        });

        await step('native move and delete actions persist in IMAP', async () => {
            await page.goto(base + '/?_task=mail&_mbox=INBOX', { waitUntil: 'networkidle' });
            await search('all', 'Action move probe');
            await selectOnlyRow();
            const moveResponse = page.waitForResponse(response => response.url().includes('_action=move') && response.request().method() === 'POST');
            await page.evaluate(() => rcmail.command('move', 'Archive'));
            assert.equal((await moveResponse).status(), 200);
            await page.waitForFunction(() => !rcmail.busy, null, { timeout: 10000 });
            await waitFor(() => {
                const state = inspect(python, imapPort);
                return state.Archive.some(message => message.subject === 'Action move probe') && !state.INBOX.some(message => message.subject === 'Action move probe' && !message.flags.includes('\\Deleted'));
            }, 'Native move did not update IMAP');
            await search('all', 'Action delete probe');
            await selectOnlyRow();
            const deleteButton = await page.locator('#toolbar-menu a.delete:visible').evaluate(element => ({ outer: element.outerHTML, selected: rcmail.message_list.get_selection(), uid: rcmail.env.uid, mailbox: rcmail.env.mailbox, trash: rcmail.env.trash_mailbox, busy: rcmail.busy, command: rcmail.command_enabled('delete') }));
            report.nativeActions = { move: 'Archive', deleteButton };
            const deleteResponse = page.waitForResponse(response => /_action=(move|delete)/.test(response.url()) && response.request().method() === 'POST');
            await page.locator('#toolbar-menu a.delete:visible').click();
            const action = await deleteResponse;
            report.nativeActions.deleteResponse = await action.text();
            await waitFor(() => {
                const state = inspect(python, imapPort);
                return state.Trash.some(message => message.subject === 'Action delete probe') && !state.INBOX.some(message => message.subject === 'Action delete probe' && !message.flags.includes('\\Deleted'));
            }, 'Native delete did not move the message to Trash');
            report.nativeActions = { move: 'Archive', delete: 'Trash' };
        });

        await step('native reply preserves the message and sends through SMTP', async () => {
            await search('all', 'Action reply probe');
            await selectOnlyRow();
            await page.locator('#toolbar-menu a.reply:visible').click();
            await page.waitForURL('**/*_action=compose*', { timeout: 15000 });
            await page.locator('#compose-subject').waitFor({ timeout: 15000 });
            assert.equal(await page.locator('#compose-subject').inputValue(), 'Re: Action reply probe');
            assert.ok((await page.locator('#_to').inputValue()).includes('sender@example.test'));
            assert.ok((await page.locator('#composebody').inputValue()).includes('Action reply probe'));
            await page.locator('#composebody').fill('Disposable native reply from the integration suite.');
            await page.locator('.formbuttons .send').click();
            const message = await smtpMessage('Re: Action reply probe');
            assert.match(message.text, /In-Reply-To: <action-reply@example\.test>/i);
            assert.ok(message.text.includes('Disposable native reply from the integration suite.'));
            report.nativeActions.reply = message.file;
        });

        await step('native mark and copy preserve qualified UIDs and IMAP state', async () => {
            await page.goto(base + '/?_task=mail&_mbox=INBOX', { waitUntil: 'networkidle' });
            await search('all', 'Action reply probe', 2);
            await selectOnlyRow('Action reply probe');
            assert.match(await page.evaluate(() => rcmail.message_list.get_selection()[0]), /^\d+-INBOX$/);
            await page.locator('#markmessagemenulink').click();
            const markResponse = page.waitForResponse(response => response.url().includes('_action=mark') && response.request().method() === 'POST');
            await page.locator('#markmessage-menu a.flag').click();
            assert.equal((await markResponse).status(), 200);
            await waitFor(() => inspect(python, imapPort).INBOX.some(message => message.subject === 'Action reply probe' && message.flags.includes('\\Flagged')), 'Native mark did not set IMAP Flagged');
            await page.locator('#markmessagemenulink').click();
            const unmarkResponse = page.waitForResponse(response => response.url().includes('_action=mark') && response.request().method() === 'POST');
            await page.locator('#markmessage-menu a.unflag').click();
            assert.equal((await unmarkResponse).status(), 200);
            await waitFor(() => inspect(python, imapPort).INBOX.some(message => message.subject === 'Action reply probe' && !message.flags.includes('\\Flagged')), 'Native unmark did not clear IMAP Flagged');
            const copyResponse = page.waitForResponse(response => response.url().includes('_action=copy') && response.request().method() === 'POST');
            await page.evaluate(() => rcmail.command('copy', 'Archive'));
            assert.equal((await copyResponse).status(), 200);
            await waitFor(() => {
                const state = inspect(python, imapPort);
                return state.Archive.some(message => message.subject === 'Action reply probe') && state.INBOX.some(message => message.subject === 'Action reply probe');
            }, 'Native copy did not preserve the source and create the Archive copy');
            report.nativeActions.mark = 'Flagged/cleared';
            report.nativeActions.copy = 'Archive (source preserved)';
        });

        await step('Elastic preferences persist and all images load', async () => {
            await page.goto(base + '/?_task=settings&_action=edit-prefs&_section=advancedsearch', { waitUntil: 'networkidle' });
            const preferences = await page.evaluate(() => ({
                fields: [...document.querySelectorAll('fieldset input, fieldset select')].map(element => [element.id, element.type, element.checked, element.value]),
                images: [...document.querySelectorAll('.avsearchpref img')].map(image => [image.getAttribute('src'), image.complete, image.naturalWidth]),
            }));
            report.preferences = preferences;
            assert.ok(preferences.fields.length >= 3);
            assert.equal(preferences.images.length, 3);
            assert.ok(preferences.images.every(([, complete, width]) => complete && width > 0));
            await shot('preferences');
            await page.locator('label.custom-control-label[for=_show_message_label_header]').click();
            assert.equal(await page.locator('#_show_message_label_header').isChecked(), false);
            await page.locator('.formbuttons .submit').click();
            await page.waitForLoadState('networkidle');
            await page.reload({ waitUntil: 'networkidle' });
            assert.equal(await page.locator('#_show_message_label_header').isChecked(), false);
            await page.locator('label.custom-control-label[for=_show_message_label_header]').click();
            assert.equal(await page.locator('#_show_message_label_header').isChecked(), true);
            await page.locator('.formbuttons .submit').click();
            await page.waitForLoadState('networkidle');
            await page.reload({ waitUntil: 'networkidle' });
            assert.equal(await page.locator('#_show_message_label_header').isChecked(), true);
        });

        await step('Roundcube About shows the installed short Git revision', async () => {
            await page.goto(base + '/?_task=settings&_action=about', { waitUntil: 'networkidle' });
            const row = page.locator('#pluginlist tr').filter({ hasText: 'advanced_search' });
            await row.waitFor({ state: 'visible' });
            report.aboutVersion = {
                name: (await row.locator('td').nth(0).innerText()).trim(),
                version: (await row.locator('td').nth(1).innerText()).trim(),
                source: await row.locator('td').nth(3).locator('a').getAttribute('href'),
            };
            assert.deepEqual(report.aboutVersion, {
                name: 'advanced_search', version: `3.7.2+${fixtureRevision.slice(0, 7)}`,
                source: 'https://github.com/acjohnson/roundcube_advanced_search',
            });
            await shot('about-version');
        });

        await step('mobile Elastic dialog is visible and usable', async () => {
            await page.goto(base + '/?_task=mail', { waitUntil: 'networkidle' });
            await openDialog();
            await page.setViewportSize({ width: 390, height: 844 });
            await page.waitForFunction(() => {
                const element = document.querySelector('.advanced_search_dialog');
                return element && element.getBoundingClientRect().width <= 390 && element.querySelector('.ui-dialog-content').getBoundingClientRect().height > 400;
            });
            const mobile = await page.locator('.advanced_search_dialog').evaluate(element => {
                const content = element.querySelector('.ui-dialog-content');
                const close = element.querySelector('.ui-dialog-titlebar-close');
                const input = element.querySelector('input[name=filter-val]');
                const rect = element.getBoundingClientRect();
                const field = input.getBoundingClientRect();
                const filter = element.querySelector('select[name=filter]').getBoundingClientRect();
                const not = element.querySelector('[name=not]').getBoundingClientRect();
                const exclude = element.querySelector('[name=filter-exclude]').getBoundingClientRect();
                const add = element.querySelector('button[name=add]').getBoundingClientRect();
                const search = element.querySelector('input[name=search]').getBoundingClientRect();
                const save = element.querySelector('#save_the_search').getBoundingClientRect();
                const where = element.querySelector('.adv-search-where').getBoundingClientRect();
                const folder = element.querySelector('.adv-search-folder').getBoundingClientRect();
                const saved = [...element.querySelectorAll('.saved-search-actions button')].map(button => button.getBoundingClientRect().y);
                return { x: rect.x, y: rect.y, width: rect.width, scrollWidth: element.scrollWidth, viewport: innerWidth,
                    contentHeight: content.getBoundingClientRect().height, fieldVisible: field.width > 0 && field.height > 0 && field.bottom <= innerHeight,
                    fieldHit: document.elementFromPoint(field.x + 10, field.y + 10) === input,
                    closeVisible: getComputedStyle(close).display !== 'none', searchCount: element.querySelectorAll('input[name=search]').length,
                    topAction: !!element.querySelector('.adv-search-top-action'), stacked: field.y >= filter.bottom && Math.abs(field.x - filter.x) <= 2,
                    whereSeparate: where.y >= folder.bottom, optionsAligned: Math.abs(not.y - exclude.y) <= 2 && exclude.right <= add.x,
                    actionsAligned: Math.abs(search.y - save.y) <= 2, savedRows: saved };
            });
            report.mobile = mobile;
            assert.equal(mobile.x, 0);
            assert.equal(mobile.y, 0);
            assert.ok(mobile.width <= 390 && mobile.scrollWidth <= mobile.width + 1);
            assert.ok(mobile.contentHeight > 400 && mobile.fieldVisible && mobile.fieldHit && mobile.closeVisible);
            assert.equal(mobile.searchCount, 1);
            assert.equal(mobile.topAction, false);
            assert.ok(mobile.stacked && mobile.whereSeparate && mobile.optionsAligned && mobile.actionsAligned, 'mobile should stack fields and keep related controls aligned');
            assert.ok(Math.abs(mobile.savedRows[0] - mobile.savedRows[1]) <= 2 && Math.abs(mobile.savedRows[2] - mobile.savedRows[3]) <= 2 && mobile.savedRows[2] > mobile.savedRows[0], 'saved actions should use two mobile rows');
            await shot('mobile');
            await page.locator('.advanced_search_dialog .ui-dialog-titlebar-close').click();
            assert.equal(await page.locator('#adsearch-popup').isVisible(), false);
        });

        await step('large sparse snapshots stay exact across native, chained and multifolder pagination', async () => {
            await page.setViewportSize({ width: 1440, height: 950 });
            const seeded = bulk(python, imapPort, 'bulk-seed');
            assert.equal(seeded.count, 1100);
            const initial = bulk(python, imapPort, 'bulk-inspect');
            assert.equal(initial.Bulk.length, 1100);
            assert.ok(initial.Bulk.join(',').length > 4000, 'fixture must exceed the bounded UID query');
            await page.goto(base + '/?_task=mail&_mbox=Bulk', { waitUntil: 'networkidle' });
            await page.evaluate(() => rcmail.set_searchmods({ subject: 1 }));
            const nativeResponse = page.waitForResponse(response => {
                const url = new URL(response.url());
                return url.searchParams.get('_action') === 'search' && url.searchParams.get('_q') === 'bulkparent';
            });
            await page.locator('#mailsearchform').fill('bulkparent');
            await page.locator('#mailsearchform').press('Enter');
            assert.equal((await nativeResponse).status(), 200);
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 1100 && document.querySelectorAll('#messagelist tr.message').length === 10, null, { timeout: 60000 });
            const nativeToken = (await env()).search;
            const late = bulk(python, imapPort, 'bulk-append', 'late');
            assert.equal(late.uids.length, 1);

            async function within(value, count, rowsCount = Math.min(count, 10)) {
                await page.locator('.advanced-search-within').first().click();
                await page.locator('#adsearch-popup').waitFor({ state: 'visible' });
                await page.locator('#adsearch-popup select[name=filter]').first().selectOption('SUBJECT');
                await page.locator('#adsearch-popup input[name=filter-val]').first().fill(value);
                const response = page.waitForResponse(response => response.url().includes('_action=plugin.trigger_search') && response.request().method() === 'POST', { timeout: 60000 });
                await page.locator('#adsearch-popup input[name=search]').first().click();
                const result = await response;
                assert.equal(result.status(), 200);
                const payload = new URLSearchParams(result.request().postData());
                assert.equal(payload.get('within_results'), 'true');
                await page.waitForFunction(({ count, rows }) => !rcmail.busy && !rcmail.env.advanced_search_incomplete && rcmail.env.messagecount === count && document.querySelectorAll('#messagelist tr.message').length === rows, { count, rows: rowsCount }, { timeout: 60000 });
                return { token: (await env()).search, payload };
            }

            const broad = await within('bulkparent', 1100);
            assert.equal(broad.payload.get('_search'), nativeToken);
            assert.ok(!(await rows()).some(row => row.subject === 'Bulkparent late'));
            await openDialog();
            await page.locator('#save_the_search').click();
            await page.locator('.advanced-search-save input').fill('Bulk refinement');
            await page.locator('.saveTheSearch .ui-dialog-buttonpane button').first().click();
            await page.waitForFunction(() => [...document.querySelectorAll('#select_saved_search option')].some(option => option.value === 'Bulk refinement'));
            const chained = await within('0001', 1);
            assert.equal(chained.payload.get('_search'), broad.token);
            assert.deepEqual((await rows()).map(row => row.subject), ['Bulkparent 0001']);

            await openDialog();
            await page.locator('#adsearch-popup input[name=reset]').click();
            await page.locator('#select_saved_search').selectOption('Bulk refinement');
            await page.waitForFunction(() => document.querySelector('#adsearch-popup input[name=filter-val]').value === 'bulkparent');
            const savedResponse = page.waitForResponse(response => response.url().includes('_action=plugin.run_saved_search') && response.request().method() === 'POST', { timeout: 60000 });
            await page.locator('.saved-search-run').click();
            assert.equal((await savedResponse).status(), 200);
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 1101 && document.querySelectorAll('#messagelist tr.message').length === 10, null, { timeout: 60000 });

            await openDialog();
            await page.locator('#adsearch-popup input[name=reset]').click();
            await page.locator('#adsearch-popup [name=folder]').selectOption('Bulk');
            await page.locator('#adsearch-popup [name=multiple_folders]').evaluate(element => { element.checked = true; element.dispatchEvent(new Event('change', { bubbles: true })); });
            await page.locator('#adsearch-popup [name="folders[]"]').selectOption(['Bulk', 'Bulk Archive']);
            await page.locator('#adsearch-popup select[name=filter]').first().selectOption('SUBJECT');
            await page.locator('#adsearch-popup input[name=filter-val]').first().fill('bulkparent');
            const multiResponse = page.waitForResponse(response => response.url().includes('_action=plugin.trigger_search') && response.request().method() === 'POST', { timeout: 60000 });
            await page.locator('#adsearch-popup input[name=search]').first().click();
            assert.equal((await multiResponse).status(), 200);
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 1102 && rcmail.env.multifolder_listing && document.querySelectorAll('#messagelist tr.message').length === 10, null, { timeout: 60000 });
            await page.locator('#listmenulink').click();
            await page.locator('#listoptions-sortcol-clone').selectOption('subject');
            await page.locator('#listoptions-sortord-clone').selectOption('ASC');
            await page.locator('.ui-dialog-buttonset button.mainaction').click();
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.sort_col === 'subject' && rcmail.env.sort_order === 'ASC' && document.querySelectorAll('#messagelist tr.message').length === 10, null, { timeout: 60000 });
            const multiToken = (await env()).search;
            const second = bulk(python, imapPort, 'bulk-append', 'second');
            assert.equal(second.uids.length, 1);
            const multiRefined = await within('bulkparent', 1102);
            assert.equal(multiRefined.payload.get('_search'), multiToken);
            const refresh = page.waitForResponse(response => new URL(response.url()).searchParams.get('_action') === 'list' && new URL(response.url()).searchParams.get('_refresh') === '1', { timeout: 60000 });
            await page.evaluate(() => rcmail.list_mailbox(rcmail.env.mailbox, 1, null, { _search: rcmail.env.search_request, _refresh: 1 }, true));
            assert.equal((await refresh).status(), 200);
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.messagecount === 1102 && document.querySelectorAll('#messagelist tr.message').length === 10, null, { timeout: 60000 });
            await page.locator('a.lastpage').click();
            await page.waitForFunction(() => !rcmail.busy && rcmail.env.current_page === 111 && document.querySelectorAll('#messagelist tr.message').length === 2, null, { timeout: 60000 });
            assert.deepEqual((await rows()).map(row => row.subject), ['Bulkparent archive', 'Bulkparent late']);
            assert.ok(!(await rows()).some(row => row.subject === 'Bulkparent second'));
            const log = path.join(runtime, 'run', 'roundcube', 'logs', 'imap.log');
            const commands = await waitFor(() => {
                if (!fs.existsSync(log)) return false;
                const lines = fs.readFileSync(log, 'utf8').split('\n').filter(line => /C: A\d+ (?:UID )?(?:SEARCH|SORT) .*bulkparent.*bulkparent/i.test(line));
                return lines.length && lines;
            }, 'IMAP did not log bounded large refinements');
            assert.ok(commands.some(line => !/\bUID [0-9,:]+/i.test(line)), 'oversized folder must not send a UID list');
            report.large = { native: 1100, nativeToken, broad: 1100, chained: 1, saved: 1101, multifolder: 1102, lastPage: 111, late: late.uids[0], second: second.uids[0], compressedLength: initial.Bulk.join(',').length, imap: commands.slice(-6) };
        });

        assert.deepEqual(report.consoleErrors, [], 'browser console errors');
        assert.deepEqual(report.httpErrors, [], 'browser HTTP errors');
        return report;
    } catch (error) {
        report.error = String(error.stack || error);
        report.diagnostics = { url: page.url(), title: await page.title().catch(() => ''), body: (await page.locator('body').innerText({ timeout: 3000 }).catch(() => '')).slice(0, 1500) };
        try { report.imap = inspect(python, imapPort); } catch (_) {}
        await shot('failure').catch(screenshot => { report.diagnostics.screenshot = String(screenshot); });
        throw error;
    } finally {
        fs.writeFileSync(path.join(artifacts, 'report.json'), JSON.stringify(report, null, 2));
        await context.close();
        await browser.close();
    }
}
