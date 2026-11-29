<?php
use Yaso\Permissions\Admin\Form_Tab;
use Yaso\Permissions\Enforcement\Admin_Guard;
use Yaso\Permissions\Enforcement\Entry_Guard;
use Yaso\Permissions\Plugin;

final class GuardTest extends Yaso_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		$this->catch_die();
		$this->rules( $this->form_a, 'entry', array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'effect' => 'can', 'view' => 'match_all', 'logic' => array( array( 'field' => '2', 'operator' => 'is', 'value' => 'boys' ) ) ) ) );
		$this->rules( $this->form_b, 'form', array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'caps' => array( 'gravityforms_delete_forms' => 'deny', 'gravityforms_view_entries' => 'deny', 'gravityforms_edit_forms_fields' => 'deny', 'gravityforms_edit_forms_settings' => 'deny', 'gravityforms_edit_forms_notifications' => 'deny', 'gravityforms_edit_forms_confirmations' => 'deny', 'gravityforms_preview_forms' => 'deny', 'gravityforms_edit_entries' => 'deny', 'gravityforms_delete_entries' => 'deny', 'gravityforms_export_entries' => 'deny', 'gravityforms_view_entry_notes' => 'deny', 'gravityforms_edit_entry_notes' => 'deny' ) ) ) );
		$this->as_user( 'staff1' );
	}

	private function expect_refusal( callable $fn, string $message ): void {
		try {
			$fn();
			$this->fail( $message );
		} catch ( Yaso_Died $e ) {
			$this->assertTrue( true );
		}
	}

	public function test_hidden_entry_detail_and_bulk_ids_are_refused(): void {
		$girls = $this->entry_ids( $this->form_a, array( 'Sara' ) )[0];
		$boys  = $this->entry_ids( $this->form_a, array( 'Ali' ) )[0];

		$this->reset_request( array( 'page' => 'gf_entries', 'view' => 'entry', 'id' => (string) $this->form_a, 'lid' => (string) $boys ) );
		Entry_Guard::guard_admin(); // allowed: no exception.

		$this->reset_request( array( 'page' => 'gf_entries', 'view' => 'entry', 'id' => (string) $this->form_a, 'lid' => (string) $girls ) );
		$this->expect_refusal( array( Entry_Guard::class, 'guard_admin' ), 'hidden entry detail' );

		$this->reset_request( array( 'page' => 'gf_entries', 'id' => (string) $this->form_a ), array( 'action' => 'delete', 'entry' => array( (string) $boys, (string) $girls ) ) );
		$this->expect_refusal( array( Entry_Guard::class, 'guard_admin' ), 'bulk with a hidden entry' );

		$entry_b = $this->entry_ids( $this->form_b, array( 'Good' ) )[0];
		$this->reset_request( array( 'page' => 'gf_entries', 'id' => (string) $this->form_a ), array( 'single_action' => 'delete', 'single_action_argument' => (string) $entry_b ) );
		$this->expect_refusal( array( Entry_Guard::class, 'guard_admin' ), 'entry of another form' );

		$this->reset_request( array( 'page' => 'gf_entries', 'id' => (string) $this->form_a ), array( 'button_delete_permanently' => '1' ) );
		$this->expect_refusal( array( Entry_Guard::class, 'guard_admin' ), 'empty trash while restricted' );
	}

	public function test_print_with_hidden_or_foreign_entries_is_refused(): void {
		$girls = $this->entry_ids( $this->form_a, array( 'Sara' ) )[0];
		$boys  = $this->entry_ids( $this->form_a, array( 'Ali' ) )[0];
		$this->reset_request( array( 'gf_page' => 'print-entry', 'fid' => (string) $this->form_a, 'lid' => $boys . ',' . $girls ) );
		$this->expect_refusal( array( Entry_Guard::class, 'guard_print' ), 'print hidden entry' );
		$this->reset_request( array( 'gf_page' => 'print-entry', 'fid' => (string) $this->form_b, 'lid' => (string) $this->entry_ids( $this->form_b, array( 'Good' ) )[0] ) );
		$this->expect_refusal( array( Entry_Guard::class, 'guard_print' ), 'print on a denied form' );
		$this->reset_request( array( 'gf_page' => 'print-entry', 'fid' => (string) $this->form_a, 'lid' => (string) $boys ) );
		Entry_Guard::guard_print();
		$this->assertTrue( true );
	}

	public function test_form_list_actions_and_lists(): void {
		$this->reset_request( array( 'page' => 'gf_edit_forms' ), array( 'single_action' => 'trash', 'single_action_argument' => (string) $this->form_b ) );
		$this->expect_refusal( array( Admin_Guard::class, 'guard_requests' ), 'trash denied form' );
		$this->reset_request( array( 'page' => 'gf_edit_forms' ), array( 'action' => 'delete_entries', 'form' => array( (string) $this->form_a ) ) );
		$this->expect_refusal( array( Admin_Guard::class, 'guard_requests' ), 'emptying a form limited by entry rules' );

		$visible = Admin_Guard::visible_forms();
		$this->assertContains( $this->form_a, $visible );
		$this->assertNotContains( $this->form_b, $visible );
		$forms = apply_filters( 'gform_form_list_forms', GFFormsModel::get_forms(), '', null, 'title', 'ASC', false );
		$ids   = array_map( 'intval', wp_list_pluck( $forms, 'id' ) );
		$this->assertContains( $this->form_a, $ids );
		$this->assertNotContains( $this->form_b, $ids );
	}

	public function test_background_bulk_select_all_is_reduced_to_visible_entries(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$this->reset_request( array(), array( 'action' => 'gf_start_bulk_action', 'action_type' => 'entries', 'form_id' => (string) $this->form_a, 'select_all' => 'true', 'search_criteria' => wp_json_encode( array( 'status' => 'active' ) ) ) );
		Entry_Guard::guard_admin();
		$this->assertSame( 'false', $_POST['select_all'] );
		$ids = json_decode( $_POST['entry_ids'], true );
		sort( $ids );
		$this->assertSame( $this->entry_ids( $this->form_a, array( 'Ali', 'Omar', 'Khalid' ) ), $ids );
	}

	public function test_unprefixed_gravity_forms_ajax_actions_are_covered(): void {
		add_filter( 'wp_doing_ajax', '__return_true' );
		$girls = $this->entry_ids( $this->form_a, array( 'Sara' ) )[0];
		$this->reset_request( array(), array( 'action' => 'delete-gf_entry', 'entry' => (string) $girls, 'status' => 'trash' ) );
		$this->expect_refusal( array( Entry_Guard::class, 'guard_admin' ), 'trash a hidden entry through delete-gf_entry' );
		$this->reset_request( array(), array( 'action' => 'admin_save_form', 'form_id' => (string) $this->form_b ) );
		$this->assertFalse( current_user_can( 'gravityforms_edit_forms' ), 'saving a form whose editing is denied' );
		$this->reset_request( array(), array( 'action' => 'admin_save_form', 'form_id' => (string) $this->form_a ) );
		$this->assertTrue( current_user_can( 'gravityforms_edit_forms' ) );
	}

	public function test_saving_rules_needs_the_capability_and_a_nonce(): void {
		$this->reset_request( array(), array( 'form_id' => (string) $this->form_a, '_wpnonce' => wp_create_nonce( 'yaso_permissions_form_' . $this->form_a ), 'yaso_rules' => '{"form":[],"entry":[]}' ) );
		$this->expect_refusal( array( Form_Tab::class, 'handle' ), 'staff cannot save rules' );

		wp_set_current_user( $this->user( 'admin' ) );
		$this->reset_request( array(), array( 'form_id' => (string) $this->form_a, '_wpnonce' => 'bad', 'yaso_rules' => '{"form":[],"entry":[]}' ) );
		$this->expect_refusal( array( Form_Tab::class, 'handle' ), 'bad nonce' );
		$this->assertNotEmpty( Plugin::rules()->get( $this->form_a, 'entry' ), 'nothing changed' );
	}
}
