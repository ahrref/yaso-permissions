<?php
/**
 * Bootstrap and service locator.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions;

use Yaso\Permissions\Audit\Log;
use Yaso\Permissions\Engine\Entry_Scope;
use Yaso\Permissions\Engine\Request_Context;
use Yaso\Permissions\Engine\Resolver;
use Yaso\Permissions\Rules\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Wires the plugin together. Every service is created once per request.
 */
final class Plugin {

	/**
	 * Capability that manages permissions. Holders are never restricted by rules.
	 */
	const MANAGE_CAP = 'yaso_manage_permissions';

	/**
	 * Shared services.
	 *
	 * @var array<string,object>
	 */
	private static array $services = array();

	/**
	 * Entry point (plugins_loaded).
	 */
	public static function boot(): void {
		add_action( 'init', array( __CLASS__, 'load_textdomain' ) );
		Installer::maybe_upgrade();
		add_action( 'yaso_permissions_daily', array( __CLASS__, 'maintenance' ) );

		self::updater();

		if ( did_action( 'gform_loaded' ) ) {
			self::start();
		} else {
			add_action( 'gform_loaded', array( __CLASS__, 'start' ), 5 );
		}

		if ( is_admin() ) {
			add_action( 'admin_notices', array( __CLASS__, 'missing_gravity_forms_notice' ) );
		}
	}

	/**
	 * Starts enforcement and the admin screens once Gravity Forms is loaded.
	 */
	public static function start(): void {
		static $started = false;
		if ( $started ) {
			return;
		}
		$started = true;

		Rules\Lifecycle::init();

		if ( Settings::get( 'enabled' ) ) {
			Enforcement\Capability_Filter::init();
			Enforcement\Admin_Guard::init();
			Enforcement\Entry_Guard::init();
			foreach ( self::integrations() as $integration ) {
				if ( $integration::available() ) {
					$integration::init();
				}
			}
		}
		if ( Settings::get( 'role_logic' ) ) {
			Integrations\Role_Logic::init();
		}
		if ( is_admin() ) {
			Admin\Admin::init();
			Admin\Form_Tab::init();
			Admin\User_Search::init();
		}
	}

	/**
	 * Integration classes. Add your own with the yaso_permissions_integrations filter: each class
	 * needs static available(): bool and init(): void. The core does not change.
	 *
	 * @return array<int,class-string>
	 */
	public static function integrations(): array {
		$list = array(
			Integrations\Rest_Api::class,
			Integrations\Gf_Abilities::class,
			Integrations\Gravity_View::class,
			Integrations\Gravity_Edit::class,
		);
		/**
		 * Filters the integration classes that enforce permissions outside the Gravity Forms screens.
		 *
		 * @param array<int,class-string> $list Class names.
		 */
		$list = (array) apply_filters( 'yaso_permissions_integrations', $list );
		return array_values(
			array_filter(
				$list,
				static fn( $c ) => is_string( $c ) && class_exists( $c ) && method_exists( $c, 'available' ) && method_exists( $c, 'init' )
			)
		);
	}

	/**
	 * Rule storage.
	 */
	public static function rules(): Repository {
		return self::service( 'rules', static fn() => new Repository() );
	}

	/**
	 * Form permission resolver.
	 */
	public static function resolver(): Resolver {
		return self::service( 'resolver', static fn() => new Resolver( self::rules() ) );
	}

	/**
	 * Entry visibility.
	 */
	public static function entries(): Entry_Scope {
		return self::service( 'entries', static fn() => new Entry_Scope( self::rules() ) );
	}

	/**
	 * What the current request is about (form, entry).
	 */
	public static function context(): Request_Context {
		return self::service( 'context', static fn() => new Request_Context() );
	}

	/**
	 * Audit log.
	 */
	public static function log(): Log {
		return self::service( 'log', static fn() => new Log() );
	}

	/**
	 * Lazily creates a shared service.
	 *
	 * @template T of object
	 * @param string        $key     Service key.
	 * @param callable(): T $factory Factory.
	 * @return T
	 */
	private static function service( string $key, callable $factory ) {
		if ( ! isset( self::$services[ $key ] ) ) {
			self::$services[ $key ] = $factory();
		}
		return self::$services[ $key ];
	}

	/**
	 * Forgets every service and cache (tests, and after rules change).
	 */
	public static function reset(): void {
		self::$services = array();
	}

	/**
	 * Licensed updates from the vendor's server. Off by default: the client is not loaded and the
	 * plugin makes no outside connection until an administrator switches updates on. The licence
	 * only governs updates: permissions keep being enforced whatever its state.
	 *
	 * @return \Yaso_Update_Client|null
	 */
	public static function updater() {
		static $client = null;
		if ( null === $client && Settings::get( 'updates_enabled' ) ) {
			require_once YASO_PERMISSIONS_DIR . 'includes/update/class-ahm-client.php';
			$client = new \Yaso_Update_Client(
				array(
					'type'    => 'plugin',
					'product' => 'yaso-permissions',
					'name'    => 'Yaso permissions',
					'version' => YASO_PERMISSIONS_VERSION,
					'dir'     => YASO_PERMISSIONS_DIR,
					'id'      => plugin_basename( YASO_PERMISSIONS_FILE ),
					'prefix'  => 'yaso_upd',
					'page'    => admin_url( 'admin.php?page=yaso-permissions&tab=settings' ),
				)
			);
		}
		return $client;
	}

	/**
	 * Loads bundled translations.
	 */
	public static function load_textdomain(): void {
		load_plugin_textdomain( 'yaso-permissions', false, dirname( plugin_basename( YASO_PERMISSIONS_FILE ) ) . '/languages' );
	}

	/**
	 * Daily clean-up of old log rows.
	 */
	public static function maintenance(): void {
		self::log()->prune( (int) Settings::get( 'log_retention_days' ) );
	}

	/**
	 * Tells administrators that nothing is enforced without Gravity Forms.
	 */
	public static function missing_gravity_forms_notice(): void {
		if ( did_action( 'gform_loaded' ) || ! current_user_can( 'activate_plugins' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Yaso permissions needs Gravity Forms. Until Gravity Forms is active, no permission rules are applied.', 'yaso-permissions' ) . '</p></div>';
	}

	/**
	 * Whether a user is never restricted by rules.
	 *
	 * Holders of the management capability and network super admins are always exempt.
	 * Administrators (manage_options) are exempt unless "apply rules to administrators" is on.
	 *
	 * @param array<string,bool> $allcaps Capabilities the user has (as passed to user_has_cap).
	 * @param int                $user_id User ID.
	 */
	public static function is_exempt( array $allcaps, int $user_id ): bool {
		if ( ! empty( $allcaps[ self::MANAGE_CAP ] ) || ( is_multisite() && is_super_admin( $user_id ) ) ) {
			$exempt = true;
		} else {
			$exempt = ! empty( $allcaps['manage_options'] ) && ! Settings::get( 'apply_to_admins' );
		}
		/**
		 * Filters whether a user is exempt from permission rules.
		 *
		 * @param bool $exempt  Exempt.
		 * @param int  $user_id User ID.
		 */
		return (bool) apply_filters( 'yaso_permissions_user_is_exempt', $exempt, $user_id );
	}
}
