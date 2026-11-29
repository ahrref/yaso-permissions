<?php
/**
 * Catalog of the permissions a rule can set.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Rules;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the permission keys. Keys are Gravity Forms capability names, except the four
 * "gravityforms_edit_forms_*" keys, which split Gravity Forms' single edit capability by screen.
 */
final class Capabilities {

	const EDIT_FIELDS        = 'gravityforms_edit_forms_fields';
	const EDIT_SETTINGS      = 'gravityforms_edit_forms_settings';
	const EDIT_NOTIFICATIONS = 'gravityforms_edit_forms_notifications';
	const EDIT_CONFIRMATIONS = 'gravityforms_edit_forms_confirmations';

	/**
	 * Gravity Forms capabilities that only make sense for one form at a time. When Gravity Forms
	 * checks one of these, the plugin works out which form the request is about.
	 */
	const FORM_SCOPED = array(
		'gravityforms_preview_forms',
		'gravityforms_edit_forms',
		'gravityforms_delete_forms',
		'gravityforms_view_entries',
		'gravityforms_edit_entries',
		'gravityforms_delete_entries',
		'gravityforms_export_entries',
		'gravityforms_view_entry_notes',
		'gravityforms_edit_entry_notes',
	);

	/**
	 * Per-request cache of add-on capabilities.
	 *
	 * @var array<string,string>|null
	 */
	private static ?array $addons = null;

	/**
	 * Built-in permission groups: group => [ key => label ].
	 *
	 * @return array<string,array<string,string>>
	 */
	public static function core(): array {
		return array(
			'form'    => array(
				'gravityforms_preview_forms' => __( 'Preview form', 'yaso-permissions' ),
				self::EDIT_FIELDS            => __( 'Edit form fields', 'yaso-permissions' ),
				self::EDIT_SETTINGS          => __( 'Edit form settings', 'yaso-permissions' ),
				self::EDIT_NOTIFICATIONS     => __( 'Edit notifications', 'yaso-permissions' ),
				self::EDIT_CONFIRMATIONS     => __( 'Edit confirmations', 'yaso-permissions' ),
				'gravityforms_delete_forms'  => __( 'Delete form', 'yaso-permissions' ),
				'gravityforms_create_form'   => __( 'Duplicate form', 'yaso-permissions' ),
			),
			'entries' => array(
				'gravityforms_view_entries'   => __( 'View entries', 'yaso-permissions' ),
				'gravityforms_edit_entries'   => __( 'Edit entries', 'yaso-permissions' ),
				'gravityforms_delete_entries' => __( 'Delete entries', 'yaso-permissions' ),
				'gravityforms_export_entries' => __( 'Export entries', 'yaso-permissions' ),
			),
			'notes'   => array(
				'gravityforms_view_entry_notes' => __( 'View notes', 'yaso-permissions' ),
				'gravityforms_edit_entry_notes' => __( 'Add and edit notes', 'yaso-permissions' ),
			),
		);
	}

	/**
	 * Group labels.
	 *
	 * @return array<string,string>
	 */
	public static function group_labels(): array {
		return array(
			'form'    => __( 'Form', 'yaso-permissions' ),
			'entries' => __( 'Entries', 'yaso-permissions' ),
			'notes'   => __( 'Entry notes', 'yaso-permissions' ),
			'addons'  => __( 'Add-on feeds and settings', 'yaso-permissions' ),
		);
	}

	/**
	 * Form-settings capabilities of registered Gravity Forms add-ons: capability => add-on title.
	 *
	 * @return array<string,string>
	 */
	public static function addons(): array {
		if ( null !== self::$addons ) {
			return self::$addons;
		}
		self::$addons = array();
		if ( class_exists( '\GFAddOn' ) && method_exists( '\GFAddOn', 'get_registered_addons' ) ) {
			foreach ( \GFAddOn::get_registered_addons( true ) as $addon ) {
				if ( ! is_object( $addon ) || ! method_exists( $addon, 'get_short_title' ) ) {
					continue;
				}
				foreach ( self::addon_caps( $addon ) as $cap ) {
					if ( '' !== $cap && ! self::is_core( $cap ) && preg_match( '/^[a-z0-9_\-]{3,80}$/', $cap ) ) {
						self::$addons[ $cap ] = wp_strip_all_tags( (string) $addon->get_short_title() );
					}
				}
			}
		}
		/**
		 * Filters the add-on capabilities rules can set: capability => label.
		 *
		 * @param array<string,string> $addons Capabilities.
		 */
		self::$addons = (array) apply_filters( 'yaso_permissions_addon_capabilities', self::$addons );
		return self::$addons;
	}

	/**
	 * The form-settings capability (or capabilities) an add-on checks.
	 *
	 * @param object $addon Add-on instance.
	 * @return array<int,string>
	 */
	private static function addon_caps( object $addon ): array {
		$caps = array();
		if ( method_exists( $addon, 'get_form_settings_capabilities' ) ) {
			$caps = (array) $addon->get_form_settings_capabilities();
		} else {
			$read = \Closure::bind(
				static function ( $instance ) {
					return property_exists( $instance, '_capabilities_form_settings' ) ? $instance->_capabilities_form_settings : array();
				},
				null,
				get_class( $addon )
			);
			$caps = (array) $read( $addon );
		}
		return array_values( array_filter( array_map( 'strval', $caps ) ) );
	}

	/**
	 * Every key a form rule may set.
	 *
	 * @return array<int,string>
	 */
	public static function keys(): array {
		$keys = array();
		foreach ( self::core() as $group ) {
			$keys = array_merge( $keys, array_keys( $group ) );
		}
		return array_merge( $keys, array_keys( self::addons() ) );
	}

	/**
	 * Whether a key is one of the built-in permissions.
	 *
	 * @param string $key Key.
	 */
	public static function is_core( string $key ): bool {
		foreach ( self::core() as $group ) {
			if ( isset( $group[ $key ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Forgets the add-on cache (tests).
	 */
	public static function flush(): void {
		self::$addons = null;
	}
}
