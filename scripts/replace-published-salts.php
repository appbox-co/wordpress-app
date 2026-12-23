#!/usr/bin/php
<?php
/*
 * Usage: replace-published-salts <wp-config.php>
 *
 * Some older Appbox WordPress images gave every site the same eight
 * authentication keys and salts, and those values are in our public
 * repositories. Replace each one still in wp-config.php with a random value.
 * The file belongs to the customer: nothing else in it changes, and a file
 * without a published value is not written at all.
 */

// SHA-384 of the published values, so that the image does not carry them.
const PUBLISHED = [
    'AUTH_KEY' => '9554f2686519c02ea383cc106c01df65630a9016e0d9591d1b7e66d396258a41f3ac250f794d00356be4491dd79627a3',
    'SECURE_AUTH_KEY' => '2e28ec2ec1ef3196bc515636f61473bd14901ccdad2ea78c813b1bfcbd4d65d39b4df33dfa63c417c53821fc79debaaa',
    'LOGGED_IN_KEY' => '66a30c616d29e592bd81d789122f3bcef46bf8703d8a2335a6c858d64ce8c11328662a4125b87852971767a9b946060d',
    'NONCE_KEY' => '8ef58b8ad7a80c2bcc477848eeb61b163e79287dd1d540579c07c458c077379303e52dac6a9491ec25d744c0c8521e05',
    'AUTH_SALT' => '94b8333a5ea9b108d3606822e9819c067ef5aa0881723c826978df20650bd2deaae3dd04187d610ba9a1e299858a5a6e',
    'SECURE_AUTH_SALT' => 'e455d8709ef94f954bfbbadb9efdc467fa0e27aa4dedf9cb53b4f4083aa1b28bb76d8e40063aaff97d7bca243bc1c21a',
    'LOGGED_IN_SALT' => 'aec8c605dab60236529f1c5172099fabd6d327714c9aed3e7dd5cf9e4da4be8facc654ccf3e15ac8734933b4f5883b92',
    'NONCE_SALT' => '7465eec09a4f095e59fdbd78463c92b6fe8ad321d215abb8a7a68a00aff5e466860d77909a7c4ba43def6e5249d3c377',
];

function fail(string $message): never
{
    fwrite(STDERR, "replace-published-salts: {$message}\n");
    exit(1);
}

function parses(string $file): bool
{
    exec(escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file) . ' 2>&1', $output, $status);
    return $status === 0;
}

// Follow a symlink, so that the file it points to is replaced and not the link.
$config = realpath($argv[1] ?? '');
$source = $config === false ? false : file_get_contents($config);
if ($source === false) {
    fail('cannot read ' . ($argv[1] ?? 'wp-config.php'));
}

// Compare every string in the file, so that the quotes, order and layout a
// customer may have changed do not matter.
$updated = '';
$replaced = 0;
foreach (PhpToken::tokenize($source) as $token) {
    $text = $token->text;
    if ($token->is(T_CONSTANT_ENCAPSED_STRING)
        && in_array(hash('sha384', substr($text, 1, -1)), PUBLISHED, true)) {
        $text = $text[0] . base64_encode(random_bytes(64)) . $text[0];
        $replaced++;
    }
    $updated .= $text;
}
if ($replaced === 0) {
    exit(0);
}

// Write a complete copy beside the file, then rename it into place. The fixed
// name means a copy left by an interrupted run is removed by the next one.
$copy = dirname($config) . '/.wp-config-new.php';
@unlink($copy);
umask(0077);
$handle = fopen($copy, 'x');
$done = $handle !== false
    && fwrite($handle, $updated) === strlen($updated)
    && fsync($handle)
    && fclose($handle)
    && parses($copy)
    && chown($copy, fileowner($config))
    && chgrp($copy, filegroup($config))
    && chmod($copy, fileperms($config) & 07777)
    && rename($copy, $config);
if (!$done) {
    @unlink($copy);
    fail("could not replace {$replaced} published keys and salts; {$config} is unchanged");
}

echo "Replaced {$replaced} published authentication keys and salts in {$config}; all users have to sign in again\n";
