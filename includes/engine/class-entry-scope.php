<?php
/**
 * Which entries of a form a user may reach.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Engine;

use Yaso\Permissions\Rules\Repository;
use Yaso\Permissions\Rules\Validator;

defined( 'ABSPATH' ) || exit;

/**
 * Entry rules, deny wins:
 * - no entry rule targets the user: every entry (subject to the user's entry permissions);
 * - "can" rules: the entries any of them selects ("all" selects every entry);
 *   with no "can" rule, every entry;
 * - "cannot" rules: entries any of them selects are removed ("all" removes every entry).
 *
 * The result is null (no restriction) or the list of visible entry IDs. Conditions are run by
 * Gravity Forms' own search (GFAPI), so the list screen and single-entry checks agree.
 */
final class Entry_Scope {

	/**
	 * Per-request cache: "user|form" => null|list of IDs.
	 *
	 * @var array<string,array<int,int>|null>
	 */
	private array $cache = array();

	/**
	 * Constructor.
	 *
	 * @param Repository $rules Rule storage.
	 */
	public function __construct( private Repository $rules ) {}

	/**
	 * Entry rules of a form that target the user.
	 *
	 * @param Subject $user    User.
	 * @param int     $form_id Form ID.
	 * @return array<int,array<string,mixed>>
	 */
	public function matching( Subject $user, int $form_id ): array {
		return array_values( array_filter( $this->rules->get( $form_id, 'entry' ), array( $user, 'matches' ) ) );
	}

	/**
	 * Whether entry rules restrict this user on this form.
	 *
	 * @param Subject $user    User.
	 * @param int     $form_id Form ID.
	 */
	public function is_restricted( Subject $user, int $form_id ): bool {
		return null !== $this->visible_ids( $user, $form_id );
	}

	/**
	 * Visible entry IDs, or null when nothing is restricted.
	 *
	 * @param Subject $user    User.
	 * @param int     $form_id Form ID.
	 * @return array<int,int>|null
	 */
	public function visible_ids( Subject $user, int $form_id ): ?array {
		$key = $user->id . '|' . $form_id;
		if ( array_key_exists( $key, $this->cache ) ) {
			return $this->cache[ $key ];
		}
		$rules = $this->matching( $user, $form_id );
		if ( ! $rules ) {
			$this->cache[ $key ] = null;
			return null;
		}
		$can    = array_values( array_filter( $rules, static fn( $r ) => 'can' === $r['effect'] ) );
		$cannot = array_values( array_filter( $rules, static fn( $r ) => 'cannot' === $r['effect'] ) );

		foreach ( $cannot as $rule ) {
			if ( 'all' === $rule['view'] ) {
				$this->cache[ $key ] = array();
				return array();
			}
		}

		$visible = null; // null = every entry.
		if ( $can && ! in_array( 'all', array_column( $can, 'view' ), true ) ) {
			$visible = array();
			foreach ( $can as $rule ) {
				$visible = array_merge( $visible, $this->select( $rule, $form_id, $user ) );
			}
		}
		if ( $cannot ) {
			$visible = null === $visible ? $this->all_ids( $form_id ) : $visible;
			$hidden  = array();
			foreach ( $cannot as $rule ) {
				$hidden = array_merge( $hidden, $this->select( $rule, $form_id, $user ) );
			}
			$visible = array_diff( $visible, $hidden );
		}
		if ( null !== $visible ) {
			$visible = array_values( array_unique( array_map( 'intval', $visible ) ) );
			sort( $visible );
		}
		$this->cache[ $key ] = $visible;
		return $visible;
	}

	/**
	 * Whether the user may reach one entry of a form.
	 *
	 * @param Subject $user     User.
	 * @param int     $form_id  Form ID.
	 * @param int     $entry_id Entry ID.
	 */
	public function can_see( Subject $user, int $form_id, int $entry_id ): bool {
		$ids = $this->visible_ids( $user, $form_id );
		return null === $ids || in_array( $entry_id, $ids, true );
	}

	/**
	 * Adds the restriction to Gravity Forms search criteria.
	 *
	 * @param array<string,mixed> $criteria Search criteria.
	 * @param Subject             $user     User.
	 * @param int                 $form_id  Form ID.
	 * @return array<string,mixed>
	 */
	public function restrict_criteria( array $criteria, Subject $user, int $form_id ): array {
		$ids = $this->visible_ids( $user, $form_id );
		if ( null === $ids ) {
			return $criteria;
		}
		return self::and_ids( $criteria, $ids, $form_id );
	}

	/**
	 * ANDs "entry ID in list" into search criteria. Gravity Forms combines field_filters with a
	 * single mode; when the existing filters use "any", they are resolved first and replaced by the
	 * intersection, so the restriction is never weakened by an OR.
	 *
	 * @param array<string,mixed> $criteria Search criteria.
	 * @param array<int,int>      $ids      Allowed entry IDs.
	 * @param int                 $form_id  Form ID.
	 * @return array<string,mixed>
	 */
	public static function and_ids( array $criteria, array $ids, int $form_id ): array {
		$filters = isset( $criteria['field_filters'] ) && is_array( $criteria['field_filters'] ) ? $criteria['field_filters'] : array();
		$mode    = isset( $filters['mode'] ) && 'any' === strtolower( (string) $filters['mode'] ) ? 'any' : 'all';
		$others  = array_filter( $filters, static fn( $k ) => 'mode' !== $k, ARRAY_FILTER_USE_KEY );
		if ( 'any' === $mode && $others && class_exists( '\GFAPI' ) ) {
			$matching = \GFAPI::get_entry_ids( $form_id, $criteria );
			$ids      = array_values( array_intersect( $ids, array_map( 'intval', (array) $matching ) ) );
			$others   = array();
		}
		$others[]                  = array(
			'key'      => 'id',
			'operator' => 'in',
			'value'    => $ids ? array_map( 'intval', $ids ) : array( 0 ),
		);
		$others['mode']            = 'all';
		$criteria['field_filters'] = $others;
		return $criteria;
	}

	/**
	 * Entry IDs a rule selects.
	 *
	 * @param array<string,mixed> $rule    Entry rule.
	 * @param int                 $form_id Form ID.
	 * @param Subject             $user    User the rule is evaluated for.
	 * @return array<int,int>
	 */
	private function select( array $rule, int $form_id, Subject $user ): array {
		if ( 'all' === $rule['view'] ) {
			return $this->all_ids( $form_id );
		}
		$filters = array( 'mode' => 'match_any' === $rule['view'] ? 'any' : 'all' );
		foreach ( (array) $rule['logic'] as $condition ) {
			$filters[] = self::filter( $condition, $user );
		}
		return $this->ids( $form_id, array( 'field_filters' => $filters ) );
	}

	/**
	 * One condition as a Gravity Forms field filter.
	 *
	 * @param array<string,string> $condition Condition.
	 * @param Subject              $user      User.
	 * @return array<string,string>
	 */
	public static function filter( array $condition, Subject $user ): array {
		global $wpdb;
		$value = (string) $condition['value'];
		if ( Validator::CURRENT_USER === $value ) {
			$value = (string) $user->id;
		}
		$operator = (string) $condition['operator'];
		switch ( $operator ) {
			case 'starts_with':
				$operator = 'like';
				$value    = $wpdb->esc_like( $value ) . '%';
				break;
			case 'ends_with':
				$operator = 'like';
				$value    = '%' . $wpdb->esc_like( $value );
				break;
		}
		return array(
			'key'      => (string) $condition['field'],
			'operator' => $operator,
			'value'    => $value,
		);
	}

	/**
	 * Every entry ID of the form, whatever its status.
	 *
	 * @param int $form_id Form ID.
	 * @return array<int,int>
	 */
	private function all_ids( int $form_id ): array {
		return $this->ids( $form_id, array() );
	}

	/**
	 * Entry IDs matching search criteria, across all statuses (active, spam, trash).
	 *
	 * @param int                 $form_id  Form ID.
	 * @param array<string,mixed> $criteria Search criteria.
	 * @return array<int,int>
	 */
	private function ids( int $form_id, array $criteria ): array {
		if ( ! class_exists( '\GFAPI' ) ) {
			return array();
		}
		$ids = array();
		foreach ( array( 'active', 'spam', 'trash' ) as $status ) {
			$criteria['status'] = $status;
			$found              = \GFAPI::get_entry_ids( $form_id, $criteria );
			if ( is_array( $found ) ) {
				$ids = array_merge( $ids, $found );
			}
		}
		return array_map( 'intval', $ids );
	}

	/**
	 * Forgets cached results.
	 */
	public function flush(): void {
		$this->cache = array();
	}
}
