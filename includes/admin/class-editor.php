<?php
/**
 * Rules editor (server side: data for the script, plus a no-script fallback message).
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Admin;

use Yaso\Permissions\Plugin;
use Yaso\Permissions\Rules\Capabilities;
use Yaso\Permissions\Rules\Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Prints the editor container. The script builds the interface with DOM methods only
 * (no HTML strings from data), and posts the rules as one JSON field that the server validates.
 */
final class Editor {

	/**
	 * Prints the editor.
	 *
	 * @param int                      $form_id Form ID (0 = defaults).
	 * @param array<int,string>        $kinds   form and/or entry.
	 * @param array<string,mixed>|null $draft   Rules from a failed save, shown instead of the stored ones.
	 */
	public static function render( int $form_id, array $kinds, ?array $draft = null ): void {
		$rules = array();
		foreach ( $kinds as $kind ) {
			$rules[ $kind ] = array_map( array( __CLASS__, 'public_rule' ), Plugin::rules()->get( $form_id, $kind ) );
		}
		if ( is_array( $draft ) ) {
			foreach ( $kinds as $kind ) {
				$rules[ $kind ] = is_array( $draft[ $kind ] ?? null ) ? array_values( $draft[ $kind ] ) : array();
			}
		}

		$caps = array();
		foreach ( Capabilities::core() + array( 'addons' => Capabilities::addons() ) as $group => $items ) {
			if ( $items ) {
				$caps[] = array(
					'group' => $group,
					'label' => Capabilities::group_labels()[ $group ] ?? $group,
					'items' => array_map(
						static fn( $key, $label ) => array(
							'key'   => $key,
							'label' => $label,
						),
						array_keys( $items ),
						array_values( $items )
					),
				);
			}
		}

		$roles = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			$roles[] = array(
				'value' => (string) $slug,
				'label' => translate_user_role( (string) $role['name'] ),
			);
		}

		$config = array(
			'kinds'      => array_values( $kinds ),
			'rules'      => $rules,
			'caps'       => $caps,
			'roles'      => $roles,
			'users'      => self::user_labels( $rules ),
			'fields'     => $form_id ? self::fields( $form_id ) : array(),
			'properties' => self::properties(),
			'operators'  => Validator::LOGIC_OPERATORS,
		);
		echo '<div class="yaso-editor" data-config="' . esc_attr( (string) wp_json_encode( $config ) ) . '"></div>';
		echo '<input type="hidden" name="yaso_rules" value="" class="yaso-rules-field">';
		echo '<noscript><p class="notice notice-warning">' . esc_html__( 'The rules editor needs JavaScript.', 'yaso-permissions' ) . '</p></noscript>';
	}

	/**
	 * Rule without internal columns.
	 *
	 * @param array<string,mixed> $rule Stored rule.
	 * @return array<string,mixed>
	 */
	private static function public_rule( array $rule ): array {
		unset( $rule['id'], $rule['form_id'], $rule['kind'] );
		return $rule;
	}

	/**
	 * Labels of the users the rules mention (only those, never the whole user list).
	 *
	 * @param array<string,array<int,mixed>> $rules Rules by kind.
	 * @return array<int,array{value:int,label:string}>
	 */
	private static function user_labels( array $rules ): array {
		$ids = array();
		foreach ( $rules as $list ) {
			foreach ( $list as $rule ) {
				if ( is_array( $rule ) && 'user' === ( $rule['target_type'] ?? '' ) ) {
					$ids = array_merge( $ids, array_map( 'intval', (array) ( $rule['targets'] ?? array() ) ) );
				}
			}
		}
		$ids = array_values( array_unique( array_filter( $ids ) ) );
		if ( ! $ids ) {
			return array();
		}
		$out = array();
		foreach ( get_users(
			array(
				'include' => $ids,
				'number'  => count( $ids ),
				'fields'  => array( 'ID', 'user_login', 'display_name' ),
			)
		) as $u ) {
			$out[] = array(
				'value' => (int) $u->ID,
				'label' => User_Search::label( (string) $u->display_name, (string) $u->user_login ),
			);
		}
		return $out;
	}

	/**
	 * Fields of a form a condition can test: [ { id, label } ].
	 *
	 * @param int $form_id Form ID.
	 * @return array<int,array{id:string,label:string}>
	 */
	private static function fields( int $form_id ): array {
		$form = \GFAPI::get_form( $form_id );
		$out  = array();
		foreach ( is_array( $form ) ? (array) $form['fields'] : array() as $field ) {
			if ( ! is_object( $field ) || in_array( $field->type ?? '', array( 'html', 'section', 'page', 'captcha' ), true ) ) {
				continue;
			}
			$label = wp_strip_all_tags( (string) ( $field->adminLabel ? $field->adminLabel : $field->label ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- Gravity Forms property.
			$out[] = array(
				'id'    => (string) $field->id,
				'label' => $label . ' (#' . $field->id . ')',
			);
			foreach ( (array) ( $field->inputs ?? array() ) as $input ) {
				if ( isset( $input['id'] ) && empty( $input['isHidden'] ) ) {
					$out[] = array(
						'id'    => (string) $input['id'],
						'label' => $label . ' — ' . wp_strip_all_tags( (string) ( $input['label'] ?? '' ) ) . ' (#' . $input['id'] . ')',
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Entry properties a condition can test.
	 *
	 * @return array<int,array{id:string,label:string}>
	 */
	private static function properties(): array {
		$labels = array(
			'created_by'     => __( 'Created by (user ID)', 'yaso-permissions' ),
			'date_created'   => __( 'Date created', 'yaso-permissions' ),
			'source_url'     => __( 'Source URL', 'yaso-permissions' ),
			'payment_status' => __( 'Payment status', 'yaso-permissions' ),
			'transaction_id' => __( 'Transaction ID', 'yaso-permissions' ),
			'is_starred'     => __( 'Starred', 'yaso-permissions' ),
			'is_read'        => __( 'Read', 'yaso-permissions' ),
			'status'         => __( 'Status', 'yaso-permissions' ),
		);
		$out    = array();
		foreach ( Validator::ENTRY_PROPERTIES as $key ) {
			$out[] = array(
				'id'    => $key,
				'label' => $labels[ $key ] ?? $key,
			);
		}
		return $out;
	}
}
