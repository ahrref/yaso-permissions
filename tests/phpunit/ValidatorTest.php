<?php
use Yaso\Permissions\Rules\Validator;

final class ValidatorTest extends Yaso_Test_Case {

	protected bool $needs_gravity_forms = false;

	public function test_accepts_a_valid_form_rule(): void {
		$out = Validator::rules( array( array( 'name' => '<b>Staff</b>', 'target_type' => 'role', 'operator' => 'is', 'targets' => array( 'staff_team' ), 'caps' => array( 'gravityforms_view_entries' => 'deny', 'gravityforms_edit_entries' => 'inherit' ) ) ), 'form' );
		$this->assertIsArray( $out );
		$this->assertSame( 'Staff', $out[0]['name'], 'markup is stripped from names' );
		$this->assertSame( array( 'gravityforms_view_entries' => 'deny' ), $out[0]['caps'], 'inherit is not stored' );
	}

	public function test_rejects_unknown_roles_users_permissions_and_states(): void {
		$cases = array(
			array( 'target_type' => 'role', 'targets' => array( 'ghost_role' ), 'caps' => array() ),
			array( 'target_type' => 'user', 'targets' => array( 999999 ), 'caps' => array() ),
			array( 'target_type' => 'user', 'targets' => array( '1 OR 1=1' ), 'caps' => array() ),
			array( 'target_type' => 'role', 'targets' => array(), 'caps' => array() ),
			array( 'target_type' => 'group', 'targets' => array( 'staff_team' ), 'caps' => array() ),
			array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'caps' => array( 'manage_options' => 'allow' ) ),
			array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'caps' => array( 'gravityforms_view_entries' => 'yes' ) ),
			array( 'target_type' => 'role', 'operator' => 'maybe', 'targets' => array( 'staff_team' ), 'caps' => array() ),
		);
		foreach ( $cases as $i => $rule ) {
			$this->assertWPError( Validator::rules( array( $rule ), 'form' ), "case $i" );
		}
		$this->assertWPError( Validator::rules( 'not a list', 'form' ) );
		$this->assertWPError( Validator::rules( array_fill( 0, Validator::MAX_RULES + 1, array() ), 'form' ) );
	}

	public function test_entry_rule_conditions_are_checked_against_the_form(): void {
		$fields = array( '1', '2', '3' );
		$ok     = Validator::rules( array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'effect' => 'can', 'view' => 'match_all', 'logic' => array( array( 'field' => '2', 'operator' => 'is', 'value' => 'boys' ), array( 'field' => 'created_by', 'operator' => 'is', 'value' => '{current_user}' ) ) ) ), 'entry', $fields );
		$this->assertIsArray( $ok );
		$bad = array(
			array( 'field' => '9', 'operator' => 'is', 'value' => 'x' ),
			array( 'field' => 'user_pass', 'operator' => 'is', 'value' => 'x' ),
			array( 'field' => '2', 'operator' => 'regexp', 'value' => 'x' ),
			array( 'field' => '2', 'operator' => 'is', 'value' => array( 'x' ) ),
			array( 'field' => '2', 'operator' => 'is', 'value' => str_repeat( 'x', 300 ) ),
		);
		foreach ( $bad as $i => $condition ) {
			$this->assertWPError( Validator::rules( array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'effect' => 'can', 'view' => 'match_any', 'logic' => array( $condition ) ) ), 'entry', $fields ), "condition $i" );
		}
		$this->assertWPError( Validator::rules( array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'effect' => 'can', 'view' => 'match_all', 'logic' => array() ) ), 'entry', $fields ), 'conditions required' );
	}

	private function assertWPError( $value, string $message = '' ): void {
		$this->assertInstanceOf( WP_Error::class, $value, $message );
	}
}
