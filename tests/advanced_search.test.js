'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const { JSDOM } = require('jsdom');

const root = path.resolve(__dirname, '..');
const pluginSource = fs.readFileSync(path.join(root, 'advanced_search.js'), 'utf8');
const jqueryUiSource = fs.readFileSync(require.resolve('jquery-ui-dist/jquery-ui.js'), 'utf8');

const fields = (removable = false) => '<div class="adv-search-field-layout"><div class="adv-search-field-main"><select name="filter"><option value="QUICK_SEARCH">Quick search fields</option><option value="SUBJECT">Subject</option><option value="SUBJECT_OR_FROM">Subject or From</option><option value="SEEN">Read</option><option value="HEADER FROM">From</option><option value="LARGER">Larger</option><option value="SINCE">Since</option><option value="DATE_RANGE">Date range (received)</option><option value="SENT_DATE_RANGE">Date range (sent)</option><option value="HAS_ATTACHMENT">Has attachment</option><option value="NO_ATTACHMENT">No attachment</option></select>'
    + '<input name="filter-val" type="text">'
    + '<div class="adv-search-date-options" style="display:none"><select name="date-preset"><option value="">Custom dates</option><option value="today">Today</option><option value="last7">Last 7 days</option><option value="last30">Last 30 days</option><option value="older1year">Older than 1 year</option></select><input name="date-to" type="text" style="display:none"></div></div>'
    + '<div class="adv-search-field-tools"><div class="adv-search-field-options"><label><input type="checkbox" name="not">Not</label><label><input type="checkbox" name="filter-exclude">Exclude</label></div>'
    + '<div class="adv-search-field-actions"><button type="button" name="add">Add</button>' + (removable ? '<button type="button" name="delete">Delete</button>' : '') + '</div></div></div>';
const row = '<tr class="adv-search-criteria"><td class="adv-search-and-or"><select name="method"><option value="and">And</option><option value="or">Or</option></select></td><td class="adv-search-fields">' + fields(true) + '</td></tr>';
const group = '<tr class="adv-search-group"><td class="adv-search-and-or"><select name="group-method"><option value="and">And</option><option value="or">Or</option></select></td><td class="adv-search-group-content"><div class="adv-search-group-box"><div class="adv-search-group-header"><div class="adv-search-group-options"><span class="adv-search-group-title">Group</span><input type="checkbox" name="group-not"><input type="checkbox" name="group-exclude"></div><div class="adv-search-group-actions"><button name="group_add" type="button">Add</button><button name="group_add_group" type="button">Add group</button><button name="group_delete" type="button">Remove group</button></div></div><table class="adv-search-group-table"><tbody>' + row + '</tbody></table></div></td></tr>';
const html = '<div id="adsearch-popup"><form><table class="adv-search-table"><colgroup><col class="adv-search-operator-column"><col></colgroup><tbody>'
    + '<tr class="adv-search-folder"><td colspan="2" class="adv-search-folder-options"><div class="adv-search-folder-layout"><div class="adv-search-folder-main"><div class="adv-search-folder-primary"><label for="advanced-search-folder">In:</label><select name="folder" id="advanced-search-folder"><option value="INBOX">Inbox</option><option value="Archive">Archive</option><option value="Sent">Sent</option><option value="Trash">Trash</option><option value="Junk">Junk</option><option value="all">All</option></select></div><div class="adv-search-folder-switches"><label class="sub-folders"><input type="checkbox" name="subfolder">Subfolders</label><label><input type="checkbox" name="multiple_folders">Multiple folders</label></div></div><div class="adv-search-folder-list" style="display:none"><select name="folders[]" multiple><option value="INBOX">Inbox</option><option value="Archive">Archive</option><option value="Sent">Sent</option><option value="Trash">Trash</option><option value="Junk">Junk</option></select></div><div class="adv-search-folder-exclusions"><label class="adv-search-exclude-trash"><input type="checkbox" name="exclude_trash">Exclude Trash</label><label class="adv-search-exclude-spam"><input type="checkbox" name="exclude_spam">Exclude Spam</label></div></div></td></tr>'
    + '<tr class="adv-search-criteria-heading"><td colspan="2"><span class="adv-search-where">Where</span></td></tr>'
    + '<tr class="adv-search-criteria"><td class="adv-search-and-or"></td><td class="adv-search-fields">' + fields() + '</td></tr>'
    + '<tr class="adv-search-actions"><td class="adv-search-bottom-action"><input type="submit" name="search" value="Search"></td><td class="adv-search-secondary-actions"><div class="adv-search-action-buttons"><input type="button" id="save_the_search" value="Save"><input type="reset" value="Reset"><input type="button" name="delete" class="delete_search" value="Delete" style="display:none"><button name="add_group" type="button">Add group</button><button name="search_within" type="button" style="display:none">Search within results</button><button name="new_search" type="button" style="display:none">New search</button></div></td></tr>'
    + '</tbody></table><p class="adv-search-refinement" style="display:none">Searching within the current results.</p><p class="adv-search-native-fields" aria-live="polite">Quick search fields:</p><p class="adv-search-preview"><strong>Criteria preview: </strong><span>No active criteria.</span></p></form></div>';

function setup() {
    const dom = new JSDOM('<!doctype html><html><body><div id="message"></div></body></html>', {
        url: 'https://example.test/?_task=mail',
        runScripts: 'outside-only',
        pretendToBeVisual: true,
    });
    const { window } = dom;
    const $ = require('jquery')(window);
    window.$ = window.jQuery = $;
    window.eval(jqueryUiSource);

    class Webmail {
        constructor() {
            this.env = {
                mailbox: 'INBOX', search_request: '', current_page: 1, pagecount: 3,
                messagecount: 2, messages: {}, advanced_search_flags: [],
                advanced_search_folders: [], layout: 'widescreen',
                listcols_widescreen: ['threads', 'subject', 'fromto', 'date', 'size', 'flag', 'attachment'],
                widescreen_list_template: [{ className: 'subject', cells: ['fromto', 'date', 'size', 'status', 'subject'] }],
                coltypes: { folder: { hidden: true } },
            };
            this.gui_objects = {};
            this.listeners = {};
            this.calls = [];
            this.message_list = null;
            this.lock = 0;
        }

        addEventListener(name, callback) {
            (this.listeners[name] || (this.listeners[name] = [])).push(callback);
        }

        triggerEvent(name, data) {
            let result;
            (this.listeners[name] || []).forEach(callback => {
                const value = callback(data);
                if (value !== undefined) { result = value; }
            });
            return result;
        }

        gettext(label) { return label; }
        get_label(label) { return label; }
        set_busy(active, message, id) {
            this.calls.push(['busy', active, message, id]);
            return active ? 'lock-' + (++this.lock) : id;
        }
        enable_command() { this.calls.push(['command', ...arguments]); }
        register_command() {}
        display_message(message, type) { this.calls.push(['message', message, type]); }
        clear_message_list() { this.env.messages = {}; if (this.message_list) { this.message_list.clear(true); } }
        list_mailbox() { this.calls.push(['list', ...arguments]); }
        is_multifolder_listing() { return this.env.multifolder_listing; }
        set_message_coltypes() { this.calls.push(['coltypes', ...arguments]); }
        http_request(action, data, lock) {
            this.calls.push(['request', action, data, lock]);
            const request = {
                fail(callback) { request.failCallback = callback; return request; },
                always(callback) { request.alwaysCallback = callback; return request; },
                abort() { request.aborted = true; if (request.failCallback) { request.failCallback(); } },
            };
            this.lastRequest = request;
            return request;
        }
        http_post(action, data, lock) { return this.http_request(action, data, lock); }
    }

    const rcmail = new Webmail();
    window.rcmail = rcmail;
    window.rcube_webmail = Webmail;
    window.eval(pluginSource);

    return { dom, window, $, rcmail };
}

function openSearch(ctx, names = []) {
    ctx.rcmail.triggerEvent('plugin.show', {
        title: 'Advanced Search', html, row, group, saved_searches: names,
        date_criteria: ['SINCE', 'DATE_RANGE', 'SENT_DATE_RANGE'], flag_criteria: ['SEEN', 'HAS_ATTACHMENT', 'NO_ATTACHMENT'], email_criteria: ['HEADER FROM'], size_criteria: ['LARGER'],
        range_criteria: ['DATE_RANGE', 'SENT_DATE_RANGE'], date_presets: ['today', 'last7', 'last30', 'older1year'],
    });
}

function messageList(ctx) {
    const $ = ctx.$;
    const table = $('<table class="listing messagelist"><tbody></tbody></table>').appendTo(ctx.window.document.body);
    const tbody = table.find('tbody')[0];
    const list = {
        list: table[0], tbody, rows: {}, rowcount: 0, selection: [],
        get_row_uid(row) { return row.uid; },
        get_next_row(uid) {
            let row = this.rows[uid].obj.nextSibling;
            while (row && (row.nodeType !== 1 || row.style.display === 'none')) { row = row.nextSibling; }
            return row;
        },
        get_prev_row(uid) {
            let row = this.rows[uid].obj.previousSibling;
            while (row && (row.nodeType !== 1 || row.style.display === 'none')) { row = row.previousSibling; }
            return row;
        },
        get_first_row() { return Object.keys(this.rows)[0]; },
        get_last_row() { return Object.keys(this.rows).at(-1); },
        insert_checkbox(row) { this.checkboxCalls = (this.checkboxCalls || 0) + 1; },
        hide_column() {}, focus() {}, triggerEvent() {}, clear() { $(this.tbody).empty(); this.rows = {}; this.rowcount = 0; },
    };
    function add(uid, folder, hidden = false) {
        const row = $('<tr class="message"><td>Subject</td><td>From</td></tr>')[0];
        row.uid = uid;
        if (hidden) { row.style.display = 'none'; }
        tbody.appendChild(row);
        list.rows[uid] = { obj: row };
        list.rowcount++;
        ctx.rcmail.env.messages[uid] = { mbox: folder };
    }
    add('1-INBOX', 'INBOX');
    add('2-Archive', 'Archive', true);
    add('3-Archive', 'Archive');
    ctx.rcmail.message_list = list;
    return { list, table, tbody };
}

function delay(ms) { return new Promise(resolve => setTimeout(resolve, ms)); }

function calls(ctx, type) { return ctx.rcmail.calls.filter(call => call[0] === type); }

function close(ctx) { ctx.window.close(); }

test('dialog fields, validation and saved search loading work with jQuery UI', () => {
    const ctx = setup();
    const { $, rcmail } = ctx;
    openSearch(ctx, ['Old']);
    assert.equal($('#adsearch-popup').length, 1);
    assert.equal($('#select_saved_search option').length, 2);

    $('#adsearch-popup [name=folder]').val('all').trigger('change');
    assert.equal($('#adsearch-popup .sub-folders').css('display'), 'none');
    $('#adsearch-popup [name=folder]').val('INBOX').trigger('change');
    assert.notEqual($('#adsearch-popup .sub-folders').css('display'), 'none');

    $('#adsearch-popup button[name=add]').first().trigger('click');
    assert.equal($('#adsearch-popup tr.adv-search-criteria').length, 2);
    $('#adsearch-popup tr.adv-search-criteria').last().find('[name=filter]').val('SEEN').trigger('change');
    assert.equal($('#adsearch-popup tr.adv-search-criteria').last().find('[name=filter-val]').prop('disabled'), true);
    $('#adsearch-popup tr.adv-search-criteria').last().find('[name=filter]').val('LARGER').trigger('change');
    assert.equal($('#adsearch-popup tr.adv-search-criteria').last().find('[name=filter-val]').attr('placeholder'), 'size_hint');

    $('#adsearch-popup form').trigger('submit');
    assert.equal(calls(ctx, 'request').length, 0);
    assert.equal(calls(ctx, 'message').at(-1)[1], 'emptysearch');

    $('#adsearch-popup tr.adv-search-criteria').first().find('[name=filter-val]').val('hello');
    $('#adsearch-popup form').trigger('submit');
    const request = calls(ctx, 'request').at(-1);
    assert.equal(request[1], 'plugin.trigger_search');
    assert.equal(request[2].search[0]['filter-val'], 'hello');
    assert.equal(request[2].search[1].filter, 'LARGER');
    assert.equal(request[2].folder, 'INBOX');
    assert.equal(request[2].sub_folders, false);
    assert.equal(request[3], 'lock-1');
    rcmail.triggerEvent('plugin.search_complete', false);

    rcmail.triggerEvent('plugin.saved_search_saved', '<img src=x>');
    assert.equal($('#select_saved_search option').filter(function () { return $(this).val() === '<img src=x>'; }).length, 1);
    assert.equal($('#select_saved_search img').length, 0);
    rcmail.triggerEvent('plugin.saved_search_saved', '<img src=x>');
    assert.equal($('#select_saved_search option').filter(function () { return $(this).val() === '<img src=x>'; }).length, 1);

    rcmail.triggerEvent('plugin.load_saved_search', {
        folder: 'Archive', sub_folders: 'true', search: [
            { filter: 'SEEN', 'filter-val': '', not: 'true', excluded: 'false' },
            { filter: 'SUBJECT', 'filter-val': 'saved', method: 'or', not: 'false', excluded: 'false' },
        ],
    });
    assert.equal($('#adsearch-popup [name=folder]').val(), 'Archive');
    assert.equal($('#adsearch-popup [name=subfolder]').prop('checked'), true);
    assert.equal($('#adsearch-popup tr.adv-search-criteria').length, 2);
    assert.equal($('#adsearch-popup tr.adv-search-criteria').last().find('[name=filter-val]').val(), 'saved');
    assert.equal($('#adsearch-popup tr.adv-search-criteria').last().find('[name=method]').val(), 'or');
    assert.equal($('#adsearch-popup input.delete_search').css('display') !== 'none', true);
    close(ctx);
});

test('subject and native-equivalent fields submit unmodified multiword and quoted values', () => {
    const ctx = setup();
    const { $, rcmail } = ctx;
    openSearch(ctx);
    const field = $('#adsearch-popup tr.adv-search-criteria').first();
    field.find('[name=filter]').val('SUBJECT').trigger('change');
    field.find('[name=filter-val]').val('ebay order');
    $('#adsearch-popup form').trigger('submit');
    assert.deepEqual({ ...calls(ctx, 'request').at(-1)[2].search[0] }, { filter: 'SUBJECT', 'filter-val': 'ebay order', not: false, excluded: false });
    rcmail.triggerEvent('plugin.search_complete', false);
    field.find('[name=filter]').val('SUBJECT_OR_FROM').trigger('change');
    field.find('[name=filter-val]').val('"ebay order"');
    assert.equal(field.find('[name=filter-val]').prop('disabled'), false);
    $('#adsearch-popup form').trigger('submit');
    assert.deepEqual({ ...calls(ctx, 'request').at(-1)[2].search[0] }, { filter: 'SUBJECT_OR_FROM', 'filter-val': '"ebay order"', not: false, excluded: false });
    close(ctx);
});

test('native quick fields are the default and follow live folder options without broadening Subject', () => {
    const ctx = setup();
    const { $, rcmail } = ctx;
    rcmail.env.search_mods = { '*': { subject: 1, from: 1 }, Archive: { body: 1 } };
    openSearch(ctx);
    const first = $('#adsearch-popup tr.adv-search-criteria').first();
    assert.equal(first.find('[name=filter]').val(), 'QUICK_SEARCH');
    assert.equal($('#adsearch-popup .adv-search-native-fields').text(), 'Quick search fields: Subject, From');
    first.find('[name=filter-val]').val('ebay order');
    $('#adsearch-popup form').trigger('submit');
    let request = calls(ctx, 'request').at(-1)[2];
    assert.equal(request.search[0].filter, 'QUICK_SEARCH');
    assert.equal(request.quick_headers, 'subject,from');
    rcmail.triggerEvent('plugin.search_complete', false);

    rcmail.env.search_mods.INBOX = { subject: 1 };
    $('#adsearch-popup [name=folder]').val('Archive').trigger('change');
    assert.equal($('#adsearch-popup .adv-search-native-fields').text(), 'Quick search fields: Body');
    $('#adsearch-popup form').trigger('submit');
    request = calls(ctx, 'request').at(-1)[2];
    assert.equal(request.quick_headers, 'body');
    rcmail.triggerEvent('plugin.search_complete', false);

    $('#adsearch-popup [name=folder]').val('all').trigger('change');
    assert.equal($('#adsearch-popup .adv-search-native-fields').text(), 'Quick search fields: Subject');
    $('#adsearch-popup form').trigger('submit');
    request = calls(ctx, 'request').at(-1)[2];
    assert.equal(request.quick_headers, 'subject');
    rcmail.triggerEvent('plugin.search_complete', false);

    first.find('[name=filter]').val('SUBJECT').trigger('change');
    first.find('[name=filter-val]').val('ebay');
    first.find('button[name=add]').trigger('click');
    const second = $('#adsearch-popup tr.adv-search-criteria').last();
    assert.equal(second.find('[name=filter]').val(), 'SUBJECT');
    second.find('[name=filter-val]').val('order');
    $('#adsearch-popup form').trigger('submit');
    request = calls(ctx, 'request').at(-1)[2];
    assert.deepEqual(Array.from(request.search, part => part.filter), ['SUBJECT', 'SUBJECT']);
    assert.equal(request.quick_headers, 'subject');
    close(ctx);
});

test('search within results resets criteria, retains the active token and starts a fresh search explicitly', () => {
    const ctx = setup();
    const { $, rcmail } = ctx;
    rcmail.env.search_request = 'native-result';
    rcmail.env.messagecount = 3;
    openSearch(ctx);
    let $form = $('#adsearch-popup form');
    $form.find('[name=filter-val]').first().val('previous');
    assert.notEqual($form.find('[name=search_within]').css('display'), 'none');
    $form.find('[name=search_within]').trigger('click');
    $form = $('#adsearch-popup form');
    assert.equal($form.find('[name=filter-val]').first().val(), '');
    assert.equal($form.find('[name=folder]').prop('disabled'), true);
    assert.notEqual($form.find('.adv-search-refinement').css('display'), 'none');
    $form.find('[name=filter-val]').first().val('narrow');
    $form.trigger('submit');
    let request = calls(ctx, 'request').at(-1)[2];
    assert.equal(request.within_results, true);
    assert.equal(request._search, 'native-result');
    assert.equal(request.search[0]['filter-val'], 'narrow');
    rcmail.env.search_request = 'advanced_search_active_11111111111111111111111111111111';
    rcmail.triggerEvent('plugin.search_complete', true);
    $form.find('[name=new_search]').trigger('click');
    $form = $('#adsearch-popup form');
    assert.equal($form.find('[name=folder]').prop('disabled'), false);
    $form.find('[name=filter-val]').first().val('fresh');
    $form.trigger('submit');
    request = calls(ctx, 'request').at(-1)[2];
    assert.equal(request.within_results, undefined);
    assert.equal(request._search, undefined);
    close(ctx);
});

test('loaded saved refinements keep their parent when edited and can explicitly start fresh', () => {
    const ctx = setup();
    const { $, rcmail } = ctx;
    openSearch(ctx, ['Refined']);
    rcmail.triggerEvent('plugin.load_saved_search', { search_name: 'Refined', folder: 'Archive', base_query: 'HEADER SUBJECT original', search: [{ filter: 'SUBJECT', 'filter-val': 'confirmation' }] });
    let $form = $('#adsearch-popup form');
    assert.equal($form.find('[name=folder]').prop('disabled'), true);
    assert.equal($form.find('.adv-search-where').text(), 'Where: Current results');
    assert.equal($form.find('.adv-search-refinement').text(), 'Includes the previous search.');
    $form.find('[name=filter-val]').first().val('updated');
    $form.trigger('submit');
    assert.equal(calls(ctx, 'request').at(-1)[2].saved_name, 'Refined');
    assert.equal(calls(ctx, 'request').at(-1)[2].within_results, undefined);
    rcmail.triggerEvent('plugin.search_complete', false);
    $form.find('[name=new_search]').trigger('click');
    $form = $('#adsearch-popup form');
    assert.equal($form.find('[name=folder]').prop('disabled'), false);
    assert.equal($form.find('.adv-search-where').text(), 'Where');
    $form.find('[name=filter-val]').first().val('fresh');
    $form.trigger('submit');
    assert.equal(calls(ctx, 'request').at(-1)[2].saved_name, undefined);
    close(ctx);
});

test('multiple folders, exclusions and per-folder quick fields serialize without changing the single default', () => {
    const ctx = setup();
    const { $, rcmail } = ctx;
    rcmail.env.search_mods = { '*': { subject: 1, from: 1 }, Sent: { subject: 1, to: 1 } };
    openSearch(ctx);
    const $form = $('#adsearch-popup form');
    $form.find('[name=multiple_folders]').prop('checked', true).trigger('change');
    $form.find('[name="folders[]"]').val(['INBOX', 'Sent']).trigger('change');
    $form.find('[name=exclude_trash]').prop('checked', true);
    $form.find('[name=exclude_spam]').prop('checked', true);
    assert.equal($form.find('[name=folder]').prop('disabled'), true);
    assert.match($form.find('.adv-search-native-fields').text(), /INBOX: Subject, From; Sent: Subject, To/);
    $form.find('[name=filter-val]').first().val('mail');
    $form.trigger('submit');
    const request = calls(ctx, 'request').at(-1)[2];
    assert.deepEqual(Array.from(request.folders), ['INBOX', 'Sent']);
    assert.equal(request.exclude_trash, true);
    assert.equal(request.exclude_spam, true);
    assert.deepEqual(JSON.parse(request.folder_headers), { INBOX: ['subject', 'from'], Sent: ['subject', 'to'] });
    rcmail.triggerEvent('plugin.search_complete', false);
    $form.find('[name="folders[]"]').val(['Sent']).trigger('change');
    assert.equal($form.find('[name=folder]').val(), 'Sent');
    $form.find('[name=multiple_folders]').prop('checked', false).trigger('change');
    $form.find('[name=folder]').val('all').trigger('change');
    assert.equal($form.find('[name=multiple_folders]').prop('disabled'), true);
    assert.equal($form.find('[name="folders[]"]').css('display'), 'none');
    close(ctx);
});

test('date presets stay rolling, ranges serialize boundaries and attachment flags need no value', () => {
    const ctx = setup();
    const { $, rcmail } = ctx;
    openSearch(ctx);
    const $row = $('#adsearch-popup tr.adv-search-criteria').first();
    $row.find('[name=filter]').val('DATE_RANGE').trigger('change');
    $row.find('[name=date-preset]').val('last30').trigger('change');
    assert.equal($row.find('[name=filter-val]').val(), 'last30');
    assert.equal($row.find('[name=filter-val]').css('display'), 'none');
    assert.match($('#adsearch-popup .adv-search-preview span').text(), /Last 30 days|last30/);
    $('#adsearch-popup form').trigger('submit');
    assert.equal(calls(ctx, 'request').at(-1)[2].search[0]['filter-val'], 'last30');
    rcmail.triggerEvent('plugin.search_complete', false);
    $row.find('[name=date-preset]').val('').trigger('change');
    $row.find('[name=filter-val]').val('2026-01-01');
    $row.find('[name=date-to]').val('2026-01-31');
    $('#adsearch-popup form').trigger('submit');
    assert.equal(calls(ctx, 'request').at(-1)[2].search[0]['filter-val'], '2026-01-01..2026-01-31');
    rcmail.triggerEvent('plugin.search_complete', false);
    $row.find('[name=filter]').val('HAS_ATTACHMENT').trigger('change');
    assert.equal($row.find('[name=filter-val]').prop('disabled'), true);
    $('#adsearch-popup form').trigger('submit');
    assert.equal(calls(ctx, 'request').at(-1)[2].search[0].filter, 'HAS_ATTACHMENT');
    close(ctx);
});

test('saved fixed date ranges restore both boundaries and a single date remains one day', () => {
    const ctx = setup();
    const { $, rcmail } = ctx;
    openSearch(ctx);
    rcmail.triggerEvent('plugin.load_saved_search', { folder: 'INBOX', search: [{ filter: 'DATE_RANGE', 'filter-val': '2026-01-01..2026-01-31' }] });
    let $row = $('#adsearch-popup tr.adv-search-criteria').first();
    assert.equal($row.find('[name=filter-val]').val(), '2026-01-01');
    assert.equal($row.find('[name=date-to]').val(), '2026-01-31');
    $('#adsearch-popup form').trigger('submit');
    assert.equal(calls(ctx, 'request').at(-1)[2].search[0]['filter-val'], '2026-01-01..2026-01-31');
    rcmail.triggerEvent('plugin.search_complete', false);
    rcmail.triggerEvent('plugin.load_saved_search', { folder: 'INBOX', search: [{ filter: 'DATE_RANGE', 'filter-val': '2026-02-02' }] });
    $row = $('#adsearch-popup tr.adv-search-criteria').first();
    assert.equal($row.find('[name=filter-val]').val(), '2026-02-02');
    assert.equal($row.find('[name=date-to]').val(), '2026-02-02');
    $('#adsearch-popup form').trigger('submit');
    assert.equal(calls(ctx, 'request').at(-1)[2].search[0]['filter-val'], '2026-02-02..2026-02-02');
    close(ctx);
});

test('nested groups serialize recursively and preview shows parentheses and Not', () => {
    const ctx = setup();
    const { $, rcmail } = ctx;
    openSearch(ctx);
    const $root = $('#adsearch-popup tr.adv-search-criteria').first();
    $root.find('[name=filter]').val('SUBJECT').trigger('change');
    $root.find('[name=filter-val]').val('root');
    $('#adsearch-popup [name=add_group]').trigger('click');
    const $group = $('#adsearch-popup tr.adv-search-group').first();
    $group.find('[name=group-method]').first().val('or').trigger('change');
    $group.find('[name=group-not]').first().prop('checked', true).trigger('change');
    const $child = $group.find('tr.adv-search-criteria').first();
    $child.find('[name=filter]').val('SUBJECT').trigger('change');
    $child.find('[name=filter-val]').val('child');
    $group.find('[name=group_add_group]').first().trigger('click');
    const $nested = $group.find('tr.adv-search-group').first();
    $nested.find('[name=filter]').first().val('SUBJECT').trigger('change');
    $nested.find('[name=filter-val]').first().val('nested').trigger('input');
    assert.match($('#adsearch-popup .adv-search-preview span').text(), /root.*or.*\(not.*child.*and.*\(.*nested/i);
    $('#adsearch-popup form').trigger('submit');
    const parts = calls(ctx, 'request').at(-1)[2].search;
    assert.equal(parts[0]['filter-val'], 'root');
    assert.equal(parts[1].type, 'group');
    assert.equal(parts[1].method, 'or');
    assert.equal(parts[1].not, true);
    assert.equal(parts[1].children[1].type, 'group');
    assert.equal(parts[1].children[1].children[0]['filter-val'], 'nested');
    close(ctx);
});

test('saved searches expose one-click Run, Rename, Overwrite and favorites safely', () => {
    const ctx = setup();
    const { $, rcmail } = ctx;
    openSearch(ctx, ['Old', 'Favorite']);
    rcmail.triggerEvent('plugin.saved_search_favorite', { name: 'Favorite', favorite: true });
    assert.equal($('#select_saved_search option').eq(1).val(), 'Favorite');
    assert.equal($('#select_saved_search option').eq(1).text(), '★ Favorite');
    $('#select_saved_search').val('Favorite').trigger('change');
    assert.equal($('.saved-search-run').prop('disabled'), false);
    $('.saved-search-run').trigger('click');
    assert.equal(calls(ctx, 'request').at(-1)[1], 'plugin.run_saved_search');
    assert.equal(calls(ctx, 'request').at(-1)[2].search_name, 'Favorite');
    rcmail.triggerEvent('plugin.search_complete', false);
    $('.saved-search-rename').trigger('click');
    $('.renameTheSearch input').val('<new>');
    $('.renameTheSearch button').filter(function() { return $(this).text() === 'Rename'; }).trigger('click');
    assert.deepEqual({ ...calls(ctx, 'request').at(-1)[2] }, { search_name: 'Favorite', new_name: '<new>' });
    rcmail.triggerEvent('plugin.saved_search_renamed', { old: 'Favorite', new: '<new>' });
    assert.equal($('#select_saved_search').val(), '<new>');
    assert.equal($('#select_saved_search option').eq(1).text(), '★ <new>');
    assert.equal($('#select_saved_search new').length, 0);
    $('#save_the_search').trigger('click');
    assert.equal($('.saveTheSearch input').val(), '');
    $('.saveTheSearch .ui-dialog-buttonpane button').last().trigger('click');
    $('.saved-search-overwrite').trigger('click');
    assert.equal($('.saveTheSearch input').val(), '<new>');
    assert.equal($('.saveTheSearch .ui-dialog-buttonpane button').first().text(), 'Overwrite');
    close(ctx);
});

test('dialog keeps Elastic styling and resizes without clipping mobile content', () => {
    const ctx = setup();
    const { $, window } = ctx;
    let styled = 0;
    window.UI = { bootstrap_style(node) {
        styled++;
        $(node).find('input, select, button').addClass('elastic-test');
    } };
    const viewport = (width, height) => {
        Object.defineProperty(window.document.documentElement, 'clientWidth', { configurable: true, value: width });
        Object.defineProperty(window.document.documentElement, 'clientHeight', { configurable: true, value: height });
    };
    viewport(1440, 950);
    openSearch(ctx);
    const dialog = $('#adsearch-popup').closest('.ui-dialog-content');
    assert.equal(dialog.dialog('option', 'width'), 760);
    assert.equal(dialog.dialog('option', 'maxHeight'), 918);
    assert.equal(dialog.dialog('option', 'draggable'), true);
    assert.ok(styled > 0);
    assert.equal($('#adsearch-popup [name=search]').length, 1);
    assert.equal($('#adsearch-popup [name=search]').first().hasClass('elastic-test'), true);
    assert.equal($('#adsearch-popup .adv-search-top-action').length, 0);
    assert.equal($('.saved_searches').attr('aria-labelledby'), 'advanced-search-saved-label');
    assert.equal($('.saved-search-field label').attr('for'), 'select_saved_search');
    assert.equal($('.saved-search-actions button').length, 4);
    assert.equal($('#adsearch-popup .adv-search-folder-exclusions').find('[name=exclude_trash], [name=exclude_spam]').length, 2);
    assert.equal($('#adsearch-popup .adv-search-criteria-heading .adv-search-where').length, 1);
    assert.equal($('#adsearch-popup .adv-search-field-main [name=filter]').next().attr('name'), 'filter-val');
    assert.equal(window.document.activeElement, $('#adsearch-popup [name=filter-val]')[0]);
    assert.equal($('#adsearch-popup .adv-search-field-options [name=not]').length, 1);
    assert.equal($('#adsearch-popup .adv-search-field-options [name=filter-exclude]').length, 1);
    $('#adsearch-popup button[name=add]').first().trigger('click');
    assert.equal($('#adsearch-popup tr.adv-search-criteria').last().find('[name=filter]').hasClass('elastic-test'), true);
    assert.equal($('#adsearch-popup tr.adv-search-criteria').last().find('.adv-search-field-actions [name=delete]').length, 1);
    viewport(390, 844);
    $(window).trigger('resize');
    assert.equal(dialog.dialog('option', 'width'), 390);
    assert.equal(dialog.dialog('option', 'maxHeight'), null);
    assert.equal(dialog.dialog('option', 'draggable'), false);
    viewport(800, 700);
    $(window).trigger('resize');
    assert.equal(dialog.dialog('option', 'maxHeight'), 668);
    assert.equal(dialog.dialog('option', 'draggable'), true);
    $('#adsearch-popup form').trigger('reset');
    assert.equal($('#adsearch-popup [name=search]').first().hasClass('elastic-test'), true);

    const css = fs.readFileSync(path.join(root, 'skins/elastic/advanced_search.css'), 'utf8');
    const style = window.document.createElement('style');
    style.textContent = css;
    window.document.head.appendChild(style);
    const operator = Array.from(style.sheet.cssRules).find(item => item.selectorText?.split(',').map(selector => selector.trim()).includes('#adsearch-popup .adv-search-table .adv-search-and-or'));
    assert.equal(operator.style.getPropertyValue('width'), '5rem');
    const tableCells = Array.from(style.sheet.cssRules).find(item => item.selectorText === '#adsearch-popup .adv-search-table td');
    assert.equal(tableCells.style.getPropertyValue('vertical-align'), 'top');
    const operatorSelect = Array.from(style.sheet.cssRules).find(item => item.selectorText === '#adsearch-popup .adv-search-and-or select');
    assert.equal(operatorSelect.style.getPropertyValue('margin-top'), '0px');
    assert.equal(operatorSelect.style.getPropertyValue('margin-right'), '0px');
    const rulesAll = Array.from(style.sheet.cssRules);
    const hint = rulesAll.find(item => item.selectorText?.split(',').map(selector => selector.trim()).includes('#adsearch-popup .adv-search-hint'));
    assert.equal(hint.style.getPropertyValue('font-size'), '0.875rem');
    assert.ok(hint.selectorText.includes('#adsearch-popup .adv-search-native-fields'));
    const baseInput = rulesAll.find(item => item.selectorText === '#adsearch-popup input[name="filter-val"]');
    const darkInput = rulesAll.find(item => item.selectorText === 'html.dark-mode #adsearch-popup input[name="filter-val"]');
    const darkFocus = rulesAll.find(item => item.selectorText === 'html.dark-mode #adsearch-popup input[name="filter-val"]:focus');
    assert.equal(baseInput.style.getPropertyValue('--advanced-search-autofill-background'), '#fff');
    assert.equal(darkInput.style.getPropertyValue('--advanced-search-autofill-background'), '#21292c');
    assert.equal(darkFocus.style.getPropertyValue('--advanced-search-autofill-background'), '#2c373b');
    for (const pseudo of [':-webkit-autofill', ':autofill']) {
        const autofill = rulesAll.find(item => item.selectorText === '#adsearch-popup input[name="filter-val"]' + pseudo);
        assert.ok(autofill, pseudo);
        assert.ok(autofill.style.getPropertyValue('box-shadow').includes('inset'));
        assert.ok(autofill.style.getPropertyValue('box-shadow').includes('--advanced-search-autofill-focus-shadow'));
        assert.equal(autofill.style.getPropertyValue('appearance'), 'auto');
        assert.equal(autofill.style.getPropertyValue('transition'), 'border-color .15s ease-in-out');
        assert.equal(autofill.style.getPropertyValue('-webkit-text-fill-color'), 'var(--advanced-search-autofill-color)');
        assert.equal(autofill.style.getPropertyValue('caret-color'), 'var(--advanced-search-autofill-color)');
    }
    assert.equal((css.match(/box-shadow: [^\n]+!important;/g) || []).length, 2);
    assert.equal((css.match(/-webkit-text-fill-color: [^\n]+!important;/g) || []).length, 2);
    assert.equal($('#adsearch-popup [name=filter-val]').attr('autocomplete'), undefined);
    const mobile = Array.from(style.sheet.cssRules).find(item => item.conditionText === 'screen and (max-width: 480px)');
    const rules = Array.from(mobile.cssRules);
    assert.equal(rules.find(item => item.selectorText === '.advanced_search_dialog .ui-dialog-content').style.getPropertyValue('max-height'), 'none');
    assert.equal(rules.find(item => item.selectorText === '.advanced_search_dialog.ui-dialog .ui-dialog-titlebar-close').style.getPropertyValue('display'), 'block');
    const larry = window.document.createElement('style');
    larry.textContent = fs.readFileSync(path.join(root, 'skins/larry/advanced_search.css'), 'utf8');
    window.document.head.appendChild(larry);
    const larryRules = Array.from(larry.sheet.cssRules);
    const larryRule = (selector, property) => larryRules.find(item => item.selectorText?.split(',').map(value => value.trim()).includes(selector) && item.style.getPropertyValue(property));
    assert.equal(larryRule('#adsearch-popup .adv-search-folder-primary', 'grid-template-columns').style.getPropertyValue('display'), 'grid');
    assert.equal(larryRule('#adsearch-popup .adv-search-field-tools', 'flex-wrap').style.getPropertyValue('flex-wrap'), 'wrap');
    const larryMobile = larryRules.find(item => item.conditionText === 'screen and (max-width: 640px)');
    assert.equal(Array.from(larryMobile.cssRules).find(item => item.selectorText === '#adsearch-popup .adv-search-table .adv-search-actions').style.getPropertyValue('align-items'), 'flex-start');
    close(ctx);
});

test('folder headers are safe and do not intercept native row navigation or checkboxes', () => {
    const ctx = setup();
    const { $, rcmail } = ctx;
    const { list, tbody } = messageList(ctx);
    rcmail.env.search_request = 'advanced_search_active';
    rcmail.env.advanced_search_folders = [
        { folder: 'INBOX', name: 'Inbox', count: 4 },
        { folder: 'Archive', name: '<Archive>', count: 2 },
    ];

    rcmail.triggerEvent('listupdate');
    assert.equal($(tbody).children('tr.aslabel_mbox').length, 2);
    assert.equal($(tbody).children('tr.aslabel_mbox').first().find('.aslabel_folder').text(), 'Inbox');
    assert.equal($(tbody).children('tr.aslabel_mbox').last().find('.aslabel_folder').text(), '<Archive>');
    assert.equal($(tbody).children('tr.aslabel_mbox').last().find('.aslabel_found').text(), '2');
    assert.equal($(tbody).children('tr.aslabel_mbox').last().find('td').attr('colspan'), '2');
    assert.equal($(tbody).find('archive').length, 0);

    assert.equal(list.get_next_row('1-INBOX').uid, '3-Archive');
    assert.equal(list.get_prev_row('3-Archive').uid, '1-INBOX');
    assert.equal(list.get_next_row('3-Archive'), null);
    assert.equal(list.get_prev_row('1-INBOX'), null);
    assert.equal(list.get_first_row(), '1-INBOX');
    assert.equal(list.get_last_row(), '3-Archive');

    list.insert_checkbox($(tbody).children('tr.aslabel_mbox')[0]);
    assert.equal(list.checkboxCalls || 0, 0);
    list.insert_checkbox(list.rows['1-INBOX'].obj);
    assert.equal(list.checkboxCalls, 1);

    rcmail.triggerEvent('plugin.advanced_search_del_header');
    assert.equal($(tbody).children('tr.aslabel_mbox').length, 0);
    close(ctx);
});

test('native pagination compatibility preserves sort, columns and search context', () => {
    const ctx = setup();
    const id = 'advanced_search_active_0123456789abcdef0123456789abcdef';
    ctx.rcmail.env.search_request = id;
    ctx.rcmail.advanced_search_active('_page=2&_sort=subject_ASC&_cols=subject%2Cdate&_bad=%ZZ');
    const call = calls(ctx, 'list').at(-1);
    assert.equal(call[1], 'INBOX');
    assert.equal(call[2], '2');
    assert.equal(call[3], 'subject_ASC');
    assert.equal(call[4]._cols, 'subject,date');
    assert.equal(call[4]._search, id);
    assert.equal(calls(ctx, 'request').length, 0);
    close(ctx);
});

test('incomplete searches continue once with a fresh lock and cancel when leaving', async () => {
    const ctx = setup();
    const id = 'advanced_search_active_0123456789abcdef0123456789abcdef';
    ctx.rcmail.env.search_request = id;
    ctx.rcmail.triggerEvent('plugin.search_continue', 'advanced_search_active_11111111111111111111111111111111');
    await delay(130);
    assert.equal(calls(ctx, 'request').length, 0);
    ctx.rcmail.triggerEvent('plugin.search_continue', id);
    ctx.rcmail.triggerEvent('plugin.search_continue', id);
    await delay(130);
    assert.equal(calls(ctx, 'request').length, 1);
    assert.equal(calls(ctx, 'request')[0][1], 'plugin.trigger_search_pagination');
    assert.equal(calls(ctx, 'request')[0][2]._continue, 1);
    assert.equal(calls(ctx, 'request')[0][2]._search, id);
    assert.equal(calls(ctx, 'request')[0][3], 'lock-1');
    ctx.rcmail.triggerEvent('plugin.search_complete', true);
    assert.equal(calls(ctx, 'busy').at(-1)[1], false);

    ctx.rcmail.triggerEvent('plugin.search_continue', id);
    ctx.rcmail.triggerEvent('requestlist', {});
    await delay(130);
    assert.equal(calls(ctx, 'request').length, 1);

    ctx.rcmail.triggerEvent('plugin.search_continue', id);
    await delay(130);
    assert.equal(calls(ctx, 'request').length, 2);
    const inFlight = ctx.rcmail.lastRequest;
    ctx.rcmail.triggerEvent('requestlist', {});
    assert.equal(inFlight.aborted, true);
    assert.equal(calls(ctx, 'busy').at(-1)[1], false);
    close(ctx);
});

test('flag changes refresh only searches that use the affected criterion', () => {
    const ctx = setup();
    ctx.rcmail.env.search_request = 'advanced_search_active';
    ctx.rcmail.env.advanced_search_flags = ['SEEN'];
    ctx.rcmail.message_list = {};
    ctx.rcmail.triggerEvent('requestmark', { _flag: 'read' });
    ctx.rcmail.triggerEvent('responseaftermark');
    assert.equal(calls(ctx, 'list').length, 1);
    const call = calls(ctx, 'list')[0];
    assert.deepEqual(call.slice(1, 4), ['INBOX', 1, null]);
    assert.equal(call[4]._clear, 1);
    assert.equal(call[4]._refresh, 1);
    assert.equal(call[5], true);
    ctx.rcmail.triggerEvent('requestmark', { _flag: 'flagged' });
    ctx.rcmail.triggerEvent('responseaftermark');
    assert.equal(calls(ctx, 'list').length, 1);
    close(ctx);
});

test('widescreen folder column preference and Elastic header CSS are applied', () => {
    const ctx = setup();
    ctx.rcmail.env.search_request = 'advanced_search_active';
    ctx.rcmail.env.advanced_search_show_folder = true;
    ctx.rcmail.triggerEvent('msglist_layout', 'widescreen');
    assert.equal(ctx.rcmail.env.listcols_widescreen.includes('folder'), true);
    assert.equal(ctx.rcmail.env.widescreen_list_template[0].cells.includes('folder'), true);
    ctx.rcmail.env.advanced_search_show_folder = false;
    ctx.rcmail.triggerEvent('msglist_layout', 'widescreen');
    assert.equal(ctx.rcmail.env.listcols_widescreen.includes('folder'), false);
    assert.equal(ctx.rcmail.env.widescreen_list_template[0].cells.includes('folder'), false);

    const css = fs.readFileSync(path.join(root, 'skins/elastic/advanced_search.css'), 'utf8');
    const style = ctx.window.document.createElement('style');
    style.textContent = css;
    ctx.window.document.head.appendChild(style);
    const rule = Array.from(style.sheet.cssRules).find(item => item.selectorText === '.listing tbody tr.aslabel_mbox td');
    assert.equal(rule.style.width, '100%');
    assert.match(rule.style.flex, /^1(?:\s|$)/);
    close(ctx);
});
