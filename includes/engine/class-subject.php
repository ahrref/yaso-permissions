<?php
/**
 * The user a permission check is about.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Engine;

defined( 'ABSPATH' ) || exit;

/**
 * User ID and roles, and whether a rule targets them.
 */
final class Subject {

	/**
	 * Constructor.
	 *
	 * @param int               $id    User ID (0 = visitor).
	 * @param array<int,string> $roles Role slugs.
	 */
	public function __construct( public readonly int $id, public readonly array $roles ) {}

	/**
	 * From a WP_User.
	 *
	 * @param \WP_User $user User.
	 */
	public static function from_user( \WP_User $user ): self {
		return new self( (int) $user->ID, array_values( array_map( 'strval', (array) $user->roles ) ) );
	}

	/**
	 * The current user.
	 */
	public static function current(): self {
		return self::from_user( wp_get_current_user() );
	}

	/**
	 * Whether a rule applies to this user.
	 *
	 * @param array<string,mixed> $rule Rule with target_type, operator and targets.
	 */
	public function matches( array $rule ): bool {
		if ( $this->id <= 0 || empty( $rule['targets'] ) ) {
			return false;
		}
		if ( 'role' === $rule['target_type'] ) {
			$hit = (bool) array_intersect( $this->roles, (array) $rule['targets'] );
		} elseif ( 'user' === $rule['target_type'] ) {
			$hit = in_array( $this->id, array_map( 'intval', (array) $rule['targets'] ), true );
		} else {
			return false;
		}
		return 'is_not' === $rule['operator'] ? ! $hit : $hit;
	}
}
