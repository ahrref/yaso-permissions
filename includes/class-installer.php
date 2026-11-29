<?php
/**
 * Database tables and lifecycle.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Creates tables on activation, grants the management capability, removes everything on uninstall.
 */
final class Installer {

	const DB_VERSION = '1';
	const TABLES     = array( 'rules', 'audit' );

	/**
	 * Full table name.
	 *
	 * @param string $name Short name.
	 */
	public static function table( string $name ): string {
		global $wpdb;
		return $wpdb->prefix . 'yaso_' . $name;
	}

	/**
	 * Activation.
	 */
	public static function activate(): void {
		self::create_tables();
		if ( false === get_option( Settings::OPTION, false ) ) {
			add_option( Settings::OPTION, Settings::sanitize( Settings::defaults() ), '', true );
		}
		$role = get_role( 'administrator' );
		if ( $role && ! $role->has_cap( Plugin::MANAGE_CAP ) ) {
			$role->add_cap( Plugin::MANAGE_CAP );
		}
		if ( ! wp_next_scheduled( 'yaso_permissions_daily' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'yaso_permissions_daily' );
		}
	}

	/**
	 * Deactivation: stop the schedule. Rules, settings and the log stay for reactivation.
	 */
	public static function deactivate(): void {
		wp_clear_scheduled_hook( 'yaso_permissions_daily' );
	}

	/**
	 * Upgrades tables when the schema version changes.
	 */
	public static function maybe_upgrade(): void {
		if ( self::DB_VERSION !== get_option( 'yaso_permissions_db_version' ) ) {
			self::create_tables();
		}
	}

	/**
	 * Creates or updates the tables.
	 */
	public static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $wpdb->get_charset_collate();
		$rules   = self::table( 'rules' );
		$audit   = self::table( 'audit' );

		dbDelta(
			"CREATE TABLE {$rules} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				form_id bigint(20) unsigned NOT NULL DEFAULT 0,
				kind varchar(10) NOT NULL,
				position int(11) NOT NULL DEFAULT 0,
				name varchar(191) NOT NULL DEFAULT '',
				target_type varchar(10) NOT NULL,
				operator varchar(10) NOT NULL,
				targets longtext NOT NULL,
				data longtext NOT NULL,
				updated_at datetime NOT NULL,
				updated_by bigint(20) unsigned NOT NULL DEFAULT 0,
				PRIMARY KEY  (id),
				KEY form_kind (form_id,kind,position)
			) {$charset};"
		);
		dbDelta(
			"CREATE TABLE {$audit} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				user_id bigint(20) unsigned NOT NULL DEFAULT 0,
				action varchar(40) NOT NULL,
				form_id bigint(20) unsigned NOT NULL DEFAULT 0,
				details longtext NOT NULL,
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY form_id (form_id)
			) {$charset};"
		);
		update_option( 'yaso_permissions_db_version', self::DB_VERSION, true );
	}

	/**
	 * Removes every table, option, capability and schedule (uninstall.php).
	 */
	public static function uninstall(): void {
		global $wpdb;
		foreach ( self::TABLES as $name ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . self::table( $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.SchemaChange,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed internal table name.
		}
		$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'yaso\\_permissions\\_%' OR option_name LIKE 'yaso\\_upd\\_%' OR option_name LIKE '\\_transient\\_yaso\\_%' OR option_name LIKE '\\_transient\\_timeout\\_yaso\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- uninstall clean-up, fixed patterns.
		foreach ( wp_roles()->role_objects as $role ) {
			if ( $role->has_cap( Plugin::MANAGE_CAP ) ) {
				$role->remove_cap( Plugin::MANAGE_CAP );
			}
		}
		// The capability may also have been granted to individual users: take only that one capability away.
		$users = get_users(
			array(
				'fields'       => 'ID',
				'meta_key'     => $wpdb->prefix . 'capabilities', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- one-off uninstall query.
				'meta_value'   => Plugin::MANAGE_CAP, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- one-off uninstall query.
				'meta_compare' => 'LIKE',
			)
		);
		foreach ( $users as $user_id ) {
			$user = get_userdata( (int) $user_id );
			if ( $user && isset( $user->caps[ Plugin::MANAGE_CAP ] ) ) {
				$user->remove_cap( Plugin::MANAGE_CAP );
			}
		}
		wp_clear_scheduled_hook( 'yaso_permissions_daily' );
		wp_clear_scheduled_hook( 'yaso_upd_license_check' );
		wp_cache_flush();
	}
}
