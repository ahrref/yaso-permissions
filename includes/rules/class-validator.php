<?php
/**
 * Strict validation of rules coming from the admin screen, an import or a migration.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Rules;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Turns untrusted rule arrays into normalized rules, or explains what is wrong.
 *
 * Normalized form rule:  { name, target_type, operator, targets, caps: { key: allow|deny } }
 * Normalized entry rule: { name, target_type, operator, targets, effect: can|cannot,
 *                          view: all|match_all|match_any, logic: [ { field, operator, value } ] }
 */
final class Validator {

	const MAX_RULES   = 50;
	const MAX_TARGETS = 200;
	const MAX_LOGIC   = 20;
	const MAX_VALUE   = 255;
	const MAX_NAME    = 100;

	const TARGET_TYPES    = array( 'role', 'user' );
	const OPERATORS       = array( 'is', 'is_not' );
	const STATES          = array( 'allow', 'deny' );
	const EFFECTS         = array( 'can', 'cannot' );
	const VIEWS           = array( 'all', 'match_all', 'match_any' );
	const LOGIC_OPERATORS = array( 'is', 'isnot', '>', '<', 'contains', 'starts_with', 'ends_with' );

	/**
	 * Value token that stands for the ID of the user looking at the entries.
	 */
	const CURRENT_USER = '{current_user}';

	/**
	 * Entry properties (not form fields) a condition may test.
	 */
	const ENTRY_PROPERTIES = array( 'created_by', 'date_created', 'source_url', 'payment_status', 'transaction_id', 'is_starred', 'is_read', 'status' );

	/**
	 * Validates a list of rules of one kind.
	 *
	 * @param mixed             $rules     Raw rules.
	 * @param string            $kind      form|entry.
	 * @param array<int,string> $fields    Field IDs of the form (entry rules), empty to skip the check.
	 * @param array<int,string> $cap_keys  Allowed capability keys (form rules).
	 * @return array<int,array<string,mixed>>|WP_Error
	 */
	public static function rules( $rules, string $kind, array $fields = array(), array $cap_keys = array() ) {
		if ( ! is_array( $rules ) ) {
			return self::error( __( 'The rules must be a list.', 'yaso-permissions' ) );
		}
		if ( count( $rules ) > self::MAX_RULES ) {
			/* translators: %d: maximum number of rules. */
			return self::error( sprintf( __( 'A form can have at most %d rules of each kind.', 'yaso-permissions' ), self::MAX_RULES ) );
		}
		$out = array();
		foreach ( array_values( $rules ) as $i => $rule ) {
			$clean = 'entry' === $kind ? self::entry_rule( $rule, $fields ) : self::form_rule( $rule, $cap_keys ? $cap_keys : Capabilities::keys() );
			if ( is_wp_error( $clean ) ) {
				/* translators: 1: rule number, 2: problem. */
				return self::error( sprintf( __( 'Rule %1$d: %2$s', 'yaso-permissions' ), $i + 1, $clean->get_error_message() ) );
			}
			$out[] = $clean;
		}
		return $out;
	}

	/**
	 * One form rule.
	 *
	 * @param mixed             $rule     Raw rule.
	 * @param array<int,string> $cap_keys Allowed capability keys.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function form_rule( $rule, array $cap_keys ) {
		$base = self::base( $rule );
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$caps = array();
		$raw  = is_array( $rule ) && isset( $rule['caps'] ) ? $rule['caps'] : array();
		if ( ! is_array( $raw ) ) {
			return self::error( __( 'the permissions must be a list.', 'yaso-permissions' ) );
		}
		foreach ( $raw as $key => $state ) {
			if ( ! is_string( $key ) || ! in_array( $key, $cap_keys, true ) ) {
				return self::error( __( 'it contains an unknown permission.', 'yaso-permissions' ) );
			}
			if ( 'inherit' === $state || null === $state || '' === $state ) {
				continue;
			}
			if ( ! in_array( $state, self::STATES, true ) ) {
				return self::error( __( 'a permission has an unknown state.', 'yaso-permissions' ) );
			}
			$caps[ $key ] = $state;
		}
		ksort( $caps );
		return $base + array( 'caps' => $caps );
	}

	/**
	 * One entry rule.
	 *
	 * @param mixed             $rule   Raw rule.
	 * @param array<int,string> $fields Field IDs of the form, empty to skip the check.
	 * @return array<string,mixed>|WP_Error
	 */
	public static function entry_rule( $rule, array $fields ) {
		$base = self::base( $rule );
		if ( is_wp_error( $base ) ) {
			return $base;
		}
		$effect = $rule['effect'] ?? 'can';
		$view   = $rule['view'] ?? 'all';
		if ( ! in_array( $effect, self::EFFECTS, true ) ) {
			return self::error( __( 'unknown effect.', 'yaso-permissions' ) );
		}
		if ( ! in_array( $view, self::VIEWS, true ) ) {
			return self::error( __( 'unknown entry selection.', 'yaso-permissions' ) );
		}
		$logic = array();
		if ( 'all' !== $view ) {
			$raw = $rule['logic'] ?? array();
			if ( ! is_array( $raw ) || ! $raw ) {
				return self::error( __( 'a condition-based rule needs at least one condition.', 'yaso-permissions' ) );
			}
			if ( count( $raw ) > self::MAX_LOGIC ) {
				/* translators: %d: maximum number of conditions. */
				return self::error( sprintf( __( 'at most %d conditions per rule.', 'yaso-permissions' ), self::MAX_LOGIC ) );
			}
			foreach ( $raw as $condition ) {
				$clean = self::condition( $condition, $fields );
				if ( is_wp_error( $clean ) ) {
					return $clean;
				}
				$logic[] = $clean;
			}
		}
		return $base + array(
			'effect' => $effect,
			'view'   => $view,
			'logic'  => $logic,
		);
	}

	/**
	 * One condition of an entry rule.
	 *
	 * @param mixed             $condition Raw condition.
	 * @param array<int,string> $fields    Field IDs of the form, empty to skip the check.
	 * @return array<string,string>|WP_Error
	 */
	private static function condition( $condition, array $fields ) {
		if ( ! is_array( $condition ) ) {
			return self::error( __( 'a condition is malformed.', 'yaso-permissions' ) );
		}
		$field    = isset( $condition['field'] ) && is_scalar( $condition['field'] ) ? trim( (string) $condition['field'] ) : '';
		$operator = $condition['operator'] ?? 'is';
		$value    = $condition['value'] ?? '';
		$is_field = (bool) preg_match( '/^\d{1,6}(\.\d{1,3})?$/', $field );
		if ( ! $is_field && ! in_array( $field, self::ENTRY_PROPERTIES, true ) ) {
			return self::error( __( 'a condition uses an unknown field.', 'yaso-permissions' ) );
		}
		if ( $is_field && $fields && ! in_array( $field, $fields, true ) && ! in_array( (string) (int) $field, $fields, true ) ) {
			return self::error( __( 'a condition uses a field that is not in this form.', 'yaso-permissions' ) );
		}
		if ( ! in_array( $operator, self::LOGIC_OPERATORS, true ) ) {
			return self::error( __( 'a condition uses an unknown operator.', 'yaso-permissions' ) );
		}
		if ( ! is_scalar( $value ) ) {
			return self::error( __( 'a condition value must be text.', 'yaso-permissions' ) );
		}
		$value = sanitize_text_field( (string) $value );
		if ( mb_strlen( $value ) > self::MAX_VALUE ) {
			return self::error( __( 'a condition value is too long.', 'yaso-permissions' ) );
		}
		return array(
			'field'    => $field,
			'operator' => $operator,
			'value'    => $value,
		);
	}

	/**
	 * Fields shared by both kinds: name, target type, operator, targets.
	 *
	 * @param mixed $rule Raw rule.
	 * @return array<string,mixed>|WP_Error
	 */
	private static function base( $rule ) {
		if ( ! is_array( $rule ) ) {
			return self::error( __( 'it is malformed.', 'yaso-permissions' ) );
		}
		$type     = $rule['target_type'] ?? '';
		$operator = $rule['operator'] ?? 'is';
		if ( ! in_array( $type, self::TARGET_TYPES, true ) ) {
			return self::error( __( 'choose whether it targets roles or users.', 'yaso-permissions' ) );
		}
		if ( ! in_array( $operator, self::OPERATORS, true ) ) {
			return self::error( __( 'unknown target operator.', 'yaso-permissions' ) );
		}
		$targets = self::targets( $type, $rule['targets'] ?? array() );
		if ( is_wp_error( $targets ) ) {
			return $targets;
		}
		$name = isset( $rule['name'] ) && is_scalar( $rule['name'] ) ? sanitize_text_field( (string) $rule['name'] ) : '';
		return array(
			'name'        => mb_substr( $name, 0, self::MAX_NAME ),
			'target_type' => $type,
			'operator'    => $operator,
			'targets'     => $targets,
		);
	}

	/**
	 * Roles must be registered; users must exist.
	 *
	 * @param string $type    role|user.
	 * @param mixed  $targets Raw targets.
	 * @return array<int,int|string>|WP_Error
	 */
	public static function targets( string $type, $targets ) {
		if ( ! is_array( $targets ) || ! $targets ) {
			return self::error( __( 'choose at least one role or user.', 'yaso-permissions' ) );
		}
		if ( count( $targets ) > self::MAX_TARGETS ) {
			/* translators: %d: maximum number of targets. */
			return self::error( sprintf( __( 'at most %d roles or users per rule.', 'yaso-permissions' ), self::MAX_TARGETS ) );
		}
		if ( 'role' === $type ) {
			$roles = array_keys( wp_roles()->roles );
			$out   = array();
			foreach ( $targets as $role ) {
				if ( ! is_string( $role ) || ! in_array( $role, $roles, true ) ) {
					return self::error( __( 'it targets a role that does not exist.', 'yaso-permissions' ) );
				}
				$out[] = $role;
			}
			return array_values( array_unique( $out ) );
		}
		$ids = array();
		foreach ( $targets as $id ) {
			if ( ! ( is_int( $id ) || ( is_string( $id ) && preg_match( '/^\d{1,19}$/', $id ) ) ) || (int) $id <= 0 ) {
				return self::error( __( 'it targets a user that does not exist.', 'yaso-permissions' ) );
			}
			$ids[] = (int) $id;
		}
		$ids   = array_values( array_unique( $ids ) );
		$found = get_users(
			array(
				'include' => $ids,
				'fields'  => 'ID',
				'number'  => count( $ids ),
			)
		);
		if ( count( $found ) !== count( $ids ) ) {
			return self::error( __( 'it targets a user that does not exist.', 'yaso-permissions' ) );
		}
		sort( $ids );
		return $ids;
	}

	/**
	 * Error helper.
	 *
	 * @param string $message Message (already translated).
	 */
	private static function error( string $message ): WP_Error {
		return new WP_Error( 'yaso_invalid_rules', $message );
	}
}
