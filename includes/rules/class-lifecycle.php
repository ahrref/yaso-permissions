<?php
/**
 * Keeps rules in step with forms: defaults for new forms, copies for duplicates, clean-up on delete.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Rules;

use Yaso\Permissions\Plugin;
use Yaso\Permissions\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Form lifecycle hooks.
 */
final class Lifecycle {

	/**
	 * Registers hooks.
	 */
	public static function init(): void {
		add_action( 'gform_after_save_form', array( __CLASS__, 'saved' ), 10, 2 );
		add_action( 'gform_post_form_duplicated', array( __CLASS__, 'duplicated' ), 10, 2 );
		add_action( 'gform_after_delete_form', array( __CLASS__, 'deleted' ) );
	}

	/**
	 * New form: copy the default rules when that is switched on.
	 *
	 * @param array<string,mixed> $form   Form.
	 * @param bool                $is_new Whether it was just created.
	 */
	public static function saved( $form, $is_new ): void {
		$form_id = (int) ( $form['id'] ?? 0 );
		if ( ! $is_new || $form_id <= 0 || ! Settings::get( 'defaults_enabled' ) ) {
			return;
		}
		$repo = Plugin::rules();
		if ( $repo->get( $form_id, 'form' ) ) {
			return;
		}
		$repo->copy( 0, $form_id, array( 'form' ) );
		Plugin::log()->record( 'rules_copied', $form_id, array( 'from' => 'defaults' ) );
	}

	/**
	 * Duplicated form: the copy gets the same rules.
	 *
	 * @param int $form_id Original form.
	 * @param int $new_id  New form.
	 */
	public static function duplicated( $form_id, $new_id ): void {
		$form_id = (int) $form_id;
		$new_id  = (int) $new_id;
		if ( $form_id > 0 && $new_id > 0 ) {
			Plugin::rules()->copy( $form_id, $new_id );
			Plugin::log()->record( 'rules_copied', $new_id, array( 'from' => $form_id ) );
		}
	}

	/**
	 * Deleted form: its rules go too.
	 *
	 * @param int $form_id Form ID.
	 */
	public static function deleted( $form_id ): void {
		$form_id = (int) $form_id;
		if ( $form_id > 0 ) {
			Plugin::rules()->delete_form( $form_id );
			Plugin::log()->record( 'rules_deleted', $form_id );
		}
	}
}
