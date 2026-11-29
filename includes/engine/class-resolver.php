<?php
/**
 * Form permission resolution. Deny always wins.
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Engine;

use Yaso\Permissions\Rules\Repository;

defined( 'ABSPATH' ) || exit;

/**
 * Works out what a user may do with a form.
 *
 * For a user, a form and a permission:
 * - every rule of the form that targets the user is considered, whatever its position;
 * - if any of them denies the permission, it is denied;
 * - otherwise, if any of them allows it, it is allowed;
 * - otherwise the user's normal WordPress capability decides ("inherit").
 */
final class Resolver {

	/**
	 * Per-request cache.
	 *
	 * @var array<string,bool|null>
	 */
	private array $cache = array();

	/**
	 * Constructor.
	 *
	 * @param Repository $rules Rule storage.
	 */
	public function __construct( private Repository $rules ) {}

	/**
	 * Decision of the rules alone.
	 *
	 * @param Subject $user    User.
	 * @param int     $form_id Form ID.
	 * @param string  $key     Permission key.
	 * @return bool|null True allowed, false denied, null no rule says anything.
	 */
	public function decide( Subject $user, int $form_id, string $key ): ?bool {
		$cache_key = $user->id . '|' . $form_id . '|' . $key;
		if ( array_key_exists( $cache_key, $this->cache ) ) {
			return $this->cache[ $cache_key ];
		}
		$decision = null;
		foreach ( $this->rules->get( $form_id, 'form' ) as $rule ) {
			if ( ! $user->matches( $rule ) ) {
				continue;
			}
			$state = $rule['caps'][ $key ] ?? null;
			if ( 'deny' === $state ) {
				$decision = false;
				break;
			}
			if ( 'allow' === $state ) {
				$decision = true;
			}
		}
		$this->cache[ $cache_key ] = $decision;
		return $decision;
	}

	/**
	 * Final answer for one form: the rules' decision, or the user's own capability.
	 *
	 * @param Subject $user    User.
	 * @param int     $form_id Form ID.
	 * @param string  $key     Permission key.
	 * @param bool    $base    What WordPress would answer without this plugin.
	 */
	public function can( Subject $user, int $form_id, string $key, bool $base ): bool {
		return $this->decide( $user, $form_id, $key ) ?? $base;
	}

	/**
	 * Answer when no single form is concerned (menus, lists): true when the user may do it
	 * on at least one form.
	 *
	 * @param Subject        $user     User.
	 * @param string         $key      Permission key.
	 * @param bool           $base     What WordPress would answer without this plugin.
	 * @param array<int,int> $form_ids Forms to consider.
	 */
	public function can_any( Subject $user, string $key, bool $base, array $form_ids ): bool {
		foreach ( $form_ids as $form_id ) {
			if ( $this->can( $user, (int) $form_id, $key, $base ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Forms on which the user may do something.
	 *
	 * @param Subject            $user     User.
	 * @param array<string,bool> $keys     Permission key => base answer.
	 * @param array<int,int>     $form_ids Forms to consider.
	 * @return array<int,int>
	 */
	public function forms_with_any( Subject $user, array $keys, array $form_ids ): array {
		$out = array();
		foreach ( $form_ids as $form_id ) {
			foreach ( $keys as $key => $base ) {
				if ( $this->can( $user, (int) $form_id, $key, $base ) ) {
					$out[] = (int) $form_id;
					break;
				}
			}
		}
		return $out;
	}

	/**
	 * Forgets cached answers.
	 */
	public function flush(): void {
		$this->cache = array();
	}
}
