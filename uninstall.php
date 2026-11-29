<?php
/**
 * Removes everything Yaso permissions stored: tables, options, capability, schedules.
 *
 * @package Yaso_Permissions
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

if ( ! defined( 'YASO_PERMISSIONS_DIR' ) ) {
	define( 'YASO_PERMISSIONS_DIR', plugin_dir_path( __FILE__ ) );
}
require_once YASO_PERMISSIONS_DIR . 'includes/class-plugin.php';
require_once YASO_PERMISSIONS_DIR . 'includes/class-settings.php';
require_once YASO_PERMISSIONS_DIR . 'includes/class-installer.php';

if ( is_multisite() ) {
	foreach ( get_sites( array( 'fields' => 'ids' ) ) as $yaso_site_id ) {
		switch_to_blog( (int) $yaso_site_id );
		Yaso\Permissions\Installer::uninstall();
		restore_current_blog();
	}
} else {
	Yaso\Permissions\Installer::uninstall();
}
