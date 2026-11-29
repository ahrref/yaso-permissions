<?php
/**
 * Translated strings for the rules editor script.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Strings passed to the editor (kept in PHP so they are translated with the rest of the plugin).
 */
final class Editor_Strings {

	/**
	 * All strings.
	 *
	 * @return array<string,string>
	 */
	public static function all(): array {
		return array(
			'formRules'      => __( 'Form permissions', 'yaso-permissions' ),
			'formRulesHelp'  => __( 'What the targeted roles or users may do with this form and its entries.', 'yaso-permissions' ),
			'entryRules'     => __( 'Entry permissions', 'yaso-permissions' ),
			'entryRulesHelp' => __( 'Which entries of this form the targeted roles or users can reach (list, single entry, print, export, REST API, Views).', 'yaso-permissions' ),
			'addRoleRule'    => __( 'Add rule by role', 'yaso-permissions' ),
			'addUserRule'    => __( 'Add rule by user', 'yaso-permissions' ),
			'noRules'        => __( 'No rules: everyone keeps their normal access.', 'yaso-permissions' ),
			'ruleName'       => __( 'Rule name (optional)', 'yaso-permissions' ),
			'rule'           => __( 'Rule', 'yaso-permissions' ),
			'roles'          => __( 'Roles', 'yaso-permissions' ),
			'users'          => __( 'Users', 'yaso-permissions' ),
			'appliesTo'      => __( 'Applies to', 'yaso-permissions' ),
			'is'             => __( 'these', 'yaso-permissions' ),
			'isNot'          => __( 'everyone except these', 'yaso-permissions' ),
			'searchUsers'    => __( 'Type 2 or more letters to search users', 'yaso-permissions' ),
			'remove'         => __( 'Remove', 'yaso-permissions' ),
			'removeRule'     => __( 'Delete rule', 'yaso-permissions' ),
			'confirmRemove'  => __( 'Delete this rule?', 'yaso-permissions' ),
			'moveUp'         => __( 'Move up', 'yaso-permissions' ),
			'moveDown'       => __( 'Move down', 'yaso-permissions' ),
			'deny'           => __( 'Deny', 'yaso-permissions' ),
			'inherit'        => __( 'Inherit', 'yaso-permissions' ),
			'allow'          => __( 'Allow', 'yaso-permissions' ),
			'setAll'         => __( 'Set all:', 'yaso-permissions' ),
			'effect'         => __( 'These users', 'yaso-permissions' ),
			'can'            => __( 'can see', 'yaso-permissions' ),
			'cannot'         => __( 'cannot see', 'yaso-permissions' ),
			'viewAll'        => __( 'all entries', 'yaso-permissions' ),
			'viewMatchAll'   => __( 'entries matching all of these conditions', 'yaso-permissions' ),
			'viewMatchAny'   => __( 'entries matching any of these conditions', 'yaso-permissions' ),
			'addCondition'   => __( 'Add condition', 'yaso-permissions' ),
			'field'          => __( 'Field', 'yaso-permissions' ),
			'entryProps'     => __( 'Entry details', 'yaso-permissions' ),
			'value'          => __( 'Value', 'yaso-permissions' ),
			'currentUser'    => __( 'Tip: use {current_user} as the value to mean the user who is looking.', 'yaso-permissions' ),
			'op_is'          => __( 'is', 'yaso-permissions' ),
			'op_isnot'       => __( 'is not', 'yaso-permissions' ),
			'op_>'           => __( 'greater than', 'yaso-permissions' ),
			'op_<'           => __( 'less than', 'yaso-permissions' ),
			'op_contains'    => __( 'contains', 'yaso-permissions' ),
			'op_starts_with' => __( 'starts with', 'yaso-permissions' ),
			'op_ends_with'   => __( 'ends with', 'yaso-permissions' ),
			'needTargets'    => __( 'Every rule needs at least one role or user.', 'yaso-permissions' ),
			'needLogic'      => __( 'A condition-based entry rule needs at least one condition with a field.', 'yaso-permissions' ),
			'searchFailed'   => __( 'Search failed.', 'yaso-permissions' ),
			'noMatches'      => __( 'No users found.', 'yaso-permissions' ),
		);
	}
}
