<?php
/**
 * Plugin Name:       Yaso permissions
 * Plugin URI:        https://mero.pw/
 * Description:       Per-form permissions for Gravity Forms: decide, form by form, what each role or user may see and do with forms, entries, notes and add-on feeds, and which entries they can reach. Deny always wins.
 * Version:           1.0.0
 * Requires at least: 6.6
 * Requires PHP:      8.1
 * Requires Plugins:  gravityforms
 * Author:            mero Tec
 * Author URI:        https://mero.pw/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       yaso-permissions
 * Domain Path:       /languages
 * Update URI:        https://ahm.mero.pw/yaso-permissions
 *
 * Yaso permissions is free software: you can redistribute it and/or modify it under the terms of
 * the GNU General Public License as published by the Free Software Foundation, either version 2
 * of the License, or (at your option) any later version.
 *
 * @package Yaso_Permissions
 */

defined( 'ABSPATH' ) || exit;

define( 'YASO_PERMISSIONS_VERSION', '1.0.0' );
define( 'YASO_PERMISSIONS_FILE', __FILE__ );
define( 'YASO_PERMISSIONS_DIR', plugin_dir_path( __FILE__ ) );
define( 'YASO_PERMISSIONS_URL', plugin_dir_url( __FILE__ ) );

spl_autoload_register(
	static function ( string $class_name ): void {
		$prefix = 'Yaso\\Permissions\\';
		if ( ! str_starts_with( $class_name, $prefix ) ) {
			return;
		}
		$parts = explode( '\\', substr( $class_name, strlen( $prefix ) ) );
		$name  = (string) array_pop( $parts );
		$dir   = $parts ? strtolower( str_replace( '_', '-', implode( '/', $parts ) ) ) . '/' : '';
		$file  = YASO_PERMISSIONS_DIR . 'includes/' . $dir . 'class-' . strtolower( str_replace( '_', '-', $name ) ) . '.php';
		if ( is_file( $file ) ) {
			require_once $file;
		}
	}
);

register_activation_hook( __FILE__, array( 'Yaso\\Permissions\\Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Yaso\\Permissions\\Installer', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Yaso\\Permissions\\Plugin', 'boot' ), 5 );
