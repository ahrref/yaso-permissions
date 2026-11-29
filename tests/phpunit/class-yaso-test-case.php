<?php
use PHPUnit\Framework\TestCase;
use Yaso\Permissions\Plugin;
use Yaso\Permissions\Rules\Capabilities;
use Yaso\Permissions\Rules\Validator;
use Yaso\Permissions\Settings;

/**
 * Shared helpers. Each test starts with no rules and factory settings.
 */
abstract class Yaso_Test_Case extends TestCase {

	protected int $form_a = 0;
	protected int $form_b = 0;

	/** Tests that do not touch Gravity Forms set this to false so they also run without it. */
	protected bool $needs_gravity_forms = true;

	protected function setUp(): void {
		global $wpdb;
		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'yaso_rules' );
		$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'yaso_audit' );
		delete_option( Settings::OPTION );
		Settings::flush();
		Capabilities::flush();
		wp_cache_flush();
		Plugin::reset();
		$this->reset_request();
		$forms        = (array) get_option( 'yaso_test_forms', array() );
		$this->form_a = (int) ( $forms['a'] ?? 0 );
		$this->form_b = (int) ( $forms['b'] ?? 0 );
		if ( $this->needs_gravity_forms && ( ! $this->form_a || ! class_exists( 'GFAPI' ) ) ) {
			$this->markTestSkipped( 'Gravity Forms is not installed on the test site.' );
		}
		wp_set_current_user( 0 );
	}

	protected function tearDown(): void {
		remove_all_filters( 'wp_doing_ajax' );
		$this->reset_request();
		wp_set_current_user( 0 );
	}

	protected function reset_request( array $get = array(), array $post = array() ): void {
		$_GET     = $get;
		$_POST    = $post;
		$_REQUEST = array_merge( $get, $post );
		// Admin screens: make is_admin() true, as it is on wp-admin requests.
		if ( isset( $get['page'] ) || ( isset( $post['action'] ) && wp_doing_ajax() ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-screen.php';
			require_once ABSPATH . 'wp-admin/includes/screen.php';
			$GLOBALS['current_screen'] = WP_Screen::get( 'admin_page_test' );
		} else {
			unset( $GLOBALS['current_screen'] );
		}
		Plugin::context()->reset();
		Plugin::resolver()->flush();
		Plugin::entries()->flush();
	}

	protected function user( string $login ): int {
		return (int) get_user_by( 'login', $login )->ID;
	}

	protected function as_user( string $login ): void {
		wp_set_current_user( 0 ); // Forces a fresh WP_User, so changed roles are seen.
		wp_set_current_user( $this->user( $login ) );
	}

	/** Validates and stores rules for a form. */
	protected function rules( int $form_id, string $kind, array $rules ): void {
		$form   = $form_id ? GFAPI::get_form( $form_id ) : null;
		$fields = $form ? Yaso\Permissions\Migration\Importer::field_ids( $form ) : array();
		$clean  = Validator::rules( $rules, $kind, $fields );
		$this->assertIsArray( $clean, is_wp_error( $clean ) ? $clean->get_error_message() : '' );
		$this->assertTrue( Plugin::rules()->replace( $form_id, $kind, $clean, 1 ) );
		Plugin::reset();
	}

	protected function entry_ids( int $form_id, array $names ): array {
		$out = array();
		foreach ( GFAPI::get_entries( $form_id, array(), null, array( 'page_size' => 100 ) ) as $entry ) {
			if ( in_array( $entry['1'], $names, true ) ) {
				$out[] = (int) $entry['id'];
			}
		}
		sort( $out );
		return $out;
	}

	/** Makes wp_die() throw so refusals can be asserted. */
	protected function catch_die(): void {
		add_filter( 'wp_die_handler', static fn() => static function ( $message, $title = '', $args = array() ) {
			$code = is_array( $args ) && isset( $args['response'] ) ? (int) $args['response'] : 0;
			throw new Yaso_Died( is_string( $message ) ? $message : 'died', $code );
		} );
		add_filter( 'wp_die_ajax_handler', static fn() => static function ( $message, $title = '', $args = array() ) {
			throw new Yaso_Died( 'ajax', 403 );
		} );
	}
}

final class Yaso_Died extends RuntimeException {}
