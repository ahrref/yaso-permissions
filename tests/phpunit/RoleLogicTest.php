<?php
use Yaso\Permissions\Integrations\Role_Logic;

final class RoleLogicTest extends Yaso_Test_Case {

	public function test_server_side_role_match(): void {
		$rule = array( 'fieldId' => Role_Logic::FIELD, 'operator' => 'is', 'value' => 'staff_team' );
		$this->as_user( 'staff1' );
		$this->assertTrue( GFFormsModel::is_value_match( '', 'staff_team', 'is', null, $rule ) );
		$this->assertFalse( GFFormsModel::is_value_match( '', 'staff_team', 'isnot', null, $rule ) );
		$this->as_user( 'volunteer' );
		$this->assertFalse( GFFormsModel::is_value_match( '', 'staff_team', 'is', null, $rule ) );
		wp_set_current_user( 0 );
		$this->assertTrue( GFFormsModel::is_value_match( '', Role_Logic::GUEST, 'is', null, array( 'fieldId' => Role_Logic::FIELD ) + $rule ) );
		$this->assertTrue( GFFormsModel::is_value_match( 'abc', 'abc', 'is', null, array( 'fieldId' => '1' ) ), 'other rules untouched' );
	}
}
