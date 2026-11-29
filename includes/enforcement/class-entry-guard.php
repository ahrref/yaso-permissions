<?php
/**
 * Entry-level protection: lists, single entries, bulk actions, print, export.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Enforcement;

use Yaso\Permissions\Engine\Request_Context;
use Yaso\Permissions\Engine\Subject;
use Yaso\Permissions\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Applies entry rules wherever Gravity Forms reads entries, and checks every entry ID a
 * request names (Gravity Forms itself does not always check that an entry belongs to the form
 * on screen).
 */
final class Entry_Guard {

	/**
	 * Registers hooks.
	 */
	public static function init(): void {
		add_filter( 'gform_search_criteria_entry_list', array( __CLASS__, 'restrict_criteria' ), 999, 2 );
		add_filter( 'gform_search_criteria_export_entries', array( __CLASS__, 'restrict_criteria' ), 999, 2 );
		add_filter( 'gform_get_entries_args_entry_list', array( __CLASS__, 'restrict_args' ), 999 );
		add_action( 'admin_init', array( __CLASS__, 'guard_admin' ), 2 );
		add_action( 'wp', array( __CLASS__, 'guard_print' ), 1 );
	}

	/**
	 * Adds the visible-entries restriction to search criteria.
	 *
	 * @param mixed $criteria Search criteria.
	 * @param mixed $form_id  Form ID.
	 * @return mixed
	 */
	public static function restrict_criteria( $criteria, $form_id = 0 ) {
		$subject = Admin_Guard::restricted_user();
		if ( ! $subject || ! is_array( $criteria ) || (int) $form_id <= 0 ) {
			return $criteria;
		}
		return Plugin::entries()->restrict_criteria( $criteria, $subject, (int) $form_id );
	}

	/**
	 * Same, for the entry-list arguments array (also used by bulk print).
	 *
	 * @param mixed $args Arguments with form_id and search_criteria.
	 * @return mixed
	 */
	public static function restrict_args( $args ) {
		if ( ! is_array( $args ) || empty( $args['form_id'] ) ) {
			return $args;
		}
		$args['search_criteria'] = self::restrict_criteria( (array) ( $args['search_criteria'] ?? array() ), (int) $args['form_id'] );
		return $args;
	}

	/**
	 * Admin screens and background requests.
	 */
	public static function guard_admin(): void {
		$subject = Admin_Guard::restricted_user();
		if ( ! $subject ) {
			return;
		}
		$context = Plugin::context();
		if ( ! $context->is_gravity_forms() ) {
			return;
		}
		if ( $context->conflict() ) {
			Admin_Guard::refuse();
		}
		$form_id = $context->form_id();

		// Every single entry the request names must be reachable.
		foreach ( $context->entries_named() as $entry_id ) {
			self::require_entry( $subject, $form_id, $entry_id );
		}

		// phpcs:disable WordPress.Security.NonceVerification -- Gravity Forms verifies its nonces; this only refuses more.
		if ( wp_doing_ajax() ) {
			self::guard_ajax( $subject, $context );
			return;
		}

		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'gf_entries' !== $page ) {
			return;
		}
		if ( ! $form_id ) {
			self::redirect_to_first_form( $subject );
			return;
		}
		if ( isset( $_POST['single_action_argument'] ) && isset( $_POST['single_action'] ) && 'change_columns' !== $_POST['single_action'] ) {
			self::require_entry( $subject, $form_id, absint( $_POST['single_action_argument'] ) );
		}
		if ( isset( $_POST['entry'] ) && is_array( $_POST['entry'] ) ) {
			foreach ( array_map( 'absint', wp_unslash( $_POST['entry'] ) ) as $entry_id ) {
				self::require_entry( $subject, $form_id, $entry_id );
			}
		}
		if ( ! empty( $_POST['button_delete_permanently'] ) && Plugin::entries()->is_restricted( $subject, $form_id ) ) {
			Admin_Guard::refuse( $form_id );
		}
		if ( isset( $_POST['note'] ) && is_array( $_POST['note'] ) ) {
			$entry_id = $context->entry_id();
			foreach ( array_map( 'absint', wp_unslash( $_POST['note'] ) ) as $note_id ) {
				if ( ! $entry_id || self::note_entry( $note_id ) !== $entry_id ) {
					Admin_Guard::refuse( $form_id );
				}
			}
		}
		// phpcs:enable
	}

	/**
	 * Background requests that touch entries.
	 *
	 * @param Subject         $subject User.
	 * @param Request_Context $context Request.
	 */
	private static function guard_ajax( Subject $subject, Request_Context $context ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- see guard_admin().
		$action  = $context->action();
		$form_id = $context->form_id();

		if ( 'gf_resend_notifications' === $action ) {
			$raw = isset( $_POST['leadIds'] ) ? wp_unslash( $_POST['leadIds'] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cast to integers below.
			$ids = is_array( $raw ) ? $raw : explode( ',', (string) $raw );
			$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );
			if ( ! $ids && Plugin::entries()->is_restricted( $subject, $form_id ) ) {
				Admin_Guard::refuse( $form_id ); // "All entries" with search criteria from the browser.
			}
			foreach ( $ids as $entry_id ) {
				self::require_entry( $subject, $form_id, $entry_id );
			}
		}

		if ( 'gf_start_bulk_action' === $action && 'entries' === ( isset( $_POST['action_type'] ) ? sanitize_key( wp_unslash( $_POST['action_type'] ) ) : '' ) ) {
			if ( ! $form_id ) {
				Admin_Guard::refuse();
			}
			$raw = isset( $_POST['entry_ids'] ) ? wp_unslash( $_POST['entry_ids'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decoded and cast below.
			$ids = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
			$ids = array_values( array_filter( array_map( 'absint', is_array( $ids ) ? $ids : array() ) ) );
			if ( isset( $_POST['select_all'] ) && 'true' === $_POST['select_all'] ) {
				$visible = Plugin::entries()->visible_ids( $subject, $form_id );
				if ( null !== $visible ) {
					// The browser sends its own search criteria: resolve them, then keep only
					// visible entries, and hand Gravity Forms an explicit list instead.
					$criteria            = isset( $_POST['search_criteria'] ) ? wp_unslash( $_POST['search_criteria'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- passed to Gravity Forms' own query builder, as Gravity Forms does.
					$criteria            = is_string( $criteria ) ? json_decode( $criteria, true ) : $criteria;
					$matching            = \GFAPI::get_entry_ids( $form_id, is_array( $criteria ) ? $criteria : array() );
					$ids                 = array_values( array_intersect( array_map( 'intval', (array) $matching ), $visible ) );
					$_POST['select_all'] = 'false';
					$_POST['entry_ids']  = wp_json_encode( $ids );
				}
			}
			foreach ( $ids as $entry_id ) {
				self::require_entry( $subject, $form_id, $entry_id );
			}
		}
		// phpcs:enable
	}

	/**
	 * Bulk print and single print (front-end gf_page=print-entry).
	 */
	public static function guard_print(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only screen; this only refuses more.
		if ( ! isset( $_GET['gf_page'] ) || 'print-entry' !== $_GET['gf_page'] ) {
			return;
		}
		$subject = Admin_Guard::restricted_user();
		if ( ! $subject ) {
			return;
		}
		$form_id = isset( $_GET['fid'] ) ? absint( $_GET['fid'] ) : 0;
		$raw     = isset( $_GET['lid'] ) ? sanitize_text_field( wp_unslash( $_GET['lid'] ) ) : '';
		// phpcs:enable
		if ( ! $form_id ) {
			Admin_Guard::refuse();
		}
		Admin_Guard::enforce( $subject, array( $form_id => 'gravityforms_view_entries' ) );
		foreach ( array_filter( array_map( 'absint', explode( ',', $raw ) ) ) as $entry_id ) {
			self::require_entry( $subject, $form_id, $entry_id );
		}
	}

	/**
	 * Refuses unless the entry exists, belongs to the form (when one is named) and is visible.
	 *
	 * @param Subject $subject  User.
	 * @param int     $form_id  Form on screen (0 = take the entry's own form).
	 * @param int     $entry_id Entry ID.
	 */
	public static function require_entry( Subject $subject, int $form_id, int $entry_id ): void {
		if ( $entry_id <= 0 ) {
			return;
		}
		$owner = Request_Context::entry_form( $entry_id );
		if ( $owner <= 0 || ( $form_id > 0 && $owner !== $form_id ) || ! Plugin::entries()->can_see( $subject, $owner, $entry_id ) ) {
			Admin_Guard::refuse( $form_id ? $form_id : $owner );
		}
	}

	/**
	 * Sends a restricted user who opened Entries without a form to the first form they may read.
	 *
	 * @param Subject $subject User.
	 */
	private static function redirect_to_first_form( Subject $subject ): void {
		$user  = wp_get_current_user();
		$base  = Capability_Filter::base_capability( $user, 'gravityforms_view_entries' );
		$forms = class_exists( '\GFFormsModel' ) ? (array) \GFFormsModel::get_forms( null, 'title' ) : array();
		foreach ( $forms as $form ) {
			$id = (int) ( $form->id ?? 0 );
			if ( $id && Plugin::resolver()->can( $subject, $id, 'gravityforms_view_entries', $base ) ) {
				wp_safe_redirect(
					add_query_arg(
						array(
							'page' => 'gf_entries',
							'id'   => $id,
						),
						admin_url( 'admin.php' )
					)
				);
				exit;
			}
		}
		Admin_Guard::refuse();
	}

	/**
	 * Entry a note belongs to.
	 *
	 * @param int $note_id Note ID.
	 */
	public static function note_entry( int $note_id ): int {
		global $wpdb;
		$table = class_exists( '\GFFormsModel' ) && method_exists( '\GFFormsModel', 'get_entry_notes_table_name' ) ? \GFFormsModel::get_entry_notes_table_name() : $wpdb->prefix . 'gf_entry_notes';
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT entry_id FROM {$table} WHERE id = %d", $note_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Gravity Forms table; indexed lookup.
	}
}
