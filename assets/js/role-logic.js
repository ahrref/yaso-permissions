/**
 * Yaso permissions — "User role" conditional logic in the browser. The server re-checks on submit.
 *
 * @package Yaso_Permissions
 */
( function () {
	'use strict';
	if ( ! window.gform || 'function' !== typeof window.gform.addFilter ) {
		return;
	}
	var roles = ( window.yasoRoleLogic && Array.isArray( window.yasoRoleLogic.roles ) ) ? window.yasoRoleLogic.roles : [ '_guest' ];
	window.gform.addFilter( 'gform_is_value_match', function ( isMatch, formId, rule ) {
		if ( ! rule || 'yaso_user_role' !== String( rule.fieldId ) ) {
			return isMatch;
		}
		var hit = roles.indexOf( String( rule.value ) ) !== -1;
		return 'isnot' === rule.operator ? ! hit : hit;
	} );
}() );
