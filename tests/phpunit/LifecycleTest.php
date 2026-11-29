<?php
use Yaso\Permissions\Plugin;
use Yaso\Permissions\Settings;

final class LifecycleTest extends Yaso_Test_Case {

	public function test_duplicate_copies_delete_removes_defaults_apply(): void {
		wp_set_current_user( $this->user( 'admin' ) );
		$this->rules( $this->form_a, 'form', array( array( 'target_type' => 'role', 'targets' => array( 'staff_team' ), 'caps' => array( 'gravityforms_view_entries' => 'deny' ) ) ) );
		$copy = (int) GFAPI::duplicate_form( $this->form_a );
		Plugin::reset();
		$this->assertCount( 1, Plugin::rules()->get( $copy, 'form' ), 'duplicate keeps rules' );
		GFAPI::delete_form( $copy );
		Plugin::reset();
		$this->assertSame( array(), Plugin::rules()->get( $copy, 'form' ), 'rules deleted with the form' );

		$this->rules( 0, 'form', array( array( 'target_type' => 'role', 'targets' => array( 'volunteer' ), 'caps' => array( 'gravityforms_view_entries' => 'deny' ) ) ) );
		Settings::update( array( 'defaults_enabled' => true ) );
		$new = (int) GFAPI::add_form( array( 'title' => 'New one', 'fields' => array() ) );
		// The form editor fires this when a form is created (GFAPI::add_form does not).
		do_action( 'gform_after_save_form', GFAPI::get_form( $new ), true, array() );
		Plugin::reset();
		$this->assertCount( 1, Plugin::rules()->get( $new, 'form' ), 'defaults applied to new form' );
		GFAPI::delete_form( $new );
		Plugin::rules()->replace( 0, 'form', array(), 1 );
	}
}
