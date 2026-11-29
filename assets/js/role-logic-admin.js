/**
 * Yaso permissions — adds "User role" to Gravity Forms' conditional logic editors.
 *
 * @package Yaso_Permissions
 */
( function () {
	'use strict';
	var cfg = window.yasoRoleLogicAdmin;
	if ( ! cfg || ! window.gform || 'function' !== typeof window.gform.addFilter ) {
		return;
	}

	function esc( value ) {
		return String( value ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#039;' }[ c ];
		} );
	}

	window.gform.addFilter( 'gform_conditional_logic_fields', function ( options ) {
		options = options || [];
		options.push( { label: cfg.label, value: cfg.field } );
		return options;
	} );

	window.gform.addFilter( 'gform_conditional_logic_operators', function ( operators, objectType, fieldId ) {
		if ( String( fieldId ) === cfg.field ) {
			return { is: 'is', isnot: 'isNot' };
		}
		return operators;
	} );

	window.gform.addFilter( 'gform_conditional_logic_values_input', function ( str, objectType, ruleIndex, selectedFieldId, selectedValue ) {
		if ( String( selectedFieldId ) !== cfg.field ) {
			return str;
		}
		var id = esc( objectType ) + '_rule_value_' + esc( ruleIndex );
		var html = '<select id="' + id + '" name="' + id + '" class="gfield_rule_select gfield_rule_value_dropdown gfield_rule_input">';
		cfg.roles.forEach( function ( role ) {
			html += '<option value="' + esc( role.value ) + '"' + ( String( selectedValue ) === String( role.value ) ? ' selected="selected"' : '' ) + '>' + esc( role.label ) + '</option>';
		} );
		return html + '</select>';
	} );
}() );
