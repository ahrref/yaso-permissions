<?php
/**
 * Works out which form (and entry) the current request is about.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * Gravity Forms checks capabilities without saying which form they are for. This class reads the
 * request (admin screen, background request or REST route) to find the form and the entry.
 *
 * When an entry is named, its own form is authoritative: if the request also names a different
 * form, the request is marked as conflicting and every form-level permission is refused.
 */
final class Request_Context {

	/**
	 * Resolved state, or null before resolution.
	 *
	 * @var array{form:int,entry:int,conflict:bool,screen:string,subview:string,action:string,gf:bool}|null
	 */
	private ?array $state = null;

	/**
	 * Explicit forms pushed by integrations (innermost last).
	 *
	 * @var array<int,int>
	 */
	private array $stack = array();

	/**
	 * Forms a multi-form request is about, after a guard checked each of them.
	 *
	 * @var array<int,int>
	 */
	private array $forms = array();

	/**
	 * Form the request is about (0 = none or unknown).
	 */
	public function form_id(): int {
		if ( $this->stack ) {
			return (int) end( $this->stack );
		}
		return $this->state()['form'];
	}

	/**
	 * Entry the request is about (0 = none).
	 */
	public function entry_id(): int {
		return $this->stack ? 0 : $this->state()['entry'];
	}

	/**
	 * The request names an entry and a different form.
	 */
	public function conflict(): bool {
		return ! $this->stack && $this->state()['conflict'];
	}

	/**
	 * Kind of request: admin, ajax, rest or front.
	 */
	public function screen(): string {
		return $this->state()['screen'];
	}

	/**
	 * Settings sub-screen on the form settings page (settings, notification, confirmation, add-on slug).
	 */
	public function subview(): string {
		return $this->state()['subview'];
	}

	/**
	 * Name of the AJAX action, or the Gravity Forms page action.
	 */
	public function action(): string {
		return $this->state()['action'];
	}

	/**
	 * Whether this is a Gravity Forms screen, background request or REST route.
	 */
	public function is_gravity_forms(): bool {
		return $this->stack ? true : $this->state()['gf'];
	}

	/**
	 * Runs a callback as if the request were about one form (used by integrations).
	 *
	 * @template T
	 * @param int           $form_id Form ID.
	 * @param callable(): T $callback Callback.
	 * @return T
	 */
	public function with_form( int $form_id, callable $callback ) {
		$this->stack[] = $form_id;
		try {
			return $callback();
		} finally {
			array_pop( $this->stack );
		}
	}

	/**
	 * Sets the state from a REST request (called by the REST integration before callbacks run).
	 *
	 * @param int  $form_id  Form ID.
	 * @param int  $entry_id Entry ID.
	 * @param bool $conflict Conflict.
	 */
	public function set_rest( int $form_id, int $entry_id, bool $conflict ): void {
		$this->state = array(
			'form'     => $form_id,
			'entry'    => $entry_id,
			'conflict' => $conflict,
			'screen'   => 'rest',
			'subview'  => '',
			'action'   => '',
			'gf'       => true,
		);
	}

	/**
	 * Declares the forms a multi-form request (bulk actions) is about. Form-level permissions
	 * are then granted only if granted on every one of them.
	 *
	 * @param array<int,int> $form_ids Form IDs.
	 */
	public function set_forms( array $form_ids ): void {
		$this->forms = array_values( array_unique( array_map( 'intval', $form_ids ) ) );
	}

	/**
	 * Forms declared with set_forms().
	 *
	 * @return array<int,int>
	 */
	public function forms(): array {
		return $this->forms;
	}

	/**
	 * Forgets the resolved state.
	 */
	public function reset(): void {
		$this->state = null;
		$this->stack = array();
		$this->forms = array();
	}

	/**
	 * Resolves once per request.
	 *
	 * @return array{form:int,entry:int,conflict:bool,screen:string,subview:string,action:string,gf:bool}
	 */
	private function state(): array {
		if ( null === $this->state ) {
			$this->state = $this->resolve();
		}
		return $this->state;
	}

	/**
	 * Reads the request.
	 *
	 * @return array{form:int,entry:int,conflict:bool,screen:string,subview:string,action:string,gf:bool}
	 */
	private function resolve(): array {
		// phpcs:disable WordPress.Security.NonceVerification -- reading identifiers only; Gravity Forms verifies its own nonces.
		$get  = $_GET;
		$post = $_POST;
		// phpcs:enable
		$req    = array_merge( $get, $post );
		$screen = wp_doing_ajax() ? 'ajax' : ( is_admin() ? 'admin' : 'front' );
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$screen = 'rest';
		}
		$page    = self::key( $get['page'] ?? '' );
		$gf_page = self::key( $get['gf_page'] ?? '' );
		$action  = self::key( $req['action'] ?? '' );
		$subview = self::key( $get['subview'] ?? '' );
		$view    = self::key( $get['view'] ?? '' );

		$is_gf = ( 'admin' === $screen && str_starts_with( $page, 'gf_' ) )
			|| ( 'ajax' === $screen && self::is_gf_action( $action ) )
			|| in_array( $gf_page, array( 'preview', 'print-entry' ), true );

		$form  = 0;
		$entry = 0;
		if ( $is_gf ) {
			$form  = $this->form_from( $req, $page, $gf_page );
			$entry = $this->entry_from();
		}
		$conflict = false;
		if ( $is_gf && class_exists( '\GFAPI' ) ) {
			foreach ( $this->entries_named() as $named ) {
				$owner = self::entry_form( $named );
				if ( $owner <= 0 || ( $form > 0 && $form !== $owner ) ) {
					$conflict = true;
					break;
				}
				$form = $owner;
			}
		}
		if ( 'settings' !== $view ) {
			$subview = '';
		} elseif ( '' === $subview ) {
			$subview = 'settings';
		}
		return array(
			'form'     => $form,
			'entry'    => $entry,
			'conflict' => $conflict,
			'screen'   => $screen,
			'subview'  => $subview,
			'action'   => $action,
			'gf'       => $is_gf,
		);
	}

	/**
	 * Form ID from the usual parameters.
	 *
	 * @param array<string,mixed> $req     Request.
	 * @param string              $page    Admin page.
	 * @param string              $gf_page Front-end Gravity Forms page.
	 */
	private function form_from( array $req, string $page, string $gf_page ): int {
		$keys = array( 'form_id', 'formId', 'export_form', 'fid', 'form-id' );
		if ( in_array( $page, array( 'gf_edit_forms', 'gf_entries' ), true ) || 'preview' === $gf_page ) {
			$keys[] = 'id';
		}
		foreach ( $keys as $key ) {
			if ( isset( $req[ $key ] ) && is_scalar( $req[ $key ] ) && preg_match( '/^\d{1,10}$/', (string) $req[ $key ] ) ) {
				return (int) $req[ $key ];
			}
		}
		return 0;
	}

	/**
	 * First entry ID named in the request (0 = none).
	 */
	private function entry_from(): int {
		$ids = $this->entries_named();
		return $ids ? $ids[0] : 0;
	}

	/**
	 * Every single entry ID named in the query string or the body, under any usual name
	 * (Gravity Forms reads POST entry_id before GET lid, so both are collected and checked).
	 *
	 * @return array<int,int>
	 */
	public function entries_named(): array {
		$ids = array();
		// phpcs:disable WordPress.Security.NonceVerification -- reading identifiers only.
		foreach ( array( $_POST, $_GET ) as $source ) {
			foreach ( array( 'entry_id', 'lid', 'entryId', 'leadId', 'lead_id', 'entry' ) as $key ) {
				if ( isset( $source[ $key ] ) && is_scalar( $source[ $key ] ) && preg_match( '/^\d{1,12}$/', (string) $source[ $key ] ) && (int) $source[ $key ] > 0 ) {
					$ids[] = (int) $source[ $key ];
				}
			}
		}
		// phpcs:enable
		return array_values( array_unique( $ids ) );
	}

	/**
	 * Form an entry belongs to (0 if the entry does not exist).
	 *
	 * @param int $entry_id Entry ID.
	 */
	public static function entry_form( int $entry_id ): int {
		global $wpdb;
		$table = class_exists( '\GFFormsModel' ) && method_exists( '\GFFormsModel', 'get_entry_table_name' ) ? \GFFormsModel::get_entry_table_name() : $wpdb->prefix . 'gf_entry';
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT form_id FROM {$table} WHERE id = %d", $entry_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Gravity Forms table name; tiny indexed lookup.
	}

	/**
	 * Whether an AJAX action belongs to Gravity Forms or one of its add-ons.
	 *
	 * @param string $action Action.
	 */
	public static function is_gf_action( string $action ): bool {
		$named = array( 'admin_save_form', 'form_editor_save_form', 'create_from_template', 'delete-gf_entry', 'delete_key' );
		return in_array( $action, $named, true ) || (bool) preg_match( '/^(gf_|gform_|rg_|gravityforms|gravityview|gv_|gp_|gaddon_|gfwebapi_|gresults_)/', $action );
	}

	/**
	 * Sanitized key.
	 *
	 * @param mixed $value Value.
	 */
	private static function key( $value ): string {
		return is_scalar( $value ) ? sanitize_key( (string) $value ) : '';
	}
}
