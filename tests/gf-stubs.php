<?php
/**
 * Minimal declarations of the Gravity Forms API used by the plugin, for static analysis only
 * (Gravity Forms is commercial and is not part of this repository).
 *
 * @phpcs:ignoreFile
 */

class GFAPI {
	/** @return array<string,mixed>|false */
	public static function get_form( $form_id ) { return false; }
	/** @return array<int,array<string,mixed>> */
	public static function get_forms( $active = true, $trash = false, $sort_column = 'id', $sort_dir = 'ASC' ) { return array(); }
	/** @return array<int,int>|WP_Error */
	public static function get_entry_ids( $form_id, $search_criteria = array(), $sorting = array(), $paging = array(), &$total_count = null ) { return array(); }
	/** @return array<string,mixed>|WP_Error */
	public static function get_feed( $feed_id ) { return array(); }
	/** @return array<string,mixed>|WP_Error */
	public static function get_entry( $entry_id ) { return array(); }
}
class GFFormsModel {
	/** @return array<int,string> */
	public static function get_form_ids( $active = true, $trash = false, $sort_column = 'id', $sort_dir = 'ASC' ) { return array(); }
	/** @return array<int,object> */
	public static function get_forms( $is_active = null, $sort_column = 'title', $sort_dir = 'ASC', $is_trash = false ) { return array(); }
	public static function get_entry_table_name(): string { return ''; }
	public static function get_entry_notes_table_name(): string { return ''; }
}
class GFCommon {
	/** @return array<int,string> */
	public static function all_caps() { return array(); }
}
class GFForms {
	/** @return array<string,bool> */
	public static function user_has_cap( $all_caps, $cap, $args, $user = null ) { return $all_caps; }
}
class GFAddOn {
	/** @return array<int,object> */
	public static function get_registered_addons( $return_instances = false ) { return array(); }
}
class GFFormSettings {
	public static function page_header( $title = '' ): void {}
	public static function page_footer(): void {}
}
