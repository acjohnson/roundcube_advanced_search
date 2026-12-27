<?php
/**
 * Processing an advanced search over an E-Mail Account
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
 * @see     https://github.com/texxasrulez/advanced_search
 */

class advanced_search extends rcube_plugin
{

    
    const PLUGIN_VERSION = '3.7.1';
    const SEARCH_REQUEST = 'advanced_search_active';
    const PLUGIN_PACKAGE = 'acjohnson/advanced_search';
    const QUICK_HEADERS = ['subject', 'from', 'to', 'cc', 'bcc', 'replyto', 'followupto', 'body', 'text'];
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

    private function search_request($parts, $folder, $sub_folders, $quick_headers = [])
    {
        $context = [$parts, $folder, $sub_folders];
        foreach ($parts as $part) {
            if (($part['filter'] ?? null) === 'QUICK_SEARCH') {
                $context[] = $quick_headers;
                break;
            }
        }
        return self::SEARCH_REQUEST . '_' . md5(serialize($context));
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
            $this->rc->output->set_env('search_request', '');
            $this->rc->output->set_env('advanced_search_show_folder', false);
            $this->rc->output->set_env('advanced_search_folders', []);
            $this->rc->output->set_env('advanced_search_flags', []);
            $this->rc->output->set_env('advanced_search_scope', '');
            $this->rc->output->set_env('advanced_search_flag_filter', false);
            $this->rc->output->set_env('advanced_search_incomplete', false);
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
            $storage->set_folder($current);
            $storage->set_threading($threads);
            $storage->set_search_set($_SESSION['search']);
            $_SESSION['search'] = $storage->refresh_search();
        }

        return $args;
    }

    /**
     * Keep Roundcube's folder column and expose folder counts for optional result headers.
     */
    public function messages_list($args)
    {
        $set = $this->rc->storage->get_search_set();
        if (!$set || !$this->is_search_request($_SESSION['search_request'] ?? null)) {
            return $args;
        }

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
            if (is_array($part) && !$this->boolean_value($part['excluded'] ?? false)
                && in_array($part['filter'] ?? null, (array) ($this->config['flag_criteria'] ?? []), true)
            ) {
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

    private function normalize_search_parts($input)
    {
        if (!is_array($input) || count($input) > 100) {
            return false;
        }

        $parts = [];
        foreach ($input as $part) {
            if (!is_array($part) || !isset($part['filter']) || !is_string($part['filter'])) {
                return false;
            }
            $filter = strtoupper(trim($part['filter']));
            if (!array_key_exists($filter, (array) ($this->config['criteria'] ?? [])) && !in_array($filter, ['QUICK_SEARCH', 'SUBJECT_OR_FROM'], true)) {
                return false;
            }
            $method = $part['method'] ?? 'and';
            if (!is_string($method) || !in_array(strtolower($method), ['and', 'or'], true)) {
                return false;
            }
            $value = $part['filter-val'] ?? '';
            if (!is_scalar($value) || strlen((string) $value) > 4096 || strpos((string) $value, "\0") !== false) {
                return false;
            }
            $parts[] = [
                'filter' => $filter,
                'filter-val' => preg_replace('/[\r\n]+/', ' ', (string) $value),
                'method' => strtolower($method),
                'not' => $this->boolean_value($part['not'] ?? false) ? 'true' : 'false',
                'excluded' => $this->boolean_value($part['excluded'] ?? false) ? 'true' : 'false',
            ];
        }

        return $parts;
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
        $flag = in_array($filter, (array) ($this->config['flag_criteria'] ?? []), true);
        if (!$flag && trim($value) === '') {
            return 1;
        }

        $negated = $this->boolean_value($search_part['not']);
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
            $format = $this->rc->config->get('date_format', 'Y-m-d');
            $formats = array_unique([$format, strtr($format, ['d' => 'j']), strtr($format, ['m' => 'n']), strtr($format, ['d' => 'j', 'm' => 'n'])]);
            $date = false;
            foreach ($formats as $candidate) {
                $parsed = DateTimeImmutable::createFromFormat('!' . $candidate, $value);
                $errors = DateTimeImmutable::getLastErrors();
                if ($parsed && (!$errors || (!$errors['warning_count'] && !$errors['error_count'])) && $parsed->format($candidate) === $value) {
                    $date = $parsed;
                    break;
                }
            }
            if (!$date) {
                return 0;
            }
            $months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
            $command .= ' ' . $this->quote($date->format('d') . '-' . $months[(int) $date->format('n') - 1] . '-' . $date->format('Y'));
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
        if ($parts === false) {
            return 0;
        }
        if ($quick_headers !== null) {
            $quick_headers = $this->normalize_quick_headers($quick_headers);
        } else {
            $quick_headers = [];
            foreach ($parts as $part) {
                if ($part['filter'] === 'QUICK_SEARCH') {
                    $quick_headers = $this->quick_search_headers();
                    break;
                }
            }
        }

        $command = [];
        foreach ($parts as $part) {
            if ($this->boolean_value($part['excluded'])) {
                continue;
            }
            $part_command = $this->process_search_part($part, $quick_headers);
            if ($part_command === 0) {
                return 0;
            }
            if ($part_command === 1) {
                continue;
            }
            $command[] = ['method' => $part['method'], 'command' => $part_command['command'], 'group' => $part_command['group']];
        }

        return $this->build_search_string($command);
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
            $commands[] = $command;
        }

        // IMAP implicitly ANDs adjacent criteria; parentheses preserve OR groups.
        return implode(' ', $commands);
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
            'saved_searches' => $this->get_saved_search_names(),
            'title' => $this->i18n_strings['advsearch'],
            'date_criteria' => $this->config['date_criteria'] ?? [],
            'flag_criteria' => $this->config['flag_criteria'] ?? [],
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
        $layout_table->add_row(['class' => 'adv-search-folder']);
        $layout_table->add(['class' => 'adv-search-top-action'], $search_button->show());
        $folderConfig = ['name' => 'folder', 'id' => 'advanced-search-folder'];
        $layout_table->add(
            ['class' => 'adv-search-folder-options'],
            html::label('advanced-search-folder', rcube::Q($this->i18n_strings['in']) . ': ') .
            $this->folder_selector($folderConfig)->show($this->rc->storage->get_folder()) .
            html::tag('label', ['class' => 'sub-folders'],
                rcube::Q($this->i18n_strings['andsubfolders']) . ': ' .
                html::tag('input', ['type' => 'checkbox', 'name' => 'subfolder'])
            ) .
            html::span('adv-search-where', rcube::Q($this->i18n_strings['where']))
        );
        $first_row = $this->add_row(true);
        $layout_table->add_row(['class' => 'adv-search-criteria']);
        $layout_table->add(['class' => 'adv-search-and-or'], null);
        $layout_table->add(['class' => 'adv-search-fields'], $first_row);
        $layout_table->add_row(['class' => 'adv-search-actions']);
        $layout_table->add(['class' => 'adv-search-bottom-action'], $search_button->show());
        $layout_table->add(['class' => 'adv-search-secondary-actions'], $save_button . ' ' . $reset_button->show() . ' ' . $delete_button->show());

        $native_fields = array_map([$this, 'quick_header_label'], $this->quick_search_headers($this->rc->get_storage()->get_folder()));
        return html::tag(
            'div',
            ['id' => 'adsearch-popup'],
            html::tag(
                'form',
                ['method' => 'post', 'action' => '#'],
                $layout_table->show()
                    . html::tag('p', ['class' => 'adv-search-hint'], rcube::Q($this->gettext('subject_search_hint')))
                    . html::tag('p', ['class' => 'adv-search-native-fields', 'aria-live' => 'polite'], rcube::Q($this->gettext('quick_search_fields') . ' ' . implode(', ', $native_fields)))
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
        $preferred = (array) ($this->config['prefered_criteria'] ?? []);
        if (!in_array('QUICK_SEARCH', $preferred, true)) { array_unshift($preferred, 'QUICK_SEARCH'); }
        if (!in_array('SUBJECT_OR_FROM', $preferred, true)) { $preferred[] = 'SUBJECT_OR_FROM'; }
        $default = $this->config['default_criterion'] ?? 'QUICK_SEARCH';
        if (!isset($criteria[$default])) { $default = 'QUICK_SEARCH'; }
        $selected = false;
        $all_criteria = [
            $this->gettext('Common') => $preferred,
            $this->gettext('Addresses') => $this->config['email_criteria'] ?? [],
            $this->gettext('Dates') => $this->config['date_criteria'] ?? [],
            $this->gettext('Flags') => $this->config['flag_criteria'] ?? [],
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

        $tmp = html::tag('select', ['name' => 'filter', 'aria-label' => $this->gettext('searchcriteria')], $optgroups);
        $tmp .= html::tag('label', ['class' => 'adv-search-not'], rcube::Q($this->i18n_strings['not']) . ': ' . html::tag('input', ['type' => 'checkbox', 'name' => 'not']));
        $tmp .= html::tag('input', ['type' => 'text', 'name' => 'filter-val', 'aria-label' => $this->gettext('searchvalue')]);
        $tmp .= html::tag('label', ['class' => 'adv-search-exclude'], rcube::Q($this->i18n_strings['exclude']) . ': ' . html::tag('input', ['type' => 'checkbox', 'name' => 'filter-exclude']));
        $tmp .= html::tag('button', ['type' => 'button', 'name' => 'add', 'class' => 'add'], rcube::Q($this->i18n_strings['addfield']));

        if ($first) {
            $row_html = $tmp;
        } else {
            $and_or_select = new html_select(['name' => 'method', 'aria-label' => $this->gettext('searchoperator')]);
            $and_or_select->add($this->i18n_strings['and'], 'and');
            $and_or_select->add($this->i18n_strings['or'], 'or');
            $tmp .= html::tag('button', ['type' => 'button', 'name' => 'delete', 'class' => 'delete'], rcube::Q($this->i18n_strings['delete']));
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
    public function folder_selector($p = [])
    {
        $select = rcmail_action::folder_selector($p);
        $select->add($this->i18n_strings['allfolders'], 'all');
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
    public function trigger_search($inPagination = false)
    {
        $storage = $this->rc->get_storage();
        $search = $inPagination ? ($_SESSION['av_search'] ?? null) : rcube_utils::get_input_value('search', rcube_utils::INPUT_POST, true);
        $parts = $this->normalize_search_parts($search);
        $mbox = $inPagination ? ($_SESSION['av_folder'] ?? '') : rcube_utils::get_input_string('folder', rcube_utils::INPUT_POST, true);
        $current = $inPagination ? ($_SESSION['av_current_folder'] ?? $storage->get_folder() ?: 'INBOX') : rcube_utils::get_input_string('current_folder', rcube_utils::INPUT_POST, true);
        if (($mbox !== '' && !$this->valid_folder($mbox)) || ($current !== '' && !$this->valid_folder($current))) {
            $this->rc->output->show_message($this->gettext('invalidcriteria'), 'error');
            $this->rc->output->command('plugin.search_complete', false);
            $this->rc->output->send();
            return;
        }
        $mbox = strlen($mbox) ? $mbox : $storage->get_folder();
        $requested_headers = $inPagination ? ($_SESSION['av_quick_headers'] ?? null) : rcube_utils::get_input_value('quick_headers', rcube_utils::INPUT_POST);
        $quick_headers = $this->quick_search_headers($mbox === 'all' ? ($current ?: $storage->get_folder()) : $mbox, $requested_headers);
        $search_str = $this->get_search_query($search, $quick_headers);
        if ($parts === false || $search_str === 0 || $search_str === '') {
            $this->rc->output->show_message($this->gettext($parts === false || $search_str === 0 ? 'invalidcriteria' : 'emptysearch'), 'error');
            $this->rc->output->command('plugin.search_complete', false);
            $this->rc->output->send();
            return;
        }

        $sub = $inPagination ? ($_SESSION['av_sub_folders'] ?? false) : rcube_utils::get_input_value('sub_folders', rcube_utils::INPUT_POST);
        $sub = $this->boolean_value($sub);
        $request = $inPagination ? ($_SESSION['search_request'] ?? null) : $this->search_request($parts, $mbox, $sub, $quick_headers);
        $saved = $inPagination && !empty($_SESSION['search']) && $this->is_search_request($request);
        $folders = $saved ? [] : $this->search_folders($mbox, $sub);
        if ($mbox !== 'all') {
            $current = $mbox;
        } elseif (!strlen($current)) {
            $current = $storage->get_folder() ?: 'INBOX';
        }
        $storage->set_folder($current);
        $_SESSION['mbox'] = $current;

        $page = $inPagination ? (int) (rcube_utils::get_input_value('_page', rcube_utils::INPUT_POST) ?? ($_SESSION['page'] ?? 1)) : 1;
        $page = max(1, $page);
        $continue = $inPagination && $this->boolean_value(rcube_utils::get_input_value('_continue', rcube_utils::INPUT_POST));
        $refresh = $inPagination && $this->boolean_value(rcube_utils::get_input_value('_refresh', rcube_utils::INPUT_POST));
        if ($saved) {
            $storage->set_search_set($_SESSION['search']);
            if ($continue || $refresh) {
                $storage->refresh_search();
            }
        } else {
            $storage->set_search_set(null);
            $storage->search($folders, $search_str, RCUBE_CHARSET, rcmail_action_mail_index::sort_column());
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
        $_SESSION['search_scope'] = $mbox === 'all' ? 'all' : ($sub ? 'sub' : 'base');
        $_SESSION['last_text_search'] = '';
        $_SESSION['search_filter'] = 'ALL';
        $_SESSION['search_interval'] = '';
        $_SESSION['av_search'] = $parts;
        $_SESSION['av_folder'] = $mbox;
        $_SESSION['av_current_folder'] = $current;
        $_SESSION['av_sub_folders'] = $sub ? 'true' : 'false';
        $_SESSION['av_quick_headers'] = $quick_headers;

        $flags = $this->search_flag_filters($parts);
        $this->rc->output->set_env('advanced_search_flag_filter', !empty($flags));
        $this->rc->output->set_env('advanced_search_flags', $flags);
        $this->rc->output->set_env('advanced_search_quick_headers', $quick_headers);
        $this->rc->output->set_env('advanced_search_incomplete', !empty($result->incomplete));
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

    private function search_folders($mbox, $sub_folders)
    {
        $storage = $this->rc->get_storage();
        if ($mbox === 'all') {
            $folders = (array) $storage->list_folders_subscribed('', '*', 'mail', null, true);
            natcasesort($folders);
        } elseif ($sub_folders) {
            $folders = (array) $storage->list_folders_subscribed($mbox . $storage->get_hierarchy_delimiter(), '*', 'mail');
            natcasesort($folders);
            array_unshift($folders, $mbox);
        } else {
            $folders = [$mbox];
        }

        $folders = array_values(array_unique(array_filter($folders, static function ($folder) { return is_string($folder) && strlen($folder); })));
        return $folders ?: ['INBOX'];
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
        $folder = rcube_utils::get_input_string('folder', rcube_utils::INPUT_POST, true);
        if ($folder !== '' && !$this->valid_folder($folder)) {
            $this->rc->output->show_message($this->gettext('invalidcriteria'), 'error');
            $this->rc->output->send();
            return;
        }
        $saved[$search_name] = [
            'search' => $parts,
            'search_name' => $search_name,
            'folder' => strlen($folder) ? $folder : $this->rc->storage->get_folder(),
            'sub_folders' => $this->boolean_value(rcube_utils::get_input_value('sub_folders', rcube_utils::INPUT_POST)) ? 'true' : 'false',
        ];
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
        if ($parts === false || $query === 0 || $query === '' || !is_string($folder) || ($folder !== '' && !$this->valid_folder($folder))) {
            return false;
        }

        return [
            'search' => $parts,
            'search_name' => $search_name,
            'folder' => $folder !== '' ? $folder : $this->rc->storage->get_folder(),
            'sub_folders' => $this->boolean_value($search['sub_folders'] ?? false) ? 'true' : 'false',
        ];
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

    private function get_saved_search_names()
    {
        $prefs = (array) $this->rc->user->get_prefs();
        $saved = isset($prefs['advanced_search']) && is_array($prefs['advanced_search']) ? $prefs['advanced_search'] : [];
        $names = [];
        foreach (array_keys($saved) as $name) {
            $name = (string) $name;
            if ($name !== '' && $this->normalize_search_name($name) === $name) {
                $names[] = $name;
            }
        }
        return $names;
    }
}
