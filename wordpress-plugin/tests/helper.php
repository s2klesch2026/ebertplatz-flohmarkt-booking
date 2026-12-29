<?php
/** Testhilfe: php helper.php <WordPress-Pfad> <php-ausdruck>. Nur für eine lokale Testinstallation. */
PHP_SAPI === 'cli' || exit;
$_SERVER['HTTP_HOST'] = '127.0.0.1:8088';
require $argv[1] . '/wp-load.php';
global $wpdb;
echo json_encode( eval( 'global $wpdb; return ' . $argv[2] . ';' ) );
