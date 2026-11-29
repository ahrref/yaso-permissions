<?php
/**
 * Form-level protection on Gravity Forms screens: lists, switchers, actions on several forms.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Enforcement;

use Yaso\Permissions\Engine\Subject;
use Yaso\Permissions\Plugin;
use Yaso\Permissions\Rules\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Hides forms a restricted user cannot use and refuses actions on them, before Gravity Forms
 * processes the request.
 */
final class Admin_Guard {

	/**
	 * Registers hooks.
	 */
	public static function init(): void {
		add_filter( 'gform_form_list_forms', array( __CLASS__, 'filter_forms' ), 999 );
		add_filter( 'gform_form_list_count', array( __CLASS__, 'filter_count' ), 999 );
		add_filter( 'gform_form_switcher_forms', array( __CLASS__, 'filter_forms' ), 999 );
		add_filter( 'gform_block_form_forms', array( __CLASS__, 'filter_forms' ), 999 );
		add_filter( 'get_user_metadata', array( __CLASS__, 'filter_recent_forms' ), 999, 4 );
		add_action( 'admin_init', array( __CLASS__, 'guard_requests' ), 1 );
		add_action( 'wp_dashboard_setup', array( __CLASS__, 'dashboard' ), 999 );
	}

	/**
	 * The current user, when rules can restrict them.
	 */
	public static function restricted_user(): ?Subject {
		$user = wp_get_current_user();
		if ( ! $user->ID || Plugin::is_exempt( (array) $user->allcaps, (int) $user->ID ) ) {
			return null;
		}
		return Subject::from_user( $user );
	}

	/**
	 * Forms the current user may see in lists: those where at least one form, entry or note
	 * permission is granted.
	 *
	 * @return array<int,int>|null Null when the user is not restricted.
	 */
	public static function visible_forms(): ?array {
		static $cache = array();
		$subject      = self::restricted_user();
		if ( ! $subject ) {
			return null;
		}
		if ( isset( $cache[ $subject->id ] ) ) {
			return $cache[ $subject->id ];
		}
		$user = wp_get_current_user();
		$keys = array();
		foreach ( Capabilities::core() as $group ) {
			foreach ( array_keys( $group ) as $key ) {
				if ( 'gravityforms_create_form' !== $key ) {
					$keys[ $key ] = Capability_Filter::base_capability( $user, $key );
				}
			}
		}
		$all = class_exists( '\GFFormsModel' ) ? array_map( 'intval', (array) \GFFormsModel::get_form_ids( null, null ) ) : array();

		$cache[ $subject->id ] = Plugin::resolver()->forms_with_any( $subject, $keys, $all );
		return $cache[ $subject->id ];
	}

	/**
	 * Removes hidden forms from a list of forms (objects or arrays).
	 *
	 * @param mixed $forms Forms.
	 * @return mixed
	 */
	public static function filter_forms( $forms ) {
		$visible = self::visible_forms();
		if ( null === $visible || ! is_array( $forms ) ) {
			return $forms;
		}
		$out = array();
		foreach ( $forms as $key => $form ) {
			$id = is_object( $form ) ? (int) ( $form->id ?? 0 ) : (int) ( is_array( $form ) ? ( $form['id'] ?? 0 ) : $form );
			if ( in_array( $id, $visible, true ) ) {
				$out[ $key ] = $form;
			}
		}
		return is_int( key( $forms ) ) || array() === $forms ? array_values( $out ) : $out;
	}

	/**
	 * Recounts the form list tabs for the forms the user can see.
	 *
	 * @param mixed $count Counts.
	 * @return mixed
	 */
	public static function filter_count( $count ) {
		$visible = self::visible_forms();
		if ( null === $visible || ! class_exists( '\GFFormsModel' ) ) {
			return $count;
		}
		$active   = array_intersect( $visible, array_map( 'intval', (array) \GFFormsModel::get_form_ids( true, false ) ) );
		$inactive = array_intersect( $visible, array_map( 'intval', (array) \GFFormsModel::get_form_ids( false, false ) ) );
		$trash    = array_intersect( $visible, array_map( 'intval', (array) \GFFormsModel::get_form_ids( null, true ) ) );
		return array(
			'total'    => count( $active ) + count( $inactive ),
			'active'   => count( $active ),
			'inactive' => count( $inactive ),
			'trash'    => count( $trash ),
		);
	}

	/**
	 * Keeps hidden forms out of "recent forms" (admin bar, form switcher).
	 *
	 * @param mixed  $value    Short-circuit value.
	 * @param int    $user_id  User ID.
	 * @param string $meta_key Meta key.
	 * @param bool   $single   Single value requested.
	 * @return mixed
	 */
	public static function filter_recent_forms( $value, $user_id, $meta_key, $single ) {
		static $busy = false;
		if ( 'gform_recent_forms' !== $meta_key || $busy || get_current_user_id() !== (int) $user_id ) {
			return $value;
		}
		$visible = self::visible_forms();
		if ( null === $visible ) {
			return $value;
		}
		$busy = true;
		$ids  = get_user_meta( (int) $user_id, 'gform_recent_forms', true );
		$busy = false;
		$ids  = array_values( array_intersect( array_map( 'intval', is_array( $ids ) ? $ids : array() ), $visible ) );
		if ( ! $ids ) {
			$ids = array_slice( $visible, 0, 10 );
		}
		return $single ? array( $ids ) : array( $ids );
	}

	/**
	 * Restricted users do not get the dashboard summary of all forms.
	 */
	public static function dashboard(): void {
		if ( self::restricted_user() ) {
			remove_meta_box( 'rg_forms_dashboard', 'dashboard', 'normal' );
			remove_meta_box( 'rg_forms_dashboard', 'dashboard', 'side' );
		}
	}

	/**
	 * Checks requests on the forms list and the export screen before Gravity Forms runs them.
	 */
	public static function guard_requests(): void {
		$subject = self::restricted_user();
		if ( ! $subject ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification -- Gravity Forms verifies its nonces; this only refuses more.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';

		if ( wp_doing_ajax() ) {
			self::guard_bulk_forms( $subject );
			return;
		}

		if ( 'gf_edit_forms' === $page && empty( $_GET['id'] ) ) {
			$checks = array();
			$single = isset( $_POST['single_action'] ) ? sanitize_key( wp_unslash( $_POST['single_action'] ) ) : '';
			if ( $single && isset( $_POST['single_action_argument'] ) ) {
				$checks[ absint( $_POST['single_action_argument'] ) ] = self::form_action_key( $single );
			}
			$remote = isset( $_GET['action'] ) ? sanitize_key( wp_unslash( $_GET['action'] ) ) : '';
			if ( $remote && isset( $_GET['arg'] ) ) {
				$checks[ absint( $_GET['arg'] ) ] = self::form_action_key( $remote );
			}
			$bulk = '';
			foreach ( array( 'action', 'action2' ) as $field ) {
				$value = isset( $_POST[ $field ] ) ? sanitize_key( wp_unslash( $_POST[ $field ] ) ) : '';
				if ( $value && '-1' !== $value ) {
					$bulk = $value;
				}
			}
			if ( $bulk && isset( $_POST['form'] ) && is_array( $_POST['form'] ) ) {
				foreach ( array_map( 'absint', wp_unslash( $_POST['form'] ) ) as $form_id ) {
					$checks[ $form_id ] = self::form_action_key( $bulk );
				}
			}
			self::enforce( $subject, $checks );
		}

		if ( 'gf_export' === $page && isset( $_POST['gf_form_id'] ) && is_array( $_POST['gf_form_id'] ) ) {
			$checks = array();
			foreach ( array_map( 'absint', wp_unslash( $_POST['gf_form_id'] ) ) as $form_id ) {
				$checks[ $form_id ] = Capabilities::EDIT_FIELDS;
			}
			self::enforce( $subject, $checks );
		}
		// phpcs:enable
	}

	/**
	 * Background bulk actions on several forms (delete forms, empty forms of entries).
	 *
	 * @param Subject $subject User.
	 */
	private static function guard_bulk_forms( Subject $subject ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- see guard_requests().
		$action = isset( $_POST['action'] ) ? sanitize_key( wp_unslash( $_POST['action'] ) ) : '';
		if ( 'gf_start_bulk_action' !== $action || 'forms' !== ( isset( $_POST['action_type'] ) ? sanitize_key( wp_unslash( $_POST['action_type'] ) ) : '' ) ) {
			return;
		}
		$raw  = isset( $_POST['form_ids'] ) ? wp_unslash( $_POST['form_ids'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded and cast to integers below.
		$ids  = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
		$ids  = array_values( array_filter( array_map( 'absint', is_array( $ids ) ? $ids : array() ) ) );
		$bulk = isset( $_POST['bulk_action'] ) ? sanitize_key( wp_unslash( $_POST['bulk_action'] ) ) : '';
		// phpcs:enable
		$key    = 'delete_entries' === $bulk ? 'gravityforms_delete_entries' : 'gravityforms_delete_forms';
		$checks = array_fill_keys( $ids, $key );
		self::enforce( $subject, $checks );
		if ( 'delete_entries' === $bulk ) {
			foreach ( $ids as $form_id ) {
				if ( Plugin::entries()->is_restricted( $subject, $form_id ) ) {
					self::refuse();
				}
			}
		}
		Plugin::context()->set_forms( $ids );
	}

	/**
	 * Permission an action on the forms list needs.
	 *
	 * @param string $action Action.
	 */
	public static function form_action_key( string $action ): string {
		switch ( $action ) {
			case 'trash':
			case 'restore':
			case 'delete':
				return 'gravityforms_delete_forms';
			case 'duplicate':
				return 'gravityforms_create_form';
			case 'delete_entries':
				return 'gravityforms_delete_entries';
			default:
				return Capabilities::EDIT_SETTINGS;
		}
	}

	/**
	 * Refuses unless every form allows its permission.
	 *
	 * @param Subject           $subject User.
	 * @param array<int,string> $checks  Form ID => permission key.
	 */
	public static function enforce( Subject $subject, array $checks ): void {
		$user = wp_get_current_user();
		foreach ( $checks as $form_id => $key ) {
			if ( $form_id <= 0 ) {
				continue;
			}
			if ( ! Plugin::resolver()->can( $subject, (int) $form_id, $key, Capability_Filter::base_capability( $user, $key ) ) ) {
				self::refuse( (int) $form_id );
			}
			if ( 'gravityforms_delete_entries' === $key && Plugin::entries()->is_restricted( $subject, (int) $form_id ) ) {
				self::refuse( (int) $form_id );
			}
		}
	}

	/**
	 * Stops the request with a generic message.
	 *
	 * @param int $form_id Form concerned, for the log.
	 */
	public static function refuse( int $form_id = 0 ): void {
		Plugin::log()->record( 'access_denied', $form_id, array( 'screen' => Plugin::context()->screen() ) );
		if ( wp_doing_ajax() ) {
			wp_send_json_error( array( 'message' => __( 'Sorry, you are not allowed to do that.', 'yaso-permissions' ) ), 403 );
		}
		wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'yaso-permissions' ), '', array( 'response' => 403 ) );
	}
}
