<?php
/**
 * Plugin screen: settings, default rules, import, permission check, audit log.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Admin;

use Yaso\Permissions\Engine\Subject;
use Yaso\Permissions\Enforcement\Capability_Filter;
use Yaso\Permissions\Migration\Importer;
use Yaso\Permissions\Plugin;
use Yaso\Permissions\Rules\Capabilities;
use Yaso\Permissions\Rules\Validator;
use Yaso\Permissions\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Admin screen under the Forms menu. Every action checks the capability and a nonce.
 */
final class Admin {

	const SLUG = 'yaso-permissions';
	const TABS = array( 'settings', 'defaults', 'import', 'check', 'log' );

	/**
	 * Registers hooks.
	 */
	public static function init(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_post_yaso_permissions', array( __CLASS__, 'handle' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( YASO_PERMISSIONS_FILE ), array( __CLASS__, 'action_links' ) );
	}

	/**
	 * Menu entry under Forms (falls back to Settings if Gravity Forms' menu is missing).
	 */
	public static function menu(): void {
		$title  = __( 'Yaso permissions', 'yaso-permissions' );
		$parent = class_exists( '\GFForms' ) ? 'gf_edit_forms' : 'options-general.php';
		add_submenu_page( $parent, $title, $title, Plugin::MANAGE_CAP, self::SLUG, array( __CLASS__, 'render' ) );
	}

	/**
	 * Settings link on the Plugins screen.
	 *
	 * @param array<int|string,string> $links Links.
	 * @return array<int|string,string>
	 */
	public static function action_links( array $links ): array {
		if ( current_user_can( Plugin::MANAGE_CAP ) ) {
			array_unshift( $links, '<a href="' . esc_url( self::url() ) . '">' . esc_html__( 'Settings', 'yaso-permissions' ) . '</a>' );
		}
		return $links;
	}

	/**
	 * Admin URL of a tab.
	 *
	 * @param string               $tab  Tab.
	 * @param array<string,string> $args Extra query args.
	 */
	public static function url( string $tab = 'settings', array $args = array() ): string {
		$base = class_exists( '\GFForms' ) ? 'admin.php' : 'options-general.php';
		return add_query_arg(
			array_merge(
				array(
					'page' => self::SLUG,
					'tab'  => $tab,
				),
				$args
			),
			admin_url( $base )
		);
	}

	/**
	 * Styles and the rules editor, only on our screens.
	 *
	 * @param string $hook Screen hook.
	 */
	public static function assets( $hook ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- screen detection only.
		$page    = isset( $_GET['page'] ) ? sanitize_key( wp_unslash( $_GET['page'] ) ) : '';
		$subview = isset( $_GET['subview'] ) ? sanitize_key( wp_unslash( $_GET['subview'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( self::SLUG !== $page && Form_Tab::SUBVIEW !== $subview ) {
			return;
		}
		wp_enqueue_style( 'yaso-permissions-admin', YASO_PERMISSIONS_URL . 'assets/css/admin.css', array(), YASO_PERMISSIONS_VERSION );
		wp_enqueue_script( 'yaso-permissions-editor', YASO_PERMISSIONS_URL . 'assets/js/rules-editor.js', array(), YASO_PERMISSIONS_VERSION, true );
		wp_localize_script(
			'yaso-permissions-editor',
			'yasoPermissions',
			array(
				'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
				'searchNonce' => wp_create_nonce( User_Search::ACTION ),
				'i18n'        => Editor_Strings::all(),
			)
		);
	}

	/**
	 * Screen output.
	 */
	public static function render(): void {
		if ( ! current_user_can( Plugin::MANAGE_CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'yaso-permissions' ), 403 );
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation only.
		$tab    = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'settings';
		$tab    = in_array( $tab, self::TABS, true ) ? $tab : 'settings';
		$labels = array(
			'settings' => __( 'Settings', 'yaso-permissions' ),
			'defaults' => __( 'Default rules', 'yaso-permissions' ),
			'import'   => __( 'Import', 'yaso-permissions' ),
			'check'    => __( 'Check a user', 'yaso-permissions' ),
			'log'      => __( 'Audit log', 'yaso-permissions' ),
		);
		echo '<div class="wrap yaso-wrap"><h1>' . esc_html__( 'Yaso permissions', 'yaso-permissions' ) . '</h1>';
		self::notice();
		echo '<nav class="nav-tab-wrapper">';
		foreach ( $labels as $key => $label ) {
			echo '<a class="nav-tab' . ( $key === $tab ? ' nav-tab-active' : '' ) . '" href="' . esc_url( self::url( $key ) ) . '">' . esc_html( $label ) . '</a>';
		}
		echo '</nav>';
		call_user_func( array( __CLASS__, 'tab_' . $tab ) );
		echo '</div>';
	}

	/**
	 * Settings tab.
	 */
	private static function tab_settings(): void {
		$s = Settings::all();
		self::form_open( 'settings', 'settings' );
		echo '<div class="yaso-box"><h2>' . esc_html__( 'Enforcement', 'yaso-permissions' ) . '</h2><table class="form-table"><tbody>';
		self::checkbox( 'enabled', $s['enabled'], __( 'Apply permission rules', 'yaso-permissions' ), __( 'When off, Gravity Forms behaves as if this plugin were not installed. Rules are kept.', 'yaso-permissions' ) );
		self::checkbox( 'apply_to_admins', $s['apply_to_admins'], __( 'Apply rules to administrators', 'yaso-permissions' ), __( 'Off by default. Users who can manage Yaso permissions are always exempt, so you cannot lock yourself out.', 'yaso-permissions' ) );
		self::checkbox( 'strict_ajax', $s['strict_ajax'], __( 'Refuse unclear background requests', 'yaso-permissions' ), __( 'Recommended. A Gravity Forms background request that needs a form permission but does not say which form is refused for restricted users.', 'yaso-permissions' ) );
		self::checkbox( 'role_logic', $s['role_logic'], __( 'User role in conditional logic', 'yaso-permissions' ), __( 'Adds "User role" to Gravity Forms conditional logic, so fields can be shown or hidden by the role of the person filling in the form.', 'yaso-permissions' ) );
		echo '</tbody></table></div>';

		echo '<div class="yaso-box"><h2>' . esc_html__( 'Audit log', 'yaso-permissions' ) . '</h2><table class="form-table"><tbody><tr><th scope="row"><label for="yaso-retention">' . esc_html__( 'Keep the log (days)', 'yaso-permissions' ) . '</label></th><td><input id="yaso-retention" type="number" min="7" max="3650" name="log_retention_days" value="' . esc_attr( (string) $s['log_retention_days'] ) . '" class="small-text"></td></tr></tbody></table></div>';

		echo '<div class="yaso-box"><h2>' . esc_html__( 'Updates', 'yaso-permissions' ) . '</h2><table class="form-table"><tbody>';
		self::checkbox( 'updates_enabled', $s['updates_enabled'], __( 'Licensed updates', 'yaso-permissions' ), __( 'Off by default. When on, the plugin contacts the vendor update server (ahm.mero.pw) to check the licence and download new versions; it sends the licence key, the site address and the installed version, nothing else. Permissions are enforced whatever the licence state.', 'yaso-permissions' ) );
		echo '</tbody></table></div>';
		submit_button( __( 'Save settings', 'yaso-permissions' ) );
		echo '</form>';

		$updater = Plugin::updater();
		if ( $updater ) {
			echo '<div class="yaso-box"><h2>' . esc_html__( 'Update licence', 'yaso-permissions' ) . '</h2>';
			$updater->render_box();
			echo '</div>';
		}
	}

	/**
	 * Default rules tab.
	 */
	private static function tab_defaults(): void {
		echo '<div class="yaso-box"><p>' . esc_html__( 'Form rules copied to every new form while "Apply to new forms" is on. Existing forms are not changed. Entry rules depend on a form\'s fields, so they are set on each form.', 'yaso-permissions' ) . '</p>';
		self::form_open( 'defaults', 'defaults' );
		echo '<p><label><input type="checkbox" name="defaults_enabled" value="1"' . checked( (bool) Settings::get( 'defaults_enabled' ), true, false ) . '> ' . esc_html__( 'Apply to new forms', 'yaso-permissions' ) . '</label></p>';
		Editor::render( 0, array( 'form' ), Form_Tab::submitted_draft( 0 ) );
		submit_button( __( 'Save default rules', 'yaso-permissions' ) );
		echo '</form></div>';
	}

	/**
	 * Import tab.
	 */
	private static function tab_import(): void {
		$importer = new Importer();
		$found    = $importer->discover();
		echo '<div class="yaso-box"><h2>' . esc_html__( 'Import from Advanced Permissions for Gravity Forms', 'yaso-permissions' ) . '</h2>';
		echo '<p>' . esc_html__( 'Reads the rules saved by that plugin and converts them. The old rules are only read: they are never changed or deleted, and the old plugin keeps working until you deactivate it.', 'yaso-permissions' ) . '</p>';
		if ( ! $found ) {
			echo '<p><strong>' . esc_html__( 'No rules from that plugin were found on this site.', 'yaso-permissions' ) . '</strong></p></div>';
			return;
		}
		$report = $importer->preview();
		$t      = $report['totals'];
		/* translators: 1: forms, 2: form rules, 3: entry rules, 4: skipped, 5: differences. */
		echo '<p>' . esc_html( sprintf( __( 'Forms: %1$d · form rules: %2$d · entry rules: %3$d · skipped: %4$d · behaviour changes under "deny wins": %5$d', 'yaso-permissions' ), $t['forms'], $t['form_rules'], $t['entry_rules'], $t['skipped'], $t['differences'] ) ) . '</p>';
		echo '<table class="widefat striped yaso-import"><thead><tr><th>' . esc_html__( 'Form', 'yaso-permissions' ) . '</th><th>' . esc_html__( 'Rules', 'yaso-permissions' ) . '</th><th>' . esc_html__( 'Notes', 'yaso-permissions' ) . '</th></tr></thead><tbody>';
		foreach ( $report['forms'] as $form_id => $item ) {
			echo '<tr><td>#' . esc_html( (string) $form_id ) . ' ' . esc_html( $item['title'] ) . ( $item['trashed'] ? ' <em>(' . esc_html__( 'in trash', 'yaso-permissions' ) . ')</em>' : '' ) . '</td>';
			/* translators: 1: form rules, 2: entry rules. */
			echo '<td>' . esc_html( sprintf( __( '%1$d form · %2$d entry', 'yaso-permissions' ), count( $item['form'] ), count( $item['entry'] ) ) ) . '</td><td>';
			$notes = array_merge( $item['skipped'], array() );
			if ( $item['dropped'] ) {
				/* translators: %s: permission names. */
				$notes[] = sprintf( __( 'Permissions not available on this site, left out: %s', 'yaso-permissions' ), implode( ', ', $item['dropped'] ) );
			}
			foreach ( $item['differences'] ?? array() as $diff ) {
				/* translators: 1: user login, 2: permission, 3: old state, 4: new state. */
				$notes[] = sprintf( __( '%1$s · %2$s: %3$s → %4$s', 'yaso-permissions' ), $diff['login'], $diff['permission'], self::state_label( $diff['old'] ), self::state_label( $diff['new'] ) );
			}
			if ( ! empty( $item['entry_notes'] ) ) {
				/* translators: %s: user logins. */
				$notes[] = sprintf( __( 'Several entry rules apply to: %s. They are now combined (deny wins) instead of using only the last one.', 'yaso-permissions' ), implode( ', ', $item['entry_notes'] ) );
			}
			echo $notes ? '<ul><li>' . implode( '</li><li>', array_map( 'esc_html', $notes ) ) . '</li></ul>' : '—';
			echo '</td></tr>';
		}
		echo '</tbody></table>';
		self::form_open( 'import', 'import' );
		echo '<p><label><input type="checkbox" name="overwrite" value="1"> ' . esc_html__( 'Replace rules already set in Yaso permissions for these forms', 'yaso-permissions' ) . '</label></p>';
		submit_button( __( 'Import now', 'yaso-permissions' ), 'primary', 'submit', false, array( 'data-yaso-confirm' => __( 'Import the rules shown above?', 'yaso-permissions' ) ) );
		echo '</form></div>';
	}

	/**
	 * Permission check tab: what one user can do on one form.
	 */
	private static function tab_check(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only report.
		$user_id = isset( $_GET['user'] ) ? absint( $_GET['user'] ) : 0;
		$form_id = isset( $_GET['form'] ) ? absint( $_GET['form'] ) : 0;
		// phpcs:enable
		$forms = class_exists( '\GFAPI' ) ? \GFAPI::get_forms( null, false, 'title' ) : array();
		echo '<div class="yaso-box"><form method="get"><input type="hidden" name="page" value="' . esc_attr( self::SLUG ) . '"><input type="hidden" name="tab" value="check">';
		echo '<label>' . esc_html__( 'User', 'yaso-permissions' ) . ' <select name="user">';
		foreach ( get_users(
			array(
				'number'  => 500,
				'orderby' => 'login',
				'fields'  => array( 'ID', 'user_login', 'display_name' ),
			)
		) as $u ) {
			echo '<option value="' . esc_attr( (string) $u->ID ) . '"' . selected( $user_id, (int) $u->ID, false ) . '>' . esc_html( $u->display_name . ' (' . $u->user_login . ')' ) . '</option>';
		}
		echo '</select></label> <label>' . esc_html__( 'Form', 'yaso-permissions' ) . ' <select name="form">';
		foreach ( (array) $forms as $f ) {
			echo '<option value="' . esc_attr( (string) $f['id'] ) . '"' . selected( $form_id, (int) $f['id'], false ) . '>' . esc_html( '#' . $f['id'] . ' ' . $f['title'] ) . '</option>';
		}
		echo '</select></label> ';
		submit_button( __( 'Check', 'yaso-permissions' ), 'secondary', '', false );
		echo '</form>';

		$user = $user_id ? get_userdata( $user_id ) : false;
		if ( ! $user || ! $form_id ) {
			echo '</div>';
			return;
		}
		if ( Plugin::is_exempt( (array) $user->allcaps, $user_id ) ) {
			echo '<p><strong>' . esc_html__( 'This user is exempt: rules never restrict them.', 'yaso-permissions' ) . '</strong></p></div>';
			return;
		}
		$subject = Subject::from_user( $user );
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Permission', 'yaso-permissions' ) . '</th><th>' . esc_html__( 'Without rules', 'yaso-permissions' ) . '</th><th>' . esc_html__( 'Rules say', 'yaso-permissions' ) . '</th><th>' . esc_html__( 'Result', 'yaso-permissions' ) . '</th></tr></thead><tbody>';
		$groups = Capabilities::core() + array( 'addons' => Capabilities::addons() );
		foreach ( $groups as $group ) {
			foreach ( $group as $key => $label ) {
				$base     = Capability_Filter::base_capability( $user, $key );
				$decision = Plugin::resolver()->decide( $subject, $form_id, $key );
				$final    = $decision ?? $base;
				echo '<tr><td>' . esc_html( $label ) . '</td><td>' . esc_html( $base ? __( 'Yes', 'yaso-permissions' ) : __( 'No', 'yaso-permissions' ) ) . '</td><td>' . esc_html( self::state_label( null === $decision ? 'inherit' : ( $decision ? 'allow' : 'deny' ) ) ) . '</td><td><strong>' . esc_html( $final ? __( 'Yes', 'yaso-permissions' ) : __( 'No', 'yaso-permissions' ) ) . '</strong></td></tr>';
			}
		}
		echo '</tbody></table>';
		$ids = Plugin::entries()->visible_ids( $subject, $form_id );
		/* translators: %d: number of entries. */
		echo '<p>' . esc_html( null === $ids ? __( 'Entries: no entry rule restricts this user on this form.', 'yaso-permissions' ) : sprintf( __( 'Entries: entry rules let this user reach %d entries of this form.', 'yaso-permissions' ), count( $ids ) ) ) . '</p></div>';
	}

	/**
	 * Audit log tab.
	 */
	private static function tab_log(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- pagination only.
		$page  = max( 1, isset( $_GET['paged'] ) ? absint( $_GET['paged'] ) : 1 );
		$total = Plugin::log()->count();
		$rows  = Plugin::log()->query( array(), 50, ( $page - 1 ) * 50 );
		echo '<div class="yaso-box">';
		self::form_open( 'export_log', 'log' );
		submit_button( __( 'Export CSV', 'yaso-permissions' ), 'secondary', 'submit', false );
		echo '</form>';
		echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'When (UTC)', 'yaso-permissions' ) . '</th><th>' . esc_html__( 'User', 'yaso-permissions' ) . '</th><th>' . esc_html__( 'Action', 'yaso-permissions' ) . '</th><th>' . esc_html__( 'Form', 'yaso-permissions' ) . '</th><th>' . esc_html__( 'Details', 'yaso-permissions' ) . '</th></tr></thead><tbody>';
		foreach ( $rows as $row ) {
			$u = get_userdata( (int) $row->user_id );
			echo '<tr><td>' . esc_html( (string) $row->created_at ) . '</td><td>' . esc_html( $u ? $u->user_login : '—' ) . '</td><td>' . esc_html( self::action_label( (string) $row->action ) ) . '</td><td>' . esc_html( $row->form_id ? '#' . $row->form_id : '—' ) . '</td><td><code class="yaso-details" dir="ltr">' . esc_html( mb_substr( (string) $row->details, 0, 400 ) ) . '</code></td></tr>';
		}
		if ( ! $rows ) {
			echo '<tr><td colspan="5">' . esc_html__( 'Nothing recorded yet.', 'yaso-permissions' ) . '</td></tr>';
		}
		echo '</tbody></table>';
		$pages = (int) ceil( $total / 50 );
		if ( $pages > 1 ) {
			echo '<p class="yaso-pager">' . wp_kses_post(
				(string) paginate_links(
					array(
						'base'    => add_query_arg( 'paged', '%#%', self::url( 'log' ) ),
						'format'  => '',
						'current' => $page,
						'total'   => $pages,
					)
				)
			) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Handles every POST from the screen.
	 */
	public static function handle(): void {
		if ( ! current_user_can( Plugin::MANAGE_CAP ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'yaso-permissions' ), 403 );
		}
		$op = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified next.
		check_admin_referer( 'yaso_permissions_' . $op );

		switch ( $op ) {
			case 'settings':
				$values = array();
				foreach ( array( 'enabled', 'apply_to_admins', 'strict_ajax', 'role_logic', 'updates_enabled' ) as $key ) {
					$values[ $key ] = ! empty( $_POST[ $key ] );
				}
				$values['log_retention_days'] = isset( $_POST['log_retention_days'] ) ? absint( $_POST['log_retention_days'] ) : 180;
				Settings::update( $values );
				Plugin::log()->record( 'settings_saved', 0, $values );
				self::redirect( 'settings', 'saved' );
				break;

			case 'defaults':
				Settings::update( array( 'defaults_enabled' => ! empty( $_POST['defaults_enabled'] ) ) );
				$result = Form_Tab::save_from_post( 0, array( 'form' ) );
				self::redirect( 'defaults', is_wp_error( $result ) ? 'invalid' : 'saved', is_wp_error( $result ) ? $result->get_error_message() : '' );
				break;

			case 'import':
				$result = ( new Importer() )->run( ! empty( $_POST['overwrite'] ) );
				Plugin::reset();
				/* translators: 1: imported forms, 2: kept forms, 3: failed forms. */
				self::redirect( 'import', 'imported', sprintf( __( 'Imported: %1$d forms · kept as they were: %2$d · failed: %3$d', 'yaso-permissions' ), count( $result['imported'] ), count( $result['kept'] ), count( $result['failed'] ) ) );
				break;

			case 'export_log':
				self::export_log();
				break;

			default:
				wp_die( esc_html__( 'Unknown action.', 'yaso-permissions' ), 400 );
		}
	}

	/**
	 * Streams the audit log as CSV (formula injection neutralized).
	 */
	private static function export_log(): void {
		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=yaso-permissions-log-' . gmdate( 'Ymd-His' ) . '.csv' );
		header( 'X-Content-Type-Options: nosniff' );
		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- streaming download.
		if ( false === $out ) {
			exit;
		}
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- UTF-8 BOM for spreadsheets.
		fputcsv( $out, array( 'id', 'created_at_utc', 'user', 'action', 'form_id', 'details' ) );
		$offset = 0;
		do {
			$rows = Plugin::log()->query( array(), 1000, $offset );
			foreach ( $rows as $row ) {
				$u = get_userdata( (int) $row->user_id );
				fputcsv( $out, array_map( array( __CLASS__, 'csv_cell' ), array( $row->id, $row->created_at, $u ? $u->user_login : '', $row->action, $row->form_id, $row->details ) ) );
			}
			$offset += 1000;
			$fetched = count( $rows );
		} while ( 1000 === $fetched );
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- streaming download.
		exit;
	}

	/**
	 * Neutralizes spreadsheet formulas.
	 *
	 * @param mixed $value Cell.
	 */
	public static function csv_cell( $value ): string {
		$value = (string) $value;
		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	/**
	 * Opens a POST form with op and nonce.
	 *
	 * @param string $op  Operation.
	 * @param string $tab Tab to return to.
	 */
	public static function form_open( string $op, string $tab ): void {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="yaso_permissions"><input type="hidden" name="op" value="' . esc_attr( $op ) . '"><input type="hidden" name="tab" value="' . esc_attr( $tab ) . '">';
		wp_nonce_field( 'yaso_permissions_' . $op );
	}

	/**
	 * Checkbox row.
	 *
	 * @param string $key   Name.
	 * @param bool   $value Checked.
	 * @param string $label Label.
	 * @param string $help  Help.
	 */
	private static function checkbox( string $key, bool $value, string $label, string $help ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td><label><input type="checkbox" name="' . esc_attr( $key ) . '" value="1"' . checked( $value, true, false ) . '> ' . esc_html__( 'On', 'yaso-permissions' ) . '</label><p class="description">' . esc_html( $help ) . '</p></td></tr>';
	}

	/**
	 * Redirects back to a tab with a one-time message.
	 *
	 * @param string $tab     Tab.
	 * @param string $code    saved|invalid|imported.
	 * @param string $message Optional text.
	 */
	public static function redirect( string $tab, string $code, string $message = '' ): void {
		set_transient( 'yaso_notice_' . get_current_user_id(), array( $code, $message ), 60 );
		wp_safe_redirect( self::url( $tab ) );
		exit;
	}

	/**
	 * Prints and clears the one-time message.
	 */
	public static function notice(): void {
		$notice = get_transient( 'yaso_notice_' . get_current_user_id() );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( 'yaso_notice_' . get_current_user_id() );
		list( $code, $message ) = $notice + array( '', '' );
		$error                  = 'invalid' === $code;
		$text                   = $message ? $message : ( $error ? __( 'Nothing was saved.', 'yaso-permissions' ) : __( 'Saved.', 'yaso-permissions' ) );
		echo '<div class="notice ' . ( $error ? 'notice-error' : 'notice-success' ) . ' is-dismissible"><p>' . esc_html( $text ) . '</p></div>';
	}

	/**
	 * Human label of a state.
	 *
	 * @param string $state allow|deny|inherit.
	 */
	public static function state_label( string $state ): string {
		return array(
			'allow'   => __( 'Allowed', 'yaso-permissions' ),
			'deny'    => __( 'Denied', 'yaso-permissions' ),
			'inherit' => __( 'Inherit', 'yaso-permissions' ),
		)[ $state ] ?? $state;
	}

	/**
	 * Human label of a log action.
	 *
	 * @param string $action Action.
	 */
	private static function action_label( string $action ): string {
		return array(
			'rules_saved'    => __( 'Rules saved', 'yaso-permissions' ),
			'defaults_saved' => __( 'Default rules saved', 'yaso-permissions' ),
			'settings_saved' => __( 'Settings saved', 'yaso-permissions' ),
			'import_run'     => __( 'Import', 'yaso-permissions' ),
			'rules_copied'   => __( 'Rules copied', 'yaso-permissions' ),
			'rules_deleted'  => __( 'Rules deleted with the form', 'yaso-permissions' ),
			'access_denied'  => __( 'Access refused', 'yaso-permissions' ),
		)[ $action ] ?? $action;
	}
}
