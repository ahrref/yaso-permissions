<?php
/**
 * "User role" in Gravity Forms conditional logic.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Integrations;

defined( 'ABSPATH' ) || exit;

/**
 * Lets fields, notifications and confirmations depend on the role of the person filling in the
 * form. The server decides on submission (authoritative); the browser copy only shows or hides
 * fields while typing, and receives nothing but the visitor's own roles.
 */
final class Role_Logic {

	const FIELD = 'yaso_user_role';
	const GUEST = '_guest';

	/**
	 * Registers hooks.
	 */
	public static function init(): void {
		add_filter( 'gform_is_value_match', array( __CLASS__, 'match' ), 10, 6 );
		add_action( 'gform_enqueue_scripts', array( __CLASS__, 'front_script' ), 10, 1 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'editor_script' ) );
	}

	/**
	 * Server-side match.
	 *
	 * @param bool                $is_match     Current result.
	 * @param mixed               $field_value  Field value (unused).
	 * @param mixed               $target_value Role chosen in the rule.
	 * @param string              $operation    is|isnot.
	 * @param mixed               $source_field Field (unused).
	 * @param array<string,mixed> $rule         Rule.
	 */
	public static function match( $is_match, $field_value, $target_value, $operation, $source_field = null, $rule = array() ): bool {
		if ( ! is_array( $rule ) || self::FIELD !== (string) ( $rule['fieldId'] ?? '' ) ) {
			return (bool) $is_match;
		}
		$hit = in_array( (string) $target_value, self::roles(), true );
		return 'isnot' === $operation ? ! $hit : $hit;
	}

	/**
	 * Roles of the current visitor ("_guest" when logged out).
	 *
	 * @return array<int,string>
	 */
	public static function roles(): array {
		$user = wp_get_current_user();
		return $user->ID ? array_values( array_map( 'strval', (array) $user->roles ) ) : array( self::GUEST );
	}

	/**
	 * Browser-side match on forms that use the role in their logic.
	 *
	 * @param array<string,mixed> $form Form.
	 */
	public static function front_script( $form ): void {
		if ( ! is_array( $form ) || ! str_contains( (string) wp_json_encode( $form ), '"' . self::FIELD . '"' ) ) {
			return;
		}
		wp_enqueue_script( 'yaso-role-logic', YASO_PERMISSIONS_URL . 'assets/js/role-logic.js', array( 'gform_gravityforms' ), YASO_PERMISSIONS_VERSION, true );
		wp_add_inline_script( 'yaso-role-logic', 'window.yasoRoleLogic = ' . wp_json_encode( array( 'roles' => self::roles() ) ) . ';', 'before' );
	}

	/**
	 * Adds the choice to the conditional logic editors in the admin.
	 */
	public static function editor_script(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection only.
		$page = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		if ( 'gf_edit_forms' !== $page || ! current_user_can( 'gravityforms_edit_forms' ) ) {
			return;
		}
		$roles = array(
			array(
				'value' => self::GUEST,
				'label' => __( 'Not logged in', 'yaso-permissions' ),
			),
		);
		foreach ( wp_roles()->roles as $slug => $role ) {
			$roles[] = array(
				'value' => (string) $slug,
				'label' => translate_user_role( (string) $role['name'] ),
			);
		}
		wp_enqueue_script( 'yaso-role-logic-admin', YASO_PERMISSIONS_URL . 'assets/js/role-logic-admin.js', array( 'gform_form_admin' ), YASO_PERMISSIONS_VERSION, true );
		wp_add_inline_script(
			'yaso-role-logic-admin',
			'window.yasoRoleLogicAdmin = ' . wp_json_encode(
				array(
					'field' => self::FIELD,
					'label' => __( 'User role', 'yaso-permissions' ),
					'roles' => $roles,
				)
			) . ';',
			'before'
		);
	}
}
