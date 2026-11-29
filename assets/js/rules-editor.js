/**
 * Yaso permissions — rules editor.
 *
 * Builds the interface with DOM methods only (textContent, never innerHTML from data) and
 * writes the rules to one hidden JSON field on submit. The server validates everything again.
 *
 * @package Yaso_Permissions
 */
( function () {
	'use strict';

	var cfgGlobal = window.yasoPermissions || { i18n: {} };
	var T = cfgGlobal.i18n || {};

	function t( key ) {
		return Object.prototype.hasOwnProperty.call( T, key ) ? T[ key ] : key;
	}

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( name ) {
			var value = attrs[ name ];
			if ( 'text' === name ) {
				node.textContent = value;
			} else if ( 'className' === name ) {
				node.className = value;
			} else if ( 0 === name.indexOf( 'on' ) && 'function' === typeof value ) {
				node.addEventListener( name.slice( 2 ), value );
			} else if ( true === value ) {
				node.setAttribute( name, name );
			} else if ( false !== value && null !== value && undefined !== value ) {
				node.setAttribute( name, String( value ) );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( null === child || undefined === child ) {
				return;
			}
			node.appendChild( 'string' === typeof child ? document.createTextNode( child ) : child );
		} );
		return node;
	}

	var uid = 0;
	function nextId( prefix ) {
		uid += 1;
		return 'yaso-' + prefix + '-' + uid;
	}

	function Editor( root ) {
		var config;
		try {
			config = JSON.parse( root.getAttribute( 'data-config' ) || '{}' );
		} catch ( e ) {
			config = {};
		}
		this.root = root;
		this.kinds = config.kinds || [ 'form' ];
		this.rules = config.rules || {};
		this.caps = config.caps || [];
		this.roles = config.roles || [];
		this.fields = config.fields || [];
		this.properties = config.properties || [];
		this.operators = config.operators || [];
		this.userLabels = {};
		var self = this;
		( config.users || [] ).forEach( function ( u ) {
			self.userLabels[ String( u.value ) ] = u.label;
		} );
		this.kinds.forEach( function ( kind ) {
			if ( ! Array.isArray( self.rules[ kind ] ) ) {
				self.rules[ kind ] = [];
			}
		} );
		this.form = root.closest( 'form' );
		this.field = this.form ? this.form.querySelector( '.yaso-rules-field' ) : null;
		this.render();
		if ( this.form ) {
			this.form.addEventListener( 'submit', function ( event ) {
				var problem = self.problem();
				if ( problem ) {
					event.preventDefault();
					window.alert( problem );
					return;
				}
				self.field.value = JSON.stringify( self.rules );
			} );
		}
	}

	Editor.prototype.problem = function () {
		var self = this;
		var message = '';
		this.kinds.forEach( function ( kind ) {
			self.rules[ kind ].forEach( function ( rule ) {
				if ( ! rule.targets || ! rule.targets.length ) {
					message = t( 'needTargets' );
				}
				if ( 'entry' === kind && 'all' !== rule.view ) {
					var ok = ( rule.logic || [] ).some( function ( c ) {
						return c.field;
					} );
					if ( ! ok ) {
						message = message || t( 'needLogic' );
					}
				}
			} );
		} );
		return message;
	};

	Editor.prototype.render = function () {
		var self = this;
		while ( this.root.firstChild ) {
			this.root.removeChild( this.root.firstChild );
		}
		this.kinds.forEach( function ( kind ) {
			self.root.appendChild( self.section( kind ) );
		} );
	};

	Editor.prototype.section = function ( kind ) {
		var self = this;
		var list = this.rules[ kind ];
		var box = el( 'section', { className: 'yaso-section yaso-section-' + kind }, [
			el( 'h3', { text: t( 'form' === kind ? 'formRules' : 'entryRules' ) } ),
			el( 'p', { className: 'description', text: t( 'form' === kind ? 'formRulesHelp' : 'entryRulesHelp' ) } ),
		] );
		if ( ! list.length ) {
			box.appendChild( el( 'p', { className: 'yaso-empty', text: t( 'noRules' ) } ) );
		}
		list.forEach( function ( rule, index ) {
			box.appendChild( self.card( kind, rule, index ) );
		} );
		box.appendChild(
			el( 'p', { className: 'yaso-add' }, [
				el( 'button', { type: 'button', className: 'button', text: t( 'addRoleRule' ), onclick: function () {
					self.add( kind, 'role' );
				} } ),
				' ',
				el( 'button', { type: 'button', className: 'button', text: t( 'addUserRule' ), onclick: function () {
					self.add( kind, 'user' );
				} } ),
			] )
		);
		return box;
	};

	Editor.prototype.add = function ( kind, type ) {
		var rule = { name: '', target_type: type, operator: 'is', targets: [] };
		if ( 'form' === kind ) {
			rule.caps = {};
		} else {
			rule.effect = 'can';
			rule.view = 'all';
			rule.logic = [];
		}
		this.rules[ kind ].push( rule );
		this.render();
	};

	Editor.prototype.card = function ( kind, rule, index ) {
		var self = this;
		var list = this.rules[ kind ];
		var nameId = nextId( 'name' );
		var opId = nextId( 'op' );
		var head = el( 'div', { className: 'yaso-card-head' }, [
			el( 'strong', { text: t( 'rule' ) + ' ' + ( index + 1 ) + ' · ' + t( 'role' === rule.target_type ? 'roles' : 'users' ) } ),
			el( 'span', { className: 'yaso-card-tools' }, [
				el( 'button', { type: 'button', className: 'button-link', disabled: 0 === index, 'aria-label': t( 'moveUp' ), text: '↑', onclick: function () {
					list.splice( index - 1, 0, list.splice( index, 1 )[ 0 ] );
					self.render();
				} } ),
				el( 'button', { type: 'button', className: 'button-link', disabled: index === list.length - 1, 'aria-label': t( 'moveDown' ), text: '↓', onclick: function () {
					list.splice( index + 1, 0, list.splice( index, 1 )[ 0 ] );
					self.render();
				} } ),
				el( 'button', { type: 'button', className: 'button-link yaso-danger', text: t( 'removeRule' ), onclick: function () {
					if ( window.confirm( t( 'confirmRemove' ) ) ) {
						list.splice( index, 1 );
						self.render();
					}
				} } ),
			] ),
		] );

		var name = el( 'input', { id: nameId, type: 'text', className: 'regular-text', maxlength: 100, value: rule.name || '', oninput: function ( e ) {
			rule.name = e.target.value;
		} } );

		var operator = el( 'select', { id: opId, onchange: function ( e ) {
			rule.operator = e.target.value;
		} }, [
			el( 'option', { value: 'is', selected: 'is_not' !== rule.operator, text: t( 'is' ) } ),
			el( 'option', { value: 'is_not', selected: 'is_not' === rule.operator, text: t( 'isNot' ) } ),
		] );

		var card = el( 'div', { className: 'yaso-card' }, [
			head,
			el( 'p', {}, [ el( 'label', { for: nameId, text: t( 'ruleName' ) } ), el( 'br' ), name ] ),
			el( 'p', {}, [ el( 'label', { for: opId, text: t( 'appliesTo' ) + ' ' } ), operator ] ),
			'role' === rule.target_type ? this.rolePicker( rule ) : this.userPicker( rule ),
		] );
		card.appendChild( 'form' === kind ? this.capsTable( rule ) : this.entryPanel( rule ) );
		return card;
	};

	Editor.prototype.rolePicker = function ( rule ) {
		var wrap = el( 'fieldset', { className: 'yaso-roles' }, [ el( 'legend', { text: t( 'roles' ) } ) ] );
		rule.targets = rule.targets || [];
		this.roles.forEach( function ( role ) {
			var box = el( 'input', { type: 'checkbox', value: role.value, checked: rule.targets.indexOf( role.value ) !== -1, onchange: function ( e ) {
				var at = rule.targets.indexOf( role.value );
				if ( e.target.checked && -1 === at ) {
					rule.targets.push( role.value );
				} else if ( ! e.target.checked && -1 !== at ) {
					rule.targets.splice( at, 1 );
				}
			} } );
			wrap.appendChild( el( 'label', { className: 'yaso-chip-check' }, [ box, ' ' + role.label ] ) );
		} );
		return wrap;
	};

	Editor.prototype.userPicker = function ( rule ) {
		var self = this;
		rule.targets = ( rule.targets || [] ).map( Number );
		var chips = el( 'div', { className: 'yaso-chips' } );
		var results = el( 'ul', { className: 'yaso-results', role: 'listbox' } );
		var status = el( 'span', { className: 'yaso-status', 'aria-live': 'polite' } );
		var searchId = nextId( 'search' );
		var timer = null;

		function drawChips() {
			while ( chips.firstChild ) {
				chips.removeChild( chips.firstChild );
			}
			rule.targets.forEach( function ( id, at ) {
				chips.appendChild( el( 'span', { className: 'yaso-chip' }, [
					self.userLabels[ String( id ) ] || ( '#' + id ),
					el( 'button', { type: 'button', className: 'button-link', 'aria-label': t( 'remove' ), text: '×', onclick: function () {
						rule.targets.splice( at, 1 );
						drawChips();
					} } ),
				] ) );
			} );
		}

		function search( term ) {
			while ( results.firstChild ) {
				results.removeChild( results.firstChild );
			}
			status.textContent = '';
			if ( term.length < 2 ) {
				return;
			}
			var url = cfgGlobal.ajaxUrl + '?action=yaso_permissions_user_search&nonce=' + encodeURIComponent( cfgGlobal.searchNonce ) + '&q=' + encodeURIComponent( term );
			window.fetch( url, { credentials: 'same-origin' } ).then( function ( r ) {
				return r.json();
			} ).then( function ( body ) {
				if ( ! body || ! body.success ) {
					status.textContent = t( 'searchFailed' );
					return;
				}
				if ( ! body.data.length ) {
					status.textContent = t( 'noMatches' );
				}
				body.data.forEach( function ( u ) {
					results.appendChild( el( 'li', {}, [ el( 'button', { type: 'button', className: 'button-link', text: u.label, onclick: function () {
						self.userLabels[ String( u.value ) ] = u.label;
						if ( rule.targets.indexOf( Number( u.value ) ) === -1 ) {
							rule.targets.push( Number( u.value ) );
						}
						drawChips();
						while ( results.firstChild ) {
							results.removeChild( results.firstChild );
						}
					} } ) ] ) );
				} );
			} ).catch( function () {
				status.textContent = t( 'searchFailed' );
			} );
		}

		drawChips();
		return el( 'fieldset', { className: 'yaso-users' }, [
			el( 'legend', { text: t( 'users' ) } ),
			chips,
			el( 'label', { for: searchId, className: 'screen-reader-text', text: t( 'searchUsers' ) } ),
			el( 'input', { id: searchId, type: 'search', className: 'regular-text', placeholder: t( 'searchUsers' ), autocomplete: 'off', oninput: function ( e ) {
				var term = e.target.value.trim();
				window.clearTimeout( timer );
				timer = window.setTimeout( function () {
					search( term );
				}, 300 );
			}, onkeydown: function ( e ) {
				if ( 'Enter' === e.key ) {
					e.preventDefault();
				}
			} } ),
			status,
			results,
		] );
	};

	Editor.prototype.capsTable = function ( rule ) {
		var self = this;
		rule.caps = rule.caps && 'object' === typeof rule.caps && ! Array.isArray( rule.caps ) ? rule.caps : {};
		var wrap = el( 'div', { className: 'yaso-caps' } );
		var setAll = el( 'p', { className: 'yaso-setall' }, [ t( 'setAll' ) + ' ' ] );
		[ 'deny', 'inherit', 'allow' ].forEach( function ( state ) {
			setAll.appendChild( el( 'button', { type: 'button', className: 'button button-small yaso-state-' + state, text: t( state ), onclick: function () {
				self.caps.forEach( function ( group ) {
					group.items.forEach( function ( item ) {
						if ( 'inherit' === state ) {
							delete rule.caps[ item.key ];
						} else {
							rule.caps[ item.key ] = state;
						}
					} );
				} );
				self.render();
			} } ) );
			setAll.appendChild( document.createTextNode( ' ' ) );
		} );
		wrap.appendChild( setAll );
		this.caps.forEach( function ( group ) {
			var table = el( 'table', { className: 'widefat yaso-cap-table' }, [
				el( 'thead', {}, [ el( 'tr', {}, [ el( 'th', { scope: 'col', text: group.label } ), el( 'th', { scope: 'col', text: t( 'deny' ) } ), el( 'th', { scope: 'col', text: t( 'inherit' ) } ), el( 'th', { scope: 'col', text: t( 'allow' ) } ) ] ) ] ),
			] );
			var body = el( 'tbody' );
			group.items.forEach( function ( item ) {
				var current = rule.caps[ item.key ] || 'inherit';
				var name = nextId( 'cap' );
				var row = el( 'tr', {}, [ el( 'th', { scope: 'row', text: item.label } ) ] );
				[ 'deny', 'inherit', 'allow' ].forEach( function ( state ) {
					row.appendChild( el( 'td', { className: 'yaso-state-' + state }, [ el( 'label', {}, [
						el( 'input', { type: 'radio', name: name, value: state, checked: current === state, onchange: function () {
							if ( 'inherit' === state ) {
								delete rule.caps[ item.key ];
							} else {
								rule.caps[ item.key ] = state;
							}
						} } ),
						el( 'span', { className: 'screen-reader-text', text: item.label + ': ' + t( state ) } ),
					] ) ] ) );
				} );
				body.appendChild( row );
			} );
			table.appendChild( body );
			wrap.appendChild( table );
		} );
		return wrap;
	};

	Editor.prototype.entryPanel = function ( rule ) {
		var self = this;
		rule.logic = Array.isArray( rule.logic ) ? rule.logic : [];
		var effectId = nextId( 'effect' );
		var viewId = nextId( 'view' );
		var logicBox = el( 'div', { className: 'yaso-logic' } );

		function drawLogic() {
			while ( logicBox.firstChild ) {
				logicBox.removeChild( logicBox.firstChild );
			}
			if ( 'all' === rule.view ) {
				return;
			}
			rule.logic.forEach( function ( condition, at ) {
				logicBox.appendChild( self.conditionRow( rule, condition, at, drawLogic ) );
			} );
			logicBox.appendChild( el( 'p', {}, [
				el( 'button', { type: 'button', className: 'button button-small', text: t( 'addCondition' ), onclick: function () {
					rule.logic.push( { field: '', operator: 'is', value: '' } );
					drawLogic();
				} } ),
			] ) );
			logicBox.appendChild( el( 'p', { className: 'description', text: t( 'currentUser' ) } ) );
		}

		var panel = el( 'div', { className: 'yaso-entry' }, [
			el( 'p', {}, [
				el( 'label', { for: effectId, text: t( 'effect' ) + ' ' } ),
				el( 'select', { id: effectId, onchange: function ( e ) {
					rule.effect = e.target.value;
				} }, [
					el( 'option', { value: 'can', selected: 'cannot' !== rule.effect, text: t( 'can' ) } ),
					el( 'option', { value: 'cannot', selected: 'cannot' === rule.effect, text: t( 'cannot' ) } ),
				] ),
				' ',
				el( 'label', { for: viewId, className: 'screen-reader-text', text: t( 'viewAll' ) } ),
				el( 'select', { id: viewId, onchange: function ( e ) {
					rule.view = e.target.value;
					if ( 'all' !== rule.view && ! rule.logic.length ) {
						rule.logic.push( { field: '', operator: 'is', value: '' } );
					}
					drawLogic();
				} }, [
					el( 'option', { value: 'all', selected: 'all' === rule.view, text: t( 'viewAll' ) } ),
					el( 'option', { value: 'match_all', selected: 'match_all' === rule.view, text: t( 'viewMatchAll' ) } ),
					el( 'option', { value: 'match_any', selected: 'match_any' === rule.view, text: t( 'viewMatchAny' ) } ),
				] ),
			] ),
			logicBox,
		] );
		drawLogic();
		return panel;
	};

	Editor.prototype.conditionRow = function ( rule, condition, at, redraw ) {
		var fieldSelect = el( 'select', { 'aria-label': t( 'field' ), onchange: function ( e ) {
			condition.field = e.target.value;
		} }, [ el( 'option', { value: '', text: '—' } ) ] );
		var fieldGroup = el( 'optgroup', { label: t( 'field' ) } );
		this.fields.forEach( function ( f ) {
			fieldGroup.appendChild( el( 'option', { value: f.id, selected: String( condition.field ) === String( f.id ), text: f.label } ) );
		} );
		var propGroup = el( 'optgroup', { label: t( 'entryProps' ) } );
		this.properties.forEach( function ( p ) {
			propGroup.appendChild( el( 'option', { value: p.id, selected: condition.field === p.id, text: p.label } ) );
		} );
		fieldSelect.appendChild( fieldGroup );
		fieldSelect.appendChild( propGroup );

		var opSelect = el( 'select', { 'aria-label': t( 'op_is' ), onchange: function ( e ) {
			condition.operator = e.target.value;
		} } );
		this.operators.forEach( function ( op ) {
			opSelect.appendChild( el( 'option', { value: op, selected: condition.operator === op, text: t( 'op_' + op ) } ) );
		} );

		return el( 'div', { className: 'yaso-condition' }, [
			fieldSelect,
			' ',
			opSelect,
			' ',
			el( 'input', { type: 'text', 'aria-label': t( 'value' ), maxlength: 255, value: condition.value || '', oninput: function ( e ) {
				condition.value = e.target.value;
			} } ),
			' ',
			el( 'button', { type: 'button', className: 'button-link yaso-danger', text: t( 'remove' ), onclick: function () {
				rule.logic.splice( at, 1 );
				redraw();
			} } ),
		] );
	};

	function confirmButtons() {
		document.querySelectorAll( '[data-yaso-confirm]' ).forEach( function ( button ) {
			button.addEventListener( 'click', function ( event ) {
				if ( ! window.confirm( button.getAttribute( 'data-yaso-confirm' ) ) ) {
					event.preventDefault();
				}
			} );
		} );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		document.querySelectorAll( '.yaso-editor' ).forEach( function ( root ) {
			new Editor( root ); // eslint-disable-line no-new
		} );
		confirmButtons();
	} );
}() );
