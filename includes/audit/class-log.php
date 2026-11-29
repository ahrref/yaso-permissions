<?php
/**
 * Audit log of permission changes.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Audit;

use Yaso\Permissions\Installer;

defined( 'ABSPATH' ) || exit;

/**
 * Records who changed which permissions, when, and the resulting rules. Rules contain no
 * secrets; details are size-capped, and no IP address or e-mail is stored.
 */
final class Log {

	const MAX_DETAILS = 65000;

	const ACTIONS = array( 'rules_saved', 'defaults_saved', 'settings_saved', 'import_run', 'rules_copied', 'rules_deleted', 'access_denied' );

	/**
	 * Adds a row.
	 *
	 * @param string              $action  One of ACTIONS.
	 * @param int                 $form_id Form ID (0 = none / defaults).
	 * @param array<string,mixed> $details Details (JSON-encoded).
	 */
	public function record( string $action, int $form_id = 0, array $details = array() ): void {
		global $wpdb;
		if ( ! in_array( $action, self::ACTIONS, true ) ) {
			return;
		}
		$json = (string) wp_json_encode( $details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( strlen( $json ) > self::MAX_DETAILS ) {
			$json = (string) wp_json_encode( array( 'truncated' => true ) );
		}
		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- log write.
			Installer::table( 'audit' ),
			array(
				'created_at' => current_time( 'mysql', true ),
				'user_id'    => get_current_user_id(),
				'action'     => $action,
				'form_id'    => max( 0, $form_id ),
				'details'    => $json,
			),
			array( '%s', '%d', '%s', '%d', '%s' )
		);
	}

	/**
	 * Rows, newest first.
	 *
	 * @param array<string,mixed> $filters action, form_id.
	 * @param int                 $limit   Limit.
	 * @param int                 $offset  Offset.
	 * @return array<int,object>
	 */
	public function query( array $filters = array(), int $limit = 50, int $offset = 0 ): array {
		global $wpdb;
		list( $where, $args ) = $this->where( $filters );
		$args[]               = max( 1, min( 5000, $limit ) );
		$args[]               = max( 0, $offset );
		$table                = Installer::table( 'audit' );
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY id DESC LIMIT %d OFFSET %d", $args ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- table name fixed, WHERE built from placeholders only.
	}

	/**
	 * Row count.
	 *
	 * @param array<string,mixed> $filters Filters.
	 */
	public function count( array $filters = array() ): int {
		global $wpdb;
		list( $where, $args ) = $this->where( $filters );
		$table                = Installer::table( 'audit' );
		$sql                  = "SELECT COUNT(*) FROM {$table} WHERE {$where}";
		return (int) $wpdb->get_var( $args ? $wpdb->prepare( $sql, $args ) : $sql ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- see query().
	}

	/**
	 * Deletes rows older than the retention period.
	 *
	 * @param int $days Days to keep.
	 */
	public function prune( int $days ): void {
		global $wpdb;
		$table = Installer::table( 'audit' );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", gmdate( 'Y-m-d H:i:s', time() - max( 7, $days ) * DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- fixed table.
	}

	/**
	 * WHERE clause from filters.
	 *
	 * @param array<string,mixed> $filters Filters.
	 * @return array{0:string,1:array<int,mixed>}
	 */
	private function where( array $filters ): array {
		$where = array( '1=1' );
		$args  = array();
		if ( ! empty( $filters['action'] ) && in_array( $filters['action'], self::ACTIONS, true ) ) {
			$where[] = 'action = %s';
			$args[]  = $filters['action'];
		}
		if ( ! empty( $filters['form_id'] ) ) {
			$where[] = 'form_id = %d';
			$args[]  = (int) $filters['form_id'];
		}
		return array( implode( ' AND ', $where ), $args );
	}
}
