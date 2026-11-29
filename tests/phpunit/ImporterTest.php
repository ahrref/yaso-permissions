<?php
use Yaso\Permissions\Migration\Importer;
use Yaso\Permissions\Plugin;

final class ImporterTest extends Yaso_Test_Case {

	protected function tearDown(): void {
		delete_option( Importer::FORM_PREFIX . $this->form_a );
		delete_option( Importer::ENTRY_PREFIX . $this->form_a );
		delete_option( Importer::FORM_PREFIX . '987654' );
		parent::tearDown();
	}

	private function plant(): void {
		$staff1 = $this->user( 'staff1' );
		update_option(
			Importer::FORM_PREFIX . $this->form_a,
			wp_json_encode(
				array(
					array( 'id' => 'x1', 'name' => 'Rule 1', 'operator' => 'is', 'targetType' => 'user', 'targets' => array( $staff1, 999999 ), 'capabilities' => array( 'gravityforms_view_entries' => false, 'gravityforms_turnstile_unknown' => false ) ),
					array( 'id' => 'x2', 'name' => 'Rule 2', 'operator' => 'is', 'targetType' => 'role', 'targets' => array( 'staff_team' ), 'capabilities' => array( 'gravityforms_view_entries' => true, 'gravityforms_edit_entries' => true ) ),
					array( 'id' => 'x3', 'name' => 'Gone', 'operator' => 'is', 'targetType' => 'role', 'targets' => array( 'deleted_role' ), 'capabilities' => array( 'gravityforms_view_entries' => true ) ),
				)
			)
		);
		update_option( Importer::ENTRY_PREFIX . $this->form_a, wp_json_encode( array( array( 'id' => 'e1', 'name' => '', 'targetType' => 'role', 'operator' => 'cannot', 'targets' => array( 'volunteer' ), 'view' => 'logic_all', 'logic' => array( array( 'id' => 'l1', 'fieldId' => '2', 'operator' => 'is', 'value' => 'girls' ) ) ) ) ) );
		update_option( Importer::FORM_PREFIX . '987654', wp_json_encode( array( array( 'targetType' => 'role', 'targets' => array( 'staff_team' ), 'capabilities' => array() ) ) ) );
	}

	public function test_preview_converts_and_reports_without_writing(): void {
		$this->plant();
		$report = ( new Importer() )->preview();
		$item   = $report['forms'][ $this->form_a ];
		$this->assertCount( 2, $item['form'] );
		$this->assertSame( array( $this->user( 'staff1' ) ), $item['form'][0]['targets'], 'deleted user dropped' );
		$this->assertSame( array( 'gravityforms_view_entries' => 'deny' ), $item['form'][0]['caps'] );
		$this->assertContains( 'gravityforms_turnstile_unknown', $item['dropped'] );
		$this->assertCount( 1, $item['skipped'], 'rule with only a deleted role skipped' );
		$this->assertSame( 'cannot', $item['entry'][0]['effect'] );
		$this->assertSame( 'match_all', $item['entry'][0]['view'] );
		$this->assertFalse( $report['forms'][987654]['exists'] );

		// Old: rule 2 (last) allows view for staff1. New: deny wins.
		$diff = wp_list_filter( $item['differences'], array( 'login' => 'staff1', 'permission' => 'gravityforms_view_entries' ) );
		$this->assertCount( 1, $diff );
		$this->assertSame( array( 'old' => 'allow', 'new' => 'deny' ), array_intersect_key( array_values( $diff )[0], array( 'old' => 1, 'new' => 1 ) ) );

		$this->assertSame( array(), Plugin::rules()->get( $this->form_a, 'form' ), 'preview writes nothing' );
	}

	public function test_run_imports_and_never_touches_old_options(): void {
		$this->plant();
		$before = get_option( Importer::FORM_PREFIX . $this->form_a );
		wp_set_current_user( $this->user( 'admin' ) );
		$result = ( new Importer() )->run( false );
		$this->assertSame( array( $this->form_a ), $result['imported'] );
		Plugin::reset();
		$this->assertCount( 2, Plugin::rules()->get( $this->form_a, 'form' ) );
		$this->assertCount( 1, Plugin::rules()->get( $this->form_a, 'entry' ) );
		$this->assertSame( $before, get_option( Importer::FORM_PREFIX . $this->form_a ) );

		$again = ( new Importer() )->run( false );
		$this->assertSame( array( $this->form_a ), $again['kept'], 'existing rules kept without overwrite' );
	}
}
