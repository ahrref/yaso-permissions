<?php
final class AbilitiesTest extends Yaso_Test_Case {

	protected function setUp(): void {
		parent::setUp();
		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'Abilities API not available.' );
		}
		if ( ! get_option( 'gform_mcp_enabled' ) ) {
			$this->markTestSkipped( 'Gravity Forms abilities are not enabled on the test site (see tests/local/install.php).' );
		}
		$this->rules( $this->form_a, 'entry', array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'effect' => 'can', 'view' => 'match_all', 'logic' => array( array( 'field' => '2', 'operator' => 'is', 'value' => 'boys' ) ) ) ) );
		$this->rules( $this->form_b, 'form', array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'caps' => array( 'gravityforms_view_entries' => 'deny', 'gravityforms_edit_forms_fields' => 'deny', 'gravityforms_edit_forms_settings' => 'deny', 'gravityforms_edit_forms_notifications' => 'deny', 'gravityforms_edit_forms_confirmations' => 'deny', 'gravityforms_preview_forms' => 'deny', 'gravityforms_delete_forms' => 'deny', 'gravityforms_edit_entries' => 'deny', 'gravityforms_delete_entries' => 'deny', 'gravityforms_export_entries' => 'deny', 'gravityforms_view_entry_notes' => 'deny', 'gravityforms_edit_entry_notes' => 'deny' ) ) ) );
		$this->as_user( 'staff1' );
	}

	private function run_ability( string $name, array $input ) {
		$ability = wp_get_ability( $name );
		$this->assertNotNull( $ability, "$name registered" );
		return $ability->execute( $input );
	}

	public function test_entries_get_respects_entry_rules(): void {
		$boys  = $this->entry_ids( $this->form_a, array( 'Ali' ) )[0];
		$girls = $this->entry_ids( $this->form_a, array( 'Sara' ) )[0];
		$this->assertNotInstanceOf( WP_Error::class, $this->run_ability( 'gravityforms/entries-get', array( 'entry_id' => $boys ) ) );
		$this->assertInstanceOf( WP_Error::class, $this->run_ability( 'gravityforms/entries-get', array( 'entry_id' => $girls ) ) );
	}

	public function test_bulk_search_refused_on_restricted_form_and_forms_list_filtered(): void {
		$this->assertInstanceOf( WP_Error::class, $this->run_ability( 'gravityforms/entries-search', array( 'form_ids' => array( $this->form_a ) ) ) );
		$this->assertInstanceOf( WP_Error::class, $this->run_ability( 'gravityforms/entries-search', array( 'form_ids' => array( $this->form_b ) ) ) );
		$list = $this->run_ability( 'gravityforms/forms-list', array() );
		$this->assertNotInstanceOf( WP_Error::class, $list );
		$ids = array_map( 'intval', wp_list_pluck( isset( $list['forms'] ) ? $list['forms'] : $list, 'id' ) );
		$this->assertContains( $this->form_a, $ids );
		$this->assertNotContains( $this->form_b, $ids );
	}
}
