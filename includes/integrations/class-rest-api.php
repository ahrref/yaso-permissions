<?php
/**
 * Applies the rules to the Gravity Forms REST API (gf/v2).
 *
 * @package Yaso_Permissions
 */

namespace Yaso\Permissions\Integrations;

use WP_Error;
use WP_REST_Request;
use Yaso\Permissions\Engine\Entry_Scope;
use Yaso\Permissions\Engine\Request_Context;
use Yaso\Permissions\Engine\Subject;
use Yaso\Permissions\Enforcement\Admin_Guard;
use Yaso\Permissions\Enforcement\Capability_Filter;
use Yaso\Permissions\Enforcement\Entry_Guard;
use Yaso\Permissions\Plugin;
use Yaso\Permissions\Rules\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Before Gravity Forms' own permission callbacks run, the form the route is about is worked out
 * (from the URL, or from the entry, feed or note it names), named entries are checked, and entry
 * searches are narrowed. After the callbacks, collections are filtered again as a safety net.
 */
final class Rest_Api {

	const NS = '/gf/v2/';

	/**
	 * Always available with Gravity Forms.
	 */
	public static function available(): bool {
		return true;
	}

	/**
	 * Registers hooks.
	 */
	public static function init(): void {
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'before' ), 5, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'after' ), 999, 3 );
	}

	/**
	 * Sets the context and refuses what the rules do not allow.
	 *
	 * @param mixed           $response Response so far.
	 * @param array<mixed>    $handler  Route handler.
	 * @param WP_REST_Request $request  Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return mixed
	 */
	public static function before( $response, $handler, $request ) {
		if ( ! $request instanceof WP_REST_Request || ! str_starts_with( $request->get_route(), self::NS ) || is_wp_error( $response ) ) {
			return $response;
		}
		$route = substr( $request->get_route(), strlen( self::NS ) );
		// Public form submissions are governed by the form itself, not by user permissions.
		if ( preg_match( '#^forms/\d+/submissions#', $route ) ) {
			return $response;
		}
		$subject = Admin_Guard::restricted_user();
		if ( ! $subject ) {
			return $response;
		}

		$params   = $request->get_url_params();
		$form_id  = (int) ( $params['form_id'] ?? 0 );
		$entry_id = (int) ( $params['entry_id'] ?? 0 );
		if ( ! $form_id && preg_match( '#^forms/(\d+)$#', $route, $m ) ) {
			$form_id = (int) $m[1];
		}
		if ( ! $entry_id && preg_match( '#^entries/(\d+)$#', $route, $m ) ) {
			$entry_id = (int) $m[1];
		}
		$conflict = false;
		if ( isset( $params['feed_id'] ) ) {
			$feed    = \GFAPI::get_feed( (int) $params['feed_id'] );
			$owner   = is_array( $feed ) ? (int) ( $feed['form_id'] ?? 0 ) : 0;
			$form_id = $owner;
			if ( ! $owner ) {
				return self::forbidden();
			}
		}
		if ( isset( $params['note_id'] ) ) {
			$entry_id = Entry_Guard::note_entry( (int) $params['note_id'] );
			if ( ! $entry_id ) {
				return self::forbidden();
			}
		}
		if ( $entry_id ) {
			$owner = Request_Context::entry_form( $entry_id );
			if ( ! $owner || ( $form_id && $owner !== $form_id ) ) {
				$conflict = true;
			} else {
				$form_id = $owner;
			}
		}
		Plugin::context()->set_rest( $form_id, $entry_id, $conflict );
		if ( $conflict ) {
			return self::forbidden();
		}
		if ( $entry_id && ! Plugin::entries()->can_see( $subject, $form_id, $entry_id ) ) {
			return self::forbidden();
		}

		// Entry bodies that name a form (create, update) must not switch forms.
		$body_form = (int) ( $request->get_param( 'form_id' ) ?? 0 );
		if ( $body_form && $form_id && $body_form !== $form_id ) {
			return self::forbidden();
		}

		if ( 'GET' === $request->get_method() && preg_match( '#^(forms/\d+/)?entries$#', $route ) ) {
			return self::narrow_entry_search( $request, $subject, $form_id, $response );
		}
		return $response;
	}

	/**
	 * Narrows entry searches to what the user may read.
	 *
	 * @param WP_REST_Request $request  Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @param Subject         $subject  User.
	 * @param int             $form_id  Form in the URL (0 = all forms).
	 * @param mixed           $response Response so far.
	 * @return mixed
	 */
	private static function narrow_entry_search( WP_REST_Request $request, Subject $subject, int $form_id, $response ) {
		$user  = wp_get_current_user();
		$base  = Capability_Filter::base_capability( $user, 'gravityforms_view_entries' );
		$asked = $form_id ? array( $form_id ) : array_filter( array_map( 'absint', (array) ( $request->get_param( 'form_ids' ) ?? array() ) ) );
		if ( ! $asked ) {
			$asked = Capability_Filter::form_ids();
		}
		$allowed = array();
		foreach ( $asked as $id ) {
			if ( Plugin::resolver()->can( $subject, (int) $id, 'gravityforms_view_entries', $base ) ) {
				$allowed[] = (int) $id;
			}
		}
		if ( ! $allowed ) {
			return self::forbidden();
		}
		$restricted = array_values( array_filter( $allowed, static fn( $id ) => Plugin::entries()->is_restricted( $subject, $id ) ) );
		if ( count( $allowed ) > 1 ) {
			// Several forms at once: forms limited by entry rules are left out.
			$allowed = array_values( array_diff( $allowed, $restricted ) );
			if ( ! $allowed ) {
				return self::forbidden();
			}
			$request->set_param( 'form_ids', $allowed );
			return $response;
		}
		$only = $allowed[0];
		if ( ! $form_id ) {
			$request->set_param( 'form_ids', array( $only ) );
		}
		if ( $restricted ) {
			$search = $request->get_param( 'search' );
			if ( is_string( $search ) ) {
				$search = json_decode( urldecode( stripslashes( $search ) ), true );
			}
			$search = is_array( $search ) ? $search : array();
			$ids    = (array) Plugin::entries()->visible_ids( $subject, $only );
			$request->set_param( 'search', Entry_Scope::and_ids( $search, $ids, $only ) );
		}
		return $response;
	}

	/**
	 * Safety net on collections: removes forms, entries, feeds and notes the user may not see.
	 *
	 * @param mixed           $response Response.
	 * @param array<mixed>    $handler  Handler.
	 * @param WP_REST_Request $request  Request.
	 * @phpstan-param WP_REST_Request<array<string,mixed>> $request
	 * @return mixed
	 */
	public static function after( $response, $handler, $request ) {
		if ( ! $request instanceof WP_REST_Request || ! str_starts_with( $request->get_route(), self::NS ) || ! $response instanceof \WP_REST_Response || 'GET' !== $request->get_method() ) {
			return $response;
		}
		$subject = Admin_Guard::restricted_user();
		if ( ! $subject ) {
			return $response;
		}
		$route = substr( $request->get_route(), strlen( self::NS ) );
		$data  = $response->get_data();
		if ( ! is_array( $data ) ) {
			return $response;
		}
		$user = wp_get_current_user();

		if ( 'forms' === $route ) {
			$visible = (array) Admin_Guard::visible_forms();
			$data    = array_filter( $data, static fn( $form, $key ) => in_array( (int) ( is_array( $form ) ? ( $form['id'] ?? $key ) : $key ), $visible, true ), ARRAY_FILTER_USE_BOTH );
		} elseif ( 'feeds' === $route || preg_match( '#^forms/\d+/feeds$#', $route ) ) {
			$base = Capability_Filter::base_capability( $user, Capabilities::EDIT_SETTINGS );
			$data = array_values( array_filter( $data, static fn( $feed ) => is_array( $feed ) && Plugin::resolver()->can( $subject, (int) ( $feed['form_id'] ?? 0 ), Capabilities::EDIT_SETTINGS, $base ) ) );
		} elseif ( 'notes' === $route || preg_match( '#^entries/\d+/notes$#', $route ) ) {
			$base = Capability_Filter::base_capability( $user, 'gravityforms_view_entry_notes' );
			$data = array_filter(
				$data,
				static function ( $note ) use ( $subject, $base ) {
					$entry_id = (int) ( is_array( $note ) ? ( $note['entry_id'] ?? 0 ) : ( $note->entry_id ?? 0 ) );
					$form_id  = Request_Context::entry_form( $entry_id );
					return $form_id && Plugin::entries()->can_see( $subject, $form_id, $entry_id ) && Plugin::resolver()->can( $subject, $form_id, 'gravityforms_view_entry_notes', $base );
				}
			);
		} elseif ( preg_match( '#^(forms/\d+/)?entries$#', $route ) ) {
			$data = self::filter_entries( $data, $subject );
		} else {
			return $response;
		}
		$response->set_data( $data );
		return $response;
	}

	/**
	 * Removes entries the user may not reach, in both response shapes.
	 *
	 * @param array<mixed> $data    Response data.
	 * @param Subject      $subject User.
	 * @return array<mixed>
	 */
	private static function filter_entries( array $data, Subject $subject ): array {
		$keep = static function ( $entry ) use ( $subject ): bool {
			if ( ! is_array( $entry ) || empty( $entry['id'] ) ) {
				return false;
			}
			$form_id = Request_Context::entry_form( (int) $entry['id'] );
			return $form_id > 0 && Plugin::entries()->can_see( $subject, $form_id, (int) $entry['id'] )
				&& Plugin::resolver()->can( $subject, $form_id, 'gravityforms_view_entries', Capability_Filter::base_capability( wp_get_current_user(), 'gravityforms_view_entries' ) );
		};
		if ( isset( $data['entries'] ) && is_array( $data['entries'] ) ) {
			$before          = count( $data['entries'] );
			$data['entries'] = array_values( array_filter( $data['entries'], $keep ) );
			if ( isset( $data['total_count'] ) ) {
				$data['total_count'] = max( 0, (int) $data['total_count'] - ( $before - count( $data['entries'] ) ) );
			}
			return $data;
		}
		return array_filter( $data, $keep );
	}

	/**
	 * Generic refusal (no detail about why).
	 */
	private static function forbidden(): WP_Error {
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'yaso-permissions' ), array( 'status' => rest_authorization_required_code() ) );
	}
}
