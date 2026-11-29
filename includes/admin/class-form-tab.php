<?php
/**
 * "Permissions" tab in each form's settings.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Admin;

use WP_Error;
use Yaso\Permissions\Migration\Importer;
use Yaso\Permissions\Plugin;
use Yaso\Permissions\Rules\Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the tab, renders the rules editor and saves the rules.
 */
final class Form_Tab {

	const SUBVIEW   = 'yaso_permissions';
	const MAX_BYTES = 524288;

	/**
	 * Registers hooks.
	 */
	public static function init(): void {
		add_filter( 'gform_form_settings_menu', array( __CLASS__, 'menu' ), 50, 2 );
		add_action( 'gform_form_settings_page_' . self::SUBVIEW, array( __CLASS__, 'render' ) );
		add_action( 'admin_post_yaso_permissions_form', array( __CLASS__, 'handle' ) );
	}

	/**
	 * Adds the tab for users who manage permissions.
	 *
	 * @param array<int,array<string,mixed>> $items   Menu items.
	 * @param int                            $form_id Form ID.
	 * @return array<int,array<string,mixed>>
	 */
	public static function menu( $items, $form_id = 0 ): array {
		$items   = is_array( $items ) ? $items : array();
		$items[] = array(
			'name'         => self::SUBVIEW,
			'label'        => __( 'Permissions', 'yaso-permissions' ),
			'icon'         => 'gform-icon--lock',
			'capabilities' => array( Plugin::MANAGE_CAP ),
		);
		return $items;
	}

	/**
	 * Tab content.
	 */
	public static function render(): void {
		$form_id = isset( $_GET['id'] ) ? absint( $_GET['id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen routing.
		if ( class_exists( '\GFFormSettings' ) ) {
			\GFFormSettings::page_header( __( 'Permissions', 'yaso-permissions' ) );
		}
		if ( ! current_user_can( Plugin::MANAGE_CAP ) || ! $form_id || ! is_array( \GFAPI::get_form( $form_id ) ) ) {
			echo '<p>' . esc_html__( 'Sorry, you are not allowed to do that.', 'yaso-permissions' ) . '</p>';
		} else {
			Admin::notice();
			echo '<div class="yaso-wrap yaso-form-tab">';
			echo '<p class="description">' . esc_html__( 'Rules apply to everyone except administrators and users who manage Yaso permissions. When several rules apply to a user, a denial always wins over an allowance; "Inherit" keeps the user\'s normal access.', 'yaso-permissions' ) . '</p>';
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="yaso_permissions_form"><input type="hidden" name="form_id" value="' . esc_attr( (string) $form_id ) . '">';
			wp_nonce_field( 'yaso_permissions_form_' . $form_id );
			Editor::render( $form_id, array( 'form', 'entry' ), self::submitted_draft( $form_id ) );
			submit_button( __( 'Save permissions', 'yaso-permissions' ) );
			echo '</form>';
			echo '<p><a href="' . esc_url( Admin::url( 'check', array( 'form' => (string) $form_id ) ) ) . '">' . esc_html__( 'Check what a user can do on this form', 'yaso-permissions' ) . '</a></p></div>';
		}
		if ( class_exists( '\GFFormSettings' ) ) {
			\GFFormSettings::page_footer();
		}
	}

	/**
	 * Saves the rules of a form.
	 */
	public static function handle(): void {
		$form_id = isset( $_POST['form_id'] ) ? absint( $_POST['form_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified next.
		check_admin_referer( 'yaso_permissions_form_' . $form_id );
		if ( ! current_user_can( Plugin::MANAGE_CAP ) || ! $form_id || ! is_array( \GFAPI::get_form( $form_id ) ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'yaso-permissions' ), 403 );
		}
		$result = self::save_from_post( $form_id, array( 'form', 'entry' ) );
		set_transient( 'yaso_notice_' . get_current_user_id(), is_wp_error( $result ) ? array( 'invalid', $result->get_error_message() ) : array( 'saved', '' ), 60 );
		wp_safe_redirect(
			add_query_arg(
				array(
					'page'    => 'gf_edit_forms',
					'view'    => 'settings',
					'subview' => self::SUBVIEW,
					'id'      => $form_id,
				),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	/**
	 * Validates and stores the rules posted by the editor. The caller has checked the
	 * capability and the nonce.
	 *
	 * @param int               $form_id Form ID (0 = defaults).
	 * @param array<int,string> $kinds   Kinds the editor showed.
	 * @return true|WP_Error
	 */
	public static function save_from_post( int $form_id, array $kinds ) {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- nonce checked by the caller; JSON validated strictly below.
		$raw = isset( $_POST['yaso_rules'] ) ? (string) wp_unslash( $_POST['yaso_rules'] ) : '';
		if ( '' === $raw || strlen( $raw ) > self::MAX_BYTES ) {
			return new WP_Error( 'yaso_invalid_rules', __( 'The rules could not be read.', 'yaso-permissions' ) );
		}
		$data = json_decode( $raw, true );
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'yaso_invalid_rules', __( 'The rules could not be read.', 'yaso-permissions' ) );
		}
		$fields = array();
		if ( $form_id > 0 ) {
			$form   = \GFAPI::get_form( $form_id );
			$fields = is_array( $form ) ? Importer::field_ids( $form ) : array();
		}
		$clean = array();
		foreach ( $kinds as $kind ) {
			$rules = Validator::rules( $data[ $kind ] ?? array(), $kind, $fields );
			if ( is_wp_error( $rules ) ) {
				set_transient( self::draft_key( $form_id ), $raw, 10 * MINUTE_IN_SECONDS );
				return $rules;
			}
			$clean[ $kind ] = $rules;
		}
		$repo = Plugin::rules();
		foreach ( $clean as $kind => $rules ) {
			if ( ! $repo->replace( $form_id, $kind, $rules, get_current_user_id() ) ) {
				set_transient( self::draft_key( $form_id ), $raw, 10 * MINUTE_IN_SECONDS );
				return new WP_Error( 'yaso_save_failed', __( 'The rules could not be saved. Nothing was changed.', 'yaso-permissions' ) );
			}
		}
		delete_transient( self::draft_key( $form_id ) );
		Plugin::log()->record( $form_id ? 'rules_saved' : 'defaults_saved', $form_id, $clean );
		return true;
	}

	/**
	 * Rules the user submitted last time if saving failed (so no work is lost).
	 *
	 * @param int $form_id Form ID.
	 * @return array<string,mixed>|null
	 */
	public static function submitted_draft( int $form_id ): ?array {
		$raw = get_transient( self::draft_key( $form_id ) );
		if ( ! is_string( $raw ) ) {
			return null;
		}
		$data = json_decode( $raw, true );
		return is_array( $data ) ? $data : null;
	}

	/**
	 * Draft transient key (per user and form).
	 *
	 * @param int $form_id Form ID.
	 */
	private static function draft_key( int $form_id ): string {
		return 'yaso_draft_' . get_current_user_id() . '_' . $form_id;
	}
}
