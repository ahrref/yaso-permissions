<?php
/**
 * Plugin settings (one option, strictly sanitized).
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes the settings option.
 */
final class Settings {

	const OPTION = 'yaso_permissions_settings';

	/**
	 * Per-request cache.
	 *
	 * @var array<string,mixed>|null
	 */
	private static ?array $cache = null;

	/**
	 * Factory settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function defaults(): array {
		return array(
			// Enforce the rules. Off means Gravity Forms behaves as if this plugin were not active.
			'enabled'            => true,
			// Administrators (manage_options) are exempt unless this is on. Holders of
			// yaso_manage_permissions are always exempt, so nobody can lock themselves out.
			'apply_to_admins'    => false,
			// Gravity Forms AJAX calls that need a form-level permission but name no form are refused.
			'strict_ajax'        => true,
			// "User role" in Gravity Forms conditional logic.
			'role_logic'         => true,
			// Apply the default rules to forms created from now on.
			'defaults_enabled'   => false,
			'log_retention_days' => 180,
			// Licensed updates through ahm.mero.pw. Off: no outside connection at all.
			'updates_enabled'    => false,
		);
	}

	/**
	 * All settings.
	 *
	 * @return array<string,mixed>
	 */
	public static function all(): array {
		if ( null === self::$cache ) {
			$stored      = get_option( self::OPTION, array() );
			self::$cache = self::sanitize( is_array( $stored ) ? $stored : array() );
		}
		return self::$cache;
	}

	/**
	 * One setting.
	 *
	 * @param string $key Key.
	 * @return mixed
	 */
	public static function get( string $key ) {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Merges and saves values. Unknown keys are dropped.
	 *
	 * @param array<string,mixed> $values Values.
	 */
	public static function update( array $values ): void {
		$merged = self::sanitize( array_merge( self::all(), $values ) );
		update_option( self::OPTION, $merged, true );
		self::$cache = $merged;
	}

	/**
	 * Clears the per-request cache.
	 */
	public static function flush(): void {
		self::$cache = null;
	}

	/**
	 * Keeps known keys with the right types and ranges.
	 *
	 * @param array<string,mixed> $in Raw values.
	 * @return array<string,mixed>
	 */
	public static function sanitize( array $in ): array {
		$out = array();
		foreach ( self::defaults() as $key => $default ) {
			$value = array_key_exists( $key, $in ) ? $in[ $key ] : $default;
			if ( is_bool( $default ) ) {
				$out[ $key ] = filter_var( $value, FILTER_VALIDATE_BOOLEAN );
			} else {
				$out[ $key ] = max( 7, min( 3650, (int) $value ) );
			}
		}
		return $out;
	}
}
