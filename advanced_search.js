(function($) {
    /**
     * The fontend scripts for an advanced search.
     *
     * @version 3.7.1
     * @licence GNU GPLv3+
     * @author  Wilwert Claude
     * @author  Ludovicy Steve
     * @author  Chris Moules
     * @author  Gene Hawkins
     * @author  Aaron Johnson
     * @website https://github.com/acjohnson/roundcube_advanced_search
     * @see     http://www.gms.lu
     * @see     https://www.genesworld.net
     * @see     https://github.com/texxasrulez/advanced_search
     */

    $.stack = {
        /**
         * This object is used to buffer all the server side information which doesn't change. So the script
         * doesn't have to send an ajax-request for every new added row.
         *
         * @name stack
         * @namespace
         */
        date_criteria: [],
        flag_criteria: [],
        email_criteria: [],
        size_criteria: [],
        range_criteria: ['DATE_RANGE', 'SENT_DATE_RANGE'],
        attachment_criteria: ['HAS_ATTACHMENT', 'NO_ATTACHMENT'],
        date_presets: [],
        saved_favorites: [],
        default_criterion: 'QUICK_SEARCH',
        quick_current_folder: 'INBOX',
        quick_headers: [],
        quick_mods: null,
        quick_header_labels: {},
        row: null
    };

    var search_loading = null;
    var search_in_progress = false;
    var search_xhr = null;
    var continuation_timer = null;
    var dialog_loading = false;
    var autocomplete_initialized = false;
    var mark_refresh = false;
    var refinement_request = null;
    var saved_refinement = null;
    var dialog_refine = false;
    var search_request = 'advanced_search_active';

    var is_search_request = function(value) {
        return value === search_request || (typeof value === 'string' && new RegExp('^' + search_request + '_[a-f0-9]{32}$').test(value));
    };

    var escape_html = function(value) {
        return $('<div/>').text(value === null || value === undefined ? '' : String(value)).html();
    };

    var is_true = function(value) {
        return value === true || value === 1 || value === '1' || value === 'true';
    };

    var label = function(key, fallback) {
        var value = rcmail.gettext(key, 'advanced_search');
        return !value || value === key || value === '[' + key + ']' ? (fallback || key) : value;
    };

    var append_saved_search_option = function($select, name) {
        var safe_name = name === null || name === undefined ? '' : String(name);
        if (safe_name && !$select.find('option').filter(function() { return $(this).val() === safe_name; }).length) {
            $('<option/>', { value: safe_name, text: safe_name }).appendTo($select);
        }
    };

    var update_saved_controls = function() {
        var $select = $('[name=select_saved_search]');
        var name = $select.val();
        var favorite = $.inArray(name, $.stack.saved_favorites) >= 0;
        $select.find('option').each(function() {
            var option = $(this), value = option.val();
            if (value) { option.text(($.inArray(value, $.stack.saved_favorites) >= 0 ? '★ ' : '') + value); }
        });
        var options = $select.find('option').filter(function() { return !!$(this).val(); }).get();
        options.sort(function(a, b) { return Number($.inArray(b.value, $.stack.saved_favorites) >= 0) - Number($.inArray(a.value, $.stack.saved_favorites) >= 0); });
        options.forEach(function(option) { $select.append(option); });
        if (name) { $select.val(name); }
        $('.saved-search-action').prop('disabled', !name);
        var $favorite = $('.saved-search-favorite');
        $favorite.attr('aria-pressed', favorite ? 'true' : 'false').text(label(favorite ? 'unfavorite_search' : 'favorite_search', favorite ? 'Remove favorite' : 'Favorite'));
    };

    var style_search_controls = function($context) {
        if (window.UI && typeof window.UI.bootstrap_style === 'function') {
            $context.find('td').each(function() { window.UI.bootstrap_style(this); });
        }
    };

    var quick_search_headers = function(folder) {
        var supported = ['subject', 'from', 'to', 'cc', 'bcc', 'replyto', 'followupto', 'body', 'text'];
        var current = folder === 'all' || !folder ? rcmail.env.mailbox || $.stack.quick_current_folder || 'INBOX' : folder;
        var mods = rcmail.env.search_mods;
        if (!mods || !Object.keys(mods).length) { mods = $.stack.quick_mods; }
        var selected;
        if (mods && typeof mods === 'object') {
            selected = mods[current] || mods['*'];
        } else if (current === rcmail.env.mailbox && $.stack.quick_headers && $.stack.quick_headers.length) {
            return $.stack.quick_headers.slice();
        } else if (current === rcmail.env.sent_mailbox || current === rcmail.env.drafts_mailbox || current === 'Sent' || current === 'Drafts') {
            return ['subject', 'to'];
        } else {
            return ['subject', 'from'];
        }
        var headers = [];
        if (selected && typeof selected === 'object') {
            for (var key in selected) {
                if (!Object.prototype.hasOwnProperty.call(selected, key)) { continue; }
                var header = (Array.isArray(selected) ? selected[key] : key);
                if (typeof header !== 'string') { continue; }
                header = header.toLowerCase();
                if ($.inArray(header, supported) >= 0 && $.inArray(header, headers) < 0) {
                    headers.push(header);
                }
            }
        }
        return headers.length ? headers : ['subject'];
    };

    var quick_header_label = function(header) {
        return $.stack.quick_header_labels[header] || { subject: 'Subject', from: 'From', to: 'To', cc: 'Cc', bcc: 'Bcc', replyto: 'Reply-To', followupto: 'Followup-To', body: 'Body', text: 'Entire message' }[header] || header;
    };

    var selected_folders = function($form) {
        var $multiple = $form.find('[name=multiple_folders]');
        var $folders = $form.find('[name="folders[]"]');
        if (!$multiple.prop('checked') || !$folders.length) { return []; }
        return ($folders.val() || []).filter(function(folder) { return folder && folder !== 'all'; });
    };

    var update_quick_fields = function($form) {
        var $fields = $form.find('.adv-search-native-fields');
        if (!$fields.length) { return; }
        var folders = selected_folders($form);
        var folder = $form.find('[name=folder]').val();
        var headers = folders.length > 1 ? folders.map(function(name) { return name + ': ' + quick_search_headers(name).map(quick_header_label).join(', '); }) : [quick_search_headers(folders[0] || folder).map(quick_header_label).join(', ')];
        $fields.text(label('quick_search_fields', 'Quick search fields:') + ' ' + headers.join('; '));
    };

    var folder_payload = function($form) {
        var folders = selected_folders($form);
        var folder = folders.length ? folders[0] : $form.find('[name=folder]').val();
        var headers = {};
        if (folders.length > 1) {
            folders.forEach(function(name) { headers[name] = quick_search_headers(name); });
        }
        return { folder: folder, folders: folders, sub_folders: $form.find('[name=subfolder]').prop('checked'),
            exclude_trash: $form.find('[name=exclude_trash]').prop('checked'), exclude_spam: $form.find('[name=exclude_spam]').prop('checked'),
            quick_headers: quick_search_headers(folder).join(','), folder_headers: Object.keys(headers).length ? JSON.stringify(headers) : '' };
    };

    var root_table = function($form) {
        var $table = $form.find('table.adv-search-table').first();
        return $table.length ? $table : $form.children('table').first();
    };

    var direct_rows = function($table) {
        return $table.children('tbody').children('tr.adv-search-criteria, tr.adv-search-group');
    };

    var group_table = function($group) {
        return $group.children('td.adv-search-group-content').find('table.adv-search-group-table').first();
    };

    var criterion_value = function($row) {
        var $input = $row.find('[name=filter-val]').first();
        var value = $input.val() || '';
        var filter = $row.find('[name=filter]').first().val();
        if ($.inArray(filter, $.stack.range_criteria) >= 0 && $.inArray(value, $.stack.date_presets) < 0) {
            var end = $row.find('[name=date-to]').first().val() || '';
            if (value.indexOf('..') >= 0) { var bounds = value.split('..'); value = bounds[0] || ''; end = end || bounds[1] || ''; }
            if (value || end) { value = value + '..' + end; }
        }
        return value;
    };

    var row_data = function($row) {
        if ($row.hasClass('adv-search-group')) {
            var children = [];
            direct_rows(group_table($row)).each(function() { children.push(row_data($(this))); });
            return { type: 'group', method: $row.find('[name=group-method]').first().val() || 'and', not: $row.find('[name=group-not]').first().prop('checked'), excluded: $row.find('[name=group-exclude]').first().prop('checked'), children: children };
        }
        var item = { not: $row.find('[name=not]').first().prop('checked'), excluded: $row.find('[name=filter-exclude]').first().prop('checked'),
            filter: $row.find('[name=filter]').first().val(), 'filter-val': criterion_value($row) };
        var $method = $row.find('[name=method]').first();
        if ($method.length) { item.method = $method.val(); }
        return item;
    };

    var has_part = function(part) {
        if (is_true(part.excluded)) { return false; }
        if (part.type === 'group') { return (part.children || []).some(has_part); }
        return $.inArray(part.filter, $.stack.flag_criteria) >= 0 || String(part['filter-val'] || '').trim() !== '';
    };

    var preview_parts = function(parts) {
        var pieces = [];
        parts.forEach(function(part, index) {
            if (is_true(part.excluded)) { return; }
            var text = '';
            if (part.type === 'group') {
                text = preview_parts(part.children || []);
                if (!text) { return; }
                text = '(' + (is_true(part.not) ? label('not', 'Not') + ' ' : '') + text + ')';
            } else {
                if (!has_part(part)) { return; }
                var value = String(part['filter-val'] || '');
                var filter = part.filter;
                var $option = $('#adsearch-popup select[name=filter] option').filter(function() { return $(this).val() === filter; }).first();
                var name = $option.length ? $option.text() : filter;
                if ($.inArray(value, $.stack.date_presets) >= 0) { value = label(value, value); }
                if (value.indexOf('..') >= 0) { value = value.replace('..', ' – '); }
                text = (is_true(part.not) ? label('not', 'Not') + ' ' : '') + name + (value && $.inArray(filter, $.stack.flag_criteria) < 0 ? ': ' + value : '');
            }
            if (pieces.length) { pieces.push(part.method === 'or' ? label('or', 'Or') : label('and', 'And')); }
            pieces.push(text);
        });
        return pieces.join(' ');
    };

    var update_preview = function() {
        var $preview = $('#adsearch-popup .adv-search-preview span');
        if ($preview.length) { $preview.text(preview_parts(get_search_data()) || label('preview_empty', 'No active criteria.')); }
    };

    var set_default_filter = function($row, preferred) {
        var $select = $row.find('[name=filter]');
        var value = preferred || $.stack.default_criterion || 'QUICK_SEARCH';
        if ($select.find('option').filter(function() { return $(this).val() === value; }).length) {
            $select.val(value);
        }
    };

    var sync_date = function($row, preserve) {
        var $input = $row.find('[name=filter-val]').first();
        var $options = $row.find('.adv-search-date-options').first();
        var $preset = $row.find('[name=date-preset]').first();
        var $end = $row.find('[name=date-to]').first();
        if (!$options.length) { return; }
        var filter = $row.find('[name=filter]').first().val();
        var date = $.inArray(filter, $.stack.date_criteria) >= 0;
        var range = $.inArray(filter, $.stack.range_criteria) >= 0;
        $options.toggle(date);
        $end.toggle(range && $preset.val() === '');
        $preset.find('option[value=older1year]').prop('disabled', !range);
        if (!date) { $preset.val(''); $end.val(''); return; }
        var value = $input.val() || '';
        if ($.inArray(value, $.stack.date_presets) >= 0) {
            $preset.val(value);
            $input.hide();
            $end.hide();
        } else {
            $preset.val('');
            $input.show();
            if (range && value.indexOf('..') >= 0) {
                var bounds = value.split('..');
                $input.val(bounds[0] || '');
                $end.val(bounds[1] || '');
            } else if (!preserve) { $end.val(''); }
            $end.toggle(range);
        }
    };

    var set_row_value = function($row, value) {
        $row.find('[name=filter-val]').first().val(value || '');
        if ($.inArray($row.find('[name=filter]').first().val(), $.stack.range_criteria) >= 0 && value && value.indexOf('..') < 0 && $.inArray(value, $.stack.date_presets) < 0) {
            $row.find('[name=date-to]').first().val(value);
        }
        sync_date($row, true);
    };

    var update_folder_controls = function($form) {
        var $primary = $form.find('[name=folder]');
        var $multiple = $form.find('[name=multiple_folders]');
        var multi = $multiple.prop('checked');
        var $folders = $form.find('[name="folders[]"]');
        if (!$folders.length && $primary.length) {
            $folders = $('<select name="folders[]" id="advanced-search-folders" multiple size="5"></select>');
            $primary.find('option').each(function() { if (this.value !== 'all') { $folders.append($(this).clone()); } });
            $folders.find('option').prop('selected', false);
            $primary.after($folders);
        }
        $form.find('.adv-search-folder-list').toggle(multi);
        $folders.toggle(multi);
        if (multi && $folders.val() && $folders.val().length) { $primary.val($folders.val()[0]); }
        var refining = !!refinement_request || !!saved_refinement;
        $primary.prop('disabled', multi || refining);
        $multiple.prop('disabled', refining || $primary.val() === 'all');
        if ($primary.val() === 'all' && !refining) { $multiple.prop('checked', false); $folders.hide(); $form.find('.adv-search-folder-list').hide(); }
        $form.find('.sub-folders').toggle($primary.val() !== 'all' && !refining);
        $form.find('.adv-search-exclude-trash, .adv-search-exclude-spam').toggle(!refining);
        $form.find('[name=subfolder], [name=exclude_trash], [name=exclude_spam]').prop('disabled', refining);
        $folders.prop('disabled', refining);
        update_quick_fields($form);
    };

    var active_results = function() { return !!rcmail.env.search_request && (rcmail.env.messagecount === undefined || Number(rcmail.env.messagecount) > 0) && !rcmail.env.advanced_search_incomplete; };

    var update_refinement_controls = function() {
        var $form = $('#adsearch-popup form');
        var available = active_results();
        var refining = !!refinement_request || !!saved_refinement;
        $('.advanced-search-within').toggle(available);
        $form.find('[name=search_within]').toggle(available && !refining);
        $form.find('[name=new_search]').toggle(refining);
        $form.find('.adv-search-refinement').toggle(refining);
        $form.find('.adv-search-where').text(refining ? label('where', 'Where') + ': ' + label('refinement_scope', 'Current results') : label('where', 'Where'));
        $form.toggleClass('adv-search-refining', refining);
        if ($form.length) { update_folder_controls($form); }
    };

    var reset_form = function() {
        saved_refinement = null;
        if ($.stack.html && $('#adsearch-popup').length) {
            $('#adsearch-popup').replaceWith($.stack.html);
        }
        var $form = $('#adsearch-popup form');
        style_search_controls($form);
        set_default_filter($form.find('tr.adv-search-criteria').first());
        $form.find('select[name=filter], select[name=folder]').trigger('change');
        update_folder_controls($form);
        update_preview();
        update_refinement_controls();
        resize_search_dialog();
        return $form;
    };

    var focus_search_value = function() {
        var $input = $('#adsearch-popup [name=filter-val]').first();
        if ($input.length && !$input.prop('disabled') && $input.css('display') !== 'none' && $input.data('avs_type') !== 'date') {
            $input.trigger('focus');
        }
    };

    var search_dialog_options = function() {
        var width = $(window).width();
        return {
            width: width <= 480 ? width : Math.min(760, width - 24),
            maxHeight: width <= 480 ? null : Math.max(240, $(window).height() - 32),
            draggable: width > 640
        };
    };

    var resize_search_dialog = function() {
        var $dialog = $('#adsearch-popup').closest('div.ui-dialog-content');
        if ($dialog.length && $dialog.dialog('instance')) {
            $dialog.dialog('option', search_dialog_options());
        }
    };

    $(window).on('resize.advancedSearch', resize_search_dialog);

    var close_search_dialog = function() {
        var $dialog = $('#adsearch-popup').closest('div.ui-dialog-content');
        if ($dialog.length && $dialog.dialog('instance')) {
            $dialog.dialog('close');
        }
    };

    var clear_search_loading = function() {
        if (continuation_timer !== null) {
            clearTimeout(continuation_timer);
            continuation_timer = null;
        }
        if (search_loading) {
            rcmail.set_busy(false, null, search_loading);
        }
        search_loading = null;
        search_in_progress = false;
    };

    var track_search_request = function(request) {
        if (!request || typeof request !== 'object') {
            clear_search_loading();
            return;
        }
        search_xhr = request;
        if (typeof request.fail === 'function') {
            request.fail(function() {
                if (search_xhr === request) {
                    search_xhr = null;
                    clear_search_loading();
                }
            });
        }
        if (typeof request.always === 'function') {
            request.always(function() {
                if (search_xhr === request) {
                    search_xhr = null;
                }
            });
        }
    };

    var cancel_search = function() {
        var request = search_xhr;
        search_xhr = null;
        if (request && typeof request.abort === 'function') {
            request.abort();
        }
        clear_search_loading();
    };

    $(document).on("change", "#button_display_option", function(e) {
        var img = $('img', $(this).closest('p'));
        var src = img.attr('src');
        if (this.value === 'messagemenu') {
            src = src.replace('menu_location_b.jpg', 'menu_location_a.jpg');
        } else {
            src = src.replace('menu_location_a.jpg', 'menu_location_b.jpg');
        }
        img.attr('src', src);
    });

    $(document).on("change", "#_show_message_mbox_info, #_show_message_label_header", function(e) {
        var img = $('img', $(this).closest('p'));
        if($(this).is(':checked')) {
            img.removeClass('disabled');
        } else {
            img.addClass('disabled');
        }
    });

    /**
     * The callback function of the initial dialog call. It creates the dialog and buffers the serverside
     * informations into an object.
     *
     * @param {object} r The serverside informations
     */
    rcmail.addEventListener('plugin.show', function(r) {
        dialog_loading = false;
        $.stack.date_criteria = r.date_criteria || [];
        $.stack.flag_criteria = r.flag_criteria || [];
        $.stack.email_criteria = r.email_criteria || [];
        $.stack.size_criteria = r.size_criteria || ['LARGER', 'SMALLER'];
        $.stack.range_criteria = r.range_criteria || ['DATE_RANGE', 'SENT_DATE_RANGE'];
        $.stack.attachment_criteria = r.attachment_criteria || ['HAS_ATTACHMENT', 'NO_ATTACHMENT'];
        $.stack.date_presets = r.date_presets || ['today', 'last7', 'last30', 'last90', 'thismonth', 'lastmonth', 'thisyear', 'lastyear', 'older1year'];
        $.stack.saved_favorites = r.saved_favorites || [];
        $.stack.default_criterion = r.default_criterion || 'QUICK_SEARCH';
        $.stack.quick_current_folder = r.quick_current_folder || rcmail.env.mailbox || 'INBOX';
        $.stack.quick_headers = r.quick_headers || [];
        $.stack.quick_mods = r.quick_mods || null;
        $.stack.quick_header_labels = r.quick_header_labels || {};
        $.stack.row = r.row;
        $.stack.group = r.group;
        $.stack.html = r.html;

        var saved_searches_label = rcmail.gettext('saved_searches', 'advanced_search');
        var saved_searches = '<div class="saved_searches" role="group" aria-labelledby="advanced-search-saved-label"><div class="saved-search-field"><label id="advanced-search-saved-label" for="select_saved_search">'
            + escape_html(saved_searches_label)
            + ':</label><select name="select_saved_search" id="select_saved_search"><option value=""></option></select></div>'
            + '<div class="saved-search-actions"><button type="button" class="button saved-search-action saved-search-run" disabled>' + escape_html(label('run_search', 'Run')) + '</button>'
            + '<button type="button" class="button saved-search-action saved-search-favorite" aria-pressed="false" disabled>' + escape_html(label('favorite_search', 'Favorite')) + '</button>'
            + '<button type="button" class="button saved-search-action saved-search-rename" disabled>' + escape_html(label('rename_search', 'Rename')) + '</button>'
            + '<button type="button" class="button saved-search-action saved-search-overwrite" disabled>' + escape_html(label('overwrite_search', 'Overwrite')) + '</button></div></div>';
        $.stack.saved_searches = saved_searches;
        var $html = $('<div>' + saved_searches + r.html + '</div>');
        var saved_searches_select = $('[name=select_saved_search]', $html);
        if (r.saved_searches && r.saved_searches.length) {
            for (var i = 0; i < r.saved_searches.length; i++) {
                append_saved_search_option(saved_searches_select, r.saved_searches[i]);
            }
        }
        $html.dialog($.extend(search_dialog_options(), {
            resizable: true,
            title: r.title,
            dialogClass: 'advanced_search_dialog'
        }));
        reset_form();
        update_saved_controls();
        if (dialog_refine) { dialog_refine = false; begin_refinement(); }
        else { focus_search_value(); }

        saved_searches_select.on('change', function() {
            var search_name = $(this).val();
            $('#adsearch-popup input.delete_search').hide();
            update_saved_controls();
            if (search_name === '') {
                refinement_request = null;
                reset_form();
            } else {
                rcmail.http_request('plugin.get_saved_search', { search_name: search_name });
            }
        });
    });

    var populate_rows = function($table, parts, first) {
        parts.forEach(function(part, index) {
            var $row;
            if (part.type === 'group') {
                $row = $($.stack.group);
                if (!$row.length) { return; }
                $table.children('tbody').append($row);
                $row.find('[name=group-method]').first().val(part.method || 'and');
                $row.find('[name=group-not]').first().prop('checked', is_true(part.not));
                $row.find('[name=group-exclude]').first().prop('checked', is_true(part.excluded));
                var $children = group_table($row);
                $children.children('tbody').empty();
                if (part.children && part.children.length) { populate_rows($children, part.children, null); }
                direct_rows($children).first().find('[name=method]').first().hide();
                style_search_controls($row);
            } else {
                $row = index === 0 && first ? first : $($.stack.row);
                if (!first || index > 0) { $table.children('tbody').append($row); }
                style_search_controls($row);
                $row.find('[name=method]').first().val(part.method || 'and');
                $row.find('[name=filter]').first().val(part.filter).trigger('change');
                $row.find('[name=not]').first().prop('checked', is_true(part.not));
                $row.find('[name=filter-exclude]').first().prop('checked', is_true(part.excluded));
                set_row_value($row, part['filter-val']);
            }
        });
    };

    rcmail.addEventListener('plugin.load_saved_search', function(search) {
        if (!search || !Array.isArray(search.search)) { return; }
        refinement_request = null;
        var $form = reset_form();
        var $table = root_table($form);
        var $first = $table.children('tbody').children('tr.adv-search-criteria').first();
        var $actions = $table.children('tbody').children('tr.adv-search-actions');
        $first.detach();
        if (search.search.length && search.search[0].type === 'group') { $first = null; }
        $form.find('[name=folder]').val(search.folder).trigger('change');
        $form.find('[name=subfolder]').prop('checked', is_true(search.sub_folders));
        $form.find('[name=exclude_trash]').prop('checked', is_true(search.exclude_trash));
        $form.find('[name=exclude_spam]').prop('checked', is_true(search.exclude_spam));
        var folders = Array.isArray(search.folders) ? search.folders : [];
        $form.find('[name=multiple_folders]').prop('checked', folders.length > 1);
        if (folders.length) { $form.find('[name="folders[]"]').val(folders); }
        update_folder_controls($form);
        if ($first) { $actions.before($first); }
        populate_rows($table, search.search, $first);
        $actions.appendTo($table.children('tbody'));
        $form.find('input.delete_search').show();
        if (search.search_name) { $('[name=select_saved_search]').val(search.search_name); }
        if (typeof search.favorite === 'boolean') {
            if (search.favorite && $.inArray(search.search_name, $.stack.saved_favorites) < 0) { $.stack.saved_favorites.push(search.search_name); }
            if (!search.favorite) { $.stack.saved_favorites = $.stack.saved_favorites.filter(function(name) { return name !== search.search_name; }); }
        }
        if (search.base_query) {
            saved_refinement = search.search_name || null;
            $form.find('.adv-search-refinement').text(label('refinement_saved', 'Includes the previous search.'));
        }
        update_refinement_controls();
        update_saved_controls();
        update_preview();
        resize_search_dialog();
    });
    var folder_info = function(folder) {
        var folders = rcmail.env.advanced_search_folders || [];
        for (var i = 0; i < folders.length; i++) {
            if (folders[i].folder === folder) {
                return folders[i];
            }
        }
        return { folder: folder, name: folder, count: '' };
    };

    var folder_header = function(folder, count, colspan) {
        var $row = $('<tr class="aslabel_mbox" aria-hidden="true"></tr>');
        var $cell = $('<td></td>').attr('colspan', colspan || 1);
        $('<span class="aslabel_found"></span>').text(count === undefined ? '' : count).appendTo($cell);
        $('<span class="aslabel_folder"></span>').text(folder === undefined ? '' : folder).appendTo($cell);
        return $row.append($cell);
    };

    var protect_folder_headers = function(list) {
        if (!list || list.advanced_search_headers_protected) {
            return;
        }
        list.advanced_search_headers_protected = true;
        ['get_next_row', 'get_prev_row'].forEach(function(method) {
            if (typeof list[method] !== 'function') {
                return;
            }
            var native = list[method];
            var sibling = method === 'get_next_row' ? 'nextSibling' : 'previousSibling';
            list[method] = function() {
                var row = native.apply(this, arguments);
                while (row && (row.nodeType !== 1 || row.style.display === 'none' || $(row).hasClass('aslabel_mbox'))) {
                    row = row[sibling];
                }
                return row;
            };
        });
        if (typeof list.insert_checkbox === 'function') {
            var insert_checkbox = list.insert_checkbox;
            list.insert_checkbox = function(row) {
                if (row && $(row).hasClass('aslabel_mbox')) {
                    return;
                }
                return insert_checkbox.apply(this, arguments);
            };
        }
    };

    var refresh_folder_headers = function() {
        var list = rcmail.message_list;
        if (!list || !list.tbody) {
            return;
        }
        protect_folder_headers(list);
        $(list.tbody).children('tr.aslabel_mbox').remove();
        if (!is_search_request(rcmail.env.search_request) || !Array.isArray(rcmail.env.advanced_search_folders) || !rcmail.env.advanced_search_folders.length) {
            return;
        }
        var last = null;
        $(list.tbody).children('tr.message').each(function() {
            if (this.style.display === 'none') {
                return;
            }
            var uid = list.get_row_uid ? list.get_row_uid(this) : this.uid || $(this).data('uid');
            var message = rcmail.env.messages && rcmail.env.messages[uid];
            var folder = message && message.mbox;
            if (folder && folder !== last) {
                var info = folder_info(folder);
                $(this).before(folder_header(info.name, info.count, this.cells.length));
                last = folder;
            }
        });
    };

    var update_widescreen_folder = function(layout) {
        if (layout !== 'widescreen' || !Array.isArray(rcmail.env.listcols_widescreen)) {
            return;
        }
        var show = is_search_request(rcmail.env.search_request) && rcmail.env.advanced_search_show_folder;
        var cols = rcmail.env.listcols_widescreen;
        var pos = $.inArray('folder', cols);
        if (show && pos < 0) {
            cols.push('folder');
        } else if (!show && pos >= 0) {
            cols.splice(pos, 1);
        }
        var template = rcmail.env.widescreen_list_template || [];
        for (var i = 0; i < template.length; i++) {
            if (template[i].className === 'subject' && Array.isArray(template[i].cells)) {
                pos = $.inArray('folder', template[i].cells);
                if (show && pos < 0) {
                    template[i].cells.splice($.inArray('subject', template[i].cells), 0, 'folder');
                } else if (!show && pos >= 0) {
                    template[i].cells.splice(pos, 1);
                }
            }
        }
    };

    rcmail.addEventListener('msglist_layout', update_widescreen_folder);
    rcmail.addEventListener('listupdate', refresh_folder_headers);
    rcmail.addEventListener('plugin.advanced_search_del_header', function() {
        if (rcmail.message_list && rcmail.message_list.tbody) {
            $(rcmail.message_list.tbody).children('tr.aslabel_mbox').remove();
        }
    });

    var native_set_message_coltypes = rcmail.set_message_coltypes;
    if (typeof native_set_message_coltypes === 'function') {
        rcmail.set_message_coltypes = function() {
            var result = native_set_message_coltypes.apply(this, arguments);
            if (is_search_request(this.env.search_request) && this.env.advanced_search_show_folder && this.env.coltypes && this.env.coltypes.folder) {
                this.env.coltypes.folder.hidden = false;
                if (this.message_list) {
                    this.message_list.hide_column('folder', false);
                }
            }
            return result;
        };
    }

    rcube_webmail.prototype.advanced_search_add_mbox = function(mbox, count, showMbox) {
        if (this.message_list && this.message_list.tbody) {
            var cols = $(this.message_list.tbody).find('tr.message').first().children().length;
            $(this.message_list.tbody).append(folder_header(mbox, count, cols));
            protect_folder_headers(this.message_list);
        }
    };

    rcube_webmail.prototype.advanced_search_active = function(param) {
        var params = {};
        if (typeof param === 'string') {
            param.replace(/^\?/, '').split('&').forEach(function(part) {
                var pair = part.split('='), key = pair.shift();
                if (key) {
                    try {
                        params[decodeURIComponent(key.replace(/\+/g, ' '))] = decodeURIComponent(pair.join('=').replace(/\+/g, ' '));
                    } catch (e) { /* Ignore malformed legacy parameters. */ }
                }
            });
        } else if (param && typeof param === 'object') {
            params = $.extend({}, param);
        }
        params._search = is_search_request(this.env.search_request) ? this.env.search_request : search_request;
        this.list_mailbox(this.env.mailbox, params._page || 1, params._sort || null, params);
    };

    /**
     * Builds the search to send to the server
     */
    var get_search_data = function() {
        var data = [];
        var $table = root_table($('#adsearch-popup form'));
        direct_rows($table).each(function() { data.push(row_data($(this))); });
        return data;
    };

    /**
     * The onclick event handler for the search button. This generates the search query and sends them
     * to the server. It also stores the wrapped set of the old rows into an object for later cleanup.
     *
     * @param {object} e The event element
     */
    $(document).on('submit', '#adsearch-popup form', function(e) {
        e.preventDefault();
        if (search_in_progress) {
            return;
        }
        var data = get_search_data();
        var has_criteria = data.some(has_part);
        if (!has_criteria) {
            rcmail.display_message(rcmail.gettext('emptysearch', 'advanced_search'), 'error');
            return;
        }

        var $form = $(this);
        var payload = $.extend({ search: data, current_folder: rcmail.env.mailbox }, folder_payload($form));
        if (refinement_request) { payload.within_results = true; payload._search = refinement_request; }
        else if (saved_refinement) { payload.saved_name = saved_refinement; }
        search_in_progress = true;
        search_loading = rcmail.set_busy(true, 'loading');
        track_search_request(rcmail.http_post('plugin.trigger_search', payload, search_loading));
    });

    /**
     * The onclick event handler of the "reset search" button, which resets the advanced search
     * back to its initial state.
     *
     * @param {object} e The event element
     */
    $(document).on('reset', '#adsearch-popup form', function(e) {
        e.preventDefault();
        refinement_request = null;
        reset_form();
        $('[name=select_saved_search]').val('');
        $('#adsearch-popup input.delete_search').hide();
        update_saved_controls();
    });

    /**
     * The onclick event handler for the "add" button. This adds one new row to the query dialog
     *
     * @param {object} e The event element
     */
    $(document).on('click', '#adsearch-popup button[name=add]', function(e) {
        e.preventDefault();
        var $row = $($.stack.row);
        var current = $(this).closest('tr').find('[name=filter]').val();
        var inherit = $.inArray(current, ['QUICK_SEARCH', 'SUBJECT', 'SUBJECT_OR_FROM']) >= 0 ? current : null;
        $(this).closest('tr').after($row);
        style_search_controls($row);
        set_default_filter($row, inherit);
        $row.find('[name=filter]').trigger('change');
        update_preview();
        resize_search_dialog();
        $row.find('[name=filter-val]').focus();
    });

    /**
     * The onclick event handler for the "delete" button. This removes the containing row from
     * the query dialog
     *
     * @param {object} e The event element
     */
    $(document).on('click', '#adsearch-popup button[name=delete]', function(e) {
        e.preventDefault();
        $(this).closest('tr').remove();
        update_preview();
        resize_search_dialog();
    });

    var add_group = function($table) {
        if (!$.stack.group || $table.parents('tr.adv-search-group').length >= 5) { return; }
        var $group = $($.stack.group);
        $table.children('tbody').append($group);
        style_search_controls($group);
        $group.find('[name=filter]').trigger('change');
        $group.find('[name=method]').first().hide();
        update_preview();
        resize_search_dialog();
        $group.find('[name=filter-val]').first().focus();
    };

    $(document).on('click', '#adsearch-popup [name=add_group]', function(e) {
        e.preventDefault();
        var $table = root_table($('#adsearch-popup form'));
        var $actions = $table.children('tbody').children('tr.adv-search-actions');
        add_group($table);
        $actions.appendTo($table.children('tbody'));
    });

    $(document).on('click', '#adsearch-popup [name=group_add_group]', function(e) {
        e.preventDefault();
        add_group(group_table($(this).closest('tr.adv-search-group')));
    });

    $(document).on('click', '#adsearch-popup [name=group_add]', function(e) {
        e.preventDefault();
        var $group = $(this).closest('tr.adv-search-group');
        var $row = $($.stack.row);
        if (!direct_rows(group_table($group)).length) { $row.find('[name=method]').hide(); }
        group_table($group).children('tbody').append($row);
        style_search_controls($row);
        set_default_filter($row);
        $row.find('[name=filter]').trigger('change');
        update_preview();
        resize_search_dialog();
        $row.find('[name=filter-val]').focus();
    });

    $(document).on('click', '#adsearch-popup [name=group_delete]', function(e) {
        e.preventDefault();
        $(this).closest('tr.adv-search-group').remove();
        update_preview();
        resize_search_dialog();
    });

    $(document).on('dialogclose', '.advanced_search_dialog .ui-dialog-content', function() {
        dialog_loading = false;
    });

    /**
     * The change event handler for the filter selector.
     * Make the input field context relevent.
     *
     * @param {object} e The event element
     */
    var date_selected = function() { update_preview(); };

    var hide_typed_date = function() {
        var $input = $(this);
        if (!$input.hasClass('hasDatepicker') || !$.datepicker || !$.datepicker.parseDate) { return; }
        var value = $input.val();
        if (!value) { return; }
        try {
            $.datepicker.parseDate($input.datepicker('option', 'dateFormat'), value, null);
            $input.datepicker('hide');
        } catch (e) { /* Keep the calendar available while the date is incomplete. */ }
    };

    var autocomplete_props = function() {
        return rcmail.env.autocomplete_threads > 0 ? {
            threads: rcmail.env.autocomplete_threads,
            sources: rcmail.env.autocomplete_sources
        } : '';
    };

    var enable_email_input = function($input) {
        if (!autocomplete_initialized && typeof rcmail.init_address_input_events === 'function') {
            // Register the native document click/scroll handlers once, without binding a field.
            rcmail.init_address_input_events($(), '');
            autocomplete_initialized = true;
        }
        $input.off('keydown.advancedSearchAutocomplete').on('keydown.advancedSearchAutocomplete', function(e) {
            if (typeof rcmail.ksearch_keydown === 'function') {
                return rcmail.ksearch_keydown(e, this, autocomplete_props());
            }
        });
        $input.attr({ autocomplete: 'off', 'aria-autocomplete': 'list', 'aria-expanded': 'false', role: 'combobox' });
    };

    $(document).on('change', '#adsearch-popup select[name=filter]', function() {
        var $input = $(this).closest('tr').find('[name=filter-val]');
        var old_type = $input.data('avs_type');
        var value = $(this).val();
        var type = $.inArray(value, $.stack.date_criteria) >= 0 ? 'date'
            : $.inArray(value, $.stack.email_criteria) >= 0 ? 'email'
            : $.inArray(value, $.stack.flag_criteria) >= 0 ? 'flag'
            : $.inArray(value, $.stack.size_criteria) >= 0 ? 'size' : 'text';

        if (old_type === type) {
            sync_date($(this).closest('tr'), true);
            update_preview();
            return;
        }
        if (old_type === 'date' && $input.hasClass('hasDatepicker')) {
            $input.datepicker('destroy');
        }
        if (old_type === 'email') {
            $input.off('keydown.advancedSearchAutocomplete');
            $input.removeAttr('autocomplete aria-autocomplete aria-expanded aria-activedescendant aria-owns role');
            if (rcmail.ksearch_input === $input[0] && typeof rcmail.ksearch_hide === 'function') {
                rcmail.ksearch_hide();
            }
        }
        $input.data('avs_type', type).prop('disabled', type === 'flag').show().removeAttr('placeholder');
        if (old_type === 'flag' && type !== 'flag') { $input.val(''); }
        if (type === 'date') {
            if (old_type && old_type !== 'date') { $input.val(''); }
            $input.attr('placeholder', rcmail.env.date_format_localized || rcmail.env.date_format || '');
            if ($.fn.datepicker) { $input.datepicker({ dateFormat: rcmail.env.date_format || 'yy-mm-dd', onSelect: date_selected }); }
            var $end = $(this).closest('tr').find('[name=date-to]').first();
            $end.attr('placeholder', label('date_to', 'End date'));
            if ($.fn.datepicker && !$end.hasClass('hasDatepicker')) { $end.datepicker({ dateFormat: rcmail.env.date_format || 'yy-mm-dd', onSelect: date_selected }); }
        } else if (type === 'email') {
            enable_email_input($input);
        } else if (type === 'flag') {
            $input.val('').hide();
        } else if (type === 'size') {
            $input.attr('placeholder', rcmail.gettext('size_hint', 'advanced_search'));
        }
        sync_date($(this).closest('tr'), false);
        update_preview();
    });

    $(document).on('change', '#adsearch-popup [name=date-preset]', function() {
        var $row = $(this).closest('tr');
        var value = $(this).val();
        var $input = $row.find('[name=filter-val]').first();
        if (value) { $input.val(value); }
        else if ($.inArray($input.val(), $.stack.date_presets) >= 0) { $input.val(''); $row.find('[name=date-to]').first().val(''); }
        sync_date($row, true);
        update_preview();
    });

    $(document).on('input', '#adsearch-popup [name=filter-val], #adsearch-popup [name=date-to]', hide_typed_date);
    $(document).on('input change', '#adsearch-popup [name=filter-val], #adsearch-popup [name=date-to], #adsearch-popup [name=not], #adsearch-popup [name=filter-exclude], #adsearch-popup [name=method], #adsearch-popup [name=group-method], #adsearch-popup [name=group-not], #adsearch-popup [name=group-exclude]', update_preview);

    rcmail.addEventListener('autocomplete_insert', function(e) {
        if (!e.field || !$(e.field).closest('#adsearch-popup').length || $(e.field).data('avs_type') !== 'email') {
            return;
        }
        var value = String(e.insert || '');
        var match = value.match(/<([^>]*@[^>]*)>/);
        e.field.value = match ? match[1] : value.trim().replace(/[,;]\s*$/, '');
    });

    /**
     * The change event handler for the folder select box. It makes the subfolder checkbox invisible
     * when selecting the "all folders" option
     *
     * @param {object} e The event element
     */
    $(document).on('change', '#adsearch-popup select[name=folder], #adsearch-popup [name=multiple_folders], #adsearch-popup [name="folders[]"]', function() {
        var $form = $(this).closest('form');
        if ($(this).attr('name') === 'multiple_folders' && $(this).prop('checked')) {
            var $folders = $form.find('[name="folders[]"]');
            if (!$folders.val() || !$folders.val().length) { $folders.val([$form.find('[name=folder]').val()]); }
        }
        update_folder_controls($form);
    });

    var begin_refinement = function() {
        if (!active_results()) { return; }
        var $form = reset_form();
        $('[name=select_saved_search]').val('');
        update_saved_controls();
        refinement_request = rcmail.env.search_request;
        $form.find('[name=folder]').val(rcmail.env.mailbox || 'INBOX');
        $form.find('[name=multiple_folders]').prop('checked', false);
        update_refinement_controls();
        $form.find('[name=filter-val]').first().focus();
    };

    var open_search_dialog = function(refine) {
        if ($('#adsearch-popup').length) {
            var $dialog = $('#adsearch-popup').closest('div.ui-dialog-content');
            if ($dialog.length && $dialog.dialog('instance')) {
                $dialog.dialog('open');
                if (refine) { begin_refinement(); }
                else { focus_search_value(); }
                update_refinement_controls();
                resize_search_dialog();
            }
        } else if (!dialog_loading) {
            dialog_loading = true;
            dialog_refine = !!refine;
            var request = rcmail.http_request('plugin.display_advanced_search');
            if (request && typeof request.fail === 'function') { request.fail(function() { dialog_loading = false; dialog_refine = false; }); }
        }
    };

    $(document).on('click', '#adsearch-popup [name=search_within]', function(e) { e.preventDefault(); begin_refinement(); });
    $(document).on('click', '#adsearch-popup [name=new_search]', function(e) {
        e.preventDefault(); refinement_request = null; reset_form(); $('[name=select_saved_search]').val(''); update_saved_controls();
    });
    $(document).on('click', '.advanced-search-within', function(e) { e.preventDefault(); open_search_dialog(true); });

    /**
     * The onclick event handler for the menu entry of the advanced search. This makes the initial call
     * of the advanced search and fires a query to the server to get every important information.
     *
     * @param {object} e The event element
     */
    $(document).on('click', 'a.icon.advanced_search, a.button.advanced_search', function(e) {
        e.preventDefault();
        open_search_dialog(false);
    });

    /**
     * Stop propagation of keydown and keypress events.
     * This should stop these events being processed by other listeners in the mailbox.
     *
     * @param {object} e The event element
     */
    $(document).on("keydown keypress", "#adsearch-popup", function(e) {
        e.stopPropagation();
    });

    $(document).on('click', '#adsearch-popup input.delete_search', function(e) {
        e.stopPropagation();
        e.preventDefault();
        var search_name = $('[name=select_saved_search]').val();
        if (!search_name) {
            return;
        }
        var $dialog = $('<p class="advanced-search-delete"><strong></strong></p>').find('strong').text(search_name).end();
        $dialog.dialog({
            resizable: false,
            modal: true,
            title: rcmail.gettext('deletesearch', 'advanced_search'),
            buttons: [
                {
                    text: rcmail.gettext('delete', 'advanced_search'),
                    click: function() {
                        var $button = $(this).dialog('widget').find('button').first().prop('disabled', true);
                        var lock = rcmail.set_busy(true, 'loading');
                        var request = rcmail.http_post('plugin.delete_search', { search_name: search_name }, lock);
                        if (request && typeof request.always === 'function') {
                            request.always(function() { $button.prop('disabled', false); });
                        } else {
                            $button.prop('disabled', false);
                        }
                    }
                },
                {
                    text: rcmail.gettext('cancel', 'advanced_search'),
                    click: function() { $(this).dialog('close'); }
                }
            ],
            close: function() { $(this).remove(); }
        });
    });

    rcmail.addEventListener('plugin.saved_search_deleted', function(name) {
        var $select = $('[name=select_saved_search]');
        $select.find('option').filter(function() { return $(this).val() === name; }).remove();
        $select.val('').trigger('change');
        $.stack.saved_favorites = $.stack.saved_favorites.filter(function(item) { return item !== name; });
        update_saved_controls();
        $('#adsearch-popup input.delete_search').hide();
        $('.advanced-search-delete.ui-dialog-content').dialog('close');
    });

    $(document).on('click', '.saved-search-run', function(e) {
        e.preventDefault();
        var name = $('[name=select_saved_search]').val();
        if (!name || search_in_progress) { return; }
        search_in_progress = true;
        search_loading = rcmail.set_busy(true, 'loading');
        track_search_request(rcmail.http_post('plugin.run_saved_search', { search_name: name, folder_headers: folder_payload($('#adsearch-popup form')).folder_headers }, search_loading));
    });

    $(document).on('click', '.saved-search-favorite', function(e) {
        e.preventDefault();
        var name = $('[name=select_saved_search]').val();
        if (!name) { return; }
        var favorite = $.inArray(name, $.stack.saved_favorites) < 0;
        var lock = rcmail.set_busy(true, 'loading');
        rcmail.http_post('plugin.favorite_search', { search_name: name, favorite: favorite }, lock);
    });

    rcmail.addEventListener('plugin.saved_search_favorite', function(data) {
        if (!data) { return; }
        var name = data.name, favorite = is_true(data.favorite);
        if (favorite && $.inArray(name, $.stack.saved_favorites) < 0) { $.stack.saved_favorites.push(name); }
        if (!favorite) { $.stack.saved_favorites = $.stack.saved_favorites.filter(function(item) { return item !== name; }); }
        update_saved_controls();
    });

    $(document).on('click', '.saved-search-rename', function(e) {
        e.preventDefault();
        var name = $('[name=select_saved_search]').val();
        if (!name) { return; }
        var $dialog = $('<div class="advanced-search-save"></div>');
        var $label = $('<label></label>').text(label('name', 'Name'));
        var $input = $('<input type="text" maxlength="128" required>').val(name).appendTo($label);
        $dialog.append($label).dialog({ title: label('rename_search', 'Rename'), dialogClass: 'renameTheSearch', width: Math.min(420, $(window).width() - 24), resizable: false, modal: true, buttons: [
            { text: label('rename_search', 'Rename'), click: function() {
                var new_name = $input.val().trim();
                if (!new_name) { rcmail.display_message(label('searchnameempty', 'Enter a name for this search.'), 'error'); $input.focus(); return; }
                var lock = rcmail.set_busy(true, 'loading');
                rcmail.http_post('plugin.rename_search', { search_name: name, new_name: new_name }, lock);
            } },
            { text: label('cancel', 'Cancel'), click: function() { $(this).dialog('close'); } }
        ], close: function() { $(this).remove(); } });
        $input.focus();
    });

    rcmail.addEventListener('plugin.saved_search_renamed', function(data) {
        if (!data) { return; }
        var old_name = data.old, new_name = data.new;
        var $select = $('[name=select_saved_search]');
        $select.find('option').filter(function() { return $(this).val() === old_name; }).remove();
        append_saved_search_option($select, new_name);
        if (saved_refinement === old_name) { saved_refinement = new_name; }
        if ($.inArray(old_name, $.stack.saved_favorites) >= 0) {
            $.stack.saved_favorites = $.stack.saved_favorites.filter(function(name) { return name !== old_name; });
            $.stack.saved_favorites.push(new_name);
        }
        $select.val(new_name);
        update_saved_controls();
        $('.renameTheSearch .ui-dialog-content').dialog('close');
    });

    $(document).on('click', '.saved-search-overwrite', function(e) {
        e.preventDefault();
        $('#save_the_search').trigger('click', [true]);
    });

    $(document).on('click', '#save_the_search', function(e, overwrite) {
        e.stopPropagation();
        e.preventDefault();
        var $form = $('#adsearch-popup form');
        var $dialog = $('<div class="advanced-search-save"></div>');
        var $label = $('<label></label>').text(rcmail.gettext('name', 'advanced_search'));
        var $input = $('<input type="text" name="search_name" maxlength="128" required>').appendTo($label);
        $input.val(overwrite ? $('[name=select_saved_search]').val() : '');
        $dialog.append($label);
        $dialog.dialog({
            title: label(overwrite ? 'overwrite_search' : 'save_the_search', overwrite ? 'Overwrite' : 'Save this search'),
            dialogClass: 'saveTheSearch',
            width: Math.min(420, $(window).width() - 24),
            resizable: false,
            modal: true,
            buttons: [
                {
                    text: label(overwrite ? 'overwrite_search' : 'save', overwrite ? 'Overwrite' : 'Save'),
                    click: function() {
                        var search_name = $input.val().trim();
                        if (!search_name) {
                            rcmail.display_message(rcmail.gettext('searchnameempty', 'advanced_search'), 'error');
                            $input.focus();
                            return;
                        }
                        var $button = $dialog.dialog('widget').find('button').first().prop('disabled', true);
                        var lock = rcmail.set_busy(true, 'loading');
                        var payload = $.extend({ search: get_search_data(), search_name: search_name, overwrite: !!overwrite }, folder_payload($form));
                        if (refinement_request) { payload.within_results = true; payload._search = refinement_request; }
                        else if (saved_refinement) { payload.saved_name = saved_refinement; }
                        var request = rcmail.http_post('plugin.save_search', payload, lock);
                        if (request && typeof request.always === 'function') {
                            request.always(function() { $button.prop('disabled', false); });
                        } else {
                            $button.prop('disabled', false);
                        }
                    }
                },
                {
                    text: rcmail.gettext('cancel', 'advanced_search'),
                    click: function() { $(this).dialog('close'); }
                }
            ],
            close: function() { $(this).remove(); }
        });
        $input.on('keydown', function(e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                $dialog.dialog('widget').find('.ui-dialog-buttonpane button').first().trigger('click');
            }
        }).focus();
    });

    rcmail.addEventListener('plugin.saved_search_saved', function(name) {
        var $select = $('[name=select_saved_search]');
        if (saved_refinement) { saved_refinement = name; }
        append_saved_search_option($select, name);
        $select.val(name);
        $('#adsearch-popup input.delete_search').show();
        update_saved_controls();
        $('.saveTheSearch .ui-dialog-content').dialog('close');
    });

    var finish_search = function(success) {
        search_xhr = null;
        clear_search_loading();
        if (success === false) {
            return;
        }
        if (refinement_request || (rcmail.env.advanced_search_refined && !saved_refinement)) { refinement_request = rcmail.env.search_request; }
        update_refinement_controls();
        close_search_dialog();
        var list = rcmail.message_list;
        var multifolder = typeof rcmail.is_multifolder_listing === 'function' && rcmail.is_multifolder_listing();
        if (list) {
            rcmail.enable_command('show', 'select-all', 'select-none', rcmail.env.messagecount > 0);
            rcmail.enable_command('expunge', 'purge', rcmail.env.exists && !multifolder);
            rcmail.enable_command('import-messages', !multifolder);
            rcmail.enable_command('set-listmode', rcmail.env.threads && !multifolder);
            rcmail.enable_command('expand-all', 'expand-unread', 'collapse-all', rcmail.env.threading && rcmail.env.messagecount && !multifolder);
            list.triggerEvent('select');
            rcmail.triggerEvent('listupdate', { list: list, folder: rcmail.env.mailbox, rowcount: list.rowcount });
            if (list.rowcount > 0 && !$(document.activeElement).is('input,textarea')) {
                list.focus();
            }
        }
        refresh_folder_headers();
    };

    rcmail.addEventListener('plugin.search_complete', finish_search);
    rcmail.addEventListener('plugin.search_continue', function(request_id) {
        var active = rcmail.env.search_request;
        if (continuation_timer !== null || !is_search_request(active) || (request_id && request_id !== active)) {
            return;
        }
        continuation_timer = setTimeout(function() {
            continuation_timer = null;
            if (rcmail.env.search_request !== active) {
                clear_search_loading();
                return;
            }
            search_in_progress = true;
            search_loading = rcmail.set_busy(true, 'stillsearching');
            track_search_request(rcmail.http_post('plugin.trigger_search_pagination', {
                _continue: 1,
                _page: rcmail.env.current_page || 1,
                _search: active
            }, search_loading));
        }, 100);
    });

    rcmail.addEventListener('requestlist', function(data) {
        if (!data || !is_search_request(data._search) || data._search !== rcmail.env.search_request) {
            cancel_search();
        }
    });
    rcmail.addEventListener('requestsearch', cancel_search);
    rcmail.addEventListener('responseaftersearch', update_refinement_controls);
    rcmail.addEventListener('responseafterlist', update_refinement_controls);
    rcmail.addEventListener('listupdate', update_refinement_controls);

    // Native Roundcube handlers already support folder-qualified UIDs for selection,
    // mark, move, delete, reply, drafts and forwarding (including mixed folders).
    rcmail.addEventListener('requestmark', function(data) {
        var flags = { read: 'SEEN', unread: 'SEEN', flagged: 'FLAGGED', unflagged: 'FLAGGED', delete: 'DELETED', undelete: 'DELETED' };
        mark_refresh = is_search_request(rcmail.env.search_request) && !!rcmail.message_list
            && !rcmail.env.action && $.inArray(flags[data._flag], rcmail.env.advanced_search_flags || []) >= 0;
    });
    rcmail.addEventListener('responseaftermark', function() {
        if (mark_refresh) {
            mark_refresh = false;
            rcmail.list_mailbox(rcmail.env.mailbox, rcmail.env.current_page || 1, null, { _clear: 1, _refresh: 1 }, true);
        }
    });
    rcmail.addEventListener('init', function() {
        rcmail.register_command('plugin.advanced_search', true, true);
        rcmail.enable_command('plugin.advanced_search', true);
        protect_folder_headers(rcmail.message_list);
        update_refinement_controls();
    });
})(jQuery);
