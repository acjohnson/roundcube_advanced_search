<?php
/**
 * Processing an advanced search over an E-Mail Account
 *
 * @version 3.7.2
 * @licence GNU GPLv3+
 * @author  Wilwert Claude
 * @author  Ludovicy Steve
 * @author  Chris Moules
 * @author  Gene Hawkins
 * @author  Aaron Johnson
 * @website https://github.com/acjohnson/roundcube_advanced_search
 * @see     http://www.gms.lu
 * @see     https://github.com/texxasrulez/advanced_search
 */

class advanced_search extends rcube_plugin
{

    
    const PLUGIN_VERSION = '3.7.2';
    const SEARCH_REQUEST = 'advanced_search_active';
    const PLUGIN_PACKAGE = 'acjohnson/advanced_search';
    const QUICK_HEADERS = ['subject', 'from', 'to', 'cc', 'bcc', 'replyto', 'followupto', 'body', 'text'];
    const ATTACHMENT_CRITERIA = ['HAS_ATTACHMENT', 'NO_ATTACHMENT'];
    const RANGE_CRITERIA = ['DATE_RANGE', 'SENT_DATE_RANGE'];
    const DATE_PRESETS = ['today', 'last7', 'last30', 'last90', 'thismonth', 'lastmonth', 'thisyear', 'lastyear', 'older1year'];
    const MAX_GROUP_DEPTH = 5;
    const MAX_UID_QUERY = 4000;
    const MULTIFOLDER_SORT_LIMIT = 1000;
    const MULTIFOLDER_HEADER_CHUNK = 500;
    const PLUGIN_INFO = array(
        'name' => 'advanced_search',
        'vendor' => 'Aaron Johnson',
        'version' => self::PLUGIN_VERSION,
        'license' => 'GPL-3.0',
        'uri' => 'https://github.com/acjohnson/roundcube_advanced_search',
    );

    public static function info(): array
    {
        $info = self::PLUGIN_INFO;
        $roots = [dirname(__DIR__, 2)];
        if (defined('RCUBE_INSTALL_PATH')) { $roots[] = RCUBE_INSTALL_PATH; }
        if (defined('INSTALL_PATH')) { $roots[] = INSTALL_PATH; }
        $revision = self::deployed_revision(__DIR__, array_unique($roots));
        if ($revision !== null) {
            $info['version'] .= '+' . substr($revision, 0, 7);
        }
        return $info;
    }

    private static function deployed_revision($directory, array $composer_roots = [])
    {
        // Prefer the checkout itself, then an archive's embedded ID, then Composer's installed reference.
        return self::git_revision($directory) ?? self::archive_revision($directory) ?? self::composer_revision($composer_roots);
    }

    private static function revision_hash($value)
    {
        if (!is_string($value)) { return null; }
        $value = trim($value);
        return preg_match('/\A[0-9a-f]{7,64}\z/i', $value) ? strtolower($value) : null;
    }

    private static function revision_file($file)
    {
        return is_file($file) && is_readable($file) ? @file_get_contents($file, false, null, 0, 4096) : false;
    }

    private static function git_path($base, $path)
    {
        $path = str_replace('\\', '/', $path);
        return preg_match('~\A(?:/|[A-Za-z]:/)~', $path) ? $path : $base . '/' . $path;
    }

    private static function git_revision($directory)
    {
        $git = $directory . '/.git';
        if (is_file($git)) {
            $data = self::revision_file($git);
            if ($data === false || !preg_match('/\Agitdir: (.+)\z/', trim($data), $matches)) { return null; }
            $git = self::git_path($directory, $matches[1]);
        }
        $head = self::revision_file($git . '/HEAD');
        if ($head === false) { return null; }
        $head = trim($head);
        if (($hash = self::revision_hash($head)) !== null) { return $hash; }
        if (!preg_match('#\Aref: (refs/[^\x00-\x20\x7F~^:?*\[\\\\]+)\z#', $head, $matches)) { return null; }
        $ref = $matches[1];
        if (strpos($ref, '/.') !== false || strpos($ref, '..') !== false || strpos($ref, '//') !== false || strpos($ref, '@{') !== false || substr($ref, -1) === '.' || substr($ref, -1) === '/') { return null; }

        $common = $git;
        $data = self::revision_file($git . '/commondir');
        if ($data !== false && trim($data) !== '') { $common = self::git_path($git, trim($data)); }
        foreach (array_unique([$git, $common]) as $base) {
            $data = self::revision_file($base . '/' . $ref);
            if ($data !== false && ($hash = self::revision_hash(trim($data))) !== null) { return $hash; }
        }
        foreach (array_unique([$common, $git]) as $base) {
            $file = $base . '/packed-refs';
            if (!is_file($file) || !is_readable($file) || !($handle = @fopen($file, 'r'))) { continue; }
            while (($line = fgets($handle, 4096)) !== false) {
                $parts = explode(' ', rtrim($line, "\r\n"), 2);
                if (count($parts) === 2 && $parts[1] === $ref && ($hash = self::revision_hash($parts[0])) !== null) {
                    fclose($handle);
                    return $hash;
                }
            }
            fclose($handle);
        }
        return null;
    }

    private static function archive_revision($directory)
    {
        $data = self::revision_file($directory . '/.git_archival.txt');
        return $data !== false && preg_match('/\Acommit: (\S+)\z/', trim($data), $matches) ? self::revision_hash($matches[1]) : null;
    }

    private static function composer_revision(array $roots)
    {
        foreach (array_unique($roots) as $root) {
            foreach (['vendor/composer/installed.json', 'composer.lock'] as $file) {
                $path = rtrim($root, '/\\') . '/' . $file;
                if (!is_file($path) || !is_readable($path)) { continue; }
                $data = json_decode(@file_get_contents($path), true);
                if (!is_array($data)) { continue; }
                $lists = isset($data['packages']) || isset($data['packages-dev'])
                    ? [$data['packages'] ?? [], $data['packages-dev'] ?? []] : [$data];
                foreach ($lists as $list) {
                    if (!is_array($list)) { continue; }
                    foreach ($list as $package) {
                        if (!is_array($package) || ($package['name'] ?? null) !== self::PLUGIN_PACKAGE) { continue; }
                        $keys = ($package['installation-source'] ?? null) === 'dist' ? ['dist', 'source'] : ['source', 'dist'];
                        foreach ($keys as $key) {
                            $hash = self::revision_hash($package[$key]['reference'] ?? null);
                            if ($hash !== null) { return $hash; }
                        }
                    }
                }
            }
        }
        if (class_exists('Composer\\InstalledVersions') && is_callable(['Composer\\InstalledVersions', 'getReference'])) {
            try {
                return self::revision_hash(\Composer\InstalledVersions::getReference(self::PLUGIN_PACKAGE));
            } catch (\Throwable $e) {
                // Composer may throw when the plugin is not installed in this project.
            }
        }
        return null;
    }

    /**
     * Resolve URL to a plugin-owned skin image with sane fallbacks.
     * Order: current skin -> elastic -> larry -> plugin/images
     * Returns a plugin-relative URL via $this->url(...).
     */
    private function plugin_skin_image_url($file)
    {
        $rc   = $this->rc;
        $skin = (string) $rc->config->get('skin');

        $candidates = array(
            'skins/' . $skin . '/images/' . $file,
            'skins/elastic/images/' . $file,
            'skins/larry/images/' . $file,
            'images/' . $file,
        );

        foreach ($candidates as $rel) {
            $base = rtrim(str_replace('\\', '/', $this->home), '/');
            $fs   = $base . '/' . $rel;
            if (file_exists($fs)) {
                return $this->url($rel); // plugin-relative URL
            }
        }

        return $this->url('images/' . $file);
    }
/**
     * Instance of rcmail.
     *
     * @var rcmail
     */
    private $rc;

    public $task = 'mail|settings';

    /**
     * Plugin config.
     *
     * @var array
     */
    private $config;

    /**
     * Localization strings.
     *
     * @var array
     */
    private $i18n_strings = [];

    private $refinement_plan = null;
    private $refinement_searching = false;
    private $refinement_error = false;

    /**
     * Normalize a saved-search name to a safe, bounded plain-text key.
     *
     * @param mixed $search_name
     *
     * @return string
     */
    private function normalize_search_name($search_name)
    {
        if (!is_string($search_name) || preg_match('//u', $search_name) !== 1) {
            return '';
        }

        $name = trim(preg_replace('/[\x00-\x1F\x7F]/', '', $search_name));
        if (function_exists('mb_substr')) {
            return mb_substr($name, 0, 128, 'UTF-8');
        }
        $characters = preg_split('//u', $name, -1, PREG_SPLIT_NO_EMPTY);
        return $characters === false ? substr($name, 0, 128) : implode('', array_slice($characters, 0, 128));
    }

    private function is_search_request($value)
    {
        return $value === self::SEARCH_REQUEST
            || (is_string($value) && preg_match('/^' . self::SEARCH_REQUEST . '_[a-f0-9]{32}$/D', $value) === 1);
    }

    private function search_request($parts, $folder, $sub_folders, $quick_headers = [], $scope = [])
    {
        $context = [$parts, $folder, $sub_folders];
        if ($this->has_quick_search($parts)) {
            $context[] = $quick_headers;
        }
        if ($scope) { $context[] = $scope; }
        return self::SEARCH_REQUEST . '_' . md5(serialize($context));
    }

    private function has_quick_search($parts)
    {
        foreach ((array) $parts as $part) {
            if (($part['filter'] ?? null) === 'QUICK_SEARCH'
                || (($part['type'] ?? null) === 'group' && $this->has_quick_search($part['children'] ?? []))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Initialisation of the plugin.
     *
     * @return null
     */
    public function init()
    {
        $this->rc = rcmail::get_instance();
        $configured = (array) $this->rc->config->get('advanced_search_plugin', []);
        $this->load_config('config.inc.php.dist');
        $defaults = (array) $this->rc->config->get('advanced_search_plugin', []);
        if ($this->load_config()) {
            $configured = array_replace($configured, (array) $this->rc->config->get('advanced_search_plugin', []));
        }
        $this->config = array_replace($defaults, $configured);
        $this->rc->config->set('advanced_search_plugin', $this->config);

        $this->register_action('plugin.display_advanced_search', [$this, 'display_advanced_search']);
        $this->register_action('plugin.trigger_search', [$this, 'trigger_search']);
        $this->register_action('plugin.trigger_search_pagination', [$this, 'trigger_search_pagination']);
        $this->register_action('plugin.save_search', [$this, 'save_search']);
        $this->register_action('plugin.delete_search', [$this, 'delete_search']);
        $this->register_action('plugin.get_saved_search', [$this, 'get_saved_search']);
        $this->register_action('plugin.run_saved_search', [$this, 'run_saved_search']);
        $this->register_action('plugin.rename_search', [$this, 'rename_search']);
        $this->register_action('plugin.favorite_search', [$this, 'favorite_search']);

        $file = $this->local_skin_path() . '/advanced_search.css';
        if (is_file($this->home . '/' . $file) || (defined('RCUBE_INSTALL_PATH') && is_file(RCUBE_INSTALL_PATH . $file))) {
            $this->include_stylesheet($file);
        }
        $this->add_texts('localization', true);
        $this->populate_i18n();
        foreach ((array) ($this->config['criteria'] ?? []) as $key => $translation) {
            $translated = $this->gettext($key);
            if ($translated !== $key) {
                $this->config['criteria'][$key] = $translated;
            }
        }
        $this->include_script('advanced_search.js');

        if ('mail' == $this->rc->task) {
            $this->add_hook('imap_search_before', [$this, 'imap_search_before']);
            $this->add_hook('messages_list', [$this, 'messages_list']);
            $this->add_hook('ready', [$this, 'ready']);
            if (empty($this->rc->action)) {
                $this->add_menu_entry();
            }
        } elseif ('settings' == $this->rc->task) {
            $this->add_hook('preferences_list', [$this, 'preferences_list']);
            $this->add_hook('preferences_save', [$this, 'preferences_save']);
            $this->add_hook('preferences_sections_list', [$this, 'preferences_section']);
        }

        $this->add_hook('startup', [$this, 'startup']);
    }

    public function startup($args)
    {
        if (($args['task'] ?? null) !== 'mail') {
            return $args;
        }

        $action = $args['action'] ?? '';
        $search = rcube_utils::get_input_string('_search', rcube_utils::INPUT_GPC);
        if (in_array($action, ['', 'list'], true) && $this->is_search_request($search)
            && ($_SESSION['search_request'] ?? null) === $search
            && isset($_SESSION['av_current_folder']) && is_string($_SESSION['av_current_folder']) && strlen($_SESSION['av_current_folder'])
        ) {
            $_GET['_mbox'] = $_REQUEST['_mbox'] = $_SESSION['av_current_folder'];
        }
        if (in_array($action, ['list', 'search'], true) && !$this->is_search_request($search)) {
            unset($_SESSION['av_refinement_snapshot'], $_SESSION['av_multifolder_truncated']);
            $this->rc->output->set_env('search_request', '');
            $this->rc->output->set_env('advanced_search_show_folder', false);
            $this->rc->output->set_env('advanced_search_folders', []);
            $this->rc->output->set_env('advanced_search_flags', []);
            $this->rc->output->set_env('advanced_search_scope', '');
            $this->rc->output->set_env('advanced_search_flag_filter', false);
            $this->rc->output->set_env('advanced_search_incomplete', false);
            $this->rc->output->set_env('advanced_search_refined', false);
            if ($this->is_search_request($_SESSION['search_request'] ?? null)) {
                $this->rc->output->set_env('search_scope', $this->rc->config->get('search_scope', 'base'));
            }
        }

        // Accept links from older plugin versions without redirecting native Roundcube UIDs.
        foreach (['_uid', '_draft_uid'] as $key) {
            if (isset($_GET[$key]) && is_string($_GET[$key])) {
                $uid = preg_replace('/^(\d+)__MB__[a-f0-9]{32}$/i', '$1', $_GET[$key]);
                $_GET[$key] = $_REQUEST[$key] = $uid;
            }
        }

        // Roundcube opens drafts with a qualified UID in multifolder results, but
        // stores that ID as the draft-save ID and deletes it with a separate folder.
        // Only strip the suffix when it identifies the configured Drafts folder.
        if ($action === 'compose' && isset($_GET['_draft_uid']) && is_string($_GET['_draft_uid'])) {
            $_GET['_draft_uid'] = $_REQUEST['_draft_uid'] = $this->draft_uid($_GET['_draft_uid']);
        } elseif ($action === 'send' && isset($_POST['_draft_saveid']) && is_string($_POST['_draft_saveid'])) {
            $_POST['_draft_saveid'] = $_REQUEST['_draft_saveid'] = $this->draft_uid($_POST['_draft_saveid']);
        }

        return $args;
    }

    private function draft_uid($uid)
    {
        $drafts = $this->rc->config->get('drafts_mbox');
        if (is_string($drafts) && strlen($drafts) && preg_match('/^(\d+)-(.+)$/', $uid, $matches) && $matches[2] === $drafts) {
            return $matches[1];
        }

        return $uid;
    }

    public function ready($args)
    {
        $this->refinement_error = false;
        $search = rcube_utils::get_input_string('_search', rcube_utils::INPUT_GPC);
        if (($args['task'] ?? null) === 'mail' && ($args['action'] ?? null) === 'list'
            && $this->is_search_request($search) && ($_SESSION['search_request'] ?? null) === $search
            && !empty($_SESSION['search'])
            && ($this->boolean_value(rcube_utils::get_input_value('_refresh', rcube_utils::INPUT_GPC)) || !empty($_SESSION['search'][1]->incomplete))
        ) {
            $storage = $this->rc->get_storage();
            $current = $_SESSION['av_current_folder'] ?? ($_SESSION['mbox'] ?? 'INBOX');
            $threading = (array) $this->rc->config->get('message_threading', []);
            $threads = isset($_GET['_threads']) ? $this->boolean_value($_GET['_threads'])
                : ($threading[$current] ?? $this->rc->config->get('default_list_mode', 'list') === 'threads');
            $previous = $_SESSION['search'];
            $storage->set_folder($current);
            $storage->set_threading($threads);
            $storage->set_search_set($previous);
            $refreshed = $storage->refresh_search();
            if ($this->refinement_error) { $storage->set_search_set($previous); }
            else { $_SESSION['search'] = $refreshed; }
        }

        return $args;
    }

    /**
     * Keep Roundcube's folder column and expose folder counts for optional result headers.
     */
    public function messages_list($args)
    {
        $set = $this->rc->storage->get_search_set();
        if (!$set || !is_object($set[1] ?? null)) { return $args; }
        if (!empty($set[1]->multi)) {
            $sorted = $this->sort_multifolder($set[1]);
            if (is_array($sorted)) {
                $page = max(1, (int) $this->rc->storage->get_page());
                $size = max(1, (int) $this->rc->storage->get_pagesize());
                $args['messages'] = array_slice($sorted, ($page - 1) * $size, $size);
            }
        }
        if (!$this->is_search_request($_SESSION['search_request'] ?? null)) { return $args; }

        $options = (array) $this->rc->config->get('advanced_search_display_options', []);
        $show_folder = !empty($options['_show_message_mbox_info']);
        $cols = array_values(array_filter((array) $args['cols'], static function ($col) { return $col !== 'folder'; }));
        if ($show_folder) {
            $cols[] = 'folder';
        }
        $args['cols'] = $cols;
        $_SESSION['list_attrib']['columns'] = $cols;
        $this->rc->output->set_env('advanced_search_show_folder', $show_folder);
        $this->rc->output->set_env('advanced_search_scope', $_SESSION['search_scope'] ?? 'base');
        $flags = $this->search_flag_filters($_SESSION['av_search'] ?? []);
        $this->rc->output->set_env('advanced_search_flag_filter', !empty($flags));
        $this->rc->output->set_env('advanced_search_flags', $flags);
        $this->rc->output->set_env('advanced_search_incomplete', !empty($set[1]->incomplete));
        $this->rc->output->set_env('advanced_search_refined', !empty($_SESSION['av_refinement_parent']));
        if ($this->rc->action === 'list' && !empty($set[1]->incomplete)) {
            $this->rc->output->command('plugin.search_continue', $_SESSION['search_request']);
        }

        $folders = [];
        if (!empty($options['_show_message_label_header'])) {
            $result = $set[1];
            $subsets = !empty($result->multi) ? $result->sets : [$result];
            foreach ($subsets as $subset) {
                $folder = $subset->get_parameters('MAILBOX');
                if (is_string($folder) && strlen($folder)) {
                    $folders[] = [
                        'folder' => $folder,
                        'name' => rcmail_action_mail_index::localize_foldername($folder, true),
                        'count' => $subset->count_messages(),
                    ];
                }
            }
        }
        $this->rc->output->set_env('advanced_search_folders', $folders);

        return $args;
    }

    /**
     * Roundcube's multifolder sorting fetches at most 1,000 headers per folder and
     * serializes only that aggregate index. Rebuild it from all folder UIDs when
     * needed so pagination and later refinements retain the complete result.
     */
    private function sort_multifolder($result)
    {
        if (!is_object($result) || empty($result->multi) || !empty($result->incomplete)
            || !method_exists($result, 'get') || !method_exists($result, 'get_parameters') || !method_exists($result, 'set_message_index')) { return null; }
        $sort = rcmail_action_mail_index::sort_column();
        $order = rcmail_action_mail_index::sort_order() ?: 'ASC';
        if (!$sort) { return null; }
        $large = [];
        $total = 0;
        foreach ((array) ($result->sets ?? []) as $set) {
            if (!is_object($set) || !method_exists($set, 'get_parameters') || !method_exists($set, 'get') || !method_exists($set, 'count_messages')) { return null; }
            $folder = $set->get_parameters('MAILBOX');
            $count = $set->count_messages();
            $total += $count;
            if ($count > self::MULTIFOLDER_SORT_LIMIT) { $large[] = $folder; }
        }
        if (!$large) { return null; }
        $index = $result->get();
        if (!is_array($index)) { return null; }
        $full = count($index) === $total;
        if ($full && $result->get_parameters('SORT') === $sort) {
            if ($result->get_parameters('ORDER') !== $order && method_exists($result, 'revert')) { $result->revert(); }
            unset($_SESSION['av_multifolder_truncated']);
            return null;
        }
        $storage = $this->rc->get_storage();
        if (!method_exists($storage, 'fetch_headers') || !method_exists('rcube_imap_generic', 'sortHeaders')) {
            $_SESSION['av_multifolder_truncated'] = ['request' => $_SESSION['search_request'] ?? null, 'folders' => $large];
            return null;
        }
        $headers = [];
        $missing = [];
        foreach ((array) $result->sets as $set) {
            $folder = $set->get_parameters('MAILBOX');
            $uids = $set->get();
            if (!is_array($uids) || !$this->valid_folder($folder) || $folder === '') { $_SESSION['av_multifolder_truncated'] = ['request' => $_SESSION['search_request'] ?? null, 'folders' => $large]; return null; }
            foreach (array_chunk($uids, self::MULTIFOLDER_HEADER_CHUNK) as $chunk) {
                $fetched = $storage->fetch_headers($folder, $chunk);
                if (!is_array($fetched)) { $_SESSION['av_multifolder_truncated'] = ['request' => $_SESSION['search_request'] ?? null, 'folders' => $large]; return null; }
                $found = [];
                foreach ($fetched as $header) {
                    if (!is_object($header) || !isset($header->uid)) { continue; }
                    $header->folder = $folder;
                    $found[$header->uid] = true;
                    $headers[] = $header;
                }
                foreach ($chunk as $uid) {
                    if (!isset($found[$uid])) { $missing[] = (object) ['uid' => $uid, 'folder' => $folder]; }
                }
            }
        }
        if (!$headers && $total) {
            $_SESSION['av_multifolder_truncated'] = ['request' => $_SESSION['search_request'] ?? null, 'folders' => $large];
            return null;
        }
        $headers = array_values(rcube_imap_generic::sortHeaders($headers, $sort, $order));
        $result->set_message_index(array_merge($headers, $missing), $sort, $order);
        unset($_SESSION['av_multifolder_truncated']);
        return $headers;
    }

    /**
     * This function populates an array with localization texts.
     * This is needed as ew are using a lot of localizations from core.
     * The core localizations are not avalable directly in JS.
     *
     * @return null
     */
    private function populate_i18n()
    {
        $core = ['advsearch', 'search', 'resetsearch', 'addfield', 'delete', 'cancel'];

        foreach ($core as $label) {
            $this->i18n_strings[$label] = $this->rc->gettext($label);
        }

        $local = ['in', 'and', 'or', 'not', 'where', 'exclude', 'andsubfolders', 'allfolders', 'save_the_search', 'has_been_saved', 'deletesearch', 'has_been_deleted'];

        foreach ($local as $label) {
            $this->i18n_strings[$label] = $this->gettext($label);
        }
    }

    /**
     * This adds a button into the configured menu to use the advanced search.
     *
     * @return null
     */
    public function add_menu_entry()
    {
        $label = $this->gettext('search_within_results');
        $this->api->add_content(html::tag('a', [
            'href' => '#', 'class' => 'button icon advanced-search-within', 'style' => 'display:none',
            'title' => $label, 'aria-label' => $label,
        ], html::span('inner', rcube::Q($label))), 'listcontrols');
        $displayOptions = $this->rc->config->get('advanced_search_display_options', []);
        $target_menu = (isset($displayOptions['target_menu']) && !empty($displayOptions['target_menu'])) ? $displayOptions['target_menu'] : ($this->config['target_menu'] ?? 'messagemenu');
        if ('toolbar' != $target_menu) {
            $this->api->add_content(
                html::tag(
                    'li',
                    null,
                    $this->api->output->button(
                        [
                            'command' => 'plugin.advanced_search',
                            'label' => 'advsearch',
                            'type' => 'link',
                            'classact' => 'icon advanced_search active',
                            'class' => 'icon advanced_search',
                            'innerclass' => 'icon advanced_search',
                        ]
                    )
                ),
                $target_menu
            );
        } else {
            $this->api->add_content(
                $this->api->output->button(
                    [
                        'command' => 'plugin.advanced_search',
                        'label' => 'search',
                        'type' => 'link',
                        'class' => 'button advanced_search',
                        'classact' => 'button advanced_search',
                        'classsel' => 'button advanced_search pressed',
                        'title' => 'advsearch',
                        'innerclass' => 'inner',
                    ]
                ),
                $target_menu
            );
        }
    }

    /**
     * This function quotes some specific values based on their data type.
     *
     * @param mixed $input The value to get quoted
     * @param mixed $value
     *
     * @return The quoted value
     */
    public function quote($value)
    {
        return is_string($value) ? rcube_imap_generic::escape($value, true) : $value;
    }

    private function boolean_value($value)
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    private function valid_folder($folder)
    {
        return is_string($folder) && strlen($folder) <= 1024 && !preg_match('/[\x00-\x1F\x7F]/', $folder);
    }

    private function search_flag_filters($parts)
    {
        $flags = [];
        foreach ((array) $parts as $part) {
            if (!is_array($part) || $this->boolean_value($part['excluded'] ?? false)) { continue; }
            if (($part['type'] ?? null) === 'group') {
                if (!$this->boolean_value($part['not'] ?? false)) {
                    $flags = array_merge($flags, $this->search_flag_filters($part['children'] ?? []));
                }
            } elseif (in_array($part['filter'] ?? null, (array) ($this->config['flag_criteria'] ?? []), true)
                && !in_array($part['filter'], self::ATTACHMENT_CRITERIA, true)) {
                $flags[] = $part['filter'];
            }
        }
        return array_values(array_unique($flags));
    }

    private function normalize_quick_headers($headers)
    {
        if (is_string($headers)) {
            $headers = explode(',', $headers);
        } elseif (is_array($headers)) {
            $values = [];
            foreach ($headers as $key => $value) {
                $values[] = is_int($key) ? $value : $key;
            }
            $headers = $values;
        } else {
            $headers = [];
        }

        $normalized = [];
        foreach ($headers as $header) {
            if (!is_string($header)) { continue; }
            $header = strtolower(trim($header));
            if (in_array($header, self::QUICK_HEADERS, true) && !in_array($header, $normalized, true)) {
                $normalized[] = $header;
            }
        }
        return $normalized ?: ['subject'];
    }

    private function quick_header_label($header)
    {
        $fallback = ['subject' => 'Subject', 'from' => 'From', 'to' => 'To', 'cc' => 'Cc', 'bcc' => 'Bcc', 'replyto' => 'Reply-To', 'followupto' => 'Followup-To', 'body' => 'Body', 'text' => 'Entire message'][$header] ?? ucfirst($header);
        $key = $header === 'text' ? 'msgtext' : $header;
        $translated = $this->rc->gettext($key);
        return $translated === $key || $translated === '[' . $key . ']' ? $fallback : $translated;
    }

    private function quick_search_modifiers()
    {
        $mods = $this->rc->config->get('search_mods');
        if (empty($mods)) {
            $mods = ['*' => ['subject' => 1, 'from' => 1]];
            foreach (['sent', 'drafts'] as $type) {
                $configured = $this->rc->config->get($type . '_mbox');
                if (is_string($configured) && $configured !== '') {
                    $mods[$configured] = ['subject' => 1, 'to' => 1];
                }
            }
        }
        return is_array($mods) ? $mods : [];
    }

    private function quick_search_headers($folder = null, $requested = null)
    {
        if ($requested !== null) {
            return $this->normalize_quick_headers($requested);
        }

        $folder = $folder ?: $this->rc->get_storage()->get_folder() ?: 'INBOX';
        $mods = $this->quick_search_modifiers();
        $selected = array_key_exists($folder, $mods) ? $mods[$folder] : ($mods['*'] ?? []);
        return $this->normalize_quick_headers($selected);
    }

    private function normalize_search_parts($input, $depth = 0, &$count = 0)
    {
        if (!is_array($input) || $depth > self::MAX_GROUP_DEPTH || count($input) > 100) { return false; }
        $parts = [];
        foreach ($input as $part) {
            if (++$count > 100 || !is_array($part)) { return false; }
            $method = $part['method'] ?? 'and';
            if (!is_string($method) || !in_array(strtolower($method), ['and', 'or'], true)) { return false; }
            $not = $this->boolean_value($part['not'] ?? false) ? 'true' : 'false';
            $excluded = $this->boolean_value($part['excluded'] ?? false) ? 'true' : 'false';
            if (($part['type'] ?? null) === 'group') {
                $children = $this->normalize_search_parts($part['children'] ?? null, $depth + 1, $count);
                if ($children === false) { return false; }
                $parts[] = ['type' => 'group', 'method' => strtolower($method), 'not' => $not, 'excluded' => $excluded, 'children' => $children];
                continue;
            }
            if (!isset($part['filter']) || !is_string($part['filter'])) { return false; }
            $filter = strtoupper(trim($part['filter']));
            if (!array_key_exists($filter, (array) ($this->config['criteria'] ?? []))
                && !in_array($filter, array_merge(['QUICK_SEARCH', 'SUBJECT_OR_FROM'], self::ATTACHMENT_CRITERIA, self::RANGE_CRITERIA), true)) { return false; }
            $value = $part['filter-val'] ?? '';
            if (!is_scalar($value) || strlen((string) $value) > 4096 || strpos((string) $value, "\0") !== false) { return false; }
            $parts[] = [
                'filter' => $filter,
                'filter-val' => preg_replace('/[\r\n]+/', ' ', (string) $value),
                'method' => strtolower($method),
                'not' => $not,
                'excluded' => $excluded,
            ];
        }
        return $parts;
    }

    private function normalize_folder_scope($folder, $folders = [], $sub = false, $exclude_trash = false, $exclude_spam = false)
    {
        if (!is_string($folder) || ($folder !== '' && !$this->valid_folder($folder))) { return false; }
        if (!is_array($folders) || count($folders) > 100) { return false; }
        $selected = [];
        foreach ($folders as $name) {
            if (!$this->valid_folder($name) || $name === '' || $name === 'all') { return false; }
            if (!in_array($name, $selected, true)) { $selected[] = $name; }
        }
        if ($folder === 'all') { $selected = []; }
        elseif ($selected) { $folder = $selected[0]; }
        return [
            'folder' => $folder !== '' ? $folder : ($this->rc->get_storage()->get_folder() ?: 'INBOX'),
            'folders' => $selected,
            'sub_folders' => $this->boolean_value($sub) ? 'true' : 'false',
            'exclude_trash' => $this->boolean_value($exclude_trash) ? 'true' : 'false',
            'exclude_spam' => $this->boolean_value($exclude_spam) ? 'true' : 'false',
        ];
    }

    private function folder_headers_input($input)
    {
        if (is_string($input) && strlen($input) <= 32768) { $input = json_decode($input, true); }
        if (!is_array($input) || count($input) > 100) { return []; }
        $headers = [];
        foreach ($input as $folder => $value) {
            if (is_string($folder) && $this->valid_folder($folder) && $folder !== 'all' && (is_string($value) || is_array($value))) {
                $headers[$folder] = $this->normalize_quick_headers($value);
            }
        }
        return $headers;
    }

    private function folder_excluded($folder, $scope)
    {
        $delimiter = $this->rc->get_storage()->get_hierarchy_delimiter();
        $types = [];
        if ($this->boolean_value($scope['exclude_trash'] ?? false)) {
            $types = array_merge($types, ['Trash', $this->rc->config->get('trash_mbox')]);
        }
        if ($this->boolean_value($scope['exclude_spam'] ?? false)) {
            $types = array_merge($types, ['Junk', 'Spam', $this->rc->config->get('junk_mbox'), $this->rc->config->get('spam_mbox')]);
        }
        foreach (array_unique(array_filter($types, 'is_string')) as $name) {
            if ($name !== '' && (strcasecmp($folder, $name) === 0 || ($delimiter && strncasecmp($folder, $name . $delimiter, strlen($name . $delimiter)) === 0))) { return true; }
        }
        return false;
    }

    private function parse_search_date($value)
    {
        $value = trim($value);
        if ($value === '' || strlen($value) > 64) { return false; }
        $format = $this->rc->config->get('date_format', 'Y-m-d');
        $formats = array_unique([$format, strtr($format, ['d' => 'j']), strtr($format, ['m' => 'n']), strtr($format, ['d' => 'j', 'm' => 'n']), 'Y-m-d']);
        foreach ($formats as $candidate) {
            if (!is_string($candidate) || $candidate === '') { continue; }
            $parsed = DateTimeImmutable::createFromFormat('!' . $candidate, $value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($parsed && (!$errors || (!$errors['warning_count'] && !$errors['error_count'])) && $parsed->format($candidate) === $value) { return $parsed; }
        }
        return false;
    }

    private function date_bounds($value, $now = null)
    {
        $value = trim($value);
        if (in_array($value, self::DATE_PRESETS, true)) {
            $now = $now ?: new DateTimeImmutable('today');
            switch ($value) {
                case 'today': return [$now, $now];
                case 'last7': return [$now->modify('-6 days'), $now];
                case 'last30': return [$now->modify('-29 days'), $now];
                case 'last90': return [$now->modify('-89 days'), $now];
                case 'thismonth': return [$now->modify('first day of this month'), $now->modify('last day of this month')];
                case 'lastmonth': return [$now->modify('first day of last month'), $now->modify('last day of last month')];
                case 'thisyear': return [$now->setDate((int) $now->format('Y'), 1, 1), $now->setDate((int) $now->format('Y'), 12, 31)];
                case 'lastyear': return [$now->setDate((int) $now->format('Y') - 1, 1, 1), $now->setDate((int) $now->format('Y') - 1, 12, 31)];
                case 'older1year': return [null, $now->modify('-1 year -1 day')];
            }
        }
        if (strpos($value, '..') === false) {
            $date = $this->parse_search_date($value);
            return $date ? [$date, $date] : false;
        }
        $bounds = explode('..', $value);
        if (count($bounds) !== 2) { return false; }
        $start = trim($bounds[0]);
        $end = trim($bounds[1]);
        if ($start === '' && $end === '') { return false; }
        $start = $start === '' ? null : $this->parse_search_date($start);
        $end = $end === '' ? null : $this->parse_search_date($end);
        if ($start === false || $end === false || ($start && $end && $start > $end)) { return false; }
        return [$start, $end];
    }

    private function imap_date($date)
    {
        $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
        return $this->quote($date->format('d') . '-' . $months[(int) $date->format('n') - 1] . '-' . $date->format('Y'));
    }

    private function range_command($filter, $value)
    {
        $bounds = $this->date_bounds($value);
        if ($bounds === false) { return 0; }
        $prefix = $filter === 'SENT_DATE_RANGE' ? 'SENT' : '';
        $commands = [];
        if ($bounds[0]) { $commands[] = $prefix . 'SINCE ' . $this->imap_date($bounds[0]); }
        if ($bounds[1]) { $commands[] = $prefix . 'BEFORE ' . $this->imap_date($bounds[1]->modify('+1 day')); }
        return ['command' => implode(' ', $commands), 'group' => count($commands) > 1];
    }

    private function attachment_command()
    {
        if (is_callable(['rcmail_action_mail_index', 'search_has_attachment'])) { return rcmail_action_mail_index::search_has_attachment(); }
        $types = ['application/', 'multipart/mixed', 'multipart/signed', 'multipart/report'];
        $command = ltrim(str_repeat(' OR', count($types)));
        foreach ($types as $type) { $command .= ' HEADER Content-Type ' . rcube_imap_generic::escape($type); }
        return $command . ' KEYWORD $HasAttachment NOT KEYWORD $HasNoAttachment';
    }

    private function size_value($value)
    {
        $value = trim($value);
        if (!preg_match('/^(\d+(?:\.\d+)?)\s*(B|[KMG](?:B)?)?$/i', $value, $matches)) {
            return false;
        }
        $unit = strtoupper($matches[2] ?? '');
        $factor = ['' => 1, 'B' => 1, 'K' => 1024, 'KB' => 1024, 'M' => 1048576, 'MB' => 1048576, 'G' => 1073741824, 'GB' => 1073741824][$unit];
        $size = (float) $matches[1] * $factor;
        if ($size > 4294967295 || floor($size) != $size) {
            return false;
        }

        return (string) (int) $size;
    }

    /**
     * Split subject text on unquoted whitespace. Quoted phrases stay together;
     * embedded literal quotes and escaped quotes are preserved for IMAP escaping.
     *
     * @param string $value
     *
     * @return array
     */
    private function subject_terms($value)
    {
        $terms = [];
        $token = '';
        $quoted = false;
        $length = strlen($value);
        $flush = static function () use (&$terms, &$token) {
            if ($token !== '') {
                $term = $token;
                if (strlen($term) > 1 && $term[0] === '"' && substr($term, -1) === '"') {
                    $term = substr($term, 1, -1);
                }
                $term = str_replace('\\"', '"', $term);
                if ($term !== '') {
                    $terms[] = $term;
                }
            }
            $token = '';
        };

        for ($i = 0; $i < $length; $i++) {
            $char = $value[$i];
            if ($char === '\\' && $i + 1 < $length && ($value[$i + 1] === '"' || $value[$i + 1] === '\\')) {
                $token .= $char . $value[++$i];
                continue;
            }
            if ($char === '"') {
                if ($quoted) {
                    $quoted = false;
                } else {
                    $closing = $i + 1;
                    for (; $closing < $length; $closing++) {
                        if ($value[$closing] === '\\' && $closing + 1 < $length && ($value[$closing + 1] === '"' || $value[$closing + 1] === '\\')) {
                            $closing++;
                        } elseif ($value[$closing] === '"') {
                            break;
                        }
                    }
                    $quoted = $closing < $length;
                }
                $token .= $char;
            } elseif (!$quoted && strpos(" \t\n\r\v\f", $char) !== false) {
                $flush();
            } else {
                $token .= $char;
            }
        }
        $flush();

        return $terms;
    }

    private function quick_header_command($header, $escaped)
    {
        switch ($header) {
            case 'body':
                return ['command' => 'BODY ' . $escaped, 'group' => false];
            case 'text':
                return ['command' => 'TEXT ' . $escaped, 'group' => false];
            case 'replyto':
                return ['command' => 'OR HEADER REPLY-TO ' . $escaped . ' HEADER MAIL-REPLY-TO ' . $escaped, 'group' => true];
            case 'followupto':
                return ['command' => 'OR HEADER FOLLOWUP-TO ' . $escaped . ' HEADER MAIL-FOLLOWUP-TO ' . $escaped, 'group' => true];
            default:
                return ['command' => 'HEADER ' . strtoupper($header) . ' ' . $escaped, 'group' => false];
        }
    }

    private function quick_term_command($headers, $escaped)
    {
        $commands = [];
        foreach ($headers as $header) {
            $commands[] = $this->quick_header_command($header, $escaped);
        }
        if (count($commands) === 1) {
            return $commands[0];
        }

        $operands = [];
        foreach ($commands as $part) {
            $operands[] = $part['group'] ? '(' . $part['command'] . ')' : $part['command'];
        }
        return ['command' => str_repeat('OR ', count($commands) - 1) . implode(' ', $operands), 'group' => true];
    }

    /**
     * This function generates the IMAP compatible search query based on the request data (by javascript).
     *
     * @param array $search_part The raw criterion sent by JavaScript
     * @param array $quick_headers Native quick-search headers for the selected folder
     *
     * @return array|int
     */
    private function process_search_part($search_part, $quick_headers = [])
    {
        $filter = $search_part['filter'];
        $value = $search_part['filter-val'];
        $flag = in_array($filter, (array) ($this->config['flag_criteria'] ?? []), true) || in_array($filter, self::ATTACHMENT_CRITERIA, true);
        if (!$flag && trim($value) === '') {
            return 1;
        }

        $negated = $this->boolean_value($search_part['not']);
        if (in_array($filter, self::ATTACHMENT_CRITERIA, true)) {
            $command = $this->attachment_command();
            $negated = $filter === 'NO_ATTACHMENT' ? !$negated : $negated;
            return ['command' => $negated ? 'NOT (' . $command . ')' : $command, 'group' => !$negated];
        }
        if (in_array($filter, self::RANGE_CRITERIA, true)) {
            $range = $this->range_command($filter, $value);
            if ($range === 0) { return 0; }
            if ($negated) { $range = ['command' => 'NOT ' . ($range['group'] ? '(' . $range['command'] . ')' : $range['command']), 'group' => false]; }
            return $range;
        }
        // This equivalent spelling prevents Roundcube's skip_deleted option from
        // implicitly adding UNDELETED to an explicit search for deleted messages.
        if ($filter === 'DELETED') {
            return ['command' => $negated ? 'UNDELETED' : 'NOT UNDELETED', 'group' => false];
        }

        if (in_array($filter, ['SUBJECT', 'SUBJECT_OR_FROM', 'QUICK_SEARCH'], true)) {
            $terms = $this->subject_terms($value);
            if (!$terms) {
                return 1;
            }
            $headers = $filter === 'SUBJECT' ? ['subject'] : ($filter === 'SUBJECT_OR_FROM' ? ['subject', 'from'] : $quick_headers);
            $headers = $this->normalize_quick_headers($headers);
            $commands = [];
            $group = false;
            foreach ($terms as $term) {
                $escaped = rcube_imap_generic::escape($term);
                // Roundcube's quick search uses HEADER SUBJECT, including for repeated
                // subject headers; IMAP SUBJECT can inspect only the envelope subject.
                $term_command = $this->quick_term_command($headers, $escaped);
                $commands[] = $term_command['command'];
                $group = $group || $term_command['group'];
            }
            $command = implode(' ', $commands);
            $group = $group || count($commands) > 1;
            if ($negated) {
                $command = 'NOT ' . ($group ? '(' . $command . ')' : $command);
                $group = false;
            }
            return ['command' => $command, 'group' => $group];
        }

        $command = $negated ? 'NOT ' : '';
        $command .= $filter;
        if ($flag) {
            return ['command' => $command, 'group' => false];
        }

        if (in_array($filter, (array) ($this->config['date_criteria'] ?? []), true)) {
            $value = trim($value);
            if (in_array($value, self::DATE_PRESETS, true)) {
                $bounds = $this->date_bounds($value);
                if (in_array($filter, ['ON', 'SENTON'], true)) {
                    $range = $this->range_command($filter === 'SENTON' ? 'SENT_DATE_RANGE' : 'DATE_RANGE', $value);
                    if ($negated) { $range = ['command' => 'NOT (' . $range['command'] . ')', 'group' => false]; }
                    return $range;
                }
                if (in_array($filter, ['SINCE', 'SENTSINCE'], true)) {
                    if (!$bounds[0]) { return 0; }
                    $date = $bounds[0];
                } else {
                    if (!$bounds[1]) { return 0; }
                    $date = $bounds[1]->modify('+1 day');
                }
            } else {
                $date = $this->parse_search_date($value);
                if (!$date) { return 0; }
            }
            $command .= ' ' . $this->imap_date($date);
        } elseif (in_array($filter, ['LARGER', 'SMALLER'], true)) {
            $size = $this->size_value($value);
            if ($size === false) {
                return 0;
            }
            $command .= ' ' . $size;
        } elseif (in_array($filter, (array) ($this->config['email_criteria'] ?? []), true)) {
            $value = trim($value, " \t,");
            if ($value === '') {
                return 1;
            }
            $command .= ' ' . $this->quote($value);
        } else {
            $command .= ' ' . $this->quote($value);
        }

        return ['command' => $command, 'group' => false];
    }

    /**
     * This function generates the IMAP compatible search query based on the request data (by javascript).
     *
     * @param array $input The raw criteria data sent by javascript
     * @param array|string|null $quick_headers Native quick-search fields for the selected folder
     *
     * @return The final search command
     */
    public function get_search_query($input, $quick_headers = null)
    {
        $parts = $this->normalize_search_parts($input);
        if ($parts === false) { return 0; }
        if ($quick_headers !== null) {
            $quick_headers = $this->normalize_quick_headers($quick_headers);
        } else {
            $quick_headers = $this->has_quick_search($parts) ? $this->quick_search_headers() : [];
        }
        $expression = $this->compile_search_parts($parts, $quick_headers);
        return $expression === 0 ? 0 : $expression['command'];
    }

    private function compile_search_parts($parts, $quick_headers)
    {
        $commands = [];
        foreach ($parts as $part) {
            if ($this->boolean_value($part['excluded'])) { continue; }
            if (($part['type'] ?? null) === 'group') {
                $command = $this->compile_search_parts($part['children'], $quick_headers);
                if ($command === 0) { return 0; }
                if ($command['command'] === '') { continue; }
                if ($this->boolean_value($part['not'])) {
                    $command = ['command' => 'NOT ' . ($command['group'] ? '(' . $command['command'] . ')' : $command['command']), 'group' => false];
                }
            } else {
                $command = $this->process_search_part($part, $quick_headers);
                if ($command === 0) { return 0; }
                if ($command === 1) { continue; }
            }
            $commands[] = ['method' => $part['method'], 'command' => $command['command'], 'group' => $command['group']];
        }
        return $this->build_search_expression($commands);
    }

    /**
     * This function converts the preconfigured query parts (as array) into an IMAP compatible string.
     *
     * @param array $command_array An array containing the advanced search criteria
     *
     * @return The command string
     */
    private function build_search_string($command_array)
    {
        return $this->build_search_expression($command_array)['command'];
    }

    private function build_search_expression($command_array)
    {
        $groups = [];
        $group = [];
        foreach ($command_array as $part) {
            if ($part['method'] === 'or' && $group) {
                $group[] = $part;
            } else {
                if ($group) {
                    $groups[] = $group;
                }
                $group = [$part];
            }
        }
        if ($group) {
            $groups[] = $group;
        }

        $commands = [];
        foreach ($groups as $group) {
            $right = array_pop($group);
            $command = $right['command'];
            $right_group = $right['group'];
            while ($group) {
                $left = array_pop($group);
                $left_command = $left['group'] ? '(' . $left['command'] . ')' : $left['command'];
                $right_command = $right_group ? '(' . $command . ')' : $command;
                $command = 'OR ' . $left_command . ' ' . $right_command;
                $right_group = true;
            }
            $commands[] = ['command' => $command, 'group' => $right_group];
        }

        // IMAP implicitly ANDs adjacent criteria; parentheses preserve OR groups.
        return ['command' => implode(' ', array_column($commands, 'command')), 'group' => count($commands) > 1 || (isset($commands[0]) && $commands[0]['group'])];
    }

    /**
     * This functions sends the initial data to the client side where a form (in dialog) is built for the advanced search.
     *
     * @return null
     */
    public function display_advanced_search()
    {
        $ret = ['html' => $this->generate_searchbox(),
            'row' => $this->add_row(),
            'group' => $this->add_group(),
            'saved_searches' => $this->get_saved_search_names(),
            'saved_favorites' => $this->get_saved_search_names(true),
            'title' => $this->i18n_strings['advsearch'],
            'date_criteria' => array_values(array_unique(array_merge((array) ($this->config['date_criteria'] ?? []), self::RANGE_CRITERIA))),
            'flag_criteria' => array_values(array_unique(array_merge((array) ($this->config['flag_criteria'] ?? []), self::ATTACHMENT_CRITERIA))),
            'range_criteria' => self::RANGE_CRITERIA,
            'attachment_criteria' => self::ATTACHMENT_CRITERIA,
            'date_presets' => self::DATE_PRESETS,
            'email_criteria' => $this->config['email_criteria'] ?? [],
            'size_criteria' => $this->config['size_criteria'] ?? ['LARGER', 'SMALLER'],
            'default_criterion' => $this->config['default_criterion'] ?? 'QUICK_SEARCH',
            'quick_current_folder' => $this->rc->get_storage()->get_folder() ?: 'INBOX',
            'quick_headers' => $this->quick_search_headers($this->rc->get_storage()->get_folder()),
            'quick_mods' => $this->quick_search_modifiers(),
            'quick_header_labels' => array_combine(self::QUICK_HEADERS, array_map([$this, 'quick_header_label'], self::QUICK_HEADERS)), ];

        $this->rc->output->command('plugin.show', $ret);
        $this->rc->output->send();
    }

    public function generate_searchbox()
    {
        $search_button = new html_inputfield(['type' => 'submit', 'name' => 'search', 'class' => 'button mainaction', 'value' => $this->i18n_strings['search']]);
        $reset_button = new html_inputfield(['type' => 'reset', 'name' => 'reset', 'class' => 'button reset', 'value' => $this->i18n_strings['resetsearch']]);
        $save_button = html::tag('input', ['type' => 'button', 'name' => 'save_the_search', 'id' => 'save_the_search', 'class' => 'button save_search', 'value' => $this->i18n_strings['save_the_search']]);
        $delete_button = new html_inputfield(['type' => 'button', 'name' => 'delete', 'style' => 'display: none;', 'class' => 'button delete_search', 'value' => $this->i18n_strings['deletesearch']]);
        $layout_table = new html_table(['class' => 'adv-search-table']);
        $folderConfig = ['name' => 'folder', 'id' => 'advanced-search-folder'];
        $multiConfig = ['name' => 'folders[]', 'id' => 'advanced-search-folders', 'multiple' => 'multiple', 'size' => 5];
        $folder_primary = html::tag('div', ['class' => 'adv-search-folder-primary'],
            html::label('advanced-search-folder', rcube::Q($this->i18n_strings['in']) . ':') .
            $this->folder_selector($folderConfig)->show($this->rc->storage->get_folder())
        );
        $folder_switches = html::tag('div', ['class' => 'adv-search-folder-switches'],
            html::tag('label', ['class' => 'sub-folders'],
                html::tag('input', ['type' => 'checkbox', 'name' => 'subfolder']) . ' ' . rcube::Q($this->i18n_strings['andsubfolders'])
            ) .
            html::tag('label', ['class' => 'adv-search-multiple'],
                html::tag('input', ['type' => 'checkbox', 'name' => 'multiple_folders']) . ' ' . rcube::Q($this->gettext('multiple_folders'))
            )
        );
        $folder_list = html::tag('div', ['class' => 'adv-search-folder-list', 'style' => 'display:none'],
            html::label('advanced-search-folders', rcube::Q($this->gettext('select_folders')) . ':') .
            $this->folder_selector($multiConfig, false)->show([])
        );
        $folder_exclusions = html::tag('div', ['class' => 'adv-search-folder-exclusions'],
            html::tag('label', ['class' => 'adv-search-exclude-trash'],
                html::tag('input', ['type' => 'checkbox', 'name' => 'exclude_trash']) . ' ' . rcube::Q($this->gettext('exclude_trash'))
            ) .
            html::tag('label', ['class' => 'adv-search-exclude-spam'],
                html::tag('input', ['type' => 'checkbox', 'name' => 'exclude_spam']) . ' ' . rcube::Q($this->gettext('exclude_spam'))
            )
        );
        $layout_table->add_row(['class' => 'adv-search-folder']);
        $layout_table->add(['class' => 'adv-search-folder-options', 'colspan' => 2],
            html::tag('div', ['class' => 'adv-search-folder-layout'],
                html::tag('div', ['class' => 'adv-search-folder-main'], $folder_primary . $folder_switches) . $folder_list . $folder_exclusions
            )
        );
        $layout_table->add_row(['class' => 'adv-search-criteria-heading']);
        $layout_table->add(['colspan' => 2], html::span('adv-search-where', rcube::Q($this->i18n_strings['where'])));
        $first_row = $this->add_row(true);
        $layout_table->add_row(['class' => 'adv-search-criteria']);
        $layout_table->add(['class' => 'adv-search-and-or'], null);
        $layout_table->add(['class' => 'adv-search-fields'], $first_row);
        $layout_table->add_row(['class' => 'adv-search-actions']);
        $layout_table->add(['class' => 'adv-search-bottom-action'], $search_button->show());
        $group_button = html::tag('button', ['type' => 'button', 'name' => 'add_group', 'class' => 'button add_group'], rcube::Q($this->gettext('add_group')));
        $within_button = html::tag('button', ['type' => 'button', 'name' => 'search_within', 'class' => 'button search_within', 'style' => 'display:none'], rcube::Q($this->gettext('search_within_results')));
        $new_button = html::tag('button', ['type' => 'button', 'name' => 'new_search', 'class' => 'button new_search', 'style' => 'display:none'], rcube::Q($this->gettext('new_search')));
        $layout_table->add(['class' => 'adv-search-secondary-actions'], html::tag('div', ['class' => 'adv-search-action-buttons'],
            $save_button . $reset_button->show() . $delete_button->show() . $group_button . $within_button . $new_button
        ));

        $native_fields = array_map([$this, 'quick_header_label'], $this->quick_search_headers($this->rc->get_storage()->get_folder()));
        $table = html::tag('table', ['class' => 'adv-search-table'],
            html::tag('colgroup', null, html::tag('col', ['class' => 'adv-search-operator-column']) . html::tag('col')) .
            html::tag('tbody', null, $layout_table->show(['rowsonly' => true]))
        );
        return html::tag(
            'div',
            ['id' => 'adsearch-popup'],
            html::tag(
                'form',
                ['method' => 'post', 'action' => '#'],
                $table
                    . html::tag('p', ['class' => 'adv-search-refinement', 'aria-live' => 'polite', 'style' => 'display:none'], rcube::Q($this->gettext('refinement_hint')))
                    . html::tag('p', ['class' => 'adv-search-hint'], rcube::Q($this->gettext('subject_search_hint')))
                    . html::tag('p', ['class' => 'adv-search-native-fields', 'aria-live' => 'polite'], rcube::Q($this->gettext('quick_search_fields') . ' ' . implode(', ', $native_fields)))
                    . html::tag('p', ['class' => 'adv-search-preview', 'aria-live' => 'polite'], html::tag('strong', null, rcube::Q($this->gettext('criteria_preview')) . ': ') . html::tag('span', null, rcube::Q($this->gettext('preview_empty'))))
            )
        );
    }

    /**
     * This function is used to render the html of the advanced search form and also
     * the later following rows are created by this function.
     *
     * @param array $folders Array of folders
     * @param bool  $first   True if form gets created, False to create a new row
     *
     * @return string The final html
     */
    public function add_row($first = false)
    {
        $row_html = '';
        $optgroups = '';

        $criteria = (array) ($this->config['criteria'] ?? []);
        $criteria['QUICK_SEARCH'] = $criteria['QUICK_SEARCH'] ?? $this->gettext('QUICK_SEARCH');
        $criteria['SUBJECT_OR_FROM'] = $criteria['SUBJECT_OR_FROM'] ?? $this->gettext('SUBJECT_OR_FROM');
        foreach (array_merge(self::ATTACHMENT_CRITERIA, self::RANGE_CRITERIA) as $key) { $criteria[$key] = $criteria[$key] ?? $this->gettext($key); }
        $preferred = (array) ($this->config['prefered_criteria'] ?? []);
        if (!in_array('QUICK_SEARCH', $preferred, true)) { array_unshift($preferred, 'QUICK_SEARCH'); }
        if (!in_array('SUBJECT_OR_FROM', $preferred, true)) { $preferred[] = 'SUBJECT_OR_FROM'; }
        $default = $this->config['default_criterion'] ?? 'QUICK_SEARCH';
        if (!isset($criteria[$default])) { $default = 'QUICK_SEARCH'; }
        $selected = false;
        $all_criteria = [
            $this->gettext('Common') => $preferred,
            $this->gettext('Addresses') => $this->config['email_criteria'] ?? [],
            $this->gettext('Dates') => array_values(array_unique(array_merge((array) ($this->config['date_criteria'] ?? []), self::RANGE_CRITERIA))),
            $this->gettext('Flags') => array_values(array_unique(array_merge((array) ($this->config['flag_criteria'] ?? []), self::ATTACHMENT_CRITERIA))),
            $this->gettext('Other') => $this->config['other_criteria'] ?? [],
        ];

        foreach ($all_criteria as $label => $specific_criteria) {
            $options = '';
            foreach ((array) $specific_criteria as $value) {
                if (isset($criteria[$value])) {
                    $attributes = ['value' => $value];
                    if (!$selected && $value === $default) { $attributes['selected'] = 'selected'; $selected = true; }
                    $options .= html::tag('option', $attributes, rcube::Q($criteria[$value]));
                }
            }
            if ($options !== '') {
                $optgroups .= html::tag('optgroup', ['label' => $label], $options);
            }
        }

        $field = html::tag('select', ['name' => 'filter', 'aria-label' => $this->gettext('searchcriteria')], $optgroups);
        $value = html::tag('input', ['type' => 'text', 'name' => 'filter-val', 'aria-label' => $this->gettext('searchvalue')]);
        $preset = new html_select(['name' => 'date-preset', 'aria-label' => $this->gettext('date_preset')]);
        $preset->add($this->gettext('custom_dates'), '');
        foreach (self::DATE_PRESETS as $key) { $preset->add($this->gettext($key), $key); }
        $date = html::tag('div', ['class' => 'adv-search-date-options', 'style' => 'display:none'],
            $preset->show('') . html::tag('input', ['type' => 'text', 'name' => 'date-to', 'aria-label' => $this->gettext('date_to'), 'style' => 'display:none'])
        );
        $options = html::tag('div', ['class' => 'adv-search-field-options'],
            html::tag('label', ['class' => 'adv-search-not'], html::tag('input', ['type' => 'checkbox', 'name' => 'not']) . ' ' . rcube::Q($this->i18n_strings['not'])) .
            html::tag('label', ['class' => 'adv-search-exclude'], html::tag('input', ['type' => 'checkbox', 'name' => 'filter-exclude']) . ' ' . rcube::Q($this->i18n_strings['exclude']))
        );
        $actions = html::tag('button', ['type' => 'button', 'name' => 'add', 'class' => 'add'], rcube::Q($this->i18n_strings['addfield']));
        if (!$first) {
            $actions .= html::tag('button', ['type' => 'button', 'name' => 'delete', 'class' => 'delete'], rcube::Q($this->i18n_strings['delete']));
        }
        $tmp = html::tag('div', ['class' => 'adv-search-field-layout'],
            html::tag('div', ['class' => 'adv-search-field-main'], $field . $value . $date) .
            html::tag('div', ['class' => 'adv-search-field-tools'], $options . html::tag('div', ['class' => 'adv-search-field-actions'], $actions))
        );

        if ($first) {
            $row_html = $tmp;
        } else {
            $and_or_select = new html_select(['name' => 'method', 'aria-label' => $this->gettext('searchoperator')]);
            $and_or_select->add($this->i18n_strings['and'], 'and');
            $and_or_select->add($this->i18n_strings['or'], 'or');
            $row_html = html::tag(
                'tr',
                ['class' => 'adv-search-criteria'],
                html::tag(
                    'td',
                    ['class' => 'adv-search-and-or'],
                    $and_or_select->show()
                ) .
                html::tag(
                    'td',
                    ['class' => 'adv-search-fields'],
                    $tmp
                )
            );
        }

        return $row_html;
    }

    public function add_group()
    {
        $method = new html_select(['name' => 'group-method', 'aria-label' => $this->gettext('searchoperator')]);
        $method->add($this->i18n_strings['and'], 'and');
        $method->add($this->i18n_strings['or'], 'or');
        $options = html::tag('div', ['class' => 'adv-search-group-options'],
            html::tag('span', ['class' => 'adv-search-group-title'], rcube::Q($this->gettext('group'))) .
            html::tag('label', null, html::tag('input', ['type' => 'checkbox', 'name' => 'group-not']) . ' ' . rcube::Q($this->i18n_strings['not'])) .
            html::tag('label', null, html::tag('input', ['type' => 'checkbox', 'name' => 'group-exclude']) . ' ' . rcube::Q($this->i18n_strings['exclude']))
        );
        $actions = html::tag('div', ['class' => 'adv-search-group-actions'],
            html::tag('button', ['type' => 'button', 'name' => 'group_add', 'class' => 'button'], rcube::Q($this->i18n_strings['addfield'])) .
            html::tag('button', ['type' => 'button', 'name' => 'group_add_group', 'class' => 'button'], rcube::Q($this->gettext('add_group'))) .
            html::tag('button', ['type' => 'button', 'name' => 'group_delete', 'class' => 'button'], rcube::Q($this->gettext('remove_group')))
        );
        $controls = html::tag('div', ['class' => 'adv-search-group-header'], $options . $actions);
        $table = html::tag('table', ['class' => 'adv-search-group-table'], html::tag('tbody', null, $this->add_row()));
        return html::tag('tr', ['class' => 'adv-search-group'],
            html::tag('td', ['class' => 'adv-search-and-or'], $method->show('and')) .
            html::tag('td', ['class' => 'adv-search-group-content'], html::tag('div', ['class' => 'adv-search-group-box'], $controls . $table))
        );
    }

    /**
     * Return folders list as html_select object.
     *
     * This is a copy of the core function and adapted to fit
     * the needs of the advanced_search function
     *
     * @param array $p Named parameters
     *
     * @return html_select HTML drop-down object
     */
    public function folder_selector($p = [], $include_all = true)
    {
        $select = rcmail_action::folder_selector($p);
        if ($include_all) { $select->add($this->i18n_strings['allfolders'], 'all'); }
        return $select;
    }

    public function trigger_search_pagination()
    {
        $request = rcube_utils::get_input_string('_search', rcube_utils::INPUT_POST);
        $saved_request = $_SESSION['search_request'] ?? null;
        if (empty($_SESSION['av_search']) || empty($_SESSION['search']) || !$this->is_search_request($saved_request)
            || $request !== $saved_request
        ) {
            $this->rc->output->show_message('searchexpired', 'error');
            $this->rc->output->command('plugin.search_complete', false);
            $this->rc->output->send();
            return;
        }

        $this->trigger_search(true);
    }

    /**
     * Run the advanced search once and let Roundcube paginate the saved native result.
     */
    public function trigger_search($inPagination = false, $provided = null)
    {
        $this->refinement_error = false;
        $storage = $this->rc->get_storage();
        $source = $provided !== null ? $provided : $_POST;
        $search = $inPagination ? ($_SESSION['av_search'] ?? null) : ($provided !== null ? ($source['search'] ?? null) : rcube_utils::get_input_value('search', rcube_utils::INPUT_POST, true));
        $parts = $this->normalize_search_parts($search);
        $mbox = $inPagination ? ($_SESSION['av_folder'] ?? '') : ($provided !== null ? ($source['folder'] ?? '') : rcube_utils::get_input_string('folder', rcube_utils::INPUT_POST, true));
        $current = $inPagination ? ($_SESSION['av_current_folder'] ?? $storage->get_folder() ?: 'INBOX') : ($provided !== null ? ($source['current_folder'] ?? '') : rcube_utils::get_input_string('current_folder', rcube_utils::INPUT_POST, true));
        $folders_input = $inPagination ? ($_SESSION['av_folders'] ?? []) : ($provided !== null ? ($source['folders'] ?? []) : (rcube_utils::get_input_value('folders', rcube_utils::INPUT_POST, true) ?? []));
        $sub_input = $inPagination ? ($_SESSION['av_sub_folders'] ?? false) : ($provided !== null ? ($source['sub_folders'] ?? false) : rcube_utils::get_input_value('sub_folders', rcube_utils::INPUT_POST));
        $exclude_trash = $inPagination ? ($_SESSION['av_exclude_trash'] ?? false) : ($provided !== null ? ($source['exclude_trash'] ?? false) : rcube_utils::get_input_value('exclude_trash', rcube_utils::INPUT_POST));
        $exclude_spam = $inPagination ? ($_SESSION['av_exclude_spam'] ?? false) : ($provided !== null ? ($source['exclude_spam'] ?? false) : rcube_utils::get_input_value('exclude_spam', rcube_utils::INPUT_POST));
        $scope = $this->normalize_folder_scope($mbox, $folders_input, $sub_input, $exclude_trash, $exclude_spam);
        $within = !$inPagination && $provided === null && $this->boolean_value(rcube_utils::get_input_value('within_results', rcube_utils::INPUT_POST));
        $saved_parent = null;
        $context = false;
        if ($within) {
            $context = $this->active_search_context(rcube_utils::get_input_string('_search', rcube_utils::INPUT_POST));
            if ($context === false) {
                $this->rc->output->show_message('searchexpired', 'error');
                $this->rc->output->command('plugin.search_complete', false);
                $this->rc->output->send();
                return;
            }
            $scope = $context['scope'];
            $current = $context['current'];
        } elseif (!$inPagination && $provided === null) {
            $name = $this->normalize_search_name(rcube_utils::get_input_value('saved_name', rcube_utils::INPUT_POST, true));
            if ($name !== '') {
                $saved = $this->saved_refinement($name);
                if ($saved === false) {
                    $this->rc->output->show_message($this->gettext('searchnotfound'), 'error');
                    $this->rc->output->command('plugin.search_complete', false);
                    $this->rc->output->send();
                    return;
                }
                $scope = $this->normalize_folder_scope($saved['folder'], $saved['folders'], $saved['sub_folders'], $saved['exclude_trash'], $saved['exclude_spam']);
                $saved_parent = $saved['base_query'];
            }
        }
        if ($scope === false || ($current !== '' && !$this->valid_folder($current))) {
            $this->rc->output->show_message($this->gettext('invalidcriteria'), 'error');
            $this->rc->output->command('plugin.search_complete', false);
            $this->rc->output->send();
            return;
        }
        $mbox = $scope['folder'];
        $sub = $this->boolean_value($scope['sub_folders']);
        $requested_headers = $inPagination ? ($_SESSION['av_quick_headers'] ?? null) : ($provided !== null ? ($source['quick_headers'] ?? null) : rcube_utils::get_input_value('quick_headers', rcube_utils::INPUT_POST));
        $folder_headers = $inPagination ? ($_SESSION['av_folder_headers'] ?? []) : ($provided !== null ? ($source['folder_headers'] ?? []) : $this->folder_headers_input(rcube_utils::get_input_value('folder_headers', rcube_utils::INPUT_POST)));
        if ($within && !$folder_headers) { $folder_headers = $context['folder_headers']; }
        $quick_headers = $this->quick_search_headers($mbox === 'all' ? ($current ?: $storage->get_folder()) : $mbox, $requested_headers);
        $search_str = $parts === false ? 0 : $this->get_search_query($parts, $quick_headers);
        if ($parts === false || $search_str === 0 || $search_str === '') {
            $this->rc->output->show_message($this->gettext($parts === false || $search_str === 0 ? 'invalidcriteria' : 'emptysearch'), 'error');
            $this->rc->output->command('plugin.search_complete', false);
            $this->rc->output->send();
            return;
        }

        $parent = $inPagination ? ($_SESSION['av_refinement_parent'] ?? null) : ($provided !== null ? ($source['base_query'] ?? null) : ($within ? $context['base'] : $saved_parent));
        if ($parent !== null && !$this->valid_base_query($parent)) { $parent = null; }
        $request_scope = $scope['folders'] || $this->boolean_value($scope['exclude_trash']) || $this->boolean_value($scope['exclude_spam']) || $folder_headers || $parent !== null ? [$scope, $folder_headers, $parent] : [];
        if ($within && $context['uids']) { $request_scope[] = md5(serialize($context['uids'])); }
        $request = $inPagination ? ($_SESSION['search_request'] ?? null) : $this->search_request($parts, $mbox, $sub, $quick_headers, $request_scope);
        $saved = $inPagination && !empty($_SESSION['search']) && $this->is_search_request($request);
        $folders = $saved ? [] : $this->search_folders($mbox, $sub, $scope);
        if ($within) {
            $folders = array_values(array_filter($folders, static function ($folder) use ($context) {
                return in_array($folder, $context['folders'], true) && (!isset($context['uids'][$folder]) || $context['uids'][$folder] !== '');
            }));
            foreach ($folders as $folder) {
                if (!isset($context['uids'][$folder]) || $context['uids'][$folder] === false) {
                    $this->refinement_unavailable();
                    $this->rc->output->command('plugin.search_complete', false);
                    $this->rc->output->send();
                    return;
                }
            }
        }
        if (!$saved && !$folders) {
            if ($within) { $this->rc->output->show_message('searchnomatch', 'notice'); }
            else { $this->rc->output->show_message($this->gettext('nofolders'), 'error'); }
            $this->rc->output->command('plugin.search_complete', false);
            $this->rc->output->send();
            return;
        }
        $queries = $saved ? ($_SESSION['search'][0] ?? $search_str) : $this->search_queries($parts, $folders, $scope, $quick_headers, $folder_headers);
        if ($queries === 0 || $queries === '' || $queries === []) {
            $this->rc->output->show_message($this->gettext('invalidcriteria'), 'error');
            $this->rc->output->command('plugin.search_complete', false);
            $this->rc->output->send();
            return;
        }
        $refinement_query = null;
        $snapshot = [];
        if (!$saved && $parent !== null) {
            $refinement_query = $this->refinement_query($parent, $queries, $folders);
            $queries = $within ? $this->refinement_query($parent, $queries, $folders, $context['uids']) : $refinement_query;
            if ($within) {
                foreach ($folders as $folder) {
                    if (strlen($context['uids'][$folder]) > self::MAX_UID_QUERY) { $snapshot[$folder] = $context['uids'][$folder]; }
                }
            }
            if (!$queries) {
                $this->rc->output->show_message($this->gettext('nofolders'), 'error');
                $this->rc->output->command('plugin.search_complete', false);
                $this->rc->output->send();
                return;
            }
        } elseif ($saved) { $refinement_query = $_SESSION['av_refinement_query'] ?? null; }
        if (!$saved && $mbox !== 'all') {
            $current = in_array($current, $folders, true) ? $current : (in_array($mbox, $folders, true) ? $mbox : $folders[0]);
        } elseif (!strlen($current)) { $current = $storage->get_folder() ?: 'INBOX'; }
        $storage->set_folder($current);
        $_SESSION['mbox'] = $current;

        $page = $inPagination ? (int) (rcube_utils::get_input_value('_page', rcube_utils::INPUT_POST) ?? ($_SESSION['page'] ?? 1)) : 1;
        $page = max(1, $page);
        $continue = $inPagination && $this->boolean_value(rcube_utils::get_input_value('_continue', rcube_utils::INPUT_POST));
        $refresh = $inPagination && $this->boolean_value(rcube_utils::get_input_value('_refresh', rcube_utils::INPUT_POST));
        $previous = $_SESSION['search'] ?? null;
        $previous_snapshot = $_SESSION['av_refinement_snapshot'] ?? null;
        $previous_truncated = $_SESSION['av_multifolder_truncated'] ?? null;
        if ($saved) {
            $storage->set_search_set($previous);
            if ($continue || $refresh) { $storage->refresh_search(); }
        } else {
            unset($_SESSION['av_refinement_snapshot'], $_SESSION['av_multifolder_truncated']);
            $storage->set_search_set(null);
            $this->refinement_plan = $snapshot ? ['query' => $queries, 'uids' => $snapshot] : null;
            try {
                $storage->search($folders, $queries, RCUBE_CHARSET, rcmail_action_mail_index::sort_column());
            } finally {
                $this->refinement_plan = null;
            }
        }
        if ($this->refinement_error) {
            if ($within || $saved) {
                $storage->set_search_set($previous);
                if ($previous_snapshot !== null) { $_SESSION['av_refinement_snapshot'] = $previous_snapshot; }
                if ($previous_truncated !== null) { $_SESSION['av_multifolder_truncated'] = $previous_truncated; }
            }
            $this->rc->output->command('plugin.search_complete', false);
            $this->rc->output->send();
            return;
        }

        $set = $storage->get_search_set();
        $result = $set[1] ?? null;
        $message_count = $result ? $result->count_messages() : 0;
        $count = $storage->get_threading() && $result ? $result->count() : $message_count;
        $pagesize = max(1, (int) $storage->get_pagesize());
        $page = $count ? min($page, max(1, (int) ceil($count / $pagesize))) : 1;
        $storage->set_page($page);
        $_SESSION['page'] = $page;
        $_SESSION['search'] = $set;
        $_SESSION['search_request'] = $request;
        $_SESSION['search_scope'] = $mbox === 'all' || count($scope['folders']) > 1 ? 'all' : ($sub ? 'sub' : 'base');
        $_SESSION['last_text_search'] = '';
        $_SESSION['search_filter'] = 'ALL';
        $_SESSION['search_interval'] = '';
        $_SESSION['av_search'] = $parts;
        $_SESSION['av_folder'] = $mbox;
        $_SESSION['av_current_folder'] = $current;
        $_SESSION['av_folders'] = $scope['folders'];
        $_SESSION['av_sub_folders'] = $scope['sub_folders'];
        $_SESSION['av_exclude_trash'] = $scope['exclude_trash'];
        $_SESSION['av_exclude_spam'] = $scope['exclude_spam'];
        $_SESSION['av_quick_headers'] = $quick_headers;
        $_SESSION['av_folder_headers'] = $folder_headers;
        if ($parent !== null) { $_SESSION['av_refinement_parent'] = $parent; } else { unset($_SESSION['av_refinement_parent']); }
        if ($refinement_query !== null) { $_SESSION['av_refinement_query'] = $refinement_query; } else { unset($_SESSION['av_refinement_query']); }
        if (!$saved) {
            if ($snapshot) { $_SESSION['av_refinement_snapshot'] = ['request' => $request, 'query' => $queries, 'uids' => $snapshot]; }
            else { unset($_SESSION['av_refinement_snapshot']); }
        }

        $flags = $this->search_flag_filters($parts);
        $this->rc->output->set_env('advanced_search_flag_filter', !empty($flags));
        $this->rc->output->set_env('advanced_search_flags', $flags);
        $this->rc->output->set_env('advanced_search_quick_headers', $quick_headers);
        $this->rc->output->set_env('advanced_search_incomplete', !empty($result->incomplete));
        $this->rc->output->set_env('advanced_search_refined', $parent !== null);
        $this->rc->output->set_env('search_request', $request);
        $this->rc->output->set_env('search_text', '');
        $this->rc->output->set_env('search_filter', 'ALL');
        $this->rc->output->set_env('search_interval', '');
        $this->rc->output->set_env('advanced_search_scope', $_SESSION['search_scope']);
        $this->rc->output->set_env('mailbox', $current);
        $this->rc->output->set_env('current_page', $page);
        $this->rc->output->set_env('threading', (bool) $storage->get_threading());
        $this->rc->output->set_env('sort_col', $_SESSION['sort_col'] ?? rcmail_action_mail_index::sort_column());
        $this->rc->output->set_env('sort_order', $_SESSION['sort_order'] ?? rcmail_action_mail_index::sort_order());
        $this->rc->output->set_env('multifolder_listing', !empty($result->multi));
        $this->rc->output->set_env('messagecount', $count);
        $this->rc->output->set_env('pagecount', (int) ceil($count / $pagesize));
        $this->rc->output->set_env('exists', $storage->count($current, 'EXISTS'));

        $this->rc->output->command('clear_message_list');
        rcmail_action_mail_index::list_pagetitle();
        if ($result && !empty($result->incomplete)) {
            $this->rc->output->command('plugin.search_continue', $request);
            $this->rc->output->send();
            return;
        }

        if ($result && !empty($result->multi)) { $this->sort_multifolder($result); }
        $headers = $count ? $storage->list_messages($current, $page, rcmail_action_mail_index::sort_column(), rcmail_action_mail_index::sort_order()) : [];
        $this->rcmail_js_message_list($headers);
        $this->rc->output->command('set_rowcount', rcmail_action_mail_index::get_messagecount_text($count, $page), $current);
        if ($count && !$inPagination) {
            $this->rc->output->show_message('searchsuccessful', 'confirmation', ['nr' => $message_count]);
        } elseif (!$count && $storage->get_error_code()) {
            rcmail_action_mail_index::display_server_error();
        } elseif (!$count) {
            $this->rc->output->show_message('searchnomatch', 'notice');
        }
        $this->rc->output->command('plugin.search_complete', true);
        $this->rc->output->send();
    }

    private function search_folders($mbox, $sub_folders, $scope = [])
    {
        $storage = $this->rc->get_storage();
        $folders = [];
        if ($mbox === 'all') {
            $folders = (array) $storage->list_folders_subscribed('', '*', 'mail', null, true);
            natcasesort($folders);
        } else {
            $selected = !empty($scope['folders']) ? $scope['folders'] : [$mbox];
            foreach ($selected as $folder) {
                $folders[] = $folder;
                if ($sub_folders) {
                    $children = (array) $storage->list_folders_subscribed($folder . $storage->get_hierarchy_delimiter(), '*', 'mail');
                    natcasesort($children);
                    $folders = array_merge($folders, $children);
                }
            }
        }
        $folders = array_values(array_unique(array_filter($folders, function ($folder) use ($scope) {
            return $this->valid_folder($folder) && $folder !== '' && !$this->folder_excluded($folder, $scope);
        })));
        return $folders;
    }

    private function search_queries($parts, $folders, $scope, $quick_headers, $folder_headers)
    {
        $queries = [];
        $multi = count($scope['folders'] ?? []) > 1;
        foreach ($folders as $folder) {
            $headers = $quick_headers;
            if ($multi && $this->has_quick_search($parts)) {
                $headers = $folder_headers[$folder] ?? $this->quick_search_headers($folder);
                if (!isset($folder_headers[$folder])) {
                    foreach ($scope['folders'] as $selected) {
                        $delimiter = $this->rc->get_storage()->get_hierarchy_delimiter();
                        if ($delimiter && strpos($folder, $selected . $delimiter) === 0 && isset($folder_headers[$selected])) { $headers = $folder_headers[$selected]; break; }
                    }
                }
            }
            $query = $this->get_search_query($parts, $headers);
            if ($query === 0 || $query === '') { return $query; }
            $queries[$folder] = $query;
        }
        $unique = array_values(array_unique($queries));
        return count($unique) === 1 ? $unique[0] : $queries;
    }

    private function result_folders($result, $fallback)
    {
        $folders = [];
        if (!is_object($result) || !method_exists($result, 'get_parameters')) { return [$fallback]; }
        if (!empty($result->multi)) {
            $listed = $result->get_parameters('MAILBOX');
            if (is_array($listed)) { $folders = $listed; }
            foreach ((array) ($result->sets ?? []) as $set) {
                if (!is_object($set) || !method_exists($set, 'get_parameters')) { continue; }
                $folder = $set->get_parameters('MAILBOX');
                if (is_string($folder) && $folder !== '' && !in_array($folder, $folders, true)) { $folders[] = $folder; }
            }
        } else {
            $folder = $result->get_parameters('MAILBOX');
            if (is_string($folder) && $folder !== '') { $folders[] = $folder; }
        }
        return $folders ?: [$fallback];
    }

    private function result_uids($result, $fallback)
    {
        $uids = [];
        if (!$result || !is_object($result) || !method_exists($result, 'get_parameters')) { return [$fallback => false]; }
        if (!empty($result->multi)) {
            $folders = $result->get_parameters('MAILBOX');
            if (is_array($folders)) {
                foreach ($folders as $folder) { if ($this->valid_folder($folder) && $folder !== '') { $uids[$folder] = false; } }
            }
            $sets = (array) ($result->sets ?? []);
        } else { $sets = [$result]; }
        foreach ($sets as $set) {
            if (!is_object($set) || !method_exists($set, 'get_parameters')) { continue; }
            $folder = $set->get_parameters('MAILBOX');
            if (!is_string($folder) || $folder === '') { $folder = $fallback; }
            if (!$this->valid_folder($folder) || $folder === '' || !empty($set->incomplete)
                || (method_exists($set, 'is_error') && $set->is_error())) { $uids[$folder] = false; continue; }
            $compressed = method_exists($set, 'get_compressed') ? $set->get_compressed() : null;
            $count = method_exists($set, 'count_messages') ? $set->count_messages() : null;
            if (is_string($compressed) && $compressed !== '' && $this->valid_uid_set($compressed)) {
                $uids[$folder] = $compressed;
            } elseif ($compressed === '' && $count === 0) {
                $uids[$folder] = '';
            } elseif (method_exists($set, 'get')) {
                $list = $set->get();
                $compressed = is_array($list) ? $this->compress_uid_list($list) : false;
                $uids[$folder] = $compressed !== false && ($compressed !== '' || $count === 0 || $count === null) ? $compressed : false;
            } else { $uids[$folder] = false; }
        }
        return $uids ?: [$fallback => false];
    }

    private function valid_uid_set($uids)
    {
        if (!is_string($uids) || $uids === '') { return false; }
        foreach (explode(',', $uids) as $part) {
            if (!preg_match('/\A[1-9][0-9]{0,9}(?::[1-9][0-9]{0,9})?\z/D', $part)) { return false; }
            $range = explode(':', $part);
            if ((int) $range[0] > 4294967295 || (isset($range[1]) && ((int) $range[1] > 4294967295 || (int) $range[1] < (int) $range[0]))) { return false; }
        }
        return true;
    }

    private function compress_uid_list($uids)
    {
        $normalized = [];
        foreach ($uids as $uid) {
            if ((!is_int($uid) && !is_string($uid)) || !preg_match('/\A[1-9][0-9]{0,9}\z/D', (string) $uid) || (int) $uid > 4294967295) { return false; }
            $normalized[] = (int) $uid;
        }
        if (!$normalized) { return ''; }
        sort($normalized, SORT_NUMERIC);
        $parts = [];
        $start = $end = $normalized[0];
        foreach (array_slice($normalized, 1) as $uid) {
            if ($uid === $end) { continue; }
            if ($uid === $end + 1) { $end = $uid; continue; }
            $parts[] = $start === $end ? (string) $start : $start . ':' . $end;
            $start = $end = $uid;
        }
        $parts[] = $start === $end ? (string) $start : $start . ':' . $end;
        return implode(',', $parts);
    }

    private function active_search_context($request)
    {
        if (!is_string($request) || $request === '' || $request !== ($_SESSION['search_request'] ?? null)
            || empty($_SESSION['search']) || !is_object($_SESSION['search'][1] ?? null) || !empty($_SESSION['search'][1]->incomplete)) { return false; }
        $result = $_SESSION['search'][1];
        $plugin = $this->is_search_request($request);
        $current = $plugin ? ($_SESSION['av_current_folder'] ?? $this->rc->get_storage()->get_folder()) : ($this->rc->get_storage()->get_folder() ?: ($_SESSION['mbox'] ?? 'INBOX'));
        $scope = $_SESSION['search_scope'] ?? 'base';
        $folder = $plugin ? ($_SESSION['av_folder'] ?? $current) : ($scope === 'all' ? 'all' : $current);
        $folders = $plugin ? ($_SESSION['av_folders'] ?? []) : ($scope === 'all' || $scope === 'sub' ? [] : (!empty($result->multi) ? $this->result_folders($result, $current) : []));
        if ($scope !== 'all' && count($folders) > 1) { $folder = $folders[0]; }
        $scope = $this->normalize_folder_scope($folder, $folders, $plugin ? ($_SESSION['av_sub_folders'] ?? false) : $scope === 'sub',
            $plugin ? ($_SESSION['av_exclude_trash'] ?? false) : false, $plugin ? ($_SESSION['av_exclude_spam'] ?? false) : false);
        if ($scope === false) { return false; }
        $base = $plugin && isset($_SESSION['av_refinement_query']) ? $_SESSION['av_refinement_query'] : ($_SESSION['search'][0] ?? null);
        if (!$this->valid_base_query($base)) { return false; }
        $uids = $this->result_uids($result, $current);
        $truncated = $_SESSION['av_multifolder_truncated'] ?? null;
        if (is_array($truncated) && ($truncated['request'] ?? null) === $request) {
            foreach ((array) ($truncated['folders'] ?? []) as $folder) { $uids[$folder] = false; }
        }
        return [
            'scope' => $scope, 'current' => $current, 'base' => $base,
            'folders' => $this->result_folders($result, $current), 'uids' => $uids,
            'parent' => $plugin ? ($_SESSION['av_refinement_parent'] ?? null) : null,
            'folder_headers' => $plugin ? ($_SESSION['av_folder_headers'] ?? []) : [],
        ];
    }

    private function valid_base_query($query)
    {
        $valid = static function ($part) {
            if (!is_string($part) || $part === '' || strlen($part) > 65536 || strpos($part, "\0") !== false) { return false; }
            $plain = preg_replace('/\{\d+\}\r\n/', '', $part);
            return strpbrk($plain, "\r\n") === false;
        };
        if (is_string($query)) { return $valid($query); }
        if (!is_array($query) || !$query || count($query) > 100) { return false; }
        foreach ($query as $folder => $part) {
            if (!is_string($folder) || !$this->valid_folder($folder) || !$valid($part)) { return false; }
        }
        return true;
    }

    private function base_for_folder($base, $folder)
    {
        return is_array($base) ? ($base[$folder] ?? null) : $base;
    }

    private function combine_search_query($base, $query)
    {
        if ($base === null) { return $query; }
        return '(' . $base . ') (' . $query . ')';
    }

    private function refinement_query($base, $query, $folders, $uids = [])
    {
        $queries = [];
        foreach ($folders as $folder) {
            $previous = $this->base_for_folder($base, $folder);
            if ($previous === null) { continue; }
            $new = is_array($query) ? ($query[$folder] ?? null) : $query;
            if ($new === null || $new === '' || $new === 0) { continue; }
            $combined = $this->combine_search_query($previous, $new);
            if (isset($uids[$folder]) && is_string($uids[$folder]) && $uids[$folder] !== '' && strlen($uids[$folder]) <= self::MAX_UID_QUERY) {
                $combined = 'UID ' . $uids[$folder] . ' ' . $combined;
            }
            $queries[$folder] = $combined;
        }
        $unique = array_values(array_unique($queries));
        return count($unique) === 1 ? $unique[0] : $queries;
    }

    private function refinement_unavailable()
    {
        if ($this->refinement_error) { return; }
        $this->refinement_error = true;
        $this->rc->output->show_message($this->gettext('refinement_unavailable'), 'error');
    }

    /**
     * Keep large UID snapshots out of IMAP commands while retaining native sorting,
     * threading and continuation. The nested native search is guarded against recursion.
     */
    public function imap_search_before($args)
    {
        if ($this->refinement_searching) { return $args; }
        $plan = $this->refinement_plan;
        if ($plan === null) {
            $plan = $_SESSION['av_refinement_snapshot'] ?? null;
            if (!is_array($plan) || $this->rc->action === 'search' || !$this->is_search_request($_SESSION['search_request'] ?? null)
                || ($plan['request'] ?? null) !== $_SESSION['search_request']) { return $args; }
        }
        if (!is_array($plan) || empty($plan['uids']) || ($plan['query'] ?? null) !== ($args['search'] ?? null)) { return $args; }
        $folders = $args['folder'] ?? '';
        $folders = is_array($folders) ? $folders : [$folders !== '' ? $folders : $this->rc->get_storage()->get_folder()];
        $applies = false;
        foreach ($folders as $folder) { if (isset($plan['uids'][$folder])) { $applies = true; break; } }
        if (!$applies) { return $args; }

        $result = $args['result'] ?? null;
        if (!$result) {
            $storage = $this->rc->get_storage();
            $this->refinement_searching = true;
            try { $result = $storage->search($args['folder'], $args['search'], $args['charset'] ?? null, $args['sort_field'] ?? null); }
            finally { $this->refinement_searching = false; }
            $set = $storage->get_search_set();
            if (isset($set[4])) { $args['search_sorted'] = $set[4]; }
        }
        $filtered = $this->filter_refinement_result($result, $plan['uids']);
        if ($filtered === false) {
            $this->refinement_unavailable();
            $filtered = $this->empty_refinement_result($result, $folders);
        }
        $args['result'] = $filtered;
        return $args;
    }

    private function uid_ranges($uids)
    {
        if (!$this->valid_uid_set($uids)) { return false; }
        $ranges = [];
        foreach (explode(',', $uids) as $part) {
            $range = explode(':', $part);
            $ranges[] = [(int) $range[0], (int) ($range[1] ?? $range[0])];
        }
        usort($ranges, static function ($a, $b) { return $a[0] <=> $b[0]; });
        $merged = [];
        foreach ($ranges as $range) {
            $last = count($merged) - 1;
            if ($last >= 0 && $range[0] <= $merged[$last][1] + 1) { $merged[$last][1] = max($merged[$last][1], $range[1]); }
            else { $merged[] = $range; }
        }
        return $merged;
    }

    private function uid_in_ranges($uid, $ranges)
    {
        $uid = (int) $uid;
        $low = 0;
        $high = count($ranges) - 1;
        while ($low <= $high) {
            $middle = intdiv($low + $high, 2);
            if ($uid < $ranges[$middle][0]) { $high = $middle - 1; }
            elseif ($uid > $ranges[$middle][1]) { $low = $middle + 1; }
            else { return true; }
        }
        return false;
    }

    private function filter_refinement_result($result, $snapshots)
    {
        if (!is_object($result)) { return false; }
        if (empty($result->multi)) {
            if (!method_exists($result, 'get_parameters')) { return false; }
            $folder = $result->get_parameters('MAILBOX');
            return isset($snapshots[$folder]) ? $this->filter_refinement_set($result, $snapshots[$folder]) : $result;
        }
        if (!method_exists($result, 'get_parameters') || !method_exists($result, 'add') || empty($result->sets)) { return false; }
        $folders = $result->get_parameters('MAILBOX');
        $sets = [];
        $changed = false;
        foreach ((array) $result->sets as $set) {
            if (!is_object($set) || !method_exists($set, 'get_parameters')) { return false; }
            $folder = $set->get_parameters('MAILBOX');
            if (isset($snapshots[$folder])) {
                $filtered = $this->filter_refinement_set($set, $snapshots[$folder]);
                if ($filtered === false) { return false; }
                if ($filtered !== $set) { $changed = true; $set = $filtered; }
            }
            $sets[] = $set;
        }
        if (!$changed) { return $result; }
        $class = get_class($result);
        $filtered = new $class($folders);
        foreach ($sets as $set) { $filtered->add($set); }
        if (property_exists($result, 'folder')) { $filtered->folder = $result->folder; }
        return $filtered;
    }

    private function filter_refinement_set($set, $snapshot)
    {
        if (!empty($set->incomplete) || (method_exists($set, 'is_error') && $set->is_error())) { return $set; }
        $ranges = $this->uid_ranges($snapshot);
        if ($ranges === false || !method_exists($set, 'get')) { return false; }
        $uids = $set->get();
        if (!is_array($uids)) { return false; }
        $allowed = [];
        foreach ($uids as $uid) {
            if ((!is_int($uid) && !is_string($uid)) || !preg_match('/\A[1-9][0-9]{0,9}\z/D', (string) $uid) || (int) $uid > 4294967295) { return false; }
            if ($this->uid_in_ranges($uid, $ranges)) { $allowed[] = $uid; }
        }
        if (count($allowed) === count($uids)) { return $set; }
        if (method_exists($set, 'get_tree') && method_exists($set, 'init')) {
            $tree = $this->filter_thread_tree($set->get_tree(), $ranges);
            $filtered = clone $set;
            $filtered->init('* THREAD ' . $this->thread_response($tree));
            return $filtered;
        }
        if (!method_exists($set, 'filter')) { return false; }
        $filtered = clone $set;
        $filtered->filter($allowed);
        return $filtered;
    }

    private function filter_thread_tree($tree, $ranges)
    {
        $filtered = [];
        foreach ((array) $tree as $uid => $children) {
            $children = $this->filter_thread_tree($children, $ranges);
            if ($this->uid_in_ranges($uid, $ranges)) { $filtered[$uid] = $children; }
            else { foreach ($children as $child => $descendants) { $filtered[$child] = $descendants; } }
        }
        return $filtered;
    }

    private function thread_response($tree)
    {
        $threads = '';
        foreach ($tree as $uid => $children) {
            $threads .= '(' . $uid;
            if ($children) { $threads .= ' ' . $this->thread_response($children); }
            $threads .= ')';
        }
        return $threads;
    }

    private function empty_refinement_result($result, $folders)
    {
        if (class_exists('rcube_result_index')) {
            if (is_object($result) && !empty($result->multi) && class_exists('rcube_result_multifolder')) {
                $empty = new rcube_result_multifolder($folders);
                foreach ($folders as $folder) { $empty->add(new rcube_result_index($folder, '* SEARCH')); }
                return $empty;
            }
            return new rcube_result_index(is_array($folders) ? ($folders[0] ?? '') : $folders, '* SEARCH');
        }
        if (is_object($result) && method_exists($result, 'filter')) {
            $empty = clone $result;
            if (!empty($empty->multi)) { foreach ((array) $empty->sets as $set) { $set->filter([]); } }
            else { $empty->filter([]); }
            return $empty;
        }
        return null;
    }

    /**
     * return javascript commands to add rows to the message list.
     *
     * @param mixed      $a_headers
     * @param mixed      $insert_top
     * @param mixed|null $a_show_cols
     * @param mixed      $avmbox
     * @param mixed      $avcols
     * @param mixed      $showMboxColumn
     */
    public function rcmail_js_message_list($a_headers, $insert_top = false, $a_show_cols = null, $avmbox = false, $avcols = [], $showMboxColumn = false)
    {
        if (empty($a_show_cols)) {
            $a_show_cols = $_SESSION['list_attrib']['columns'] ?? $this->rc->config->get('list_cols', ['subject']);
        }
        if (!is_array($a_show_cols)) {
            $a_show_cols = preg_split('/[\s,;]+/', str_replace(["'", '"'], '', (string) $a_show_cols));
        }
        $a_show_cols = array_values(array_filter($a_show_cols, static function ($col) { return is_string($col) && $col !== '' && $col !== 'avmbox' && $col !== 'folder'; }));
        if (!in_array('subject', $a_show_cols, true)) {
            $a_show_cols[] = 'subject';
        }
        $options = (array) $this->rc->config->get('advanced_search_display_options', []);
        if (!empty($options['_show_message_mbox_info']) || $showMboxColumn) {
            $a_show_cols[] = 'folder';
        }
        rcmail_action_mail_index::js_message_list($a_headers, $insert_top, $a_show_cols);
    }

    /**
     * Save advanced search preferences.
     *
     * @param mixed $args
     */
    public function preferences_save($args)
    {
        if ('advancedsearch' != $args['section']) {
            return $args;
        }

        $displayOptions = [];
        $displayOptions['_show_message_label_header'] = $this->boolean_value(rcube_utils::get_input_value('_show_message_label_header', rcube_utils::INPUT_POST));
        $displayOptions['_show_message_mbox_info'] = $this->boolean_value(rcube_utils::get_input_value('_show_message_mbox_info', rcube_utils::INPUT_POST));
        $target = rcube_utils::get_input_string('button_display_option', rcube_utils::INPUT_POST);
        $displayOptions['target_menu'] = in_array($target, ['messagemenu', 'toolbar'], true) ? $target : ($this->config['target_menu'] ?? 'messagemenu');

        $args['prefs']['advanced_search_display_options'] = $displayOptions;

        return $args;
    }

    /**
     * Add a section advanced search to the preferences section list.
     *
     * @param mixed $args
     */
    public function preferences_section($args)
    {
        $args['list']['advancedsearch'] = [
            'id' => 'advancedsearch',
            'section' => rcube_utils::rep_specialchars_output($this->gettext('advancedsearch')),
        ];

        return $args;
    }

    /**
     * Display advanced search configuration in user preferences tab.
     *
     * @param mixed $args
     */
    public function preferences_list($args)
    {
        if ('advancedsearch' == $args['section']) {
            $this->rc = rcmail::get_instance();
            $args['blocks']['label_display_options'] = [
                'options' => [],
                'name' => rcube_utils::rep_specialchars_output($this->gettext('label_display_options')), ];

            $displayOptions = $this->rc->config->get('advanced_search_display_options', []);
            $target_menu = (isset($displayOptions['target_menu']) && !empty($displayOptions['target_menu'])) ? $displayOptions['target_menu'] : ($this->config['target_menu'] ?? 'messagemenu');
            $target_image = 'menu_location_a.jpg';
            $options = '';
            $optarg = ['value' => 'messagemenu'];
            if ('messagemenu' == $target_menu) {
                $optarg['selected'] = 'selected';
                $target_image = 'menu_location_a.jpg';
            }

            $options .= html::tag('option', $optarg, rcube_utils::rep_specialchars_output($this->gettext('display_in_messagemenu')));
            $optarg = ['value' => 'toolbar'];
            if ('toolbar' == $target_menu) {
                $optarg['selected'] = 'selected';
                $target_image = 'menu_location_b.jpg';
            }

            $options .= html::tag('option', $optarg, rcube_utils::rep_specialchars_output($this->gettext('display_in_toolbar')));
            $select = html::tag('select', ['name' => 'button_display_option', 'id' => 'button_display_option'], $options);
            $label1 = html::label('_show_message_label_header', rcube_utils::rep_specialchars_output($this->gettext('mailbox_headers_in_results')));
            $label2 = html::label('_show_message_mbox_info', rcube_utils::rep_specialchars_output($this->gettext('mailbox_info_in_results')));
            $label3 = html::label('button_display_option', rcube_utils::rep_specialchars_output($this->gettext('show_advanced_search')));

            $arg1 = ['name' => '_show_message_label_header', 'id' => '_show_message_label_header', 'type' => 'checkbox', 'title' => '', 'class' => 'watermark linput', 'value' => 1];
            if (isset($displayOptions['_show_message_label_header']) && true === $displayOptions['_show_message_label_header']) {
                $arg1['checked'] = 'checked';
                $img1class = 'enabled';
            } else {
                $img1class = 'disabled';
            }

            $check1 = html::tag('input', $arg1);
            $arg2 = ['name' => '_show_message_mbox_info', 'id' => '_show_message_mbox_info', 'type' => 'checkbox', 'title' => '', 'class' => 'watermark linput', 'value' => 1];
            if (isset($displayOptions['_show_message_mbox_info']) && true === $displayOptions['_show_message_mbox_info']) {
                $arg2['checked'] = 'checked';
                $img2class = 'enabled';
            } else {
                $img2class = 'disabled';
            }

            $img1 = html::img(['src' => $this->plugin_skin_image_url('show_mbox_row.jpg'), 'class' => $img1class]);
            $img2 = html::img(['src' => $this->plugin_skin_image_url('show_mbox_col.jpg'), 'class' => $img2class]);
            $img3 = html::img(['src' => $this->plugin_skin_image_url($target_image)]);

            $check2 = html::tag('input', $arg2);
            $args['blocks']['label_display_options']['options'][0] = ['title' => '', 'content' => '<p class="avsearchpref"><span>' . $check1 . ' ' . $label1 . '</span> ' . $img1 . '</p>'];
            $args['blocks']['label_display_options']['options'][1] = ['title' => '', 'content' => '<p class="avsearchpref"><span>' . $check2 . ' ' . $label2 . '</span> ' . $img2 . '</p>'];
            $args['blocks']['label_display_options']['options'][2] = ['title' => '', 'content' => '<p class="avsearchpref"><span>' . $label3 . ' ' . $select . '</span> ' . $img3 . '</p>'];
        }

        return $args;
    }

    public function save_search()
    {
        $search_name = $this->normalize_search_name(rcube_utils::get_input_value('search_name', rcube_utils::INPUT_POST, true));
        if ($search_name === '') {
            $this->rc->output->show_message($this->gettext('searchnameempty'), 'error');
            $this->rc->output->send();
            return;
        }

        $search = rcube_utils::get_input_value('search', rcube_utils::INPUT_POST, true);
        $parts = $this->normalize_search_parts($search);
        $query = $this->get_search_query($search);
        if ($parts === false || $query === 0 || $query === '') {
            $this->rc->output->show_message($this->gettext($parts === false || $query === 0 ? 'invalidcriteria' : 'emptysearch'), 'error');
            $this->rc->output->send();
            return;
        }

        $prefs = (array) $this->rc->user->get_prefs();
        $saved = isset($prefs['advanced_search']) && is_array($prefs['advanced_search']) ? $prefs['advanced_search'] : [];
        if (isset($saved[$search_name]) && !$this->boolean_value(rcube_utils::get_input_value('overwrite', rcube_utils::INPUT_POST))) {
            $this->rc->output->show_message($this->gettext('searchnameexists'), 'error');
            $this->rc->output->send();
            return;
        }
        $folder = rcube_utils::get_input_string('folder', rcube_utils::INPUT_POST, true);
        $scope = $this->normalize_folder_scope($folder, rcube_utils::get_input_value('folders', rcube_utils::INPUT_POST, true) ?? [],
            rcube_utils::get_input_value('sub_folders', rcube_utils::INPUT_POST), rcube_utils::get_input_value('exclude_trash', rcube_utils::INPUT_POST), rcube_utils::get_input_value('exclude_spam', rcube_utils::INPUT_POST));
        $base = null;
        $overwrite = $this->boolean_value(rcube_utils::get_input_value('overwrite', rcube_utils::INPUT_POST));
        if ($this->boolean_value(rcube_utils::get_input_value('within_results', rcube_utils::INPUT_POST))) {
            $context = $this->active_search_context(rcube_utils::get_input_string('_search', rcube_utils::INPUT_POST));
            if ($context === false) {
                $this->rc->output->show_message('searchexpired', 'error');
                $this->rc->output->send();
                return;
            }
            $scope = $context['scope'];
            $base = $context['base'];
            if ($this->is_search_request($_SESSION['search_request'] ?? null) && $parts === ($_SESSION['av_search'] ?? null) && $context['parent'] !== null) { $base = $context['parent']; }
        } else {
            $name = $this->normalize_search_name(rcube_utils::get_input_value('saved_name', rcube_utils::INPUT_POST, true));
            if ($name === '' && $overwrite && isset($saved[$search_name]['base_query'])) { $name = $search_name; }
            if ($name !== '') {
                $previous = $this->saved_refinement($name, $saved);
                if ($previous === false) {
                    $this->rc->output->show_message($this->gettext('searchnotfound'), 'error');
                    $this->rc->output->send();
                    return;
                }
                $scope = $this->normalize_folder_scope($previous['folder'], $previous['folders'], $previous['sub_folders'], $previous['exclude_trash'], $previous['exclude_spam']);
                $base = $previous['base_query'];
            }
        }
        if ($scope === false) {
            $this->rc->output->show_message($this->gettext('invalidcriteria'), 'error');
            $this->rc->output->send();
            return;
        }
        $favorite = isset($saved[$search_name]) && is_array($saved[$search_name]) ? $this->boolean_value($saved[$search_name]['favorite'] ?? false) : false;
        $saved[$search_name] = array_merge(['search' => $parts, 'search_name' => $search_name], $scope, ['favorite' => $favorite]);
        if ($base !== null) { $saved[$search_name]['base_query'] = $base; }
        if (!$this->rc->user->save_prefs(['advanced_search' => $saved])) {
            $this->rc->output->show_message('errorsaving', 'error');
        } else {
            $this->rc->output->show_message('"' . rcube::Q($search_name) . '" ' . $this->i18n_strings['has_been_saved'], 'confirmation');
            $this->rc->output->command('plugin.saved_search_saved', $search_name);
        }
        $this->rc->output->send();
    }

    public function delete_search()
    {
        $search_name = $this->normalize_search_name(rcube_utils::get_input_value('search_name', rcube_utils::INPUT_POST, true));
        if ($search_name === '') {
            $this->rc->output->show_message($this->gettext('searchnameempty'), 'error');
            $this->rc->output->send();
            return;
        }

        $prefs = (array) $this->rc->user->get_prefs();
        $saved = isset($prefs['advanced_search']) && is_array($prefs['advanced_search']) ? $prefs['advanced_search'] : [];
        unset($saved[$search_name]);
        if (!$this->rc->user->save_prefs(['advanced_search' => $saved])) {
            $this->rc->output->show_message('errorsaving', 'error');
        } else {
            $this->rc->output->show_message('"' . rcube::Q($search_name) . '" ' . $this->i18n_strings['has_been_deleted'], 'notice');
            $this->rc->output->command('plugin.saved_search_deleted', $search_name);
        }
        $this->rc->output->send();
    }

    private function normalize_saved_search($search_name, $search)
    {
        if ($search_name === '' || !is_array($search) || !isset($search['search'])) {
            return false;
        }

        $parts = $this->normalize_search_parts($search['search']);
        $query = $this->get_search_query($search['search']);
        $folder = $search['folder'] ?? '';
        $scope = $this->normalize_folder_scope($folder, $search['folders'] ?? [], $search['sub_folders'] ?? false, $search['exclude_trash'] ?? false, $search['exclude_spam'] ?? false);
        if ($parts === false || $query === 0 || $query === '' || $scope === false) { return false; }
        $normalized = array_merge(['search' => $parts, 'search_name' => $search_name], $scope, ['favorite' => $this->boolean_value($search['favorite'] ?? false)]);
        if (isset($search['base_query'])) {
            if (!$this->valid_base_query($search['base_query'])) { return false; }
            $normalized['base_query'] = $search['base_query'];
        }
        return $normalized;
    }

    private function saved_refinement($name, $saved = null)
    {
        if ($saved === null) {
            $prefs = (array) $this->rc->user->get_prefs();
            $saved = isset($prefs['advanced_search']) && is_array($prefs['advanced_search']) ? $prefs['advanced_search'] : [];
        }
        $search = $this->normalize_saved_search($name, $saved[$name] ?? false);
        return $search !== false && isset($search['base_query']) ? $search : false;
    }

    public function get_saved_search()
    {
        $search_name = $this->normalize_search_name(rcube_utils::get_input_value('search_name', rcube_utils::INPUT_GPC, true));
        $prefs = (array) $this->rc->user->get_prefs();
        $saved = isset($prefs['advanced_search']) && is_array($prefs['advanced_search']) ? $prefs['advanced_search'] : [];
        $search = $this->normalize_saved_search($search_name, $saved[$search_name] ?? false);
        if ($search === false) {
            $this->rc->output->show_message($this->gettext('searchnotfound'), 'error');
        }
        $this->rc->output->command('plugin.load_saved_search', $search);
        $this->rc->output->send();
    }

    public function run_saved_search()
    {
        $search_name = $this->normalize_search_name(rcube_utils::get_input_value('search_name', rcube_utils::INPUT_POST, true));
        $prefs = (array) $this->rc->user->get_prefs();
        $saved = isset($prefs['advanced_search']) && is_array($prefs['advanced_search']) ? $prefs['advanced_search'] : [];
        $search = $this->normalize_saved_search($search_name, $saved[$search_name] ?? false);
        if ($search === false) {
            $this->rc->output->show_message($this->gettext('searchnotfound'), 'error');
            $this->rc->output->command('plugin.search_complete', false);
            $this->rc->output->send();
            return;
        }
        $search['current_folder'] = $this->rc->get_storage()->get_folder() ?: 'INBOX';
        $search['quick_headers'] = $this->quick_search_headers($search['folder'] === 'all' ? $search['current_folder'] : $search['folder']);
        $search['folder_headers'] = $this->folder_headers_input(rcube_utils::get_input_value('folder_headers', rcube_utils::INPUT_POST));
        $this->rc->output->command('plugin.load_saved_search', $search);
        $this->trigger_search(false, $search);
    }

    public function rename_search()
    {
        $old = $this->normalize_search_name(rcube_utils::get_input_value('search_name', rcube_utils::INPUT_POST, true));
        $new = $this->normalize_search_name(rcube_utils::get_input_value('new_name', rcube_utils::INPUT_POST, true));
        $prefs = (array) $this->rc->user->get_prefs();
        $saved = isset($prefs['advanced_search']) && is_array($prefs['advanced_search']) ? $prefs['advanced_search'] : [];
        if ($old === '' || $new === '') { $this->rc->output->show_message($this->gettext('searchnameempty'), 'error'); }
        elseif (!isset($saved[$old])) { $this->rc->output->show_message($this->gettext('searchnotfound'), 'error'); }
        elseif ($old !== $new && isset($saved[$new])) { $this->rc->output->show_message($this->gettext('searchnameexists'), 'error'); }
        elseif ($old === $new) { $this->rc->output->command('plugin.saved_search_renamed', ['old' => $old, 'new' => $new]); }
        else {
            $entry = $saved[$old];
            if (!is_array($entry)) { $this->rc->output->show_message($this->gettext('searchnotfound'), 'error'); $this->rc->output->send(); return; }
            unset($saved[$old]);
            $entry['search_name'] = $new;
            $saved[$new] = $entry;
            if (!$this->rc->user->save_prefs(['advanced_search' => $saved])) { $this->rc->output->show_message('errorsaving', 'error'); }
            else {
                $this->rc->output->show_message('"' . rcube::Q($new) . '" ' . $this->gettext('renamed_search'), 'confirmation');
                $this->rc->output->command('plugin.saved_search_renamed', ['old' => $old, 'new' => $new]);
            }
        }
        $this->rc->output->send();
    }

    public function favorite_search()
    {
        $name = $this->normalize_search_name(rcube_utils::get_input_value('search_name', rcube_utils::INPUT_POST, true));
        $prefs = (array) $this->rc->user->get_prefs();
        $saved = isset($prefs['advanced_search']) && is_array($prefs['advanced_search']) ? $prefs['advanced_search'] : [];
        if ($name === '' || !isset($saved[$name]) || !is_array($saved[$name])) { $this->rc->output->show_message($this->gettext('searchnotfound'), 'error'); }
        else {
            $favorite = $this->boolean_value(rcube_utils::get_input_value('favorite', rcube_utils::INPUT_POST));
            $saved[$name]['favorite'] = $favorite;
            if (!$this->rc->user->save_prefs(['advanced_search' => $saved])) { $this->rc->output->show_message('errorsaving', 'error'); }
            else { $this->rc->output->command('plugin.saved_search_favorite', ['name' => $name, 'favorite' => $favorite]); }
        }
        $this->rc->output->send();
    }

    private function get_saved_search_names($favorites_only = false)
    {
        $prefs = (array) $this->rc->user->get_prefs();
        $saved = isset($prefs['advanced_search']) && is_array($prefs['advanced_search']) ? $prefs['advanced_search'] : [];
        $names = [];
        $favorites = [];
        foreach ($saved as $name => $entry) {
            $name = (string) $name;
            if ($name !== '' && $this->normalize_search_name($name) === $name) {
                if (is_array($entry) && $this->boolean_value($entry['favorite'] ?? false)) { $favorites[] = $name; }
                else { $names[] = $name; }
            }
        }
        return $favorites_only ? $favorites : array_merge($favorites, $names);
    }
}
