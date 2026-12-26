<?php

// Test-only autoloader for the pinned Roundcube source dependencies.
// The plugin's production Composer manifest is intentionally unchanged by this fixture.
$vendor = __DIR__;
$prefixes = [];
$files = [];
$include = [];

foreach (glob($vendor . '/*/*/composer.json') as $composer) {
    $base = dirname($composer);
    $config = json_decode(file_get_contents($composer), true);
    $autoload = $config['autoload'] ?? [];
    foreach (($autoload['psr-4'] ?? []) as $prefix => $paths) {
        foreach ((array) $paths as $path) {
            $prefixes[$prefix][] = $base . '/' . $path;
        }
    }
    foreach (($autoload['files'] ?? []) as $file) {
        $files[] = $base . '/' . $file;
    }
    foreach (($config['include-path'] ?? []) as $path) {
        $include[] = $base . '/' . $path;
    }
}

set_include_path(implode(PATH_SEPARATOR, array_merge($include, [get_include_path()])));
$map = [
    'PEAR' => $vendor . '/pear/pear-core-minimal/src/PEAR.php',
    'PEAR_Error' => $vendor . '/pear/pear-core-minimal/src/PEAR.php',
    'PEAR_Exception' => $vendor . '/pear/pear_exception/PEAR/Exception.php',
    'Net_SMTP' => $vendor . '/pear/net_smtp/Net/SMTP.php',
    'Net_Socket' => $vendor . '/pear/net_socket/Net/Socket.php',
    'Net_URL2' => $vendor . '/pear/net_url2/Net/URL2.php',
    'Mail_mime' => $vendor . '/pear/mail_mime/Mail/mime.php',
    'Mail_mimePart' => $vendor . '/pear/mail_mime/Mail/mimePart.php',
    'Auth_SASL' => $vendor . '/pear/auth_sasl/Auth/SASL.php',
];
foreach (glob($vendor . '/pear/auth_sasl/Auth/SASL/*.php') as $file) {
    $map['Auth_SASL_' . basename($file, '.php')] = $file;
}

uksort($prefixes, static function ($a, $b) { return strlen($b) <=> strlen($a); });
spl_autoload_register(static function ($class) use ($prefixes, $map) {
    if (isset($map[$class]) && is_file($map[$class])) {
        require_once $map[$class];
        return;
    }
    foreach ($prefixes as $prefix => $paths) {
        if (strpos($class, $prefix) !== 0) {
            continue;
        }
        $suffix = str_replace('\\', '/', substr($class, strlen($prefix)));
        foreach ($paths as $path) {
            $file = $path . '/' . $suffix . '.php';
            if (is_file($file)) {
                require_once $file;
                return;
            }
        }
    }
});

foreach ($files as $file) {
    if (is_file($file)) {
        require_once $file;
    }
}
