/**
 * Rules editor (assets/js/rules-editor.js) in a simulated browser (jsdom).
 * Run: NODE_PATH=<dir with jsdom> node tests/js/editor.test.js
 * SPDX-License-Identifier: GPL-2.0-or-later
 */
'use strict';
const fs = require( 'fs' );
const path = require( 'path' );
const { JSDOM } = require( 'jsdom' );

const script = fs.readFileSync( path.join( __dirname, '../../assets/js/rules-editor.js' ), 'utf8' );
let failed = 0;
function check( name, ok, detail ) {
	console.log( ( ok ? 'PASS ' : 'FAIL ' ) + name + ( ok ? '' : '  -> ' + detail ) );
	if ( ! ok ) failed++;
}

const evil = '<img src=x onerror="window.__xss=1">';
const config = {
	kinds: [ 'form', 'entry' ],
	rules: { form: [ { name: evil, target_type: 'user', operator: 'is', targets: [ 7 ], caps: { gravityforms_view_entries: 'deny' } } ], entry: [] },
	caps: [ { group: 'entries', label: 'Entries', items: [ { key: 'gravityforms_view_entries', label: 'View entries' }, { key: 'gravityforms_edit_entries', label: evil } ] } ],
	roles: [ { value: 'staff_team', label: 'Staff team' } ],
	users: [ { value: 7, label: evil } ],
	fields: [ { id: '2', label: 'Department' } ],
	properties: [ { id: 'created_by', label: 'Created by' } ],
	operators: [ 'is', 'isnot' ],
};
const html = '<!doctype html><form id="f"><div class="yaso-editor"></div><input type="hidden" name="yaso_rules" class="yaso-rules-field"></form>';
const dom = new JSDOM( html, { runScripts: 'outside-only' } );
const { window } = dom;
window.document.querySelector( '.yaso-editor' ).setAttribute( 'data-config', JSON.stringify( config ) );
window.yasoPermissions = { ajaxUrl: '/x', searchNonce: 'n', i18n: {} };
window.alert = () => {};
window.confirm = () => true;
window.eval( script );
window.document.dispatchEvent( new window.Event( 'DOMContentLoaded' ) );

const doc = window.document;
check( 'renders one rule card', doc.querySelectorAll( '.yaso-card' ).length === 1, doc.querySelectorAll( '.yaso-card' ).length );
check( 'untrusted labels are text, never markup', ! doc.querySelector( '.yaso-editor img' ) && window.__xss === undefined, 'img element created' );

// Add a role rule to entry rules, tick a role, choose condition-based view.
const addRole = [ ...doc.querySelectorAll( '.yaso-section-entry .yaso-add button' ) ][ 0 ];
addRole.click();
doc.querySelector( '.yaso-section-entry .yaso-roles input[type=checkbox]' ).click();
const view = doc.querySelectorAll( '.yaso-section-entry .yaso-entry select' )[ 1 ];
view.value = 'match_all';
view.dispatchEvent( new window.Event( 'change' ) );
const field = doc.querySelector( '.yaso-section-entry .yaso-condition select' );
field.value = '2';
field.dispatchEvent( new window.Event( 'change' ) );
const value = doc.querySelector( '.yaso-section-entry .yaso-condition input[type=text]' );
value.value = 'boys';
value.dispatchEvent( new window.Event( 'input' ) );

// Allow edit entries on the form rule.
const radios = [ ...doc.querySelectorAll( '.yaso-section-form input[type=radio][value=allow]' ) ];
radios[ 1 ].click();

const form = doc.getElementById( 'f' );
form.dispatchEvent( new window.Event( 'submit', { cancelable: true } ) );
const posted = JSON.parse( doc.querySelector( '.yaso-rules-field' ).value || '{}' );
check( 'form rule keeps deny and gets allow', posted.form && posted.form[ 0 ].caps.gravityforms_view_entries === 'deny' && posted.form[ 0 ].caps.gravityforms_edit_entries === 'allow', JSON.stringify( posted.form ) );
check( 'entry rule serialized', posted.entry && posted.entry[ 0 ].targets[ 0 ] === 'staff_team' && posted.entry[ 0 ].view === 'match_all' && posted.entry[ 0 ].logic[ 0 ].field === '2' && posted.entry[ 0 ].logic[ 0 ].value === 'boys', JSON.stringify( posted.entry ) );

// A rule without targets blocks the submit.
addRole.click();
doc.querySelector( '.yaso-rules-field' ).value = '';
const ev = new window.Event( 'submit', { cancelable: true } );
form.dispatchEvent( ev );
check( 'rule without roles blocks saving', ev.defaultPrevented && doc.querySelector( '.yaso-rules-field' ).value === '', 'submitted anyway' );

console.log( failed ? `\n${ failed } failed` : '\nall passed' );
process.exit( failed ? 1 : 0 );
