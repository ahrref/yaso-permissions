<?php
/**
 * Applies form rules to WordPress capability checks.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Enforcement;

use Yaso\Permissions\Engine\Subject;
use Yaso\Permissions\Plugin;
use Yaso\Permissions\Rules\Capabilities;
use Yaso\Permissions\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks user_has_cap late (after Gravity Forms and role editors) and adjusts Gravity Forms
 * capabilities for the form the request is about.
 *
 * - Exempt users are never touched.
 * - For restricted users, Gravity Forms' "full access" shortcut is replaced by the individual
 *   capabilities it stands for, so rules can take single ones away.
 * - With a form: the rules decide (deny wins), otherwise the user's own capability.
 * - Without a form (menus, lists): allowed if allowed on at least one form; on background
 *   requests that need a form and name none, refused (strict mode).
 * - An entry from another form than the one named: refused.
 */
final class Capability_Filter {

	/**
	 * Re-entrancy guard and suspension flag.
	 *
	 * @var bool
	 */
	private static bool $busy = false;

	/**
	 * Registers the filter.
	 */
	public static function init(): void {
		add_filter( 'user_has_cap', array( __CLASS__, 'filter' ), 999, 4 );
	}

	/**
	 * Capabilities a user has without any rule (the Check tab and the importer use this).
	 *
	 * @param \WP_User $user User.
	 * @param string   $key  Permission key (virtual edit keys map to gravityforms_edit_forms).
	 */
	public static function base_capability( \WP_User $user, string $key ): bool {
		$cap        = str_starts_with( $key, 'gravityforms_edit_forms_' ) ? 'gravityforms_edit_forms' : $key;
		self::$busy = true;
		try {
			return $user->has_cap( $cap ) || self::has_full_access( (array) $user->allcaps, $user );
		} finally {
			self::$busy = false;
		}
	}

	/**
	 * The user_has_cap filter.
	 *
	 * @param array<string,bool> $allcaps All capabilities of the user.
	 * @param array<int,string>  $caps    Primitive capabilities being checked.
	 * @param array<int,mixed>   $args    [ requested cap, user ID, ...object ].
	 * @param \WP_User|null      $user    User.
	 * @return array<string,bool>
	 */
	public static function filter( $allcaps, $caps, $args, $user = null ) {
		if ( self::$busy || ! is_array( $allcaps ) || ! $user instanceof \WP_User || ! $user->ID ) {
			return $allcaps;
		}
		$caps    = (array) $caps;
		$addons  = Capabilities::addons();
		$watched = array_merge( Capabilities::FORM_SCOPED, array( 'gform_full_access', 'gravityforms_create_form' ), array_keys( $addons ) );
		if ( ! array_intersect( $caps, $watched ) ) {
			return $allcaps;
		}
		if ( Plugin::is_exempt( $allcaps, (int) $user->ID ) ) {
			return $allcaps;
		}

		self::$busy = true;
		try {
			$full    = self::has_full_access( $allcaps, $user );
			$allcaps = self::expand_full_access( $allcaps );
			$subject = Subject::from_user( $user );
			$context = Plugin::context();
			foreach ( $caps as $cap ) {
				if ( 'gform_full_access' === $cap || ! in_array( $cap, $watched, true ) ) {
					continue;
				}
				$base     = ! empty( $allcaps[ $cap ] ) || $full;
				$decision = self::decide_for_entry_arg( $cap, $base, $subject, $args );
				if ( null === $decision ) {
					$decision = self::decide( $cap, $base, $subject, $context, isset( $addons[ $cap ] ) );
				}
				if ( null !== $decision ) {
					$allcaps[ $cap ] = $decision;
				}
			}
		} finally {
			self::$busy = false;
		}
		return $allcaps;
	}

	/**
	 * Whether Gravity Forms would give this user full access (administrators without
	 * individual Gravity Forms capabilities). Full access then counts as the user's own
	 * capabilities, which rules can narrow.
	 *
	 * @param array<string,bool> $allcaps Capabilities.
	 * @param \WP_User           $user    User.
	 */
	private static function has_full_access( array $allcaps, \WP_User $user ): bool {
		if ( ! empty( $allcaps['gform_full_access'] ) ) {
			return true;
		}
		if ( ! class_exists( '\GFForms' ) || ! method_exists( '\GFForms', 'user_has_cap' ) ) {
			return false;
		}
		$granted = \GFForms::user_has_cap( $allcaps, array( 'gform_full_access' ), array( 'gform_full_access', $user->ID ), $user );
		return ! empty( $granted['gform_full_access'] );
	}

	/**
	 * Replaces gform_full_access by the individual Gravity Forms capabilities.
	 *
	 * @param array<string,bool> $allcaps Capabilities.
	 * @return array<string,bool>
	 */
	private static function expand_full_access( array $allcaps ): array {
		if ( empty( $allcaps['gform_full_access'] ) ) {
			return $allcaps;
		}
		$allcaps['gform_full_access'] = false;
		$all                          = class_exists( '\GFCommon' ) && method_exists( '\GFCommon', 'all_caps' ) ? (array) \GFCommon::all_caps() : array();
		foreach ( array_merge( $all, Capabilities::FORM_SCOPED, array( 'gravityforms_create_form' ), array_keys( Capabilities::addons() ) ) as $cap ) {
			if ( ! isset( $allcaps[ $cap ] ) ) {
				$allcaps[ $cap ] = true;
			}
		}
		return $allcaps;
	}

	/**
	 * Some add-ons (GravityView, GravityEdit) pass the entry ID with an entry capability:
	 * current_user_can( 'gravityforms_edit_entries', $entry_id ). When no form is on screen,
	 * that entry decides: its own form's rules, and whether entry rules let the user reach it.
	 *
	 * @param string           $cap     Capability.
	 * @param bool             $base    Base answer.
	 * @param Subject          $subject User.
	 * @param array<int,mixed> $args    Arguments of the capability check.
	 */
	private static function decide_for_entry_arg( string $cap, bool $base, Subject $subject, array $args ): ?bool {
		$entry_caps = array( 'gravityforms_view_entries', 'gravityforms_edit_entries', 'gravityforms_delete_entries', 'gravityforms_view_entry_notes', 'gravityforms_edit_entry_notes' );
		if ( ! in_array( $cap, $entry_caps, true ) || ! isset( $args[2] ) || ! is_numeric( $args[2] ) || Plugin::context()->form_id() > 0 ) {
			return null;
		}
		$entry_id = (int) $args[2];
		$form_id  = \Yaso\Permissions\Engine\Request_Context::entry_form( $entry_id );
		if ( $form_id <= 0 ) {
			return null;
		}
		return Plugin::resolver()->can( $subject, $form_id, $cap, $base ) && Plugin::entries()->can_see( $subject, $form_id, $entry_id );
	}

	/**
	 * Decision for one primitive capability, or null to leave it as it is.
	 *
	 * @param string                                   $cap     Capability.
	 * @param bool                                     $base    What the user has without rules.
	 * @param Subject                                  $subject User.
	 * @param \Yaso\Permissions\Engine\Request_Context $context Request.
	 * @param bool                                     $addon   Whether it is an add-on capability.
	 */
	private static function decide( string $cap, bool $base, Subject $subject, $context, bool $addon ): ?bool {
		$form_id = $context->form_id();

		// Creating a new form is site-wide; only duplicating one form is governed by rules.
		if ( 'gravityforms_create_form' === $cap && ( ! $form_id || ! self::is_duplication( $context ) ) ) {
			return null;
		}
		// Add-on capabilities also guard add-on settings pages that are not about a form.
		if ( $addon && ! $form_id ) {
			return null;
		}
		if ( $context->conflict() ) {
			return false;
		}

		$resolver = Plugin::resolver();
		if ( $form_id > 0 ) {
			if ( 'gravityforms_edit_forms' === $cap ) {
				return $resolver->can( $subject, $form_id, self::edit_key( $context ), $base );
			}
			return $resolver->can( $subject, $form_id, $cap, $base );
		}

		// A bulk request about several forms, each named and checked by a guard: all must allow.
		if ( $context->forms() ) {
			$key = 'gravityforms_edit_forms' === $cap ? Capabilities::EDIT_SETTINGS : $cap;
			foreach ( $context->forms() as $id ) {
				if ( ! $resolver->can( $subject, $id, $key, $base ) ) {
					return false;
				}
			}
			return true;
		}

		// No form named.
		if ( 'ajax' === $context->screen() && $context->is_gravity_forms() && Settings::get( 'strict_ajax' ) && ! self::formless_ajax_allowed( $context->action() ) ) {
			return false;
		}
		$forms = self::form_ids();
		if ( 'gravityforms_edit_forms' === $cap ) {
			foreach ( array( Capabilities::EDIT_FIELDS, Capabilities::EDIT_SETTINGS, Capabilities::EDIT_NOTIFICATIONS, Capabilities::EDIT_CONFIRMATIONS ) as $key ) {
				if ( $resolver->can_any( $subject, $key, $base, $forms ) ) {
					return true;
				}
			}
			return $forms ? false : $base;
		}
		return $forms ? $resolver->can_any( $subject, $cap, $base, $forms ) : $base;
	}

	/**
	 * Virtual edit key for the screen being edited.
	 *
	 * @param \Yaso\Permissions\Engine\Request_Context $context Request.
	 */
	public static function edit_key( $context ): string {
		$map     = array(
			'settings'     => Capabilities::EDIT_SETTINGS,
			'notification' => Capabilities::EDIT_NOTIFICATIONS,
			'confirmation' => Capabilities::EDIT_CONFIRMATIONS,
		);
		$subview = $context->subview();
		if ( isset( $map[ $subview ] ) ) {
			return $map[ $subview ];
		}
		$action = $context->action();
		if ( in_array( $action, array( 'rg_update_form_active', 'gf_save_form_settings' ), true ) ) {
			return Capabilities::EDIT_SETTINGS;
		}
		if ( in_array( $action, array( 'rg_update_notification_active', 'gf_save_notification' ), true ) ) {
			return Capabilities::EDIT_NOTIFICATIONS;
		}
		if ( in_array( $action, array( 'rg_update_confirmation_active', 'gf_save_confirmation' ), true ) ) {
			return Capabilities::EDIT_CONFIRMATIONS;
		}
		return Capabilities::EDIT_FIELDS;
	}

	/**
	 * Whether the request duplicates a form.
	 *
	 * @param \Yaso\Permissions\Engine\Request_Context $context Request.
	 */
	private static function is_duplication( $context ): bool {
		return in_array( $context->action(), array( 'duplicate', 'gf_duplicate_form', 'rg_duplicate_form' ), true );
	}

	/**
	 * Gravity Forms background requests that may run without naming a form.
	 *
	 * @param string $action AJAX action.
	 */
	private static function formless_ajax_allowed( string $action ): bool {
		/**
		 * Filters the Gravity Forms AJAX actions allowed to run without naming a form, for users
		 * restricted by rules, in strict mode.
		 *
		 * @param array<int,string> $actions Actions.
		 */
		$allowed = (array) apply_filters( 'yaso_permissions_formless_ajax_actions', array( 'gf_dismiss_message', 'gf_dismiss_notice', 'gform_dismiss_upgrade_notice', 'gf_save_custom_choice', 'gf_delete_custom_choice', 'gf_save_new_form', 'gf_check_background_tasks', 'gf_save_editor_settings', 'gf_form_switcher_get_forms' ) );
		return in_array( $action, $allowed, true );
	}

	/**
	 * Forms that exist (not in the trash).
	 *
	 * @return array<int,int>
	 */
	public static function form_ids(): array {
		static $ids = null;
		if ( null === $ids ) {
			$ids = class_exists( '\GFFormsModel' ) ? array_map( 'intval', (array) \GFFormsModel::get_form_ids( null, false ) ) : array();
		}
		return $ids;
	}
}
