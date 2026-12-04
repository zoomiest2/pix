#!/usr/bin/env bash
# Sets (or changes) the gallery's admin password.
# Run it on the server, in the gallery folder next to index.php:
#   ./set-admin-password.sh
# Only a hash of the password is stored, in config.php.
set -euo pipefail
cd "$(dirname "$0")"

command -v php >/dev/null || { echo "PHP isn't installed on this machine." >&2; exit 1; }

read -rsp "New admin password: " pw1; echo
read -rsp "Type it again: " pw2; echo
[ "$pw1" = "$pw2" ] || { echo "The passwords don't match. Nothing was changed." >&2; exit 1; }
[ "${#pw1}" -ge 8 ] || { echo "Use at least 8 characters. Nothing was changed." >&2; exit 1; }

GALLERY_PW="$pw1" php <<'PHP'
<?php
$hash = password_hash(getenv('GALLERY_PW'), PASSWORD_DEFAULT);
$line = "define('ADMIN_PASSWORD_HASH', " . var_export($hash, true) . ");";
$file = 'config.php';
$text = is_file($file)
    ? file_get_contents($file)
    : "<?php\n// Settings for this gallery. See config.sample.php for everything you can set.\n";
$pattern = "/^define\\('ADMIN_PASSWORD_HASH'.*$/m";
if (preg_match($pattern, $text)) {
    $text = preg_replace_callback($pattern, fn() => $line, $text);
} else {
    $text = rtrim($text) . "\n" . $line . "\n";
}
if (file_put_contents($file, $text) === false) {
    fwrite(STDERR, "Could not write config.php. Check this folder's permissions.\n");
    exit(1);
}
echo "Admin password saved in config.php.\n";
PHP
