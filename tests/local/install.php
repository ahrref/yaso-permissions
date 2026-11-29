<?php
/**
 * Installs the disposable test site: WordPress, users and roles, Gravity Forms with sample forms
 * and entries, Yaso permissions. Run by setup.sh only.
 *
 * Usage: php install.php <site dir> <url> <with gravity forms: 1|"">
 *
 * @phpcs:ignoreFile
 */

list( , $site, $url, $with_gf ) = $argv + array( '', '', '', '' );
define( 'WP_INSTALLING', true );
$_SERVER['HTTP_HOST']   = parse_url( $url, PHP_URL_HOST ) . ':' . parse_url( $url, PHP_URL_PORT );
$_SERVER['REQUEST_URI'] = '/';
require $site . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

wp_install( 'Yaso Test', 'admin', 'admin@example.test', false, '', 'Adm1n-Local-Only-xyz' );
update_option( 'siteurl', $url );
update_option( 'home', $url );
update_option( 'permalink_structure', '/%postname%/' );
update_option( 'acme_api_key', 'PLANTEDoptKEY112233445566' );

$gf_caps = array( 'gravityforms_edit_forms', 'gravityforms_delete_forms', 'gravityforms_create_form', 'gravityforms_view_entries', 'gravityforms_edit_entries', 'gravityforms_delete_entries', 'gravityforms_export_entries', 'gravityforms_view_entry_notes', 'gravityforms_edit_entry_notes', 'gravityforms_preview_forms' );
add_role( 'staff_team', 'Staff team', array_fill_keys( array_merge( array( 'read' ), $gf_caps ), true ) );
add_role( 'volunteer', 'Volunteer', array( 'read' => true, 'gravityforms_view_entries' => true ) );

$users = array(
	'admin2'    => 'administrator',
	'staff1'    => 'staff_team',
	'staff2'    => 'staff_team',
	'volunteer' => 'volunteer',
	'editor1'   => 'editor',
);
foreach ( $users as $login => $role ) {
	wp_insert_user( array( 'user_login' => $login, 'user_pass' => ucfirst( $login ) . '-Local-Only-xyz', 'user_email' => $login . '@example.test', 'role' => $role, 'display_name' => ucfirst( $login ) ) );
}

if ( $with_gf ) {
	$result = activate_plugin( 'gravityforms/gravityforms.php' );
	if ( is_wp_error( $result ) ) {
		fwrite( STDERR, 'Gravity Forms: ' . $result->get_error_message() . "\n" );
		exit( 1 );
	}
	require_once WP_PLUGIN_DIR . '/gravityforms/gravityforms.php';
	do_action( 'gform_loaded' );
	if ( function_exists( 'gf_upgrade' ) ) {
		gf_upgrade()->upgrade( '', true );
	}
	update_option( 'gform_pending_installation', false );
	update_option( 'rg_gforms_disable_css', 1 );
	update_option( 'gform_enable_background_updates', false );

	$staff1 = get_user_by( 'login', 'staff1' )->ID;
	$staff2 = get_user_by( 'login', 'staff2' )->ID;
	$form_a = GFAPI::add_form(
		array(
			'title'  => 'Registrations',
			'fields' => array(
				array( 'id' => 1, 'type' => 'text', 'label' => 'Name' ),
				array( 'id' => 2, 'type' => 'select', 'label' => 'Department', 'choices' => array( array( 'text' => 'boys', 'value' => 'boys' ), array( 'text' => 'girls', 'value' => 'girls' ) ) ),
				array( 'id' => 3, 'type' => 'email', 'label' => 'Email' ),
			),
		)
	);
	$form_b = GFAPI::add_form( array( 'title' => 'Feedback', 'fields' => array( array( 'id' => 1, 'type' => 'text', 'label' => 'Comment' ) ) ) );
	$rows = array(
		array( 'Ali', 'boys', $staff1 ),
		array( 'Omar', 'boys', $staff2 ),
		array( 'Sara', 'girls', $staff1 ),
		array( 'Mona', 'girls', $staff2 ),
		array( 'Khalid', 'boys', 0 ),
		array( 'Huda', 'girls', 0 ),
	);
	foreach ( $rows as $i => $row ) {
		GFAPI::add_entry( array( 'form_id' => $form_a, '1' => $row[0], '2' => $row[1], '3' => strtolower( $row[0] ) . '@example.test', 'created_by' => $row[2] ) );
	}
	foreach ( array( 'Good', 'Bad', 'Okay' ) as $comment ) {
		GFAPI::add_entry( array( 'form_id' => $form_b, '1' => $comment ) );
	}
	// Gravity Forms abilities (MCP tools) used by the tests.
	update_option( 'gform_mcp_enabled', 1 );
	update_option( 'gform_mcp_enabled_tools', array( 'gravityforms/entries-get', 'gravityforms/entries-search', 'gravityforms/forms-list' ) );
	update_option( 'gravityformsaddon_gravityformswebapi_settings', array( 'enabled' => '1' ) );
	update_option( 'yaso_test_forms', array( 'a' => $form_a, 'b' => $form_b ) );
}

if ( ! $with_gf ) {
	// "Requires Plugins: gravityforms" blocks normal activation without Gravity Forms; for the
	// Gravity-Forms-free test run, enable the plugin directly and run its activation routine.
	update_option( 'active_plugins', array( 'yaso-permissions/yaso-permissions.php' ) );
	require_once WP_PLUGIN_DIR . '/yaso-permissions/yaso-permissions.php';
	Yaso\Permissions\Installer::activate();
	echo "installed (without Gravity Forms)\n";
	exit( 0 );
}
$result = activate_plugin( 'yaso-permissions/yaso-permissions.php' );
if ( is_wp_error( $result ) ) {
	fwrite( STDERR, 'Yaso: ' . $result->get_error_message() . "\n" );
	exit( 1 );
}
echo "installed\n";
