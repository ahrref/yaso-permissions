<?php
use Yaso\Permissions\Plugin;
use Yaso\Permissions\Settings;

final class CapabilityFilterTest extends Yaso_Test_Case {

	private function deny_view_on_a(): void {
		$this->rules( $this->form_a, 'form', array( array( 'target_type' => 'role', 'targets' => array( 'staff_team', 'administrator' ), 'caps' => array( 'gravityforms_view_entries' => 'deny', 'gravityforms_edit_forms_notifications' => 'deny' ) ) ) );
	}

	public function test_form_context_decides(): void {
		$this->deny_view_on_a();
		$this->as_user( 'staff1' );
		$this->reset_request( array( 'page' => 'gf_entries', 'id' => (string) $this->form_a ) );
		$this->assertFalse( current_user_can( 'gravityforms_view_entries' ), 'denied on form A' );
		$this->assertTrue( current_user_can( 'gravityforms_edit_entries' ), 'inherit keeps the role capability' );

		$this->reset_request( array( 'page' => 'gf_entries', 'id' => (string) $this->form_b ) );
		$this->assertTrue( current_user_can( 'gravityforms_view_entries' ), 'form B unaffected' );

		$this->reset_request( array( 'page' => 'gf_edit_forms' ) );
		$this->assertTrue( current_user_can( 'gravityforms_view_entries' ), 'menus: allowed on at least one form' );
	}

	public function test_edit_capability_is_split_by_settings_screen(): void {
		$this->deny_view_on_a();
		$this->as_user( 'staff1' );
		$this->reset_request( array( 'page' => 'gf_edit_forms', 'view' => 'settings', 'subview' => 'notification', 'id' => (string) $this->form_a ) );
		$this->assertFalse( current_user_can( 'gravityforms_edit_forms' ) );
		$this->reset_request( array( 'page' => 'gf_edit_forms', 'view' => 'settings', 'subview' => 'confirmation', 'id' => (string) $this->form_a ) );
		$this->assertTrue( current_user_can( 'gravityforms_edit_forms' ) );
	}

	public function test_entry_from_another_form_is_refused(): void {
		$this->as_user( 'staff1' );
		$entry_b = $this->entry_ids( $this->form_b, array( 'Good' ) )[0];
		$this->reset_request( array( 'page' => 'gf_entries', 'view' => 'entry', 'id' => (string) $this->form_a, 'lid' => (string) $entry_b ) );
		$this->assertTrue( Plugin::context()->conflict() );
		$this->assertFalse( current_user_can( 'gravityforms_view_entries' ) );
		// POST entry_id wins over GET lid in Gravity Forms: both are checked.
		$entry_a = $this->entry_ids( $this->form_a, array( 'Ali' ) )[0];
		$this->reset_request( array( 'page' => 'gf_entries', 'view' => 'entry', 'id' => (string) $this->form_a, 'lid' => (string) $entry_a ), array( 'entry_id' => (string) $entry_b ) );
		$this->assertFalse( current_user_can( 'gravityforms_edit_entries' ) );
	}

	public function test_strict_ajax_refuses_requests_without_a_form(): void {
		$this->deny_view_on_a();
		$this->as_user( 'staff1' );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->reset_request( array(), array( 'action' => 'gf_some_action' ) );
		$this->assertFalse( current_user_can( 'gravityforms_view_entries' ) );
		Settings::update( array( 'strict_ajax' => false ) );
		$this->reset_request( array(), array( 'action' => 'gf_some_action' ) );
		$this->assertTrue( current_user_can( 'gravityforms_view_entries' ) );
	}

	public function test_administrators_exempt_unless_switched_on_and_managers_always_exempt(): void {
		$this->deny_view_on_a();
		$this->reset_request( array( 'page' => 'gf_entries', 'id' => (string) $this->form_a ) );
		$this->as_user( 'admin2' );
		$this->assertTrue( current_user_can( 'gravityforms_view_entries' ) || current_user_can( 'gform_full_access' ), 'admins exempt by default' );

		Settings::update( array( 'apply_to_admins' => true ) );
		get_role( 'administrator' )->remove_cap( Plugin::MANAGE_CAP );
		try {
			$this->as_user( 'admin2' );
			$this->reset_request( array( 'page' => 'gf_entries', 'id' => (string) $this->form_a ) );
			$this->assertFalse( current_user_can( 'gform_full_access' ), 'full access shortcut removed' );
			$this->assertFalse( current_user_can( 'gravityforms_view_entries' ), 'admin denied on A' );
			$this->reset_request( array( 'page' => 'gf_entries', 'id' => (string) $this->form_b ) );
			$this->assertTrue( current_user_can( 'gravityforms_view_entries' ), 'full access still counts as base on B' );

			$admin = get_user_by( 'login', 'admin' );
			$admin->add_cap( Plugin::MANAGE_CAP );
			wp_set_current_user( 0 );
			wp_set_current_user( $admin->ID );
			$this->reset_request( array( 'page' => 'gf_entries', 'id' => (string) $this->form_a ) );
			$this->assertTrue( current_user_can( 'gravityforms_view_entries' ) || current_user_can( 'gform_full_access' ), 'manager exempt' );
			$admin->remove_cap( Plugin::MANAGE_CAP );
		} finally {
			get_role( 'administrator' )->add_cap( Plugin::MANAGE_CAP );
		}
	}

	public function test_entry_id_argument_from_add_ons(): void {
		$this->rules( $this->form_a, 'entry', array( array( 'target_type' => 'user', 'targets' => array( $this->user( 'staff1' ) ), 'effect' => 'can', 'view' => 'match_all', 'logic' => array( array( 'field' => '2', 'operator' => 'is', 'value' => 'boys' ) ) ) ) );
		$this->as_user( 'staff1' );
		$this->reset_request();
		$boys  = $this->entry_ids( $this->form_a, array( 'Ali' ) )[0];
		$girls = $this->entry_ids( $this->form_a, array( 'Sara' ) )[0];
		$this->assertTrue( current_user_can( 'gravityforms_edit_entries', $boys ) );
		$this->assertFalse( current_user_can( 'gravityforms_edit_entries', $girls ) );
	}
}
