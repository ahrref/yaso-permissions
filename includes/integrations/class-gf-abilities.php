<?php
/**
 * Applies the rules to Gravity Forms abilities (Abilities API / MCP tools).
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Integrations;

use WP_Error;
use Yaso\Permissions\Engine\Request_Context;
use Yaso\Permissions\Enforcement\Admin_Guard;
use Yaso\Permissions\Enforcement\Capability_Filter;
use Yaso\Permissions\Enforcement\Entry_Guard;
use Yaso\Permissions\Plugin;
use Yaso\Permissions\Rules\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Gravity Forms checks an ability's capability without knowing the form; this integration
 * checks the form (and entries) named in the ability input before it runs. Abilities that
 * read many entries at once are refused for users limited by entry rules on those forms,
 * and the list of forms is filtered.
 */
final class Gf_Abilities {

	/**
	 * Permission each ability needs (key of a form rule).
	 */
	const MAP = array(
		'gravityforms/forms-get'            => Capabilities::EDIT_FIELDS,
		'gravityforms/forms-update'         => Capabilities::EDIT_FIELDS,
		'gravityforms/forms-analyze-logic'  => Capabilities::EDIT_FIELDS,
		'gravityforms/forms-delete'         => 'gravityforms_delete_forms',
		'gravityforms/forms-duplicate'      => 'gravityforms_create_form',
		'gravityforms/confirmations-list'   => Capabilities::EDIT_CONFIRMATIONS,
		'gravityforms/confirmations-create' => Capabilities::EDIT_CONFIRMATIONS,
		'gravityforms/confirmations-update' => Capabilities::EDIT_CONFIRMATIONS,
		'gravityforms/confirmations-delete' => Capabilities::EDIT_CONFIRMATIONS,
		'gravityforms/notifications-list'   => Capabilities::EDIT_NOTIFICATIONS,
		'gravityforms/notifications-create' => Capabilities::EDIT_NOTIFICATIONS,
		'gravityforms/notifications-update' => Capabilities::EDIT_NOTIFICATIONS,
		'gravityforms/notifications-delete' => Capabilities::EDIT_NOTIFICATIONS,
		'gravityforms/notifications-send'   => 'gravityforms_edit_entries',
		'gravityforms/feeds-list'           => Capabilities::EDIT_SETTINGS,
		'gravityforms/feeds-create'         => Capabilities::EDIT_SETTINGS,
		'gravityforms/feeds-update'         => Capabilities::EDIT_SETTINGS,
		'gravityforms/feeds-delete'         => Capabilities::EDIT_SETTINGS,
		'gravityforms/entries-get'          => 'gravityforms_view_entries',
		'gravityforms/entries-search'       => 'gravityforms_view_entries',
		'gravityforms/entries-count'        => 'gravityforms_view_entries',
		'gravityforms/entries-create'       => 'gravityforms_edit_entries',
		'gravityforms/entries-update'       => 'gravityforms_edit_entries',
		'gravityforms/entries-delete'       => 'gravityforms_delete_entries',
		'gravityforms/notes-list'           => 'gravityforms_view_entry_notes',
		'gravityforms/notes-add'            => 'gravityforms_edit_entry_notes',
	);

	/**
	 * Abilities that read or change many entries in one call.
	 */
	const BULK = array( 'gravityforms/entries-search', 'gravityforms/entries-count' );

	/**
	 * Whether Gravity Forms abilities exist.
	 */
	public static function available(): bool {
		return function_exists( 'wp_register_ability' );
	}

	/**
	 * Registers hooks.
	 */
	public static function init(): void {
		add_filter( 'gform_pre_execute_ability', array( __CLASS__, 'check' ), 5, 4 );
	}

	/**
	 * Refuses an ability call the rules do not allow; filters the form list.
	 *
	 * @param mixed  $pre     Null to run normally.
	 * @param string $name    Ability name.
	 * @param mixed  $input   Input.
	 * @param object $ability Ability object.
	 * @return mixed
	 */
	public static function check( $pre, $name, $input = array(), $ability = null ) {
		if ( null !== $pre ) {
			return $pre;
		}
		$subject = Admin_Guard::restricted_user();
		if ( ! $subject ) {
			return $pre;
		}
		$input = is_array( $input ) ? $input : (array) $input;

		if ( 'gravityforms/forms-list' === $name && is_object( $ability ) && method_exists( $ability, 'do_execute' ) ) {
			return self::filtered_form_list( $ability, $input );
		}
		if ( ! isset( self::MAP[ $name ] ) ) {
			return $pre;
		}
		$key   = self::MAP[ $name ];
		$forms = self::forms_in( $name, $input );
		if ( is_wp_error( $forms ) ) {
			return $forms;
		}
		if ( ! $forms ) {
			return self::denied( $name );
		}
		$base = Capability_Filter::base_capability( wp_get_current_user(), $key );
		foreach ( $forms as $form_id ) {
			if ( ! Plugin::resolver()->can( $subject, $form_id, $key, $base ) ) {
				return self::denied( $name );
			}
			if ( in_array( $name, self::BULK, true ) && Plugin::entries()->is_restricted( $subject, $form_id ) ) {
				return self::denied( $name );
			}
			if ( 'gravityforms/entries-delete' === $name && empty( $input['entry_id'] ) && Plugin::entries()->is_restricted( $subject, $form_id ) ) {
				return self::denied( $name );
			}
		}
		foreach ( self::entries_in( $input ) as $entry_id ) {
			$owner = Request_Context::entry_form( $entry_id );
			if ( ! $owner || ! in_array( $owner, $forms, true ) || ! Plugin::entries()->can_see( $subject, $owner, $entry_id ) ) {
				return self::denied( $name );
			}
		}
		return $pre;
	}

	/**
	 * Forms an ability call is about.
	 *
	 * @param string       $name  Ability name.
	 * @param array<mixed> $input Input.
	 * @return array<int,int>|WP_Error
	 */
	private static function forms_in( string $name, array $input ) {
		$forms = array();
		foreach ( array( 'form_id', 'form_ids' ) as $key ) {
			if ( isset( $input[ $key ] ) ) {
				$forms = array_merge( $forms, array_map( 'absint', (array) $input[ $key ] ) );
			}
		}
		if ( isset( $input['entry']['form_id'] ) ) {
			$forms[] = absint( $input['entry']['form_id'] );
		}
		if ( isset( $input['feed_id'] ) ) {
			$feed    = \GFAPI::get_feed( absint( $input['feed_id'] ) );
			$forms[] = is_array( $feed ) ? (int) ( $feed['form_id'] ?? 0 ) : 0;
		}
		if ( isset( $input['note_id'] ) ) {
			$forms[] = Request_Context::entry_form( Entry_Guard::note_entry( absint( $input['note_id'] ) ) );
		}
		foreach ( self::entries_in( $input ) as $entry_id ) {
			$forms[] = Request_Context::entry_form( $entry_id );
		}
		$forms = array_values( array_unique( $forms ) );
		if ( in_array( 0, $forms, true ) ) {
			return self::denied( $name );
		}
		return $forms;
	}

	/**
	 * Entries named in an ability input.
	 *
	 * @param array<mixed> $input Input.
	 * @return array<int,int>
	 */
	private static function entries_in( array $input ): array {
		$ids = array();
		if ( isset( $input['entry_id'] ) ) {
			$ids[] = absint( $input['entry_id'] );
		}
		if ( isset( $input['entry']['id'] ) ) {
			$ids[] = absint( $input['entry']['id'] );
		}
		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Runs forms-list and keeps only forms the user may see.
	 *
	 * @param object       $ability Ability.
	 * @param array<mixed> $input   Input.
	 * @return mixed
	 */
	private static function filtered_form_list( object $ability, array $input ) {
		remove_filter( 'gform_pre_execute_ability', array( __CLASS__, 'check' ), 5 );
		try {
			$result = $ability->do_execute( $input );
		} finally {
			add_filter( 'gform_pre_execute_ability', array( __CLASS__, 'check' ), 5, 4 );
		}
		if ( ! is_array( $result ) ) {
			return $result;
		}
		$visible = (array) Admin_Guard::visible_forms();
		$keep    = static fn( $form ) => is_array( $form ) && in_array( (int) ( $form['id'] ?? 0 ), $visible, true );
		if ( isset( $result['forms'] ) && is_array( $result['forms'] ) ) {
			$result['forms'] = array_values( array_filter( $result['forms'], $keep ) );
			if ( isset( $result['total'] ) ) {
				$result['total'] = count( $result['forms'] );
			}
			return $result;
		}
		return array_values( array_filter( $result, $keep ) );
	}

	/**
	 * Generic refusal.
	 *
	 * @param string $name Ability.
	 */
	private static function denied( string $name ): WP_Error {
		/* translators: %s: ability name. */
		return new WP_Error( 'yaso_permission_denied', sprintf( __( 'Permission denied for "%s".', 'yaso-permissions' ), $name ) );
	}
}
