<?php
/*
 * Usage: php published-salts-check.php <published wp-config.php>
 *
 * Check replace-published-salts on single files. Runs as root in the image.
 * The argument is the wp-config.php older images shipped, on a read-only
 * mount. Failures name the case and never print a key or salt.
 */

const COMMAND = '/usr/local/bin/replace-published-salts';
const DEFINE = '/^define\(\'((?:AUTH|SECURE_AUTH|LOGGED_IN|NONCE)_(?:KEY|SALT))\', *\'(.*)\'\);$/m';

function check(bool $ok, string $what): void
{
    if (!$ok) {
        fwrite(STDERR, "published-salts-check failed: {$what}\n");
        exit(1);
    }
}

function run_on(string $file): int
{
    exec(COMMAND . ' ' . escapeshellarg($file) . ' 2>&1', $output, $status);
    return $status;
}

function own_value(): string
{
    return base64_encode(random_bytes(64));
}

$published_file = $argv[1];
$published = file_get_contents($published_file);
preg_match_all(DEFINE, $published, $matches);
$values = array_combine($matches[1], $matches[2]);
check(count($values) === 8, 'the fixture does not hold eight keys and salts');

$dir = sys_get_temp_dir() . '/published-salts-check';
mkdir($dir);
$file = "{$dir}/wp-config.php";

// Replace what a run changed with the values that were there before, so that
// the result can be compared with the original byte for byte.
$with_values = static function (string $config, array $names) use ($values): string {
    return preg_replace_callback(DEFINE, static function (array $m) use ($values, $names): string {
        return in_array($m[1], $names, true) ? str_replace($m[2], $values[$m[1]], $m[0]) : $m[0];
    }, $config);
};

// All eight published values.
file_put_contents($file, $published);
chown($file, 1234);
chgrp($file, 1235);
chmod($file, 0640);
check(run_on($file) === 0, 'published file: command failed');
$result = file_get_contents($file);
preg_match_all(DEFINE, $result, $matches);
check(count(array_unique($matches[2])) === 8, 'published file: the new values are not eight different ones');
check(array_intersect($matches[2], $values) === [], 'published file: a published value is left');
check(min(array_map('strlen', $matches[2])) === 88, 'published file: a new value is not 64 random bytes in base64');
check($with_values($result, array_keys($values)) === $published, 'published file: something else changed');
clearstatcache();
check([fileowner($file), filegroup($file), fileperms($file) & 07777] === [1234, 1235, 0640], 'published file: owner or mode changed');
check(scandir($dir) === ['.', '..', 'wp-config.php'], 'published file: a temporary file is left');

// Own values: the file must not even be rewritten.
$own = preg_replace_callback(DEFINE, static fn (array $m): string => str_replace($m[2], own_value(), $m[0]), $published);
file_put_contents($file, $own);
touch($file, 1000000000);
$inode = fileinode($file);
check(run_on($file) === 0, 'own values: command failed');
clearstatcache();
check(file_get_contents($file) === $own, 'own values: file changed');
check([fileinode($file), filemtime($file)] === [$inode, 1000000000], 'own values: file was rewritten');

// One published value among seven own ones.
foreach (array_keys($values) as $name) {
    $partial = $with_values($own, [$name]);
    file_put_contents($file, $partial);
    check(run_on($file) === 0, "only {$name} published: command failed");
    $result = file_get_contents($file);
    check(!str_contains($result, $values[$name]), "only {$name} published: it was not replaced");
    check($with_values($result, [$name]) === $partial, "only {$name} published: something else changed");
}

// A layout the customer changed: other quotes and order, their own code
// between the values, and Windows line endings.
$layout = "<?php\r\nif (!defined('NONCE_SALT')) { define( \"NONCE_SALT\", \"{$values['NONCE_SALT']}\" ); }\r\n"
    . "define('MY_SETTING', 'kept'); // own code\r\nconst AUTH_KEY = '{$values['AUTH_KEY']}';\r\n";
file_put_contents($file, $layout);
check(run_on($file) === 0, 'changed layout: command failed');
preg_match_all('/[A-Za-z0-9+\/]{86}==/', $result = file_get_contents($file), $matches);
check(count($matches[0]) === 2, 'changed layout: two values were not replaced');
check(str_replace($matches[0], [$values['NONCE_SALT'], $values['AUTH_KEY']], $result) === $layout, 'changed layout: something else changed');

// A symlink stays one, and the file it points to is updated.
file_put_contents("{$dir}/real.php", $published);
unlink($file);
symlink('real.php', $file);
check(run_on($file) === 0, 'symlink: command failed');
check(is_link($file) && !str_contains(file_get_contents("{$dir}/real.php"), $values['AUTH_KEY']), 'symlink: target was not updated');
unlink($file);
unlink("{$dir}/real.php");

// Files it must leave alone: a result that does not parse, and a file on a
// read-only mount.
$broken = $published . "\nif (";
file_put_contents($file, $broken);
check(run_on($file) !== 0, 'broken file: command reported success');
check(file_get_contents($file) === $broken, 'broken file: file changed');
check(scandir($dir) === ['.', '..', 'wp-config.php'], 'broken file: a temporary file is left');
check(run_on($published_file) !== 0, 'read-only file: command reported success');

echo "replace-published-salts: all, one, no published values, changed layout, symlink, broken and read-only file\n";
