<?php
/**
 * Seeds rules and an application password on the disposable test site; prints JSON for run.py.
 * Usage: php seed.php <site dir>
 *
 * @phpcs:ignoreFile
 */
$_SERVER['HTTP_HOST']   = '127.0.0.1:8980';
$_SERVER['REQUEST_URI'] = '/';
require $argv[1] . '/wp-load.php';

use Yaso\Permissions\Plugin;
use Yaso\Permissions\Rules\Validator;

global $wpdb;
$wpdb->query( 'DELETE FROM ' . $wpdb->prefix . 'yaso_rules' );
$forms  = get_option( 'yaso_test_forms' );
$all    = array_fill_keys( array( 'gravityforms_view_entries', 'gravityforms_edit_forms_fields', 'gravityforms_edit_forms_settings', 'gravityforms_edit_forms_notifications', 'gravityforms_edit_forms_confirmations', 'gravityforms_preview_forms', 'gravityforms_delete_forms', 'gravityforms_edit_entries', 'gravityforms_delete_entries', 'gravityforms_export_entries', 'gravityforms_view_entry_notes', 'gravityforms_edit_entry_notes' ), 'deny' );
$form_b = Validator::rules( array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'caps' => $all ) ), 'form' );
$entry  = Validator::rules( array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'effect' => 'can', 'view' => 'match_all', 'logic' => array( array( 'field' => '2', 'operator' => 'is', 'value' => 'boys' ) ) ) ), 'entry', array( '1', '2', '3' ) );
Plugin::rules()->replace( (int) $forms['b'], 'form', $form_b, 1 );
Plugin::rules()->replace( (int) $forms['a'], 'entry', $entry, 1 );

$staff1 = get_user_by( 'login', 'staff1' );
WP_Application_Passwords::delete_all_application_passwords( $staff1->ID );
list( $password ) = WP_Application_Passwords::create_new_application_password( $staff1->ID, array( 'name' => 'e2e' ) );

$ids = array();
foreach ( GFAPI::get_entries( (int) $forms['a'], array(), null, array( 'page_size' => 100 ) ) as $e ) {
	$ids[ $e['1'] ] = (int) $e['id'];
}
foreach ( GFAPI::get_entries( (int) $forms['b'], array(), null, array( 'page_size' => 100 ) ) as $e ) {
	$ids[ $e['1'] ] = (int) $e['id'];
}
echo wp_json_encode( array( 'forms' => $forms, 'entries' => $ids, 'app_password' => $password ) );
