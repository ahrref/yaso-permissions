<?php
use Yaso\Permissions\Engine\Subject;
use Yaso\Permissions\Plugin;

final class ResolverTest extends Yaso_Test_Case {

	public function test_deny_wins_over_allow_whatever_the_order(): void {
		$staff1 = $this->user( 'staff1' );
		$this->rules( $this->form_a, 'form', array(
			array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'caps' => array( 'gravityforms_view_entries' => 'allow', 'gravityforms_edit_entries' => 'allow' ) ),
			array( 'target_type' => 'user', 'targets' => array( $staff1 ), 'caps' => array( 'gravityforms_view_entries' => 'deny' ) ),
		) );
		$subject = Subject::from_user( get_userdata( $staff1 ) );
		$this->assertFalse( Plugin::resolver()->decide( $subject, $this->form_a, 'gravityforms_view_entries' ) );
		$this->assertTrue( Plugin::resolver()->decide( $subject, $this->form_a, 'gravityforms_edit_entries' ) );
		$this->assertNull( Plugin::resolver()->decide( $subject, $this->form_a, 'gravityforms_delete_entries' ), 'inherit' );
		$this->assertNull( Plugin::resolver()->decide( $subject, $this->form_b, 'gravityforms_view_entries' ), 'other form untouched' );

		$staff2 = Subject::from_user( get_user_by( 'login', 'staff2' ) );
		$this->assertTrue( Plugin::resolver()->decide( $staff2, $this->form_a, 'gravityforms_view_entries' ) );
	}

	public function test_is_not_targets_everyone_else(): void {
		$this->rules( $this->form_a, 'form', array(
			array( 'target_type' => 'user', 'operator' => 'is_not', 'targets' => array( $this->user( 'staff1' ) ), 'caps' => array( 'gravityforms_view_entries' => 'deny' ) ),
		) );
		$this->assertNull( Plugin::resolver()->decide( Subject::from_user( get_user_by( 'login', 'staff1' ) ), $this->form_a, 'gravityforms_view_entries' ) );
		$this->assertFalse( Plugin::resolver()->decide( Subject::from_user( get_user_by( 'login', 'staff2' ) ), $this->form_a, 'gravityforms_view_entries' ) );
		$this->assertNull( Plugin::resolver()->decide( new Subject( 0, array() ), $this->form_a, 'gravityforms_view_entries' ), 'visitors are never matched' );
	}
}
