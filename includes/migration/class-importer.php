<?php
/**
 * Imports rules saved by the "Advanced Permissions for Gravity Forms" plugin.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Migration;

use Yaso\Permissions\Engine\Subject;
use Yaso\Permissions\Plugin;
use Yaso\Permissions\Rules\Capabilities;
use Yaso\Permissions\Rules\Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the old plugin's options (read only: they are never changed or deleted), converts them,
 * reports what would change under "deny wins", and writes the result on request.
 *
 * Old storage: option "forgravity-advancedpermissions_ruleset_{form}" (form rules) and
 * "advancedpermissions_entry_{form}" (entry rules), JSON lists.
 */
final class Importer {

	const FORM_PREFIX  = 'forgravity-advancedpermissions_ruleset_';
	const ENTRY_PREFIX = 'advancedpermissions_entry_';

	/**
	 * Forms that have old rules: form_id => [ form => raw[], entry => raw[] ].
	 *
	 * @return array<int,array<string,array<int,mixed>>>
	 */
	public function discover(): array {
		global $wpdb;
		$rows  = $wpdb->get_col( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- one-off read of option names.
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( self::FORM_PREFIX ) . '%',
				$wpdb->esc_like( self::ENTRY_PREFIX ) . '%'
			)
		);
		$found = array();
		foreach ( (array) $rows as $name ) {
			$name = (string) $name;
			if ( preg_match( '/^' . preg_quote( self::FORM_PREFIX, '/' ) . '(\d+)$/', $name, $m ) ) {
				$kind = 'form';
			} elseif ( preg_match( '/^' . preg_quote( self::ENTRY_PREFIX, '/' ) . '(\d+)$/', $name, $m ) ) {
				$kind = 'entry';
			} else {
				continue;
			}
			$raw  = get_option( $name );
			$list = is_string( $raw ) ? json_decode( $raw, true ) : $raw;
			if ( is_array( $list ) && $list ) {
				$found[ (int) $m[1] ][ $kind ] = array_values( $list );
			}
		}
		ksort( $found );
		return $found;
	}

	/**
	 * Converts and checks everything without writing.
	 *
	 * @return array<string,mixed> { forms: [ form_id => report ], totals }
	 */
	public function preview(): array {
		$report = array(
			'forms'  => array(),
			'totals' => array(
				'forms'       => 0,
				'form_rules'  => 0,
				'entry_rules' => 0,
				'skipped'     => 0,
				'differences' => 0,
			),
		);
		$users  = $this->users();
		foreach ( $this->discover() as $form_id => $old ) {
			$item = $this->convert_form( $form_id, $old );
			if ( $item['exists'] ) {
				$item['differences'] = $this->differences( $old['form'] ?? array(), $item['form'], $users );
				$item['entry_notes'] = $this->entry_notes( $old['entry'] ?? array(), $users );
			}
			$report['forms'][ $form_id ]      = $item;
			$report['totals']['forms']       += $item['exists'] ? 1 : 0;
			$report['totals']['form_rules']  += count( $item['form'] );
			$report['totals']['entry_rules'] += count( $item['entry'] );
			$report['totals']['skipped']     += count( $item['skipped'] );
			$report['totals']['differences'] += count( $item['differences'] ?? array() );
		}
		return $report;
	}

	/**
	 * Writes the converted rules.
	 *
	 * @param bool $overwrite Replace rules that already exist in Yaso permissions for a form.
	 * @return array{imported:array<int,int>,kept:array<int,int>,failed:array<int,int>}
	 */
	public function run( bool $overwrite ): array {
		$result = array(
			'imported' => array(),
			'kept'     => array(),
			'failed'   => array(),
		);
		$repo   = Plugin::rules();
		foreach ( $this->discover() as $form_id => $old ) {
			$item = $this->convert_form( $form_id, $old );
			if ( ! $item['exists'] ) {
				continue;
			}
			if ( ! $overwrite && ( $repo->get( $form_id, 'form' ) || $repo->get( $form_id, 'entry' ) ) ) {
				$result['kept'][] = $form_id;
				continue;
			}
			$ok = true;
			foreach ( array( 'form', 'entry' ) as $kind ) {
				$ok = $ok && $repo->replace( $form_id, $kind, $item[ $kind ], get_current_user_id() );
			}
			$result[ $ok ? 'imported' : 'failed' ][] = $form_id;
		}
		Plugin::log()->record( 'import_run', 0, $result + array( 'overwrite' => $overwrite ) );
		return $result;
	}

	/**
	 * Converts the old rules of one form.
	 *
	 * @param int                            $form_id Form ID.
	 * @param array<string,array<int,mixed>> $old     Raw rules.
	 * @return array<string,mixed>
	 */
	public function convert_form( int $form_id, array $old ): array {
		$form = class_exists( '\GFAPI' ) ? \GFAPI::get_form( $form_id ) : false;
		$item = array(
			'exists'  => is_array( $form ),
			'title'   => is_array( $form ) ? (string) ( $form['title'] ?? '' ) : '',
			'trashed' => is_array( $form ) && ! empty( $form['is_trash'] ),
			'form'    => array(),
			'entry'   => array(),
			'skipped' => array(),
			'dropped' => array(),
		);
		if ( ! $item['exists'] ) {
			$item['skipped'][] = __( 'The form no longer exists.', 'yaso-permissions' );
			return $item;
		}
		$fields   = self::field_ids( $form );
		$cap_keys = Capabilities::keys();
		foreach ( $old['form'] ?? array() as $i => $raw ) {
			$rule = $this->convert_form_rule( $raw, $cap_keys, $item['dropped'] );
			$this->accept( $rule, 'form', $i, $fields, $cap_keys, $item );
		}
		foreach ( $old['entry'] ?? array() as $i => $raw ) {
			$rule = $this->convert_entry_rule( $raw );
			$this->accept( $rule, 'entry', $i, $fields, $cap_keys, $item );
		}
		$item['dropped'] = array_values( array_unique( $item['dropped'] ) );
		return $item;
	}

	/**
	 * Validates a converted rule and files it, or records why it was skipped.
	 *
	 * @param array<string,mixed>|null $rule     Converted rule.
	 * @param string                   $kind     form|entry.
	 * @param int                      $index    Position in the old list.
	 * @param array<int,string>        $fields   Field IDs.
	 * @param array<int,string>        $cap_keys Capability keys.
	 * @param array<string,mixed>      $item     Report item (by reference).
	 */
	private function accept( ?array $rule, string $kind, int $index, array $fields, array $cap_keys, array &$item ): void {
		/* translators: 1: "form" or "entry", 2: rule number. */
		$label = sprintf( __( '%1$s rule %2$d', 'yaso-permissions' ), 'form' === $kind ? __( 'Form', 'yaso-permissions' ) : __( 'Entry', 'yaso-permissions' ), $index + 1 );
		if ( null === $rule ) {
			$item['skipped'][] = $label . ': ' . __( 'unreadable.', 'yaso-permissions' );
			return;
		}
		$rule['targets'] = $this->existing_targets( (string) $rule['target_type'], (array) $rule['targets'] );
		if ( ! $rule['targets'] ) {
			$item['skipped'][] = $label . ': ' . __( 'none of its roles or users exist any more.', 'yaso-permissions' );
			return;
		}
		$clean = 'form' === $kind ? Validator::form_rule( $rule, $cap_keys ) : Validator::entry_rule( $rule, $fields );
		if ( is_wp_error( $clean ) ) {
			$item['skipped'][] = $label . ': ' . $clean->get_error_message();
			return;
		}
		$item[ $kind ][] = $clean;
	}

	/**
	 * Old form rule to the new shape.
	 *
	 * @param mixed             $raw      Old rule.
	 * @param array<int,string> $cap_keys Known keys.
	 * @param array<int,string> $dropped  Unknown permission keys (by reference).
	 * @return array<string,mixed>|null
	 */
	public function convert_form_rule( $raw, array $cap_keys, array &$dropped ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$caps = array();
		foreach ( (array) ( $raw['capabilities'] ?? array() ) as $key => $value ) {
			if ( ! is_string( $key ) || ! in_array( $key, $cap_keys, true ) ) {
				$dropped[] = (string) $key;
				continue;
			}
			if ( true === $value || 'true' === $value || 1 === $value || '1' === $value ) {
				$caps[ $key ] = 'allow';
			} elseif ( false === $value || 'false' === $value || 0 === $value || '0' === $value ) {
				$caps[ $key ] = 'deny';
			}
		}
		return array(
			'name'        => is_scalar( $raw['name'] ?? '' ) ? (string) ( $raw['name'] ?? '' ) : '',
			'target_type' => (string) ( $raw['targetType'] ?? '' ),
			'operator'    => self::operator( $raw['operator'] ?? 'is' ),
			'targets'     => (array) ( $raw['targets'] ?? array() ),
			'caps'        => $caps,
		);
	}

	/**
	 * Old entry rule to the new shape.
	 *
	 * @param mixed $raw Old rule.
	 * @return array<string,mixed>|null
	 */
	public function convert_entry_rule( $raw ): ?array {
		if ( ! is_array( $raw ) ) {
			return null;
		}
		$views = array(
			'all'       => 'all',
			'logic_all' => 'match_all',
			'logic_any' => 'match_any',
		);
		$logic = array();
		foreach ( (array) ( $raw['logic'] ?? array() ) as $condition ) {
			if ( is_array( $condition ) ) {
				$logic[] = array(
					'field'    => (string) ( $condition['fieldId'] ?? '' ),
					'operator' => (string) ( $condition['operator'] ?? 'is' ),
					'value'    => is_scalar( $condition['value'] ?? '' ) ? (string) ( $condition['value'] ?? '' ) : '',
				);
			}
		}
		$view = $views[ (string) ( $raw['view'] ?? 'all' ) ] ?? '';
		return array(
			'name'        => is_scalar( $raw['name'] ?? '' ) ? (string) ( $raw['name'] ?? '' ) : '',
			// The old plugin always targets the listed roles/users for entry rules.
			'target_type' => (string) ( $raw['targetType'] ?? '' ),
			'operator'    => 'is',
			'targets'     => (array) ( $raw['targets'] ?? array() ),
			'effect'      => 'cannot' === ( $raw['operator'] ?? 'can' ) ? 'cannot' : 'can',
			'view'        => $view,
			'logic'       => 'all' === $view ? array() : $logic,
		);
	}

	/**
	 * Where old "last one wins" form rules and the new "deny wins" answer differ, per user.
	 *
	 * @param array<int,mixed>               $old_rules Raw old form rules.
	 * @param array<int,array<string,mixed>> $new_rules Converted rules.
	 * @param array<int,Subject>             $users     Users to simulate.
	 * @return array<int,array{user:int,login:string,permission:string,old:string,new:string}>
	 */
	public function differences( array $old_rules, array $new_rules, array $users ): array {
		$dropped = array();
		$old     = array();
		foreach ( $old_rules as $raw ) {
			$rule = $this->convert_form_rule( $raw, Capabilities::keys(), $dropped );
			if ( $rule ) {
				$old[] = $rule;
			}
		}
		$out = array();
		foreach ( $users as $user ) {
			$old_caps = array();
			foreach ( $old as $rule ) {
				if ( $user->matches( $rule ) ) {
					$old_caps = array_merge( $old_caps, $rule['caps'] );
				}
			}
			$new_caps = array();
			foreach ( $new_rules as $rule ) {
				if ( ! $user->matches( $rule ) ) {
					continue;
				}
				foreach ( $rule['caps'] as $key => $state ) {
					if ( 'deny' === $state ) {
						$new_caps[ $key ] = 'deny';
					} elseif ( ! isset( $new_caps[ $key ] ) ) {
						$new_caps[ $key ] = 'allow';
					}
				}
			}
			foreach ( array_unique( array_merge( array_keys( $old_caps ), array_keys( $new_caps ) ) ) as $key ) {
				$a = $old_caps[ $key ] ?? 'inherit';
				$b = $new_caps[ $key ] ?? 'inherit';
				if ( $a !== $b ) {
					$login = get_userdata( $user->id );
					$out[] = array(
						'user'       => $user->id,
						'login'      => $login ? (string) $login->user_login : '',
						'permission' => (string) $key,
						'old'        => $a,
						'new'        => $b,
					);
				}
			}
		}
		return $out;
	}

	/**
	 * Users for whom more than one old entry rule applies (the old plugin used only the last one;
	 * Yaso permissions combines them with deny winning).
	 *
	 * @param array<int,mixed>   $old_rules Raw old entry rules.
	 * @param array<int,Subject> $users     Users.
	 * @return array<int,string> Logins.
	 */
	private function entry_notes( array $old_rules, array $users ): array {
		$out = array();
		foreach ( $users as $user ) {
			$hits = 0;
			foreach ( $old_rules as $raw ) {
				$rule = $this->convert_entry_rule( $raw );
				if ( $rule && $user->matches( $rule ) ) {
					++$hits;
				}
			}
			if ( $hits > 1 ) {
				$data  = get_userdata( $user->id );
				$out[] = $data ? (string) $data->user_login : (string) $user->id;
			}
		}
		return $out;
	}

	/**
	 * Users the rules can apply to (everyone who is not exempt).
	 *
	 * @return array<int,Subject>
	 */
	private function users(): array {
		$out = array();
		foreach ( get_users( array( 'number' => 2000 ) ) as $user ) {
			if ( ! Plugin::is_exempt( (array) $user->allcaps, (int) $user->ID ) ) {
				$out[] = Subject::from_user( $user );
			}
		}
		return $out;
	}

	/**
	 * Keeps only roles that are registered / users that exist.
	 *
	 * @param string           $type    role|user.
	 * @param array<int,mixed> $targets Targets.
	 * @return array<int,int|string>
	 */
	private function existing_targets( string $type, array $targets ): array {
		if ( 'role' === $type ) {
			$roles = array_keys( wp_roles()->roles );
			return array_values( array_filter( array_map( 'strval', $targets ), static fn( $r ) => in_array( $r, $roles, true ) ) );
		}
		$ids = array_values( array_filter( array_map( 'intval', $targets ), static fn( $id ) => $id > 0 ) );
		if ( ! $ids ) {
			return array();
		}
		return array_map(
			'intval',
			get_users(
				array(
					'include' => $ids,
					'fields'  => 'ID',
					'number'  => count( $ids ),
				)
			)
		);
	}

	/**
	 * Old operator spelling to the new one.
	 *
	 * @param mixed $operator Old operator.
	 */
	private static function operator( $operator ): string {
		return in_array( $operator, array( 'isnot', 'is_not', 'is not', 'not' ), true ) ? 'is_not' : 'is';
	}

	/**
	 * Field and input IDs of a form, as strings.
	 *
	 * @param array<string,mixed> $form Form.
	 * @return array<int,string>
	 */
	public static function field_ids( array $form ): array {
		$ids = array();
		foreach ( (array) ( $form['fields'] ?? array() ) as $field ) {
			$id    = is_object( $field ) ? ( $field->id ?? null ) : ( $field['id'] ?? null );
			$ids[] = (string) $id;
			$input = is_object( $field ) ? ( $field->inputs ?? null ) : ( $field['inputs'] ?? null );
			foreach ( (array) $input as $sub ) {
				if ( isset( $sub['id'] ) ) {
					$ids[] = (string) $sub['id'];
				}
			}
		}
		return array_values( array_unique( array_filter( $ids, static fn( string $id ): bool => '' !== $id ) ) );
	}
}
