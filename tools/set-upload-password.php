<?php
/* Sets (or changes) the password for garnetevents.in/upload/.
   Run from the repo root:  php tools/set-upload-password.php
   Writes upload/config.php (git-ignored; scripts/deploy-hostinger.sh uploads it).
   Changing the password also logs out everyone who is logged in. */
declare(strict_types=1);

$path = dirname(__DIR__) . '/upload/config.php';
$ask = function (string $prompt): string {
    fwrite(STDOUT, $prompt);
    $tty = stream_isatty(STDIN);
    if ($tty) shell_exec('stty -echo');
    $line = rtrim((string) fgets(STDIN), "\r\n");
    if ($tty) shell_exec('stty echo');
    fwrite(STDOUT, "\n");
    return $line;
};

$pw = $ask('New upload password (at least 10 characters): ');
if (strlen($pw) < 10) { fwrite(STDERR, "Too short: use at least 10 characters.\n"); exit(1); }
if ($ask('Type it again: ') !== $pw) { fwrite(STDERR, "The two passwords don't match. Nothing changed.\n"); exit(1); }

$cfg = "<?php\n// Written by tools/set-upload-password.php. Do not commit.\nreturn " . var_export([
    'password_hash' => password_hash($pw, PASSWORD_DEFAULT),
    'secret' => bin2hex(random_bytes(32)),
], true) . ";\n";
file_put_contents($path, $cfg);
chmod($path, 0644);
echo "Saved upload/config.php. Deploy with scripts/deploy-hostinger.sh to put it live.\n";
