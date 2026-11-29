<?php
/**
 * Rule storage (custom table).
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Rules;

use Yaso\Permissions\Installer;
use Yaso\Permissions\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Reads and writes rules. Form ID 0 holds the default rules for new forms.
 *
 * Everything is loaded with one query per request: sites have tens of forms and a few
 * hundred rules at most, and permission checks run many times per page.
 */
final class Repository {

	const CACHE_GROUP = 'yaso_permissions';

	/**
	 * All rules: form_id => kind => list of rules.
	 *
	 * @var array<int,array<string,array<int,array<string,mixed>>>>|null
	 */
	private ?array $all = null;

	/**
	 * Rules of one form and kind, in order.
	 *
	 * @param int    $form_id Form ID (0 = defaults).
	 * @param string $kind    form|entry.
	 * @return array<int,array<string,mixed>>
	 */
	public function get( int $form_id, string $kind ): array {
		return $this->all()[ $form_id ][ $kind ] ?? array();
	}

	/**
	 * Every rule, grouped.
	 *
	 * @return array<int,array<string,array<int,array<string,mixed>>>>
	 */
	public function all(): array {
		if ( null !== $this->all ) {
			return $this->all;
		}
		$version = (int) wp_cache_get( 'version', self::CACHE_GROUP );
		$cached  = wp_cache_get( 'all_' . $version, self::CACHE_GROUP );
		if ( is_array( $cached ) ) {
			$this->all = $cached;
			return $this->all;
		}
		global $wpdb;
		$table = Installer::table( 'rules' );
		$rows  = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY form_id, kind, position, id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed internal table, cached below.
		$all   = array();
		foreach ( (array) $rows as $row ) {
			$rule = $this->hydrate( $row );
			if ( $rule ) {
				$all[ $rule['form_id'] ][ $rule['kind'] ][] = $rule;
			}
		}
		$this->all = $all;
		wp_cache_set( 'all_' . $version, $all, self::CACHE_GROUP, HOUR_IN_SECONDS );
		return $this->all;
	}

	/**
	 * IDs of forms that have at least one rule (defaults excluded).
	 *
	 * @return array<int,int>
	 */
	public function form_ids(): array {
		return array_values( array_filter( array_keys( $this->all() ) ) );
	}

	/**
	 * Replaces the rules of one form and kind. Rules must already be validated.
	 *
	 * @param int                            $form_id Form ID.
	 * @param string                         $kind    form|entry.
	 * @param array<int,array<string,mixed>> $rules   Normalized rules.
	 * @param int                            $user_id Who made the change.
	 */
	public function replace( int $form_id, string $kind, array $rules, int $user_id ): bool {
		global $wpdb;
		if ( ! in_array( $kind, array( 'form', 'entry' ), true ) || $form_id < 0 ) {
			return false;
		}
		$table = Installer::table( 'rules' );
		$now   = current_time( 'mysql', true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- writes; cache invalidated below.
		$wpdb->query( 'START TRANSACTION' );
		$ok = false !== $wpdb->delete(
			$table,
			array(
				'form_id' => $form_id,
				'kind'    => $kind,
			),
			array( '%d', '%s' )
		);
		foreach ( array_values( $rules ) as $position => $rule ) {
			if ( ! $ok ) {
				break;
			}
			$data = 'form' === $kind
				? array( 'caps' => $rule['caps'] )
				: array(
					'effect' => $rule['effect'],
					'view'   => $rule['view'],
					'logic'  => $rule['logic'],
				);
			$ok   = false !== $wpdb->insert(
				$table,
				array(
					'form_id'     => $form_id,
					'kind'        => $kind,
					'position'    => $position,
					'name'        => (string) $rule['name'],
					'target_type' => (string) $rule['target_type'],
					'operator'    => (string) $rule['operator'],
					'targets'     => (string) wp_json_encode( array_values( $rule['targets'] ) ),
					'data'        => (string) wp_json_encode( $data ),
					'updated_at'  => $now,
					'updated_by'  => $user_id,
				),
				array( '%d', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d' )
			);
		}
		if ( $ok ) {
			$wpdb->query( 'COMMIT' );
		} else {
			$wpdb->query( 'ROLLBACK' );
		}
		// phpcs:enable
		$this->invalidate();
		return $ok;
	}

	/**
	 * Copies every rule of one form to another (duplicated forms, defaults for new forms).
	 *
	 * @param int                    $from  Source form (0 = defaults).
	 * @param int                    $to    Target form.
	 * @param array<int,string>|null $kinds Kinds to copy (default both).
	 */
	public function copy( int $from, int $to, ?array $kinds = null ): void {
		foreach ( $kinds ?? array( 'form', 'entry' ) as $kind ) {
			$rules = $this->get( $from, $kind );
			if ( $rules ) {
				$this->replace( $to, $kind, $rules, get_current_user_id() );
			}
		}
	}

	/**
	 * Deletes every rule of a form.
	 *
	 * @param int $form_id Form ID.
	 */
	public function delete_form( int $form_id ): void {
		global $wpdb;
		$wpdb->delete( Installer::table( 'rules' ), array( 'form_id' => $form_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- write; cache invalidated.
		$this->invalidate();
	}

	/**
	 * Drops caches after a change.
	 */
	public function invalidate(): void {
		$this->all = null;
		wp_cache_set( 'version', (int) wp_cache_get( 'version', self::CACHE_GROUP ) + 1, self::CACHE_GROUP );
		Plugin::resolver()->flush();
		Plugin::entries()->flush();
	}

	/**
	 * Row to rule; malformed rows are ignored (they then grant nothing).
	 *
	 * @param array<string,mixed> $row Database row.
	 * @return array<string,mixed>|null
	 */
	private function hydrate( array $row ): ?array {
		$targets = json_decode( (string) $row['targets'], true );
		$data    = json_decode( (string) $row['data'], true );
		if ( ! is_array( $targets ) || ! is_array( $data ) || ! in_array( $row['kind'], array( 'form', 'entry' ), true ) ) {
			return null;
		}
		$rule = array(
			'id'          => (int) $row['id'],
			'form_id'     => (int) $row['form_id'],
			'kind'        => (string) $row['kind'],
			'name'        => (string) $row['name'],
			'target_type' => (string) $row['target_type'],
			'operator'    => (string) $row['operator'],
			'targets'     => 'user' === $row['target_type'] ? array_map( 'intval', $targets ) : array_map( 'strval', $targets ),
		);
		if ( 'form' === $row['kind'] ) {
			$rule['caps'] = is_array( $data['caps'] ?? null ) ? $data['caps'] : array();
		} else {
			$rule['effect'] = in_array( $data['effect'] ?? '', array( 'can', 'cannot' ), true ) ? $data['effect'] : 'cannot';
			$rule['view']   = in_array( $data['view'] ?? '', array( 'all', 'match_all', 'match_any' ), true ) ? $data['view'] : 'all';
			$rule['logic']  = is_array( $data['logic'] ?? null ) ? $data['logic'] : array();
		}
		return $rule;
	}
}
