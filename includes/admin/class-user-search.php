<?php
/**
 * User search for the rules editor.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Admin;

use Yaso\Permissions\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Returns at most 20 users by login or display name. Only for users who manage permissions,
 * nonce-protected, rate-limited, and never returns e-mail addresses.
 */
final class User_Search {

	const ACTION     = 'yaso_permissions_user_search';
	const RATE_LIMIT = 60; // Requests per user per minute.

	/**
	 * Registers the AJAX handler.
	 */
	public static function init(): void {
		add_action( 'wp_ajax_' . self::ACTION, array( __CLASS__, 'handle' ) );
	}

	/**
	 * Answers a search.
	 */
	public static function handle(): void {
		if ( ! current_user_can( Plugin::MANAGE_CAP ) || ! check_ajax_referer( self::ACTION, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'yaso-permissions' ) ), 403 );
		}
		$key   = 'yaso_rl_' . get_current_user_id();
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_LIMIT ) {
			wp_send_json_error( array( 'message' => __( 'Too many searches. Wait a minute and try again.', 'yaso-permissions' ) ), 429 );
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );

		$term = isset( $_GET['q'] ) ? sanitize_text_field( wp_unslash( $_GET['q'] ) ) : '';
		if ( mb_strlen( $term ) < 2 || mb_strlen( $term ) > 60 ) {
			wp_send_json_success( array() );
		}
		$users = get_users(
			array(
				'search'         => '*' . $term . '*',
				'search_columns' => array( 'user_login', 'display_name', 'user_nicename' ),
				'number'         => 20,
				'fields'         => array( 'ID', 'user_login', 'display_name' ),
				'orderby'        => 'display_name',
			)
		);
		$out   = array();
		foreach ( $users as $u ) {
			$out[] = array(
				'value' => (int) $u->ID,
				'label' => self::label( (string) $u->display_name, (string) $u->user_login ),
			);
		}
		wp_send_json_success( $out );
	}

	/**
	 * Display label: name and login.
	 *
	 * @param string $name  Display name.
	 * @param string $login Login.
	 */
	public static function label( string $name, string $login ): string {
		return $name && $name !== $login ? $name . ' (' . $login . ')' : $login;
	}
}
