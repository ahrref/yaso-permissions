<?php
/**
 * Applies entry rules to GravityView Views.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Integrations;

use Yaso\Permissions\Enforcement\Admin_Guard;
use Yaso\Permissions\Engine\Request_Context;
use Yaso\Permissions\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Narrows the entries a View shows to a restricted user (multiple and single entry screens,
 * which GravityView both builds from the same search criteria), and checks Edit Entry.
 * Deleting is covered by the capability filter, which receives the entry ID.
 */
final class Gravity_View {

	/**
	 * Whether GravityView is active.
	 */
	public static function available(): bool {
		return class_exists( '\GVCommon' ) || defined( 'GV_PLUGIN_VERSION' );
	}

	/**
	 * Registers hooks.
	 */
	public static function init(): void {
		add_filter( 'gravityview_search_criteria', array( __CLASS__, 'criteria' ), 999, 3 );
		add_filter( 'gravityview/edit_entry/user_can_edit_entry', array( __CLASS__, 'can_edit' ), 999, 3 );
	}

	/**
	 * Adds the restriction to a View's search criteria.
	 *
	 * @param mixed $criteria Criteria (either the full array with search_criteria, or search criteria).
	 * @param mixed $form_ids Form ID(s) of the View.
	 * @param mixed $view_id  View ID (unused).
	 * @return mixed
	 */
	public static function criteria( $criteria, $form_ids = 0, $view_id = 0 ) {
		$subject = Admin_Guard::restricted_user();
		if ( ! $subject || ! is_array( $criteria ) ) {
			return $criteria;
		}
		$forms = array_values( array_filter( array_map( 'absint', (array) $form_ids ) ) );
		if ( 1 !== count( $forms ) ) {
			// Joined forms: when any of them is limited by entry rules, show nothing.
			foreach ( $forms as $form_id ) {
				if ( Plugin::entries()->is_restricted( $subject, $form_id ) ) {
					return self::nothing( $criteria );
				}
			}
			return $criteria;
		}
		$form_id = $forms[0];
		// A rule that denies viewing entries of this form also hides them in Views for that user.
		if ( false === Plugin::resolver()->decide( $subject, $form_id, 'gravityforms_view_entries' ) ) {
			return self::nothing( $criteria );
		}
		if ( isset( $criteria['search_criteria'] ) && is_array( $criteria['search_criteria'] ) ) {
			$criteria['search_criteria'] = Plugin::entries()->restrict_criteria( $criteria['search_criteria'], $subject, $form_id );
			return $criteria;
		}
		return Plugin::entries()->restrict_criteria( $criteria, $subject, $form_id );
	}

	/**
	 * Edit Entry: also needs the form's edit permission and the entry within reach.
	 *
	 * @param mixed $can     Current answer.
	 * @param mixed $entry   Entry.
	 * @param mixed $view_id View ID.
	 */
	public static function can_edit( $can, $entry = array(), $view_id = 0 ): bool {
		$subject = Admin_Guard::restricted_user();
		if ( ! $can || ! $subject || ! is_array( $entry ) || empty( $entry['id'] ) ) {
			return (bool) $can;
		}
		$form_id = Request_Context::entry_form( (int) $entry['id'] );
		if ( $form_id <= 0 || ! Plugin::entries()->can_see( $subject, $form_id, (int) $entry['id'] ) ) {
			return false;
		}
		return false !== Plugin::resolver()->decide( $subject, $form_id, 'gravityforms_edit_entries' );
	}

	/**
	 * Criteria that match no entry.
	 *
	 * @param array<string,mixed> $criteria Criteria.
	 * @return array<string,mixed>
	 */
	private static function nothing( array $criteria ): array {
		$filter = array(
			'key'      => 'id',
			'operator' => 'in',
			'value'    => array( 0 ),
		);
		if ( isset( $criteria['search_criteria'] ) && is_array( $criteria['search_criteria'] ) ) {
			$criteria['search_criteria']['field_filters'] = array(
				$filter,
				'mode' => 'all',
			);
			return $criteria;
		}
		$criteria['field_filters'] = array(
			$filter,
			'mode' => 'all',
		);
		return $criteria;
	}
}
