<?php
/**
 * Applies the rules to GravityEdit (inline editing).
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Integrations;

use Yaso\Permissions\Enforcement\Admin_Guard;
use Yaso\Permissions\Engine\Request_Context;
use Yaso\Permissions\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Inline editing is allowed only when the entry is within reach and the form's rules do not
 * deny editing entries.
 */
final class Gravity_Edit {

	/**
	 * Whether GravityEdit is active.
	 */
	public static function available(): bool {
		return class_exists( '\GravityView_Inline_Edit' ) || defined( 'GRAVITYEDIT_VERSION' ) || defined( 'GRAVITYVIEW_INLINE_VERSION' );
	}

	/**
	 * Registers hooks.
	 */
	public static function init(): void {
		add_filter( 'gravityview-inline-edit/user-can-edit-entry', array( __CLASS__, 'can_edit' ), 999, 4 );
	}

	/**
	 * Decision.
	 *
	 * @param mixed $can      Current answer.
	 * @param mixed $entry    Entry.
	 * @param mixed $form_id  Form ID.
	 * @param mixed $field_id Field (unused).
	 */
	public static function can_edit( $can, $entry = array(), $form_id = 0, $field_id = null ): bool {
		$subject = Admin_Guard::restricted_user();
		if ( ! $can || ! $subject || ! is_array( $entry ) || empty( $entry['id'] ) ) {
			return (bool) $can;
		}
		$owner = Request_Context::entry_form( (int) $entry['id'] );
		if ( $owner <= 0 || ( (int) $form_id > 0 && (int) $form_id !== $owner ) || ! Plugin::entries()->can_see( $subject, $owner, (int) $entry['id'] ) ) {
			return false;
		}
		return false !== Plugin::resolver()->decide( $subject, $owner, 'gravityforms_edit_entries' );
	}
}
