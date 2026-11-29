<?php
final class TranslationTest extends Yaso_Test_Case {

	protected bool $needs_gravity_forms = false;

	public function test_arabic_translation_loads(): void {
		$mo = YASO_PERMISSIONS_DIR . 'languages/yaso-permissions-ar.mo';
		$this->assertFileExists( $mo );
		unload_textdomain( 'yaso-permissions' );
		$this->assertTrue( load_textdomain( 'yaso-permissions', $mo ) );
		$this->assertSame( 'سجل التدقيق', __( 'Audit log', 'yaso-permissions' ) );
		$this->assertSame( 'القاعدة 2: تستهدف دورًا غير موجود.', sprintf( __( 'Rule %1$d: %2$s', 'yaso-permissions' ), 2, __( 'it targets a role that does not exist.', 'yaso-permissions' ) ) );
		unload_textdomain( 'yaso-permissions' );
	}
}
