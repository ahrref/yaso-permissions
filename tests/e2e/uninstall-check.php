<?php
/**
 * Deactivates and uninstalls the plugin on the disposable site, checks nothing is left, then
 * reactivates it so the site can be reused. Prints "clean" or the leftovers.
 *
 * @phpcs:ignoreFile
 */
$_SERVER['HTTP_HOST']   = '127.0.0.1:8980';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1] . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';

$plugin = 'yaso-permissions/yaso-permissions.php';
// A user granted the capability individually must lose it too.
$editor = get_user_by( 'login', 'editor1' );
$editor->add_cap( 'yaso_manage_permissions' );

deactivate_plugins( $plugin );
uninstall_plugin( $plugin );
wp_cache_flush();

global $wpdb;
$left = array();
foreach ( array( 'yaso_rules', 'yaso_audit' ) as $t ) {
	if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->prefix . $t ) ) ) {
		$left[] = 'table ' . $t;
	}
}
$opts = $wpdb->get_col( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'yaso%' OR option_name LIKE '\\_transient%yaso%'" );
foreach ( array_diff( $opts, array( 'yaso_test_forms' ) ) as $o ) { // yaso_test_forms belongs to the test site.
	$left[] = 'option ' . $o;
}
wp_roles()->for_site();
foreach ( wp_roles()->role_objects as $name => $role ) {
	if ( $role->has_cap( 'yaso_manage_permissions' ) ) {
		$left[] = 'role cap ' . $name;
	}
}
$editor = new WP_User( $editor->ID );
if ( isset( $editor->caps['yaso_manage_permissions'] ) ) {
	$left[] = 'user cap editor1';
}
if ( wp_next_scheduled( 'yaso_permissions_daily' ) ) {
	$left[] = 'cron';
}
$hold = get_role( 'editor' );
echo $left ? implode( ', ', $left ) : 'clean';
activate_plugin( $plugin );
