#!/usr/bin/env bash
# Builds a disposable local WordPress with Gravity Forms and Yaso permissions, for PHPUnit and the
# HTTP tests. Never point this at a real site. Needs: php, a MySQL/MariaDB server, python3.
#
#   YASO_WP_SOURCE   directory with WordPress core files to copy (required)
#   YASO_GF_SOURCE   directory of the gravityforms plugin (optional: without it, Gravity Forms
#                    dependent tests are skipped; Gravity Forms is commercial and not in the repo)
#   YASO_DB_SOCKET   MySQL socket with root access (default /run/mysqld/mysqld.sock)
#   YASO_DB_ROOT_PASSWORD  optional root password
set -euo pipefail

HERE="$(cd "$(dirname "$0")" && pwd)"
PLUGIN="$(cd "$HERE/../.." && pwd)"
WORK="${YASO_TEST_DIR:-/tmp/yaso-test}"
SITE="$WORK/site"
SRC="${YASO_WP_SOURCE:?set YASO_WP_SOURCE}"
GF="${YASO_GF_SOURCE:-}"
SOCK="${YASO_DB_SOCKET:-/run/mysqld/mysqld.sock}"
PORT="${YASO_HTTP_PORT:-8980}"
URL="http://127.0.0.1:$PORT"
# Planted fake secrets: tests assert none of these ever appears in pages, responses or the log.
DBPASS='PLANTEDdbPASS9988776655'

pkill -f "php -S 127.0.0.1:$PORT" 2>/dev/null || true
rm -rf "$WORK"; mkdir -p "$SITE"
cp -r "$SRC/wp-admin" "$SRC/wp-includes" "$SITE/"
cp "$SRC"/*.php "$SITE/"; rm -f "$SITE/wp-config.php"
mkdir -p "$SITE/wp-content/plugins" "$SITE/wp-content/themes" "$SITE/wp-content/uploads"
cp -r "$SRC"/wp-content/themes/* "$SITE/wp-content/themes/" 2>/dev/null || true

mysql --no-defaults -S "$SOCK" -uroot ${YASO_DB_ROOT_PASSWORD:+-p"$YASO_DB_ROOT_PASSWORD"} <<SQL
DROP DATABASE IF EXISTS yaso_test;
CREATE DATABASE yaso_test DEFAULT CHARACTER SET utf8mb4;
CREATE USER IF NOT EXISTS 'yaso_test'@'localhost' IDENTIFIED BY '$DBPASS';
CREATE USER IF NOT EXISTS 'yaso_test'@'127.0.0.1' IDENTIFIED BY '$DBPASS';
GRANT ALL ON yaso_test.* TO 'yaso_test'@'localhost';
GRANT ALL ON yaso_test.* TO 'yaso_test'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL

cat > "$SITE/wp-config.php" <<PHP
<?php
define( 'DB_NAME', 'yaso_test' );
define( 'DB_USER', 'yaso_test' );
define( 'DB_PASSWORD', '$DBPASS' );
define( 'DB_HOST', '${YASO_DB_HOST:-localhost:$SOCK}' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );
define( 'AUTH_KEY', 'PLANTEDauthKEY-aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' );
define( 'SECURE_AUTH_KEY', 'PLANTEDsecureKEY-bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb' );
define( 'LOGGED_IN_KEY', 'PLANTEDloggedKEY-ccccccccccccccccccccccccccccccccccccccccccccc' );
define( 'NONCE_KEY', 'PLANTEDnonceKEY-dddddddddddddddddddddddddddddddddddddddddddddd' );
define( 'AUTH_SALT', 'PLANTEDauthSALT-eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee' );
define( 'SECURE_AUTH_SALT', 'PLANTEDsecureSALT-fffffffffffffffffffffffffffffffffffffffffff' );
define( 'LOGGED_IN_SALT', 'PLANTEDloggedSALT-ggggggggggggggggggggggggggggggggggggggggggg' );
define( 'NONCE_SALT', 'PLANTEDnonceSALT-hhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhhh' );
\$table_prefix = 'wp_';
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'WP_DEBUG_DISPLAY', false );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'DISABLE_WP_CRON', true );
define( 'GF_LICENSE_KEY', '' );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}
require_once ABSPATH . 'wp-settings.php';
PHP

mkdir -p "$SITE/wp-content/plugins/yaso-permissions"
( cd "$PLUGIN" && tar cf - --exclude=./tests --exclude=./tools --exclude=./vendor --exclude=./.git --exclude=./.github . ) | tar xf - -C "$SITE/wp-content/plugins/yaso-permissions"
if [ -n "$GF" ]; then
	cp -r "$GF" "$SITE/wp-content/plugins/gravityforms"
fi

unset HTTPS_PROXY HTTP_PROXY https_proxy http_proxy
php "$HERE/install.php" "$SITE" "$URL" "${GF:+1}"

cat > "$WORK/router.php" <<'PHP'
<?php
$path = parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
if ( '/' !== $path && is_file( $_SERVER['DOCUMENT_ROOT'] . $path ) && ! str_ends_with( $path, '.php' ) ) {
	return false;
}
if ( str_ends_with( $path, '.php' ) && is_file( $_SERVER['DOCUMENT_ROOT'] . $path ) ) {
	$_SERVER['SCRIPT_NAME'] = $path;
	$_SERVER['PHP_SELF']    = $path;
	chdir( dirname( $_SERVER['DOCUMENT_ROOT'] . $path ) );
	require $_SERVER['DOCUMENT_ROOT'] . $path;
	return true;
}
if ( is_dir( $_SERVER['DOCUMENT_ROOT'] . $path ) && is_file( rtrim( $_SERVER['DOCUMENT_ROOT'] . $path, '/' ) . '/index.php' ) ) {
	$_SERVER['SCRIPT_NAME'] = rtrim( $path, '/' ) . '/index.php';
	chdir( rtrim( $_SERVER['DOCUMENT_ROOT'] . $path, '/' ) );
	require rtrim( $_SERVER['DOCUMENT_ROOT'] . $path, '/' ) . '/index.php';
	return true;
}
$_SERVER['SCRIPT_NAME'] = '/index.php';
require $_SERVER['DOCUMENT_ROOT'] . '/index.php';
PHP
( cd "$SITE" && PHP_CLI_SERVER_WORKERS=4 setsid nohup php -S 127.0.0.1:$PORT -t "$SITE" "$WORK/router.php" >"$WORK/php.log" 2>&1 </dev/null & )
sleep 2
GFJSON=false; [ -n "$GF" ] && GFJSON=true
cat > "$WORK/state.json" <<JSON
{"site":"$SITE","url":"$URL","gf":$GFJSON}
JSON
echo "ready: $URL"
