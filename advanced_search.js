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

    var append_saved_search_option = function($select, name) {
        var safe_name = name === null || name === undefined ? '' : String(name);
        if (safe_name && !$select.find('option').filter(function() { return $(this).val() === safe_name; }).length) {
            $('<option/>', { value: safe_name, text: safe_name }).appendTo($select);
        }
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

    var update_quick_fields = function($form) {
        var $fields = $form.find('.adv-search-native-fields');
        if (!$fields.length) { return; }
        var folder = $form.find('[name=folder]').val();
        var headers = quick_search_headers(folder).map(quick_header_label);
        var label = rcmail.gettext('quick_search_fields', 'advanced_search');
        if (label === 'quick_search_fields' || label === '[quick_search_fields]') { label = 'Quick search fields:'; }
        $fields.text(label + ' ' + headers.join(', '));
    };

    var set_default_filter = function($row, preferred) {
        var $select = $row.find('[name=filter]');
        var value = preferred || $.stack.default_criterion || 'QUICK_SEARCH';
        if ($select.find('option').filter(function() { return $(this).val() === value; }).length) {
            $select.val(value);
        }
    };

    var reset_form = function() {
        if ($.stack.html && $('#adsearch-popup').length) {
            $('#adsearch-popup').replaceWith($.stack.html);
        }
        var $form = $('#adsearch-popup form');
        style_search_controls($form);
        set_default_filter($form.find('tr.adv-search-criteria').first());
        $form.find('select[name=filter], select[name=folder]').trigger('change');
        update_quick_fields($form);
        resize_search_dialog();
        return $form;
    };

    var search_dialog_options = function() {
        var width = $(window).width();
        return {
            width: width <= 480 ? width : Math.min(680, width - 24),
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
        $.stack.default_criterion = r.default_criterion || 'QUICK_SEARCH';
        $.stack.quick_current_folder = r.quick_current_folder || rcmail.env.mailbox || 'INBOX';
        $.stack.quick_headers = r.quick_headers || [];
        $.stack.quick_mods = r.quick_mods || null;
        $.stack.quick_header_labels = r.quick_header_labels || {};
        $.stack.row = r.row;
        $.stack.html = r.html;

        var saved_searches_label = rcmail.gettext('saved_searches', 'advanced_search');
        var saved_searches = '<div class="saved_searches"><label for="select_saved_search">'
            + escape_html(saved_searches_label)
            + ': <select name="select_saved_search" id="select_saved_search"><option value=""></option></select></label></div>';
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

        saved_searches_select.on('change', function() {
            var search_name = $(this).val();
            $('#adsearch-popup input.delete_search').hide();
            if (search_name === '') {
                reset_form();
            } else {
                rcmail.http_request('plugin.get_saved_search', { search_name: search_name });
            }
        });
    });

    rcmail.addEventListener('plugin.load_saved_search', function(search) {
        if (!search || !Array.isArray(search.search)) {
            return;
        }

        var $form = reset_form(),
            $last = $form.find('tr.adv-search-actions'),
            saved_search = search.search;
        $form.find('[name=folder]').val(search.folder).trigger('change');
        $form.find('[name=subfolder]').prop('checked', is_true(search.sub_folders));

        for (var i = 0; i < saved_search.length; i++) {
            var row = i === 0 ? $form.find('tr.adv-search-criteria').first() : $($.stack.row);
            if (i > 0) {
                $last.before(row);
                style_search_controls(row);
            }
            row.find('[name=method]').val(saved_search[i].method || 'and');
            row.find('[name=filter]').val(saved_search[i].filter).trigger('change');
            row.find('[name=not]').prop('checked', is_true(saved_search[i].not));
            row.find('[name=filter-exclude]').prop('checked', is_true(saved_search[i].excluded));
            row.find('[name=filter-val]').val(saved_search[i]['filter-val'] || '');
        }
        $form.find('input.delete_search').show();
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
    var get_search_data = function()
    {
        var $form = $('#adsearch-popup form'),
            data = [];
        $form.find('tr.adv-search-criteria').each(function() {
            var $row = $(this);
            var item = {
                not: $row.find('[name=not]').prop('checked'),
                excluded: $row.find('[name=filter-exclude]').prop('checked'),
                filter: $row.find('[name=filter]').val(),
                'filter-val': $row.find('[name=filter-val]').val()
            };
            if ($row.find('[name=method]').length) {
                item.method = $row.find('[name=method]').val();
            }
            data.push(item);
        });
        return data;
    }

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
        var has_criteria = data.some(function(part) {
            return !is_true(part.excluded) && ($.inArray(part.filter, $.stack.flag_criteria) >= 0 || String(part['filter-val'] || '').trim() !== '');
        });
        if (!has_criteria) {
            rcmail.display_message(rcmail.gettext('emptysearch', 'advanced_search'), 'error');
            return;
        }

        var $form = $(this);
        var folder = $form.find('[name=folder]').val();
        search_in_progress = true;
        search_loading = rcmail.set_busy(true, 'loading');
        track_search_request(rcmail.http_post('plugin.trigger_search', {
            search: data,
            current_folder: rcmail.env.mailbox,
            folder: folder,
            sub_folders: $form.find('[name=subfolder]').prop('checked'),
            quick_headers: quick_search_headers(folder).join(',')
        }, search_loading));
    });

    /**
     * The onclick event handler of the "reset search" button, which resets the advanced search
     * back to its initial state.
     *
     * @param {object} e The event element
     */
    $(document).on('reset', '#adsearch-popup form', function(e) {
        e.preventDefault();
        reset_form();
        $('[name=select_saved_search]').val('');
        $('#adsearch-popup input.delete_search').hide();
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
        if (old_type === 'flag' && type !== 'flag') {
            $input.val('');
        }
        if (type === 'date') {
            $input.val('').attr('placeholder', rcmail.env.date_format_localized || rcmail.env.date_format || '');
            if ($.fn.datepicker) {
                $input.datepicker({ dateFormat: rcmail.env.date_format || 'yy-mm-dd' });
            }
        } else if (type === 'email') {
            enable_email_input($input);
        } else if (type === 'flag') {
            $input.val('').hide();
        } else if (type === 'size') {
            $input.attr('placeholder', rcmail.gettext('size_hint', 'advanced_search'));
        }
    });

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
    $(document).on('change', '#adsearch-popup select[name=folder]', function() {
        var $form = $(this).closest('form');
        $form.find('.sub-folders').toggle($(this).val() !== 'all');
        update_quick_fields($form);
    });

    /**
     * The onclick event handler for the menu entry of the advanced search. This makes the initial call
     * of the advanced search and fires a query to the server to get every important information.
     *
     * @param {object} e The event element
     */
    $(document).on('click', 'a.icon.advanced_search, a.button.advanced_search', function(e) {
        e.preventDefault();
        if ($('#adsearch-popup').length) {
            var $dialog = $('#adsearch-popup').closest('div.ui-dialog-content');
            if ($dialog.length && $dialog.dialog('instance')) {
                update_quick_fields($('#adsearch-popup form'));
                resize_search_dialog();
                $dialog.dialog('open');
            }
        } else if (!dialog_loading) {
            dialog_loading = true;
            var request = rcmail.http_request('plugin.display_advanced_search');
            if (request && typeof request.fail === 'function') {
                request.fail(function() { dialog_loading = false; });
            }
        }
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
        $('#adsearch-popup input.delete_search').hide();
        $('.advanced-search-delete.ui-dialog-content').dialog('close');
    });

    $(document).on('click', '#save_the_search', function(e) {
        e.stopPropagation();
        e.preventDefault();
        var $form = $('#adsearch-popup form');
        var $dialog = $('<div class="advanced-search-save"></div>');
        var $label = $('<label></label>').text(rcmail.gettext('name', 'advanced_search'));
        var $input = $('<input type="text" name="search_name" maxlength="128" required>').appendTo($label);
        $input.val($('[name=select_saved_search]').val());
        $dialog.append($label);
        $dialog.dialog({
            title: rcmail.gettext('save_the_search', 'advanced_search'),
            dialogClass: 'saveTheSearch',
            width: Math.min(420, $(window).width() - 24),
            resizable: false,
            modal: true,
            buttons: [
                {
                    text: rcmail.gettext('save', 'advanced_search'),
                    click: function() {
                        var search_name = $input.val().trim();
                        if (!search_name) {
                            rcmail.display_message(rcmail.gettext('searchnameempty', 'advanced_search'), 'error');
                            $input.focus();
                            return;
                        }
                        var $button = $dialog.dialog('widget').find('button').first().prop('disabled', true);
                        var lock = rcmail.set_busy(true, 'loading');
                        var request = rcmail.http_post('plugin.save_search', {
                            search: get_search_data(),
                            search_name: search_name,
                            folder: $form.find('[name=folder]').val(),
                            sub_folders: $form.find('[name=subfolder]').prop('checked')
                        }, lock);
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
        append_saved_search_option($select, name);
        $select.val(name);
        $('#adsearch-popup input.delete_search').show();
        $('.saveTheSearch .ui-dialog-content').dialog('close');
    });

    var finish_search = function(success) {
        search_xhr = null;
        clear_search_loading();
        if (success === false) {
            return;
        }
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
    });
})(jQuery);
