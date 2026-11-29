<?php
use Yaso\Permissions\Engine\Entry_Scope;
use Yaso\Permissions\Engine\Subject;
use Yaso\Permissions\Plugin;

final class EntryScopeTest extends Yaso_Test_Case {

	private function subject( string $login ): Subject {
		return Subject::from_user( get_user_by( 'login', $login ) );
	}

	public function test_can_and_cannot_rules_combine_with_deny_winning(): void {
		$this->rules( $this->form_a, 'entry', array(
			array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'effect' => 'can', 'view' => 'match_all', 'logic' => array( array( 'field' => '2', 'operator' => 'is', 'value' => 'boys' ) ) ),
			array( 'target_type' => 'user', 'targets' => array( $this->user( 'staff1' ) ), 'effect' => 'cannot', 'view' => 'match_any', 'logic' => array( array( 'field' => '1', 'operator' => 'starts_with', 'value' => 'Kh' ) ) ),
		) );
		$this->assertSame( $this->entry_ids( $this->form_a, array( 'Ali', 'Omar' ) ), Plugin::entries()->visible_ids( $this->subject( 'staff1' ), $this->form_a ) );
		$this->assertSame( $this->entry_ids( $this->form_a, array( 'Ali', 'Omar', 'Khalid' ) ), Plugin::entries()->visible_ids( $this->subject( 'staff2' ), $this->form_a ) );
		$this->assertNull( Plugin::entries()->visible_ids( $this->subject( 'volunteer' ), $this->form_a ), 'not targeted: unrestricted' );
	}

	public function test_cannot_all_hides_everything_and_current_user_token(): void {
		$this->rules( $this->form_a, 'entry', array(
			array( 'target_type' => 'role', 'targets' => array( 'volunteer' ), 'effect' => 'cannot', 'view' => 'all' ),
			array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'effect' => 'can', 'view' => 'match_all', 'logic' => array( array( 'field' => 'created_by', 'operator' => 'is', 'value' => '{current_user}' ) ) ),
		) );
		$this->assertSame( array(), Plugin::entries()->visible_ids( $this->subject( 'volunteer' ), $this->form_a ) );
		$this->assertSame( $this->entry_ids( $this->form_a, array( 'Ali', 'Sara' ) ), Plugin::entries()->visible_ids( $this->subject( 'staff1' ), $this->form_a ) );
	}

	public function test_starts_with_does_not_treat_input_as_a_wildcard(): void {
		$this->rules( $this->form_a, 'entry', array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'effect' => 'can', 'view' => 'match_all', 'logic' => array( array( 'field' => '1', 'operator' => 'starts_with', 'value' => '%' ) ) ) ) );
		$this->assertSame( array(), Plugin::entries()->visible_ids( $this->subject( 'staff1' ), $this->form_a ) );
	}

	public function test_entry_list_criteria_are_narrowed_even_with_or_filters(): void {
		$this->rules( $this->form_a, 'entry', array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'effect' => 'can', 'view' => 'match_all', 'logic' => array( array( 'field' => '2', 'operator' => 'is', 'value' => 'girls' ) ) ) ) );
		$this->as_user( 'staff1' );
		$criteria = array(
			'status'        => 'active',
			'field_filters' => array(
				'mode' => 'any',
				array( 'key' => '1', 'value' => 'Ali' ),
				array( 'key' => '1', 'value' => 'Sara' ),
			),
		);
		$filtered = apply_filters( 'gform_search_criteria_entry_list', $criteria, $this->form_a );
		$names    = wp_list_pluck( GFAPI::get_entries( $this->form_a, $filtered ), '1' );
		$this->assertSame( array( 'Sara' ), array_values( $names ) );
		$this->assertSame( 'all', Entry_Scope::and_ids( $criteria, array( 1 ), $this->form_a )['field_filters']['mode'] );
	}
}
