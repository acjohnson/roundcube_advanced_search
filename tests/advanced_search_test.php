<?php

// Standalone regression tests for the plugin's Roundcube integration points.
// Run with: php tests/advanced_search_test.php

if (!defined('RCUBE_CHARSET')) { define('RCUBE_CHARSET', 'UTF-8'); }

class rcube_plugin
{
    public $api;
    public $ID = 'advanced_search';
    protected $home;

    public function __construct($api = null)
    {
        $this->api = $api;
        $this->home = dirname(__DIR__);
    }

    public function gettext($key) { return $key; }
    public function load_config($file = 'config.inc.php') { return $file === 'config.inc.php.dist'; }
    public function local_skin_path() { return 'skins/elastic'; }
    public function include_stylesheet($file) {}
    public function include_script($file) {}
    public function add_texts($dir, $client = false) {}
    public function add_hook($name, $callback) {}
    public function register_action($name, $callback) {}
    public function url($path) { return $path; }
}

class rcube
{
    public static function Q($value) { return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}

class rcube_utils
{
    const INPUT_GET = 1;
    const INPUT_POST = 2;
    const INPUT_GPC = 3;

    public static function get_input_value($key, $source, $allow_html = false)
    {
        $value = null;
        if (($source & self::INPUT_GET) && isset($_GET[$key])) { $value = $_GET[$key]; }
        if (($source & self::INPUT_POST) && isset($_POST[$key])) { $value = $_POST[$key]; }
        return $value;
    }

    public static function get_input_string($key, $source, $allow_html = false)
    {
        $value = self::get_input_value($key, $source, $allow_html);
        return is_string($value) ? $value : '';
    }

    public static function rep_specialchars_output($value) { return rcube::Q($value); }
}

class rcube_imap_generic
{
    public static function escape($value, $force_quotes = false)
    {
        if ($value === '') { return '""'; }
        if (!$force_quotes && !preg_match('/[\x00-\x20\x22\x25\x28-\x2A\x5B-\x5D\x7B\x7D\x80-\xFF]/', $value)) {
            return $value;
        }
        if (preg_match('/[\r\n\x00\x80-\xFF]/', $value)) {
            return '{' . strlen($value) . "}\r\n" . $value;
        }
        return '"' . addcslashes($value, '\\"') . '"';
    }
    public static function sortHeaders($headers, $field, $order = 'ASC')
    {
        usort($headers, static function ($a, $b) use ($field, $order) {
            $left = $a->{$field} ?? $a->uid;
            $right = $b->{$field} ?? $b->uid;
            $comparison = is_numeric($left) && is_numeric($right) ? $left <=> $right : strcasecmp((string) $left, (string) $right);
            return $order === 'DESC' ? -$comparison : $comparison;
        });
        return $headers;
    }
}

class TestConfig
{
    public $values = [];
    public function get($key, $default = null) { return $this->values[$key] ?? $default; }
    public function set($key, $value) { $this->values[$key] = $value; }
}

class TestOutput
{
    public $env = [];
    public $commands = [];
    public $messages = [];
    public function set_env($key, $value) { $this->env[$key] = $value; }
    public function get_env($key) { return $this->env[$key] ?? null; }
    public function command($name, ...$args) { $this->commands[] = [$name, $args]; }
    public function show_message($message, $type = 'notice', $vars = null) { $this->messages[] = [$message, $type, $vars]; }
    public function send() { throw new TestResponse(); }
}

class TestResponse extends Exception {}

class TestUser
{
    public $prefs = [];
    public $save_calls = [];
    public $fail = false;
    public function get_prefs() { return $this->prefs; }
    public function save_prefs($prefs)
    {
        $this->save_calls[] = $prefs;
        if ($this->fail) { return false; }
        $this->prefs = array_replace($this->prefs, $prefs);
        return true;
    }
}

class TestResult
{
    public $multi = false;
    public $incomplete = false;
    public $error = false;
    public $sets = [];
    public $folder;
    public $count;
    public $message_count;
    public $uids = null;
    public $index = null;
    public $sort = null;
    public $order = 'ASC';

    public function __construct($folder, $count = 0, $multi = false)
    {
        $this->folder = $folder;
        $this->count = $count;
        $this->multi = $multi || is_array($folder);
    }

    public function count() { return $this->multi && $this->sets ? array_sum(array_map(static function ($set) { return $set->count(); }, $this->sets)) : $this->count; }
    public function count_messages() { return $this->message_count ?? $this->count(); }
    public function get_parameters($key) { return $key === 'MAILBOX' ? $this->folder : ($key === 'SORT' ? $this->sort : ($key === 'ORDER' ? $this->order : null)); }
    public function get_compressed() { return $this->multi ? '' : ($this->uids === null ? ($this->count ? '1:' . $this->count : '') : $this->uids); }
    public function is_error() { return $this->error; }
    public function get()
    {
        if ($this->multi) {
            if ($this->index !== null) { return $this->index; }
            $index = [];
            foreach ($this->sets as $set) { foreach ($set->get() as $uid) { $index[] = $uid . '-' . $set->folder; } }
            return $index;
        }
        $list = [];
        foreach (explode(',', $this->get_compressed()) as $part) {
            if ($part === '') { continue; }
            $range = explode(':', $part);
            foreach (range((int) $range[0], (int) ($range[1] ?? $range[0])) as $uid) { $list[] = (string) $uid; }
        }
        return $list;
    }
    public function filter($uids)
    {
        if ($this->multi) { return; }
        $filtered = array_values(array_intersect($this->get(), $uids));
        $this->uids = implode(',', $filtered);
        $this->count = count($filtered);
        $this->message_count = null;
    }
    public function add($set)
    {
        $this->sets[] = $set;
        if (!empty($set->incomplete)) { $this->incomplete = true; }
    }
    public function set_message_index($headers, $sort, $order)
    {
        $this->index = array_map(static function ($header) { return $header->uid . '-' . $header->folder; }, $headers);
        $this->sort = $sort;
        $this->order = $order;
    }
    public function revert()
    {
        $this->order = $this->order === 'ASC' ? 'DESC' : 'ASC';
        if ($this->multi) { $this->index = array_reverse($this->get()); foreach ($this->sets as $set) { $set->revert(); } }
        else { $this->uids = implode(',', array_reverse($this->get())); }
    }
}

class TestThreadResult extends TestResult
{
    public $tree;
    public $raw;
    public function __construct($folder, $tree) { parent::__construct($folder); $this->tree = $tree; }
    public function get_tree() { return $this->tree; }
    public function get()
    {
        $flatten = static function ($tree) use (&$flatten) { $uids = []; foreach ($tree as $uid => $children) { $uids[] = (string) $uid; $uids = array_merge($uids, $flatten($children)); } return $uids; };
        return $flatten($this->tree);
    }
    public function count() { return count($this->tree); }
    public function count_messages() { return count($this->get()); }
    public function get_compressed() { return implode(',', $this->get()); }
    public function init($raw) { $this->raw = $raw; }
}

class TestStorage
{
    public $folder = 'INBOX';
    public $threading = false;
    public $pagesize = 50;
    public $page = 1;
    public $search_set = null;
    public $search_calls = [];
    public $imap_calls = [];
    public $refresh_calls = 0;
    public $list_calls = [];
    public $fetch_calls = [];
    public $folders = ['INBOX', 'Archive'];
    public $result = null;
    public $refresh_result = null;
    public $hook = null;

    public function get_folder() { return $this->folder; }
    public function set_folder($folder) { $this->folder = $folder; }
    public function get_threading() { return $this->threading; }
    public function set_threading($threading) { $this->threading = $threading; }
    public function get_pagesize() { return $this->pagesize; }
    public function set_page($page) { $this->page = $page; }
    public function get_page() { return $this->page; }
    public function get_search_set() { return $this->search_set; }
    public function set_search_set($set)
    {
        $this->search_set = $set;
        if (!empty($set[1]->multi)) { $this->threading = false; }
    }
    public function search($folders, $query, $charset, $sort)
    {
        $this->search_calls[] = [$folders, $query, $charset, $sort];
        $args = ['folder' => $folders, 'search' => $query, 'charset' => $charset, 'sort_field' => $sort, 'result' => null];
        if ($this->hook) { $args = call_user_func($this->hook, $args); }
        if (!empty($args['result'])) { $result = $args['result']; }
        else {
            $this->imap_calls[] = [$folders, $query, $charset, $sort];
            $result = $this->result ?: new TestResult(is_array($folders) ? $folders[0] : $folders, 2, is_array($folders) && count($folders) > 1);
        }
        $this->set_search_set([$args['search'], $result, $charset, $sort, $args['search_sorted'] ?? false]);
        return $result;
    }
    public function refresh_search()
    {
        $this->refresh_calls++;
        if ($this->refresh_result) { $this->search_set[1] = $this->refresh_result; }
        elseif ($this->hook && !empty($_SESSION['av_refinement_snapshot'])) {
            $set = $this->search_set;
            $folders = $set[1]->get_parameters('MAILBOX');
            $this->search($folders, $set[0], $set[2], $set[3]);
        }
        return $this->search_set;
    }
    public function list_messages($folder, $page, $sort, $order)
    {
        $this->list_calls[] = [$folder, $page, $sort, $order];
        return [];
    }
    public function fetch_headers($folder, $uids, $sort = true, $force = false)
    {
        $this->fetch_calls[] = [$folder, $uids];
        $headers = [];
        foreach ($uids as $uid) { $headers[$uid] = (object) ['uid' => $uid, 'folder' => $folder, 'subject' => sprintf('%04d', $uid), 'date' => '2026-12-26']; }
        return $headers;
    }
    public function list_folders_subscribed($root = '', $name = '*', $filter = null, $rights = null, $skip_sort = false)
    {
        return $root === '' ? $this->folders : array_values(array_filter($this->folders, static function ($folder) use ($root) { return strpos($folder, $root) === 0; }));
    }
    public function get_hierarchy_delimiter() { return '/'; }
    public function count($folder, $mode) { return 10; }
    public function get_error_code() { return null; }
}

class rcmail_action_mail_index
{
    public static $lists = [];
    public static function sort_column() { return $_SESSION['sort_col'] ?? 'date'; }
    public static function sort_order() { return $_SESSION['sort_order'] ?? 'DESC'; }
    public static function list_pagetitle() {}
    public static function get_messagecount_text($count, $page = null) { return $count . ':' . $page; }
    public static function js_message_list($headers, $insert = false, $cols = null) { self::$lists[] = [$headers, $insert, $cols]; }
    public static function localize_foldername($folder, $full = false) { return $folder; }
    public static function display_server_error() {}
}

class rcmail
{
    private static $instance;
    public $config;
    public $output;
    public $user;
    public $storage;
    public $task = 'mail';
    public $action = '';

    public function __construct()
    {
        $this->config = new TestConfig();
        $this->output = new TestOutput();
        $this->user = new TestUser();
        $this->storage = new TestStorage();
    }

    public static function get_instance() { return self::$instance ?: (self::$instance = new self()); }
    public static function reset() { self::$instance = new self(); return self::$instance; }
    public function get_storage() { return $this->storage; }
    public function gettext($key) { return $key; }
}

require dirname(__DIR__) . '/advanced_search.php';

$tests = 0;
function same($expected, $actual, $message)
{
    global $tests;
    $tests++;
    if ($expected !== $actual) {
        throw new RuntimeException($message . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
    }
}
function truth($value, $message) { same(true, (bool) $value, $message); }
function property($object, $name, $value)
{
    $property = new ReflectionProperty($object, $name);
    $property->setAccessible(true);
    $property->setValue($object, $value);
}
function response($callback)
{
    try { $callback(); } catch (TestResponse $e) { return; }
    throw new RuntimeException('Expected an AJAX response');
}
function command($output, $name)
{
    foreach ($output->commands as $command) {
        if ($command[0] === $name) { return $command[1]; }
    }
    return null;
}
function plugin()
{
    $rc = rcmail::reset();
    $rc->config->values = [
        'date_format' => 'Y-m-d',
        'drafts_mbox' => 'Drafts',
        'list_cols' => ['subject'],
        'advanced_search_display_options' => [],
    ];
    $plugin = new advanced_search();
    property($plugin, 'rc', $rc);
    property($plugin, 'config', [
        'criteria' => array_fill_keys(['SUBJECT', 'SUBJECT_OR_FROM', 'BODY', 'HEADER FROM', 'SEEN', 'DELETED', 'SINCE', 'ON', 'BEFORE', 'LARGER', 'SMALLER', 'FLAGGED', 'DATE_RANGE', 'SENT_DATE_RANGE', 'HAS_ATTACHMENT', 'NO_ATTACHMENT'], ''),
        'flag_criteria' => ['SEEN', 'DELETED', 'FLAGGED', 'HAS_ATTACHMENT', 'NO_ATTACHMENT'],
        'date_criteria' => ['SINCE', 'ON', 'BEFORE', 'DATE_RANGE', 'SENT_DATE_RANGE'],
        'size_criteria' => ['LARGER', 'SMALLER'],
        'email_criteria' => ['HEADER FROM'],
        'target_menu' => 'messagemenu',
    ]);
    property($plugin, 'i18n_strings', ['has_been_saved' => 'has been saved', 'has_been_deleted' => 'has been deleted']);
    $rc->storage->hook = [$plugin, 'imap_search_before'];
    $_GET = $_POST = $_REQUEST = $_SESSION = [];
    rcmail_action_mail_index::$lists = [];
    return [$plugin, $rc];
}
function part($filter, $value = '', $method = 'and', $not = false, $excluded = false)
{
    return ['filter' => $filter, 'filter-val' => $value, 'method' => $method, 'not' => $not, 'excluded' => $excluded];
}
function revision_call($method, ...$args)
{
    $reflection = new ReflectionMethod(advanced_search::class, $method);
    $reflection->setAccessible(true);
    return $reflection->invoke(null, ...$args);
}
function instance_call($plugin, $method, ...$args)
{
    $reflection = new ReflectionMethod($plugin, $method);
    $reflection->setAccessible(true);
    return $reflection->invoke($plugin, ...$args);
}
function revision_fixture($path, $contents)
{
    if (!is_dir(dirname($path))) { mkdir(dirname($path), 0777, true); }
    file_put_contents($path, $contents);
}
function remove_revision_fixture($directory)
{
    if (!is_dir($directory)) { return; }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($directory);
}

try {
    $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);
    $info = advanced_search::info();
    same('advanced_search', $info['name'], 'Roundcube plugin identifier remains stable');
    same($composer['authors'][0]['name'], $info['vendor'], 'plugin vendor matches Composer author');
    same($composer['homepage'], $info['uri'], 'plugin URI matches Composer homepage');
    same($composer['license'], $info['license'], 'plugin license matches Composer');
    same($composer['name'], advanced_search::PLUGIN_PACKAGE, 'revision lookup uses the Composer package name');
    truth($info['version'] === advanced_search::PLUGIN_VERSION || preg_match('/\A' . preg_quote(advanced_search::PLUGIN_VERSION, '/') . '\+[0-9a-f]{7}\z/', $info['version']) === 1, 'plugin info exposes the source version and optional short revision');
    $installed_revision = revision_call('deployed_revision', dirname(__DIR__), [dirname(__DIR__, 2)]);
    same(advanced_search::PLUGIN_VERSION . ($installed_revision !== null ? '+' . substr($installed_revision, 0, 7) : ''), $info['version'], 'plugin info uses the deployed revision');
    same(advanced_search::PLUGIN_VERSION, advanced_search::PLUGIN_INFO['version'], 'base version remains unchanged');

    $fixture = sys_get_temp_dir() . '/roundcube-advanced-search-revision-' . bin2hex(random_bytes(6));
    $hash_a = 'abcdef1234567890abcdef1234567890abcdef12';
    $hash_b = '1234567890abcdef1234567890abcdef12345678';
    $hash_c = 'fedcba9876543210fedcba9876543210fedcba98';
    try {
        $checkout = $fixture . '/checkout';
        $composer_root = $fixture . '/roundcube';
        revision_fixture($checkout . '/.git/HEAD', "ref: refs/heads/master\n");
        revision_fixture($checkout . '/.git/refs/heads/master', "$hash_a\n");
        revision_fixture($checkout . '/.git_archival.txt', "commit: $hash_b\n");
        revision_fixture($composer_root . '/vendor/composer/installed.json', json_encode(['packages' => [
            ['name' => 'other/plugin', 'source' => ['reference' => $hash_a]],
            ['name' => $composer['name'], 'source' => ['reference' => $hash_c]],
        ]]));
        same($hash_a, revision_call('git_revision', $checkout), 'Git loose branch ref');
        same($hash_a, revision_call('deployed_revision', $checkout, [$composer_root]), 'Git checkout takes priority over archive and Composer metadata');
        revision_fixture($checkout . '/.git/HEAD', strtoupper($hash_b) . "\n");
        same($hash_b, revision_call('git_revision', $checkout), 'detached Git HEAD is normalized');
        revision_fixture($checkout . '/.git/HEAD', "ref: refs/heads/packed\n");
        revision_fixture($checkout . '/.git/packed-refs', "# pack-refs with: peeled\n$hash_a refs/heads/other\n$hash_b refs/heads/packed\n^$hash_c\n");
        same($hash_b, revision_call('git_revision', $checkout), 'Git packed refs are resolved');
        revision_fixture($checkout . '/.git/HEAD', "ref: refs/heads/../../outside\n");
        same(null, revision_call('git_revision', $checkout), 'Git ref traversal is rejected');
        revision_fixture($checkout . '/.git/HEAD', "ref: refs/heads/not-found\n");
        same(null, revision_call('git_revision', $checkout), 'missing Git ref is ignored');

        $worktree = $fixture . '/worktree';
        revision_fixture($worktree . '/.git', "gitdir: .git-metadata/worktrees/feature\n");
        revision_fixture($worktree . '/.git-metadata/worktrees/feature/HEAD', "ref: refs/heads/master\n");
        revision_fixture($worktree . '/.git-metadata/worktrees/feature/commondir', "../..\n");
        revision_fixture($worktree . '/.git-metadata/refs/heads/master', "$hash_c\n");
        same($hash_c, revision_call('git_revision', $worktree), 'Git worktree or submodule gitdir and commondir');

        $archive = $fixture . '/archive';
        revision_fixture($archive . '/.git_archival.txt', 'commit: $Format:%H$' . "\n");
        same(null, revision_call('archive_revision', $archive), 'unexpanded Git archive marker is ignored');
        revision_fixture($archive . '/.git_archival.txt', "commit: $hash_b\n");
        same($hash_b, revision_call('archive_revision', $archive), 'Git archive substitution');
        same($hash_b, revision_call('deployed_revision', $archive, [$composer_root]), 'archive revision takes priority over stale Composer metadata');
        revision_fixture($archive . '/.git_archival.txt', "commit: dev-master\n");
        same(null, revision_call('archive_revision', $archive), 'invalid archive revision is ignored');
        same($hash_c, revision_call('deployed_revision', $archive, [$composer_root]), 'Composer is used when Git and archive are unavailable');

        revision_fixture($composer_root . '/vendor/composer/installed.json', json_encode([
            ['name' => $composer['name'], 'installation-source' => 'dist', 'source' => ['reference' => $hash_a], 'dist' => ['reference' => $hash_b]],
        ]));
        same($hash_b, revision_call('composer_revision', [$composer_root]), 'Composer 1 flat metadata prefers the installed dist reference');
        revision_fixture($composer_root . '/vendor/composer/installed.json', '{invalid');
        revision_fixture($composer_root . '/composer.lock', json_encode(['packages' => [], 'packages-dev' => [
            ['name' => $composer['name'], 'source' => ['reference' => $hash_a]],
        ]]));
        same($hash_a, revision_call('composer_revision', [$composer_root]), 'Composer lock dev package fallback');
        revision_fixture($composer_root . '/composer.lock', json_encode(['packages' => [['name' => $composer['name'], 'source' => ['reference' => 'dev-master']]]]));
        same(null, revision_call('composer_revision', [$composer_root]), 'invalid Composer reference is ignored');
        same(null, revision_call('deployed_revision', $fixture . '/missing', []), 'no revision remains unknown');
    } finally {
        remove_revision_fixture($fixture);
    }

    [$plugin] = plugin();
    same('HEADER SUBJECT test', $plugin->get_search_query([part('SUBJECT', 'test')]), 'single criterion uses native subject header search');
    $separate_subjects = $plugin->get_search_query([part('SUBJECT', 'ebay'), part('SUBJECT', 'order')]);
    same('HEADER SUBJECT ebay HEADER SUBJECT order', $separate_subjects, 'subject AND matches native quick search restricted to Subject');
    same($separate_subjects, $plugin->get_search_query([part('SUBJECT', 'ebay order')]), 'the exact single Inbox field matches separate subject AND');
    same($separate_subjects, $plugin->get_search_query([part('SUBJECT', "  ebay\t  order  ")]), 'whitespace is split and trimmed like quick search');
    same('HEADER SUBJECT "ebay order"', $plugin->get_search_query([part('SUBJECT', '"ebay order"')]), 'quoted words stay an exact subject phrase');
    same('HEADER SUBJECT ebay HEADER SUBJECT "order confirmation"', $plugin->get_search_query([part('SUBJECT', 'ebay "order confirmation"')]), 'mixed words and quoted phrase');
    same('HEADER SUBJECT "a b" HEADER SUBJECT c', $plugin->get_search_query([part('SUBJECT', '"a b" c')]), 'phrase then term');
    same('HEADER SUBJECT "say \\"hello\\""', $plugin->get_search_query([part('SUBJECT', '"say \\"hello\\""')]), 'escaped quotes inside a phrase stay literal');
    same('', $plugin->get_search_query([part('SUBJECT', '""')]), 'empty quoted phrase is ignored');
    same('HEADER SUBJECT AND HEADER SUBJECT OR', $plugin->get_search_query([part('SUBJECT', 'AND OR')]), 'row controls, not literal words, provide boolean operators');
    same('NOT (HEADER SUBJECT ebay HEADER SUBJECT order)', $plugin->get_search_query([part('SUBJECT', 'ebay order', 'and', true)]), 'Not negates the whole subject field');
    same('OR (HEADER SUBJECT ebay HEADER SUBJECT order) BODY "x"', $plugin->get_search_query([
        part('SUBJECT', 'ebay order'), part('BODY', 'x', 'or'),
    ]), 'multiword subject is grouped as the left OR operand');
    same('OR BODY "x" (HEADER SUBJECT ebay HEADER SUBJECT order)', $plugin->get_search_query([
        part('BODY', 'x'), part('SUBJECT', 'ebay order', 'or'),
    ]), 'multiword subject is grouped as the right OR operand');
    same('OR HEADER SUBJECT ebay HEADER FROM ebay OR HEADER SUBJECT order HEADER FROM order', $plugin->get_search_query([
        part('SUBJECT_OR_FROM', 'ebay order'),
    ]), 'Subject or From matches native Inbox headers for each term');
    same('OR HEADER SUBJECT ebay HEADER FROM ebay OR HEADER SUBJECT order HEADER FROM order', $plugin->get_search_query([
        part('SUBJECT_OR_FROM', 'ebay'), part('SUBJECT_OR_FROM', 'order'),
    ]), 'separate Subject or From fields match the single field');
    same('OR HEADER SUBJECT "ebay order" HEADER FROM "ebay order"', $plugin->get_search_query([
        part('SUBJECT_OR_FROM', '"ebay order"'),
    ]), 'Subject or From preserves quoted phrases in each header');
    same('NOT (OR HEADER SUBJECT ebay HEADER FROM ebay)', $plugin->get_search_query([
        part('SUBJECT_OR_FROM', 'ebay', 'and', true),
    ]), 'Not negates the entire Subject or From predicate');
    same('NOT (OR HEADER SUBJECT ebay HEADER FROM ebay OR HEADER SUBJECT order HEADER FROM order)', $plugin->get_search_query([
        part('SUBJECT_OR_FROM', 'ebay order', 'and', true),
    ]), 'Not negates all Subject or From terms together');
    same('OR (OR HEADER SUBJECT ebay HEADER FROM ebay) BODY "x"', $plugin->get_search_query([
        part('SUBJECT_OR_FROM', 'ebay'), part('BODY', 'x', 'or'),
    ]), 'Subject or From is atomic when used in an outer OR');
    same('HEADER SUBJECT ' . rcube_imap_generic::escape('café') . ' HEADER SUBJECT order', $plugin->get_search_query([
        part('SUBJECT', 'café order'),
    ]), 'UTF-8 terms retain native IMAP literal escaping');
    same('HEADER FROM "ebay" HEADER SUBJECT order', $plugin->get_search_query([
        part('HEADER FROM', 'ebay'), part('SUBJECT', 'order'),
    ]), 'sender and subject can be combined to find a native default sender match');
    $native_inbox = 'OR HEADER SUBJECT ebay HEADER FROM ebay OR HEADER SUBJECT order HEADER FROM order';
    same($native_inbox, $plugin->get_search_query([part('QUICK_SEARCH', 'ebay order')]), 'quick search fields use native Inbox defaults without changing Subject Contains');
    same($native_inbox, $plugin->get_search_query([part('QUICK_SEARCH', 'ebay'), part('QUICK_SEARCH', 'order')]), 'separate quick search fields are equivalent to a single field');
    same('HEADER SUBJECT ebay HEADER SUBJECT order', $plugin->get_search_query([part('QUICK_SEARCH', 'ebay order')], 'subject'), 'quick search follows a subject-only native preference');
    same('HEADER SUBJECT ebay HEADER SUBJECT order', $plugin->get_search_query([part('SUBJECT', 'ebay order')], 'body,from'), 'explicit Subject stays subject-only even when native fields differ');
    same('BODY ebay BODY order', $plugin->get_search_query([part('QUICK_SEARCH', 'ebay order')], 'body'), 'quick search can follow a body-only native preference');
    same('TEXT "ebay order"', $plugin->get_search_query([part('QUICK_SEARCH', '"ebay order"')], 'text'), 'entire message preference and quoted phrase');
    same('OR HEADER SUBJECT ebay HEADER TO ebay', $plugin->get_search_query([part('QUICK_SEARCH', 'ebay')], 'subject,to'), 'custom native recipient field');
    same('OR HEADER SUBJECT ebay HEADER FROM ebay', $plugin->get_search_query([part('QUICK_SEARCH', 'ebay')], ' SUBJECT,from,subject,invalid '), 'native headers are normalized, deduplicated and whitelisted');
    same('HEADER SUBJECT ebay', $plugin->get_search_query([part('QUICK_SEARCH', 'ebay')], []), 'empty native headers fall back to Subject');
    same('HEADER SUBJECT ebay', $plugin->get_search_query([part('QUICK_SEARCH', 'ebay')], ['invalid' => 1]), 'unknown native headers cannot inject predicates');
    same('OR HEADER SUBJECT ebay (OR HEADER REPLY-TO ebay HEADER MAIL-REPLY-TO ebay)', $plugin->get_search_query([part('QUICK_SEARCH', 'ebay')], ['subject', 'replyto']), 'Reply-To aliases are grouped when combined with other fields');
    same('OR HEADER FOLLOWUP-TO ebay HEADER MAIL-FOLLOWUP-TO ebay', $plugin->get_search_query([part('QUICK_SEARCH', 'ebay')], ['followupto']), 'Followup-To aliases match native behavior');
    same('NOT (OR HEADER SUBJECT ebay HEADER FROM ebay)', $plugin->get_search_query([part('QUICK_SEARCH', 'ebay', 'and', true)]), 'quick search Not wraps every field');
    same('OR (OR HEADER SUBJECT ebay HEADER FROM ebay) BODY "x"', $plugin->get_search_query([part('QUICK_SEARCH', 'ebay'), part('BODY', 'x', 'or')]), 'quick search fields are atomic in an outer row OR');
    same('HEADER SUBJECT AND HEADER SUBJECT OR', $plugin->get_search_query([part('QUICK_SEARCH', 'AND OR')], 'subject'), 'quick field words remain literal and row controls provide boolean operators');
    $quick_parts = [part('QUICK_SEARCH', 'ebay')];
    truth(instance_call($plugin, 'search_request', $quick_parts, 'INBOX', false, ['subject']) !== instance_call($plugin, 'search_request', $quick_parts, 'INBOX', false, ['subject', 'from']), 'quick search IDs vary with native fields');
    same(instance_call($plugin, 'search_request', [part('SUBJECT', 'ebay')], 'INBOX', false, ['subject']), instance_call($plugin, 'search_request', [part('SUBJECT', 'ebay')], 'INBOX', false, ['subject', 'from']), 'explicit subject search ID does not depend on native fields');
    same('OR HEADER SUBJECT ebay HEADER SUBJECT order', $plugin->get_search_query([
        part('SUBJECT', 'ebay'), part('SUBJECT', 'order', 'or'),
    ]), 'subject OR remains grouped');
    same('NOT HEADER SUBJECT ebay', $plugin->get_search_query([part('SUBJECT', 'ebay', 'and', true)]), 'negated subject uses native header search');
    same('OR HEADER SUBJECT a BODY "b" HEADER FROM "x@example.com"', $plugin->get_search_query([
        part('SUBJECT', 'a'), part('BODY', 'b', 'or'), part('HEADER FROM', 'x@example.com'),
    ]), 'OR group followed by implicit AND');
    same('OR HEADER SUBJECT a (OR BODY "b" HEADER SUBJECT c)', $plugin->get_search_query([
        part('SUBJECT', 'a'), part('BODY', 'b', 'or'), part('SUBJECT', 'c', 'or'),
    ]), 'OR chain grouping');
    same('NOT SEEN', $plugin->get_search_query([part('SEEN', '', 'and', true)]), 'negated flag');
    same('NOT UNDELETED', $plugin->get_search_query([part('DELETED')]), 'explicit deleted search');
    same('UNDELETED', $plugin->get_search_query([part('DELETED', '', 'and', true)]), 'negated deleted search');
    same('SINCE "26-Dec-2026"', $plugin->get_search_query([part('SINCE', '2026-12-26')]), 'strict date');
    same('SINCE "03-Feb-2026"', $plugin->get_search_query([part('SINCE', '2026-2-3')]), 'unpadded date');
    same('SINCE "03-Feb-2026"', $plugin->get_search_query([part('SINCE', ' 2026-02-03 ')]), 'trimmed date');
    same(0, $plugin->get_search_query([part('SINCE', '2026-02-30')]), 'invalid date');
    same('LARGER 1572864', $plugin->get_search_query([part('LARGER', '1.5 MB')]), 'size units');
    same('SMALLER 1024', $plugin->get_search_query([part('SMALLER', '1KB')]), 'compact size unit');
    same(0, $plugin->get_search_query([part('LARGER', '1.1 B')]), 'fractional byte');
    same(0, $plugin->get_search_query([part('LARGER', '5G')]), 'IMAP size overflow');
    same('HEADER FROM "x@example.com"', $plugin->get_search_query([part('HEADER FROM', ' x@example.com, ')]), 'email trimming');
    same('HEADER SUBJECT a HEADER SUBJECT b', $plugin->get_search_query([part('SUBJECT', 'a "b"')]), 'quotes around a single word do not become literal');
    same('HEADER SUBJECT a HEADER SUBJECT "\\"b\\""', $plugin->get_search_query([part('SUBJECT', 'a \\"b\\"')]), 'escaped literal quotes are safely escaped for IMAP');
    same('HEADER SUBJECT a HEADER SUBJECT b', $plugin->get_search_query([part('SUBJECT', "a\r\nb")]), 'newline neutralization still separates terms');
    same('BODY "a b"', $plugin->get_search_query([part('BODY', 'a b')]), 'non-subject fields retain literal multiword behavior');
    same('', $plugin->get_search_query([part('SUBJECT', 'ignored', 'and', false, true)]), 'excluded criterion');
    same('', $plugin->get_search_query([part('SUBJECT', '')]), 'empty criterion');
    same(0, $plugin->get_search_query([part('UNSUPPORTED', 'x')]), 'unknown criterion');
    same(0, $plugin->get_search_query([part('SUBJECT', ['x'])]), 'non-scalar criterion');
    same(0, $plugin->get_search_query(array_fill(0, 101, part('SUBJECT', 'x'))), 'criterion limit');
    same(0, $plugin->get_search_query([part('SUBJECT', str_repeat('a', 4097))]), 'criterion value limit');
    same(0, $plugin->get_search_query([part('SUBJECT', "a\0b")]), 'NUL rejected');
    same('HEADER SUBJECT "x\\" OR ALL OR SUBJECT \\"y"', $plugin->get_search_query([part('SUBJECT', 'x" OR ALL OR SUBJECT "y')]), 'IMAP search predicate injection escaped');
    same('HEADER SUBJECT "x\\" Z999 UID STORE 1:* +FLAGS (\\\\Deleted) Z998 SUBJECT \\"y"', $plugin->get_search_query([part('SUBJECT', "x\"\r\nZ999 UID STORE 1:* +FLAGS (\\Deleted)\r\nZ998 SUBJECT \"y")]), 'IMAP command injection neutralized');

    [$plugin, $rc] = plugin();
    $rc->config->set('sent_mbox', 'Sent');
    same(['subject', 'from'], instance_call($plugin, 'quick_search_headers', 'INBOX'), 'native defaults for Inbox');
    same(['subject', 'to'], instance_call($plugin, 'quick_search_headers', 'Sent'), 'native defaults for Sent');
    same(['subject', 'to'], instance_call($plugin, 'quick_search_headers', 'Drafts'), 'native defaults for Drafts');
    $rc->config->set('search_mods', ['*' => ['subject' => 1, 'from' => 1], 'Archive' => ['body' => 1], 'INBOX' => ['subject' => 1]]);
    same(['subject'], instance_call($plugin, 'quick_search_headers', 'INBOX'), 'folder-specific native preference overrides wildcard');
    same(['body'], instance_call($plugin, 'quick_search_headers', 'Archive'), 'different folder native preference');
    same(['subject', 'from'], instance_call($plugin, 'quick_search_headers', 'Other'), 'wildcard native preference fallback');
    $_POST = ['search' => [part('QUICK_SEARCH', 'ebay order')], 'folder' => 'Archive', 'current_folder' => 'INBOX'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same('BODY ebay BODY order', $rc->storage->search_calls[0][1], 'search uses selected folder native preference when headers are not posted');
    same(['body'], $rc->output->env['advanced_search_quick_headers'], 'search exposes its effective native fields');
    same(['body'], $_SESSION['av_quick_headers'], 'search stores effective native fields for pagination');
    $quick_request = $rc->output->env['search_request'];
    $rc->output = new TestOutput();
    $_POST = ['_page' => '1', '_search' => $quick_request, 'quick_headers' => 'subject'];
    response(function () use ($plugin) { $plugin->trigger_search_pagination(); });
    same(1, count($rc->storage->search_calls), 'quick search pagination reuses saved results');
    same(['body'], $rc->output->env['advanced_search_quick_headers'], 'pagination ignores changed headers from a different request');
    $rc->output = new TestOutput();
    $_POST = ['search' => [part('QUICK_SEARCH', 'ebay order')], 'folder' => 'INBOX', 'quick_headers' => 'subject,from'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same($native_inbox, $rc->storage->search_calls[1][1], 'browser native preference is used when it differs from saved configuration');
    truth($quick_request !== $rc->output->env['search_request'], 'different folders or native headers cannot reuse an old search');

    [$plugin, $rc] = plugin();
    $_POST = ['search_name' => '  Café <team>  ', 'search' => [part('SUBJECT', 'x')], 'folder' => 'INBOX', 'sub_folders' => 'true'];
    response(function () use ($plugin) { $plugin->save_search(); });
    same(['Café <team>'], array_keys($rc->user->prefs['advanced_search']), 'saved search name');
    same('true', $rc->user->prefs['advanced_search']['Café <team>']['sub_folders'], 'saved scope');
    truth(strpos($rc->output->messages[0][0], '&lt;team&gt;') !== false, 'saved message escaped');
    same(['Café <team>'], command($rc->output, 'plugin.saved_search_saved'), 'save acknowledgement');
    $_GET = ['search_name' => 'Café <team>'];
    $rc->output = new TestOutput();
    response(function () use ($plugin) { $plugin->get_saved_search(); });
    same('Café <team>', command($rc->output, 'plugin.load_saved_search')[0]['search_name'], 'load saved search');
    $_POST = ['search_name' => 'Café <team>'];
    $rc->output = new TestOutput();
    response(function () use ($plugin) { $plugin->delete_search(); });
    same([], $rc->user->prefs['advanced_search'], 'delete saved search');
    same(['Café <team>'], command($rc->output, 'plugin.saved_search_deleted'), 'delete acknowledgement');
    $rc->user->fail = true;
    $rc->output = new TestOutput();
    $_POST = ['search_name' => 'failure', 'search' => [part('SUBJECT', 'x')]];
    response(function () use ($plugin) { $plugin->save_search(); });
    same(null, command($rc->output, 'plugin.saved_search_saved'), 'no acknowledgement on save failure');
    same('errorsaving', $rc->output->messages[0][0], 'save failure message');

    [$plugin, $rc] = plugin();
    $_GET = ['search_name' => 'forged', 'search' => [part('SUBJECT', 'x')], 'folder' => 'INBOX'];
    response(function () use ($plugin) { $plugin->save_search(); });
    same('searchnameempty', $rc->output->messages[0][0], 'GET cannot save a preference');
    same([], $rc->user->save_calls, 'GET save never persists');
    $rc->user->prefs['advanced_search'] = ['forged' => []];
    $rc->output = new TestOutput();
    response(function () use ($plugin) { $plugin->delete_search(); });
    same('searchnameempty', $rc->output->messages[0][0], 'GET cannot delete a preference');
    same(['forged'], array_keys($rc->user->prefs['advanced_search']), 'GET delete never mutates');

    [$plugin, $rc] = plugin();
    $rc->user->prefs['advanced_search'] = [
        'legacy' => ['search' => [part('SUBJECT', 'x')], 'folder' => 'Archive', 'sub_folders' => true, 'search_name' => 'spoofed', 'extra' => 'private'],
        'bad-parts' => ['search' => [null]],
        'bad-folder' => ['search' => [part('SUBJECT', 'x')], 'folder' => "INBOX\nLOGOUT"],
        'bad-name' . "\0" => ['search' => [part('SUBJECT', 'x')]],
        'bad-utf8' . "\xFF" => ['search' => [part('SUBJECT', 'x')]],
    ];
    $_GET = ['search_name' => 'legacy'];
    response(function () use ($plugin) { $plugin->get_saved_search(); });
    $loaded = command($rc->output, 'plugin.load_saved_search')[0];
    same('legacy', $loaded['search_name'], 'legacy search name cannot be spoofed');
    same('Archive', $loaded['folder'], 'legacy folder preserved');
    same('true', $loaded['sub_folders'], 'legacy boolean normalized');
    same(false, isset($loaded['extra']), 'legacy preference fields not exposed');
    foreach (['bad-parts', 'bad-folder'] as $name) {
        $rc->output = new TestOutput();
        $_GET = ['search_name' => $name];
        response(function () use ($plugin) { $plugin->get_saved_search(); });
        same('searchnotfound', $rc->output->messages[0][0], 'malformed saved preference rejected');
        same([false], command($rc->output, 'plugin.load_saved_search'), 'malformed preference not sent to UI');
    }
    $method = new ReflectionMethod($plugin, 'get_saved_search_names');
    $method->setAccessible(true);
    same(['legacy', 'bad-parts', 'bad-folder'], $method->invoke($plugin), 'invalid preference names not exposed');

    [$plugin, $rc] = plugin();
    $_GET = ['search' => [part('SUBJECT', 'x')], 'folder' => 'INBOX'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same('invalidcriteria', $rc->output->messages[0][0], 'GET cannot start search');
    same([], $rc->storage->search_calls, 'GET search never reaches IMAP');
    $rc->output = new TestOutput();
    $_GET = [];
    $_POST = ['search' => [part('SUBJECT', 'x')], 'folder' => "INBOX\r\nZ999 LOGOUT"];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same('invalidcriteria', $rc->output->messages[0][0], 'invalid folder rejected');
    same([], $rc->storage->search_calls, 'invalid folder never reaches IMAP');
    $rc->output = new TestOutput();
    $_POST = ['search_name' => 'bad-folder', 'search' => [part('SUBJECT', 'x')], 'folder' => "INBOX\0"];
    response(function () use ($plugin) { $plugin->save_search(); });
    same('invalidcriteria', $rc->output->messages[0][0], 'saved folder rejected');
    same([], $rc->user->save_calls, 'invalid saved folder not persisted');

    [$plugin, $rc] = plugin();
    $_GET = ['_draft_uid' => '42-Drafts'];
    $_REQUEST = $_GET;
    $plugin->startup(['task' => 'mail', 'action' => 'compose']);
    same('42', $_GET['_draft_uid'], 'qualified draft UID for compose');
    same('42', $_REQUEST['_draft_uid'], 'qualified draft UID in request');
    $_GET = ['_draft_uid' => '42-Other'];
    $_REQUEST = $_GET;
    $plugin->startup(['task' => 'mail', 'action' => 'compose']);
    same('42-Other', $_GET['_draft_uid'], 'other folder draft UID preserved');
    $_POST = ['_draft_saveid' => '42-Drafts'];
    $_REQUEST = $_POST;
    $plugin->startup(['task' => 'mail', 'action' => 'send']);
    same('42', $_POST['_draft_saveid'], 'qualified draft save ID for deletion');
    $_GET = ['_uid' => '42-Archive'];
    $_REQUEST = $_GET;
    $plugin->startup(['task' => 'mail', 'action' => 'show']);
    same('42-Archive', $_GET['_uid'], 'native qualified UID preserved');
    $_GET = ['_uid' => '42__MB__0123456789abcdef0123456789abcdef'];
    $_REQUEST = $_GET;
    $plugin->startup(['task' => 'mail', 'action' => 'show']);
    same('42', $_GET['_uid'], 'legacy UID accepted');
    $_GET = [];
    $_REQUEST = [];
    $_SESSION = ['search_request' => advanced_search::SEARCH_REQUEST];
    $plugin->startup(['task' => 'mail', 'action' => 'list']);
    same('', $rc->output->env['search_request'], 'leaving advanced search clears native search token');
    same('base', $rc->output->env['search_scope'], 'leaving advanced search restores native scope');
    same([], $rc->output->env['advanced_search_flags'], 'leaving advanced search clears flags');

    [$plugin, $rc] = plugin();
    $set = ['HEADER SUBJECT x', new TestResult('INBOX', 2), 'UTF-8', 'date', false];
    $_SESSION = ['search_request' => advanced_search::SEARCH_REQUEST, 'search' => $set, 'av_current_folder' => 'INBOX', 'av_search' => [part('SUBJECT', 'x')]];
    $_GET = ['_search' => advanced_search::SEARCH_REQUEST, '_refresh' => '1'];
    $rc->config->set('message_threading', ['INBOX' => true]);
    $args = ['task' => 'mail', 'action' => 'list'];
    same($args, $plugin->ready($args), 'native list action preserved');
    same(1, $rc->storage->refresh_calls, 'native list refresh');
    same(true, $rc->storage->threading, 'native threading preserved on refresh');
    $rc->storage->refresh_calls = 0;
    $_GET = ['_search' => advanced_search::SEARCH_REQUEST];
    $plugin->ready($args);
    same(0, $rc->storage->refresh_calls, 'native pagination reuses search');
    $set[1]->incomplete = true;
    $_SESSION['search'] = $set;
    $rc->action = 'list';
    $rc->storage->set_search_set($set);
    $plugin->messages_list(['cols' => ['subject'], 'messages' => []]);
    same([advanced_search::SEARCH_REQUEST], command($rc->output, 'plugin.search_continue'), 'native incomplete search continuation');

    [$plugin, $rc] = plugin();
    $_SESSION = ['search_request' => advanced_search::SEARCH_REQUEST, 'av_search' => [part('SUBJECT', 'x')]];
    response(function () use ($plugin) { $plugin->trigger_search_pagination(); });
    same('searchexpired', $rc->output->messages[0][0], 'expired pagination');
    same([false], command($rc->output, 'plugin.search_complete'), 'expired pagination completion');

    [$plugin, $rc] = plugin();
    $rc->storage->result = new TestResult(['Archive', 'INBOX'], 3, true);
    $rc->storage->result->sets = [new TestResult('Archive', 1), new TestResult('INBOX', 2)];
    $_POST = ['search' => [part('SUBJECT', 'x')], 'folder' => 'all', 'current_folder' => 'INBOX'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same(['Archive', 'INBOX'], $rc->storage->search_calls[0][0], 'all-folder search ordering');
    same('all', $_SESSION['search_scope'], 'all-folder search scope');
    same('all', $rc->output->env['advanced_search_scope'], 'plugin-specific search scope');
    same(null, $rc->output->env['search_scope'] ?? null, 'native quick-search scope preserved');
    same('INBOX', $_SESSION['av_current_folder'], 'all-folder current folder');
    $request = $rc->output->env['search_request'];
    truth(preg_match('/^advanced_search_active_[a-f0-9]{32}$/D', $request) === 1, 'native search token');
    same($request, $_SESSION['search_request'], 'native search token stored in session');
    same(true, $rc->output->env['multifolder_listing'], 'multifolder environment');
    same([true], command($rc->output, 'plugin.search_complete'), 'search completion');
    $rc->output = new TestOutput();
    $_GET = ['_page' => '2', '_search' => $request];
    $_POST = [];
    response(function () use ($plugin) { $plugin->trigger_search_pagination(); });
    same('searchexpired', $rc->output->messages[0][0], 'GET cannot trigger plugin continuation');
    $rc->output = new TestOutput();
    $_GET = [];
    $_POST = ['_page' => '2', '_search' => $request];
    response(function () use ($plugin) { $plugin->trigger_search_pagination(); });
    same(1, count($rc->storage->search_calls), 'pagination reuses native results');
    same(1, $rc->storage->page, 'page clamped to available results');
    $_SESSION['sort_col'] = 'subject';
    $_SESSION['sort_order'] = 'ASC';
    $rc->output = new TestOutput();
    $_POST = ['_page' => '1', '_search' => $request];
    response(function () use ($plugin) { $plugin->trigger_search_pagination(); });
    same(['INBOX', 1, 'subject', 'ASC'], $rc->storage->list_calls[count($rc->storage->list_calls) - 1], 'pagination uses native sorting');
    $rc->output = new TestOutput();
    $_POST = ['_page' => '2', '_search' => 'advanced_search_active_00000000000000000000000000000000'];
    response(function () use ($plugin) { $plugin->trigger_search_pagination(); });
    same('searchexpired', $rc->output->messages[0][0], 'different tab search cannot reuse another search set');
    $rc->output = new TestOutput();
    $_GET = [];
    $_POST = ['search' => [part('SUBJECT', 'different')], 'folder' => 'all', 'current_folder' => 'INBOX'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    truth($request !== $rc->output->env['search_request'], 'different criteria produce distinct native search tokens');

    [$plugin, $rc] = plugin();
    $incomplete = new TestResult('INBOX', 1);
    $incomplete->incomplete = true;
    $rc->storage->result = $incomplete;
    $_POST = ['search' => [part('SUBJECT', 'x')], 'folder' => 'INBOX'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    $request = $rc->output->env['search_request'];
    same([$request], command($rc->output, 'plugin.search_continue'), 'incomplete plugin search continuation token');
    same(null, command($rc->output, 'plugin.search_complete'), 'incomplete plugin search waits for completion');
    $rc->output = new TestOutput();
    $rc->storage->refresh_result = new TestResult('INBOX', 2);
    $_GET = [];
    $_POST = ['_continue' => '1', '_search' => $request];
    response(function () use ($plugin) { $plugin->trigger_search_pagination(); });
    same(1, $rc->storage->refresh_calls, 'continuation refreshes native result');
    same([true], command($rc->output, 'plugin.search_complete'), 'continuation completes search');

    [$plugin, $rc] = plugin();
    $threaded = new TestResult('INBOX', 2);
    $threaded->message_count = 5;
    $rc->storage->threading = true;
    $rc->storage->result = $threaded;
    $_POST = ['search' => [part('SUBJECT', 'x')], 'folder' => 'INBOX'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same(2, $rc->output->env['messagecount'], 'threaded pagination counts roots');
    same(['nr' => 5], $rc->output->messages[0][2], 'threaded search reports all matching messages');

    [$plugin, $rc] = plugin();
    $result = new TestResult(['Archive', 'INBOX'], 3, true);
    $result->sets = [new TestResult('Archive', 1), new TestResult('INBOX', 2)];
    $rc->storage->set_search_set(['SEEN', $result, 'UTF-8', 'date', false]);
    $_SESSION = ['search_request' => advanced_search::SEARCH_REQUEST, 'av_search' => [part('SEEN')]];
    $rc->config->set('advanced_search_display_options', ['_show_message_mbox_info' => true, '_show_message_label_header' => true]);
    $args = $plugin->messages_list(['cols' => ['subject'], 'messages' => []]);
    same(['subject', 'folder'], $args['cols'], 'folder column preference');
    same(['SEEN'], $rc->output->env['advanced_search_flags'], 'flag filter environment');
    same([['folder' => 'Archive', 'name' => 'Archive', 'count' => 1], ['folder' => 'INBOX', 'name' => 'INBOX', 'count' => 2]], $rc->output->env['advanced_search_folders'], 'folder header counts');
    $rc->config->set('advanced_search_display_options', []);
    $args = $plugin->messages_list(['cols' => ['subject', 'folder'], 'messages' => []]);
    same(['subject'], $args['cols'], 'disabled folder column is removed');
    same([], $rc->output->env['advanced_search_folders'], 'disabled folder headers are removed');

    [$plugin, $rc] = plugin();
    $now = new DateTimeImmutable('2026-12-26');
    $bounds = instance_call($plugin, 'date_bounds', 'last7', $now);
    same(['2026-12-20', '2026-12-26'], array_map(static function ($date) { return $date->format('Y-m-d'); }, $bounds), 'rolling last seven days include today and six previous days');
    $bounds = instance_call($plugin, 'date_bounds', 'lastmonth', $now);
    same(['2026-11-01', '2026-11-30'], array_map(static function ($date) { return $date->format('Y-m-d'); }, $bounds), 'calendar last month boundaries');
    $bounds = instance_call($plugin, 'date_bounds', 'older1year', $now);
    same(null, $bounds[0], 'older preset has no start boundary');
    same('2025-12-25', $bounds[1]->format('Y-m-d'), 'older preset is exclusive of the anniversary');
    same('SINCE "01-Jan-2026" BEFORE "01-Feb-2026"', $plugin->get_search_query([part('DATE_RANGE', '2026-01-01..2026-01-31')]), 'range uses inclusive end with IMAP BEFORE next day');
    same('SENTSINCE "01-Jan-2026" SENTBEFORE "01-Feb-2026"', $plugin->get_search_query([part('SENT_DATE_RANGE', '2026-01-01..2026-01-31')]), 'sent range uses sent date headers');
    same('SINCE "01-Jan-2026"', $plugin->get_search_query([part('DATE_RANGE', '2026-01-01..')]), 'open start range');
    same('BEFORE "01-Feb-2026"', $plugin->get_search_query([part('DATE_RANGE', '..2026-01-31')]), 'open end range');
    same('NOT (SINCE "01-Jan-2026" BEFORE "01-Feb-2026")', $plugin->get_search_query([part('DATE_RANGE', '2026-01-01..2026-01-31', 'and', true)]), 'negation applies to whole range');
    same(0, $plugin->get_search_query([part('DATE_RANGE', '2026-02-02..2026-02-01')]), 'reversed date range rejected');
    same(0, $plugin->get_search_query([part('DATE_RANGE', '2026-02-30..')]), 'invalid range date rejected');
    $native_attachment = instance_call($plugin, 'attachment_command');
    truth(strpos($native_attachment, 'HEADER Content-Type ' . rcube_imap_generic::escape('application/')) !== false, 'attachment uses native content type');
    truth(strpos($native_attachment, 'KEYWORD $HasAttachment NOT KEYWORD $HasNoAttachment') !== false, 'attachment uses native keyword semantics');
    same($native_attachment, $plugin->get_search_query([part('HAS_ATTACHMENT')]), 'has attachment is a valueless native criterion');
    same('NOT (' . $native_attachment . ')', $plugin->get_search_query([part('NO_ATTACHMENT')]), 'no attachment negates the whole native expression');
    same($native_attachment, $plugin->get_search_query([part('NO_ATTACHMENT', '', 'and', true)]), 'Not reverses no attachment');
    same('OR (' . $native_attachment . ') HEADER SUBJECT x', $plugin->get_search_query([part('HAS_ATTACHMENT'), part('SUBJECT', 'x', 'or')]), 'attachment is grouped when used as an OR operand');
    same([], instance_call($plugin, 'search_flag_filters', [part('HAS_ATTACHMENT')]), 'attachment does not trigger native flag refresh');

    $group = static function ($children, $method = 'and', $not = false, $excluded = false) { return ['type' => 'group', 'method' => $method, 'not' => $not, 'excluded' => $excluded, 'children' => $children]; };
    same('OR HEADER SUBJECT root (OR (HEADER SUBJECT a HEADER SUBJECT b) HEADER SUBJECT c)', $plugin->get_search_query([
        part('SUBJECT', 'root'), $group([part('SUBJECT', 'a'), part('SUBJECT', 'b')], 'or'), part('SUBJECT', 'c', 'or'),
    ]), 'nested group is atomic in an outer OR chain');
    same('HEADER SUBJECT root NOT (OR HEADER SUBJECT a HEADER SUBJECT b)', $plugin->get_search_query([
        part('SUBJECT', 'root'), $group([part('SUBJECT', 'a'), part('SUBJECT', 'b', 'or')], 'and', true),
    ]), 'group Not negates its whole expression');
    same('HEADER SUBJECT root', $plugin->get_search_query([part('SUBJECT', 'root'), $group([part('SUBJECT', 'ignored')], 'or', false, true)]), 'excluded group is ignored');
    $deep = [part('SUBJECT', 'deep')];
    for ($i = 0; $i < 6; $i++) { $deep = [$group($deep)]; }
    same(0, $plugin->get_search_query($deep), 'group depth is bounded');
    same(0, $plugin->get_search_query([$group(array_fill(0, 100, part('SUBJECT', 'x')))]), 'criteria limit includes groups and children');

    [$plugin, $rc] = plugin();
    $rc->storage->folders = ['INBOX', 'Archive', 'Archive/Child', 'Trash', 'Trash/Old', 'Junk', 'Spam', 'Sent'];
    $rc->config->set('trash_mbox', 'Trash');
    $rc->config->set('junk_mbox', 'Junk');
    $scope = instance_call($plugin, 'normalize_folder_scope', 'INBOX', ['INBOX', 'Archive', 'INBOX'], true, true, true);
    same(['INBOX', 'Archive', 'Archive/Child'], instance_call($plugin, 'search_folders', 'INBOX', true, $scope), 'selected folders include subfolders once and exclude Trash/Spam');
    same(['Archive', 'Archive/Child', 'INBOX', 'Sent'], instance_call($plugin, 'search_folders', 'all', false, $scope), 'all folders excludes configured and conventional Trash/Spam roots and descendants');
    $trash_scope = instance_call($plugin, 'normalize_folder_scope', 'Trash', [], false, true, true);
    same([], instance_call($plugin, 'search_folders', 'Trash', false, $trash_scope), 'explicitly excluded folder never falls back to Inbox');
    $scope = instance_call($plugin, 'normalize_folder_scope', 'INBOX', ['INBOX', 'Sent'], false, false, false);
    $queries = instance_call($plugin, 'search_queries', [part('QUICK_SEARCH', 'x')], ['INBOX', 'Sent'], $scope, ['subject', 'from'], ['INBOX' => ['subject', 'from'], 'Sent' => ['subject', 'to']]);
    same(['INBOX' => 'OR HEADER SUBJECT x HEADER FROM x', 'Sent' => 'OR HEADER SUBJECT x HEADER TO x'], $queries, 'explicit multiple folders use each native field set');
    $scope = instance_call($plugin, 'normalize_folder_scope', 'INBOX', ['INBOX', 'Archive'], false, false, false);
    same('OR HEADER SUBJECT x HEADER FROM x', instance_call($plugin, 'search_queries', [part('QUICK_SEARCH', 'x')], ['INBOX', 'Archive'], $scope, ['subject', 'from'], []), 'identical folder headers share one native query');

    [$plugin, $rc] = plugin();
    $prior = new TestResult('INBOX', 2);
    $prior->uids = '4,7';
    $_SESSION = ['search_request' => 'native-token', 'search' => ['HEADER SUBJECT original', $prior, 'UTF-8', 'date', false], 'search_scope' => 'base', 'mbox' => 'INBOX'];
    $_POST = ['search' => [part('SUBJECT', 'new')], 'folder' => 'Archive', 'within_results' => 'true', '_search' => 'native-token'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same(['INBOX'], $rc->storage->search_calls[0][0], 'native refinement inherits the result folder instead of the posted folder');
    same('UID 4,7 (HEADER SUBJECT original) (HEADER SUBJECT new)', $rc->storage->search_calls[0][1], 'refinement intersects the exact native UID set and prior criteria');
    same('HEADER SUBJECT original', $_SESSION['av_refinement_parent'], 'refinement parent is stored without UIDs for saving');
    same('(HEADER SUBJECT original) (HEADER SUBJECT new)', $_SESSION['av_refinement_query'], 'refinement query without UIDs is retained for chaining');
    $request = $rc->output->env['search_request'];
    $rc->output = new TestOutput();
    $_POST = ['_search' => $request, '_page' => '1'];
    response(function () use ($plugin) { $plugin->trigger_search_pagination(); });
    same(1, count($rc->storage->search_calls), 'refinement pagination reuses the native set');
    $rc->output = new TestOutput();
    $_POST = ['search' => [part('SUBJECT', 'new')], 'within_results' => 'true', '_search' => 'wrong'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same('searchexpired', $rc->output->messages[0][0], 'refinement rejects stale result tokens');
    same(1, count($rc->storage->search_calls), 'stale refinement never reaches IMAP');

    [$plugin, $rc] = plugin();
    $multi = new TestResult(['INBOX', 'Archive', 'Trash'], 2, true);
    $multi->sets = [new TestResult('INBOX', 2), new TestResult('Archive', 0), new TestResult('Trash', 1)];
    $multi->sets[0]->uids = '4,7';
    $multi->sets[2]->uids = '9';
    $_SESSION = ['search_request' => 'native-multi', 'search' => ['HEADER SUBJECT original', $multi, 'UTF-8', 'date', false], 'search_scope' => 'all', 'mbox' => 'INBOX'];
    $rc->storage->folders = ['INBOX', 'Archive', 'Trash'];
    $_POST = ['search' => [part('SUBJECT', 'new')], 'folder' => 'all', 'within_results' => 'true', '_search' => 'native-multi'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same(['INBOX', 'Trash'], $rc->storage->search_calls[0][0], 'multifolder refinement omits folders with no prior results');
    same(['INBOX' => 'UID 4,7 (HEADER SUBJECT original) (HEADER SUBJECT new)', 'Trash' => 'UID 9 (HEADER SUBJECT original) (HEADER SUBJECT new)'], $rc->storage->search_calls[0][1], 'each folder is restricted to its own prior UIDs');

    [$plugin, $rc] = plugin();
    $large = implode(',', range(2, 2200, 2));
    truth(strlen($large) > advanced_search::MAX_UID_QUERY, 'sparse UID fixture exceeds the IMAP command bound');
    same(true, instance_call($plugin, 'valid_uid_set', '1:3,8,10:12'), 'bounded UID ranges are valid');
    same(false, instance_call($plugin, 'valid_uid_set', '1,,3'), 'malformed UID sets are rejected');
    same(false, instance_call($plugin, 'valid_uid_set', '0,3'), 'UID zero is rejected');
    same(false, instance_call($plugin, 'valid_uid_set', '9:3'), 'reversed UID ranges are rejected');
    same(false, instance_call($plugin, 'valid_uid_set', '4294967296'), 'UIDs outside the IMAP range are rejected');
    same('1:3,8,10:12', instance_call($plugin, 'compress_uid_list', ['12', '1', '2', '3', '8', '10', '11', '2']), 'raw UID lists are normalized and compressed');
    $ranges = instance_call($plugin, 'uid_ranges', '1:3,8,10:12');
    same(true, instance_call($plugin, 'uid_in_ranges', 11, $ranges), 'large snapshot lookup matches range members');
    same(false, instance_call($plugin, 'uid_in_ranges', 9, $ranges), 'large snapshot lookup excludes gaps');
    $prior = new TestResult('INBOX', 1100);
    $prior->uids = $large;
    $_SESSION = ['search_request' => 'native-large', 'search' => ['HEADER SUBJECT original', $prior, 'UTF-8', 'date', false], 'search_scope' => 'base', 'mbox' => 'INBOX'];
    $matched = new TestResult('INBOX', 1101);
    $matched->uids = $large . ',2202';
    $rc->storage->result = $matched;
    $_POST = ['search' => [part('SUBJECT', 'new')], 'within_results' => 'true', '_search' => 'native-large'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same('(HEADER SUBJECT original) (HEADER SUBJECT new)', $rc->storage->imap_calls[0][1], 'oversized snapshots use a bounded semantic IMAP query');
    same(1, count($rc->storage->imap_calls), 'large refinement runs one native IMAP search, not one per UID');
    same(1100, $rc->storage->get_search_set()[1]->count_messages(), 'large result is intersected exactly in PHP');
    same(false, in_array('2202', $rc->storage->get_search_set()[1]->get(), true), 'new matching mail cannot enter an oversized snapshot');
    same($large, $_SESSION['av_refinement_snapshot']['uids']['INBOX'], 'the full oversized snapshot is retained only in session');
    same('(HEADER SUBJECT original) (HEADER SUBJECT new)', $_SESSION['av_refinement_query'], 'oversized semantic parent remains reusable');
    $request = $rc->output->env['search_request'];
    $rc->output = new TestOutput();
    $rc->storage->result = new TestResult('INBOX', 1101);
    $rc->storage->result->uids = $large . ',2202';
    $_POST = ['_search' => $request, '_page' => '1', '_refresh' => 'true'];
    response(function () use ($plugin) { $plugin->trigger_search_pagination(); });
    same(2, count($rc->storage->imap_calls), 'refresh reruns only the bounded native query');
    same(1100, $rc->storage->get_search_set()[1]->count_messages(), 'refresh preserves the large exact snapshot');
    same(false, in_array('2202', $rc->storage->get_search_set()[1]->get(), true), 'new matching mail cannot enter on refresh');
    $rc->output = new TestOutput();
    $_POST = ['search_name' => 'Large refinement', 'search' => [part('SUBJECT', 'new')], 'within_results' => 'true', '_search' => $request];
    response(function () use ($plugin) { $plugin->save_search(); });
    same('HEADER SUBJECT original', $rc->user->prefs['advanced_search']['Large refinement']['base_query'], 'saving a large refinement stores only the original semantic parent');
    same(false, isset($rc->user->prefs['advanced_search']['Large refinement']['uids']), 'saved refinements never persist UID snapshots');

    [$plugin, $rc] = plugin();
    $multi = new TestResult(['INBOX', 'Archive', 'Trash'], 0, true);
    $multi->sets = [new TestResult('INBOX', 1100), new TestResult('Archive', 1), new TestResult('Trash', 0)];
    $multi->sets[0]->uids = $large;
    $multi->sets[1]->uids = '9';
    $_SESSION = ['search_request' => 'native-multi-large', 'search' => ['HEADER SUBJECT original', $multi, 'UTF-8', 'date', false], 'search_scope' => 'all', 'mbox' => 'INBOX'];
    $rc->storage->folders = ['INBOX', 'Archive', 'Trash'];
    $fresh = new TestResult(['INBOX', 'Archive'], 0, true);
    $fresh->sets = [new TestResult('INBOX', 1101), new TestResult('Archive', 1)];
    $fresh->sets[0]->uids = $large . ',2202';
    $fresh->sets[1]->uids = '9';
    $rc->storage->result = $fresh;
    $_POST = ['search' => [part('SUBJECT', 'new')], 'folder' => 'all', 'within_results' => 'true', '_search' => 'native-multi-large'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same(['Archive', 'INBOX'], $rc->storage->imap_calls[0][0], 'mixed large refinement retains only nonempty prior folders');
    same(['Archive' => 'UID 9 (HEADER SUBJECT original) (HEADER SUBJECT new)', 'INBOX' => '(HEADER SUBJECT original) (HEADER SUBJECT new)'], $rc->storage->imap_calls[0][1], 'mixed folders keep small UID commands and bound oversized ones');
    $result = $rc->storage->get_search_set()[1];
    same(1101, $result->count_messages(), 'multifolder aggregate count is rebuilt after exact filtering');
    same(false, in_array('2202-INBOX', $result->get(), true), 'multifolder aggregate does not expose new mail');
    same(true, in_array('9-Archive', $result->get(), true), 'multifolder aggregate retains the small folder result');

    [$plugin, $rc] = plugin();
    $thread = new TestThreadResult('INBOX', [1 => [2 => [4 => []]], 6 => []]);
    $filtered = instance_call($plugin, 'filter_refinement_set', $thread, $large);
    same('* THREAD (2 (4))(6)', $filtered->raw, 'thread filtering promotes matching children without keeping excluded roots');
    same([1, 2, 4, 6], array_map('intval', $thread->get()), 'thread filtering does not mutate the original result');

    [$plugin, $rc] = plugin();
    $raw = new class {
        public function get_parameters($key) { return $key === 'MAILBOX' ? 'INBOX' : null; }
        public function get() { return [3, 1, 2]; }
        public function count_messages() { return 3; }
    };
    same(['INBOX' => '1:3'], instance_call($plugin, 'result_uids', $raw, 'INBOX'), 'raw native UIDs are supported when compressed data is unavailable');
    $unknown = new class {
        public function get_parameters($key) { return $key === 'MAILBOX' ? 'INBOX' : null; }
        public function count_messages() { return 3; }
    };
    $_SESSION = ['search_request' => 'native-unknown', 'search' => ['HEADER SUBJECT original', $unknown, 'UTF-8', 'date', false], 'search_scope' => 'base', 'mbox' => 'INBOX'];
    $_POST = ['search' => [part('SUBJECT', 'new')], 'within_results' => 'true', '_search' => 'native-unknown'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same('refinement_unavailable', $rc->output->messages[0][0], 'unavailable UID data fails explicitly instead of rerunning semantics');
    same([], $rc->storage->imap_calls, 'unavailable UID data never reaches IMAP');
    same($unknown, $_SESSION['search'][1], 'failed refinement preserves the prior native result');

    [$plugin, $rc] = plugin();
    $_SESSION = ['sort_col' => 'subject', 'sort_order' => 'ASC', 'search_request' => 'native-multi-sort'];
    $multi = new TestResult(['INBOX', 'Archive'], 0, true);
    $multi->sets = [new TestResult('INBOX', 1001), new TestResult('Archive', 1)];
    $multi->sets[1]->uids = '5';
    $multi->set_message_index(array_map(static function ($uid) { return (object) ['uid' => $uid, 'folder' => 'INBOX']; }, range(1, 1000)), 'subject', 'ASC');
    $rc->storage->set_search_set(['HEADER SUBJECT x', $multi, 'UTF-8', 'subject', false]);
    $args = $plugin->messages_list(['cols' => ['subject'], 'messages' => []]);
    same(50, count($args['messages']), 'large native multifolder sorting replaces the truncated page');
    same(1002, count($multi->get()), 'large multifolder sorting retains every folder UID for serialization');
    same(true, in_array('1001-INBOX', $multi->get(), true), 'large multifolder sorting retains UIDs beyond native 1000 per folder');
    same([500, 500, 1, 1], array_map(static function ($call) { return count($call[1]); }, $rc->storage->fetch_calls), 'large multifolder header fetches are bounded');

    [$plugin, $rc] = plugin();
    $rc->user->prefs['advanced_search'] = [
        'Old' => ['search' => [part('SUBJECT', 'x')], 'folder' => 'INBOX'],
        'Existing' => ['search' => [part('SUBJECT', 'y')], 'folder' => 'Archive'],
    ];
    $_POST = ['search_name' => 'Old', 'favorite' => 'true'];
    response(function () use ($plugin) { $plugin->favorite_search(); });
    same(true, $rc->user->prefs['advanced_search']['Old']['favorite'], 'favorite persists');
    same(['Old', 'Existing'], instance_call($plugin, 'get_saved_search_names'), 'favorites sort first');
    same(['Old'], instance_call($plugin, 'get_saved_search_names', true), 'favorites are exposed separately');
    $rc->output = new TestOutput();
    $_POST = ['search_name' => 'Old', 'new_name' => 'Existing'];
    response(function () use ($plugin) { $plugin->rename_search(); });
    same('searchnameexists', $rc->output->messages[0][0], 'rename does not overwrite another saved search');
    $rc->output = new TestOutput();
    $_POST = ['search_name' => 'Old', 'new_name' => 'Renamed'];
    response(function () use ($plugin) { $plugin->rename_search(); });
    same(true, $rc->user->prefs['advanced_search']['Renamed']['favorite'], 'rename preserves favorite and criteria');
    same(false, isset($rc->user->prefs['advanced_search']['Old']), 'rename removes old key');
    $rc->output = new TestOutput();
    $_POST = ['search_name' => 'Renamed'];
    response(function () use ($plugin) { $plugin->run_saved_search(); });
    same('HEADER SUBJECT x', $rc->storage->search_calls[0][1], 'one-click saved search runs without rebuilding the form');
    same('Renamed', command($rc->output, 'plugin.load_saved_search')[0]['search_name'], 'run also loads the saved form');
    $rc->output = new TestOutput();
    $_POST = ['search_name' => 'Renamed', 'search' => [part('SUBJECT', 'updated')], 'folder' => 'INBOX'];
    response(function () use ($plugin) { $plugin->save_search(); });
    same('searchnameexists', $rc->output->messages[0][0], 'saving an existing name cannot silently overwrite it');
    same('x', $rc->user->prefs['advanced_search']['Renamed']['search'][0]['filter-val'], 'the prior saved criteria remain intact');
    $rc->output = new TestOutput();
    $_POST = ['search_name' => 'Renamed', 'search' => [part('SUBJECT', 'updated')], 'folder' => 'INBOX', 'overwrite' => 'true'];
    response(function () use ($plugin) { $plugin->save_search(); });
    same('updated', $rc->user->prefs['advanced_search']['Renamed']['search'][0]['filter-val'], 'explicit overwrite updates criteria');
    same(true, $rc->user->prefs['advanced_search']['Renamed']['favorite'], 'overwrite preserves favorite');

    [$plugin, $rc] = plugin();
    $rc->user->prefs['advanced_search']['Refined'] = ['search' => [part('SUBJECT', 'confirmation')], 'folder' => 'INBOX', 'base_query' => 'HEADER SUBJECT original'];
    $_POST = ['saved_name' => 'Refined', 'search' => [part('SUBJECT', 'updated')], 'folder' => 'Archive'];
    response(function () use ($plugin) { $plugin->trigger_search(); });
    same(['INBOX'], $rc->storage->search_calls[0][0], 'editing a saved refinement retains its original folder scope');
    same('(HEADER SUBJECT original) (HEADER SUBJECT updated)', $rc->storage->search_calls[0][1], 'editing a saved refinement reapplies its semantic parent');
    same('HEADER SUBJECT original', $_SESSION['av_refinement_parent'], 'the saved parent remains available for later refinement');
    $rc->output = new TestOutput();
    $_POST = ['search_name' => 'Refined', 'saved_name' => 'Refined', 'search' => [part('SUBJECT', 'updated')], 'folder' => 'Archive', 'overwrite' => 'true'];
    response(function () use ($plugin) { $plugin->save_search(); });
    same('HEADER SUBJECT original', $rc->user->prefs['advanced_search']['Refined']['base_query'], 'overwrite retains the saved refinement parent');
    same('INBOX', $rc->user->prefs['advanced_search']['Refined']['folder'], 'overwrite retains the saved refinement folder');
    $rc->output = new TestOutput();
    $_POST = ['search_name' => 'Copy', 'saved_name' => 'Refined', 'search' => [part('SUBJECT', 'copy')], 'folder' => 'Archive'];
    response(function () use ($plugin) { $plugin->save_search(); });
    same('HEADER SUBJECT original', $rc->user->prefs['advanced_search']['Copy']['base_query'], 'saving a copy of a refinement retains its semantic parent');

    echo "OK ($tests assertions)\n";
} catch (Throwable $e) {
    $message = $e->getMessage() . "\n" . $e->getTraceAsString() . "\n";
    if (defined('STDERR')) { fwrite(STDERR, $message); } else { echo $message; }
    exit(1);
}
