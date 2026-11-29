<?php
/**
 * Client for the AHM licensing server (https://ahm.mero.pw): license state and licensed updates.
 *
 * Loaded only when the administrator switches licensed updates on. Until then the plugin makes no
 * outside connection.
 *
 * - The license key is typed once, sent to AHM over HTTPS and never stored on this site.
 * - AHM answers with an opaque activation token (stored encrypted with a key derived from this site's
 *   salts) and a signed license token (ES256). The signed token is verified locally with the public key
 *   below on every use: it cannot be forged or extended without AHM's private key.
 * - The token is bound to the product, this site's domain and a random instance id; it is refreshed daily.
 * - Updates are offered only while the license is active, and a package is installed only when its
 *   SHA-256 matches the value signed by AHM.
 * What happens to the product's features when the license is not active is decided by the product,
 * not by this class.
 *
 * @package   Yaso_Permissions
 * @copyright 2026 mero Tec solution service company (https://mero.pw/).
 * @license   GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Yaso_Update_Client' ) ) :

	/**
	 * License + update client for one product.
	 */
	final class Yaso_Update_Client {

		const SERVER = 'https://ahm.mero.pw/api/v1/';
		const ISSUER = 'ahm.mero.pw';
		const HOST   = 'ahm.mero.pw';

		/** AHM public key (ES256 / P-256). It only verifies signatures; it cannot create them. */
		const PUBLIC_KEY = "-----BEGIN PUBLIC KEY-----\nMFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEQFBeSS5A3BUnavyuoMd1t9wHvKrz\n9ZopvkBvBZPgHmkFRiI8G2YoCKLwpGIj6V/M53KhAP0C7t/Nz5HeF7f5OQ==\n-----END PUBLIC KEY-----\n";

		/**
		 * Product configuration: type (plugin|theme), product, name, version, dir, id (plugin basename
		 * or theme stylesheet), prefix (option prefix), page (admin URL of the license screen).
		 *
		 * @var array<string,string>
		 */
		private $c;

		/**
		 * Per-request cache of status().
		 *
		 * @var array|null
		 */
		private $status = null;

		/**
		 * Constructor: registers the hooks.
		 *
		 * @param array<string,string> $config Product configuration.
		 */
		public function __construct( array $config ) {
			$this->c = $config;
			add_action( $this->k( 'license_check' ), array( $this, 'scheduled_refresh' ) );
			add_action( 'init', array( $this, 'schedule' ) );
			add_action( 'admin_init', array( $this, 'maybe_refresh' ) );
			add_action( 'admin_post_' . $this->k( 'license' ), array( $this, 'handle_post' ) );
			add_filter( 'update_' . $this->c['type'] . 's_' . self::HOST, array( $this, 'filter_update' ), 10, 3 );
			add_filter( 'upgrader_pre_download', array( $this, 'download' ), 10, 2 );
			add_action( 'upgrader_process_complete', array( $this, 'flush' ) );
			add_filter( 'upgrader_install_package_result', array( $this, 'installed' ), 10, 2 );
			add_action( 'init', array( $this, 'track_version' ), 20 );
		}

		/**
		 * Prefixed option / hook name.
		 *
		 * @param string $name Name.
		 * @return string
		 */
		private function k( $name ) {
			return $this->c['prefix'] . '_' . $name;
		}

		/* ----------------------------------------------------------------- state */

		/**
		 * Whether the license is active.
		 *
		 * @return bool
		 */
		public function is_active() {
			return 'active' === $this->status()['state'];
		}

		/**
		 * State derived only from the signed token: active, inactive (no license), expired, suspended,
		 * revoked, scheduled, stale (not validated for too long), mismatch (another site), invalid.
		 *
		 * @return array{state:string,claims:array|null,data:array}
		 */
		public function status() {
			if ( null === $this->status ) {
				$data   = $this->data();
				$claims = '' !== $data['token'] ? $this->verify( $data['token'] ) : null;
				$this->status = array(
					'state'  => '' !== $data['token'] ? $this->state_from_claims( $claims ) : 'inactive',
					'claims' => $claims,
					'data'   => $data,
				);
			}
			return $this->status;
		}

		/**
		 * Map verified claims to a state.
		 *
		 * @param array|null $c Claims.
		 * @return string
		 */
		private function state_from_claims( $c ) {
			if ( ! is_array( $c ) || 'pkg' === ( $c['typ'] ?? '' ) || self::ISSUER !== ( $c['iss'] ?? '' ) || $this->c['product'] !== ( $c['prd'] ?? '' ) ) {
				return 'invalid';
			}
			if ( ! hash_equals( (string) ( $c['ins'] ?? '' ), hash( 'sha256', $this->instance_id() ) ) || $this->domain() !== ( $c['dom'] ?? '' ) ) {
				return 'mismatch';
			}
			$sta = (string) ( $c['sta'] ?? '' );
			if ( in_array( $sta, array( 'suspended', 'revoked' ), true ) ) {
				return $sta;
			}
			if ( 'active' !== $sta ) {
				return 'invalid';
			}
			$now = time();
			if ( $now < (int) ( $c['nbf_lic'] ?? 0 ) ) {
				return 'scheduled';
			}
			if ( $now >= (int) ( $c['exp_lic'] ?? 0 ) ) {
				return 'expired';
			}
			return $now >= (int) ( $c['exp'] ?? 0 ) ? 'stale' : 'active';
		}

		/**
		 * Stored license data with defaults.
		 *
		 * @return array
		 */
		public function data() {
			$d = get_option( $this->k( 'license' ), array() );
			return array_merge(
				array(
					'activation' => '',
					'token'      => '',
					'key_hint'   => '',
					'checked_at' => 0,
					'error'      => '',
				),
				is_array( $d ) ? $d : array()
			);
		}

		/**
		 * Persist license data.
		 *
		 * @param array $data Data.
		 */
		private function save( array $data ) {
			update_option( $this->k( 'license' ), $data, true );
			$this->status = null;
		}

		/* ----------------------------------------------------------------- server calls */

		/**
		 * Activate with a license key.
		 *
		 * @param string $key License key as typed by the administrator.
		 * @return true|WP_Error
		 */
		public function activate( $key ) {
			$key = strtoupper( preg_replace( '/[^A-Za-z0-9-]/', '', (string) $key ) );
			if ( strlen( $key ) < 10 || strlen( $key ) > 64 ) {
				return new WP_Error( 'invalid_license', $this->message( 'invalid_license' ) );
			}
			$res = $this->request(
				'activate',
				array(
					'license_key' => $key,
					'instance_id' => $this->instance_id(),
					'domain'      => $this->domain(),
					'product'     => $this->c['product'],
					'app_version' => $this->c['version'],
					'integrity'   => $this->integrity(),
				)
			);
			if ( is_wp_error( $res ) ) {
				$this->remember_error( $res->get_error_code() );
				return $res;
			}
			$claims = $this->verify( (string) ( $res['token'] ?? '' ) );
			if ( 'active' !== $this->state_from_claims( $claims ) || ! preg_match( '/^[a-f0-9]{64}$/', (string) ( $res['activation_token'] ?? '' ) ) ) {
				$this->remember_error( 'bad_response' );
				return new WP_Error( 'bad_response', $this->message( 'bad_response' ) );
			}
			$this->save(
				array(
					'activation' => $this->encrypt( $res['activation_token'] ),
					'token'      => (string) $res['token'],
					'key_hint'   => substr( $key, -5 ),
					'checked_at' => time(),
					'error'      => '',
				)
			);
			$this->schedule();
			$this->flush();
			return true;
		}

		/**
		 * Re-validate with the server. A network problem keeps the current token (valid for a limited
		 * time); an answer that the activation is gone clears it.
		 *
		 * @return true|WP_Error
		 */
		public function refresh() {
			$data       = $this->data();
			$activation = $this->decrypt( $data['activation'] );
			if ( '' === $activation ) {
				return new WP_Error( 'not_activated', $this->message( 'not_activated' ) );
			}
			$res                = $this->request(
				'validate',
				array(
					'activation_token' => $activation,
					'instance_id'      => $this->instance_id(),
					'domain'           => $this->domain(),
					'app_version'      => $this->c['version'],
					'integrity'        => $this->integrity(),
				)
			);
			$data['checked_at'] = time();
			if ( is_wp_error( $res ) ) {
				if ( 'activation_invalid' === $res->get_error_code() ) {
					$data['activation'] = '';
					$data['token']      = '';
				}
				$data['error'] = $res->get_error_code();
				$this->save( $data );
				return $res;
			}
			if ( null === $this->verify( (string) ( $res['token'] ?? '' ) ) ) {
				$data['error'] = 'bad_response';
				$this->save( $data );
				return new WP_Error( 'bad_response', $this->message( 'bad_response' ) );
			}
			$data['token'] = (string) $res['token'];
			$data['error'] = '';
			$this->save( $data );
			return true;
		}

		/**
		 * Release this site's activation. Local data is cleared even if the server cannot be reached.
		 *
		 * @return true|WP_Error
		 */
		public function deactivate() {
			$activation = $this->decrypt( $this->data()['activation'] );
			$res        = true;
			if ( '' !== $activation ) {
				$res = $this->request(
					'deactivate',
					array(
						'activation_token' => $activation,
						'instance_id'      => $this->instance_id(),
					)
				);
			}
			$this->save(
				array(
					'activation' => '',
					'token'      => '',
					'key_hint'   => '',
					'checked_at' => time(),
					'error'      => '',
				)
			);
			wp_clear_scheduled_hook( $this->k( 'license_check' ) );
			$this->flush();
			return is_wp_error( $res ) && 'activation_invalid' !== $res->get_error_code() ? $res : true;
		}

		/**
		 * POST JSON to the licensing server.
		 *
		 * @param string $action Endpoint.
		 * @param array  $body   Payload.
		 * @param array  $args   Extra wp_remote_post args.
		 * @return array|WP_Error Decoded body on success.
		 */
		private function request( $action, array $body, array $args = array() ) {
			$response = wp_remote_post(
				self::SERVER . $action,
				array_merge(
					array(
						'timeout'     => 20,
						'redirection' => 0,
						'headers'     => array(
							'Content-Type' => 'application/json',
							'Accept'       => 'application/json',
						),
						'body'        => wp_json_encode( $body ),
						'user-agent'  => $this->c['product'] . '/' . $this->c['version'] . '; WordPress',
					),
					$args
				)
			);
			if ( is_wp_error( $response ) ) {
				return new WP_Error( 'unreachable', $this->message( 'unreachable' ) );
			}
			$code = (int) wp_remote_retrieve_response_code( $response );
			if ( ! empty( $args['stream'] ) ) {
				return 200 === $code ? array( 'ok' => true ) : new WP_Error( 'download_failed', $this->message( 'download_failed' ) );
			}
			$json = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( ! is_array( $json ) ) {
				return new WP_Error( 'bad_response', $this->message( 'bad_response' ) );
			}
			if ( 200 !== $code || empty( $json['ok'] ) ) {
				$err = isset( $json['error'] ) && is_string( $json['error'] ) ? sanitize_key( $json['error'] ) : 'bad_response';
				return new WP_Error( $err, $this->message( $err ) );
			}
			return $json;
		}

		/* ----------------------------------------------------------------- signatures, identity, secrets */

		/**
		 * Verify an AHM token (ahm1.<payload>.<signature>) and return its claims.
		 *
		 * @param string $token Token.
		 * @return array|null Claims, or null if the signature is not valid.
		 */
		public function verify( $token ) {
			$parts = explode( '.', (string) $token );
			if ( 3 !== count( $parts ) || 'ahm1' !== $parts[0] || ! function_exists( 'openssl_verify' ) ) {
				return null;
			}
			$sig = $this->b64u_decode( $parts[2] );
			$key = openssl_pkey_get_public( self::PUBLIC_KEY );
			if ( '' === $sig || false === $key || 1 !== openssl_verify( 'ahm1.' . $parts[1], $sig, $key, OPENSSL_ALGO_SHA256 ) ) {
				return null;
			}
			$claims = json_decode( $this->b64u_decode( $parts[1] ), true );
			return is_array( $claims ) ? $claims : null;
		}

		/**
		 * Base64url decode.
		 *
		 * @param string $s Input.
		 * @return string
		 */
		private function b64u_decode( $s ) {
			$d = base64_decode( strtr( (string) $s, '-_', '+/' ) . str_repeat( '=', ( 4 - strlen( (string) $s ) % 4 ) % 4 ), true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- token encoding.
			return false === $d ? '' : $d;
		}

		/**
		 * Random per-installation id (never autoloaded, never shown).
		 *
		 * @return string
		 */
		private function instance_id() {
			$id = get_option( $this->k( 'instance_id' ), '' );
			if ( ! is_string( $id ) || ! preg_match( '/^[a-f0-9]{64}$/', $id ) ) {
				$id = bin2hex( random_bytes( 32 ) );
				delete_option( $this->k( 'instance_id' ) );
				add_option( $this->k( 'instance_id' ), $id, '', false );
			}
			return $id;
		}

		/**
		 * This site's host name (and port, if any), lower case.
		 *
		 * @return string
		 */
		private function domain() {
			$parts = wp_parse_url( home_url() );
			$host  = strtolower( (string) ( $parts['host'] ?? '' ) );
			return isset( $parts['port'] ) ? $host . ':' . (int) $parts['port'] : $host;
		}

		/**
		 * Encryption key derived from this site's secret salts.
		 *
		 * @return string
		 */
		private function cipher_key() {
			return hash_hmac( 'sha256', $this->c['prefix'] . '-license-v1', wp_salt( 'auth' ), true );
		}

		/**
		 * AES-256-GCM encrypt.
		 *
		 * @param string $plain Plain text.
		 * @return string
		 */
		private function encrypt( $plain ) {
			$iv  = random_bytes( 12 );
			$tag = '';
			$c   = openssl_encrypt( $plain, 'aes-256-gcm', $this->cipher_key(), OPENSSL_RAW_DATA, $iv, $tag );
			return false === $c ? '' : base64_encode( $iv . $tag . $c ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- binary storage.
		}

		/**
		 * AES-256-GCM decrypt ('' when missing or tampered).
		 *
		 * @param string $blob Stored value.
		 * @return string
		 */
		private function decrypt( $blob ) {
			$b = base64_decode( (string) $blob, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- binary storage.
			if ( false === $b || strlen( $b ) < 29 ) {
				return '';
			}
			$p = openssl_decrypt( substr( $b, 28 ), 'aes-256-gcm', $this->cipher_key(), OPENSSL_RAW_DATA, substr( $b, 0, 12 ), substr( $b, 12, 16 ) );
			return false === $p ? '' : $p;
		}

		/**
		 * Manifest of the product's own files, so AHM can tell whether they differ from the release.
		 *
		 * @return array{root:string,version:string}
		 */
		private function integrity() {
			$base  = wp_normalize_path( untrailingslashit( $this->c['dir'] ) ) . '/';
			$files = array();
			$it    = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $this->c['dir'], FilesystemIterator::SKIP_DOTS ) );
			foreach ( $it as $file ) {
				if ( ! $file->isFile() ) {
					continue;
				}
				$rel = substr( wp_normalize_path( $file->getPathname() ), strlen( $base ) );
				if ( preg_match( '/(^|\/)(error_log|\.DS_Store|Thumbs\.db)$/', $rel ) ) {
					continue;
				}
				$files[ $rel ] = (string) hash_file( 'sha256', $file->getPathname() );
			}
			ksort( $files, SORT_STRING );
			$lines = '';
			foreach ( $files as $path => $hash ) {
				$lines .= $path . "\0" . $hash . "\n";
			}
			return array(
				'root'    => hash( 'sha256', $lines ),
				'version' => $this->c['version'],
			);
		}

		/* ----------------------------------------------------------------- scheduling */

		/**
		 * Daily validation while an activation exists.
		 */
		public function schedule() {
			if ( '' !== $this->data()['activation'] && ! wp_next_scheduled( $this->k( 'license_check' ) ) ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', $this->k( 'license_check' ) );
			}
		}

		/**
		 * Cron callback.
		 */
		public function scheduled_refresh() {
			if ( '' !== $this->data()['activation'] ) {
				$this->refresh();
			}
		}

		/**
		 * Fallback where WP-Cron does not run: validate from wp-admin when the last check is older than a
		 * day (at most once per hour).
		 */
		public function maybe_refresh() {
			$data = $this->data();
			if ( '' === $data['activation'] || wp_doing_ajax() || (int) $data['checked_at'] > time() - DAY_IN_SECONDS || get_transient( $this->k( 'license_lock' ) ) ) {
				return;
			}
			set_transient( $this->k( 'license_lock' ), 1, HOUR_IN_SECONDS );
			$this->refresh();
		}

		/**
		 * Remember the last error without touching the token.
		 *
		 * @param string $code Error code.
		 */
		private function remember_error( $code ) {
			$data          = $this->data();
			$data['error'] = sanitize_key( $code );
			$this->save( $data );
		}

		/* ----------------------------------------------------------------- updates */

		/**
		 * Forget the cached update information.
		 */
		public function flush() {
			delete_site_transient( $this->k( 'update_info' ) );
		}

		/**
		 * Latest release information from AHM (cached). Null when unlicensed or unavailable.
		 *
		 * @param bool $force Skip the cache.
		 * @return array|null
		 */
		private function info( $force = false ) {
			if ( ! $this->is_active() ) {
				return null;
			}
			$cached = get_site_transient( $this->k( 'update_info' ) );
			if ( ! $force && is_array( $cached ) && ( $cached['for'] ?? '' ) === $this->c['version'] ) {
				return $cached['info'] ?? null;
			}
			$info = $this->fetch();
			set_site_transient(
				$this->k( 'update_info' ),
				array(
					'for'  => $this->c['version'],
					'info' => $info,
				),
				$info ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS
			);
			return $info;
		}

		/**
		 * Credentials for update requests.
		 *
		 * @return array|null
		 */
		private function auth() {
			$activation = $this->decrypt( $this->data()['activation'] );
			return '' === $activation ? null : array(
				'activation_token' => $activation,
				'instance_id'      => $this->instance_id(),
				'domain'           => $this->domain(),
				'product'          => $this->c['product'],
			);
		}

		/**
		 * Ask AHM for the latest release. An update is offered only when AHM signed the package's
		 * fingerprint for this product and version.
		 *
		 * @return array|null
		 */
		private function fetch() {
			$auth = $this->auth();
			if ( ! $auth ) {
				return null;
			}
			$res = $this->request( 'update-check', $auth + array( 'version' => $this->c['version'] ) );
			if ( is_wp_error( $res ) || ! isset( $res['version'] ) || ! preg_match( '/^\d+(\.\d+){1,3}$/', (string) $res['version'] ) ) {
				return null;
			}
			$info = array(
				'version'      => (string) $res['version'],
				'update'       => ! empty( $res['update'] ),
				'requires'     => isset( $res['requires'] ) ? (string) $res['requires'] : '',
				'requires_php' => isset( $res['requires_php'] ) ? (string) $res['requires_php'] : '',
				'tested'       => isset( $res['tested'] ) ? (string) $res['tested'] : '',
				'sha256'       => '',
			);
			if ( $info['update'] ) {
				$claims = $this->verify( (string) ( $res['signature'] ?? '' ) );
				$sha    = strtolower( (string) ( $res['sha256'] ?? '' ) );
				$signed = is_array( $claims )
					&& 'pkg' === ( $claims['typ'] ?? '' )
					&& $this->c['product'] === ( $claims['prd'] ?? '' )
					&& (string) ( $claims['ver'] ?? '' ) === $info['version']
					&& preg_match( '/^[a-f0-9]{64}$/', $sha )
					&& hash_equals( (string) ( $claims['sha'] ?? '' ), $sha );
				if ( ! $signed ) {
					return null;
				}
				$info['sha256'] = $sha;
			}
			return $info;
		}

		/**
		 * Marker URL of a package: download() intercepts it and fetches the package with an
		 * authenticated POST.
		 *
		 * @return string
		 */
		private function marker() {
			return self::SERVER . 'download?p=' . rawurlencode( $this->c['product'] ) . '&v=';
		}

		/**
		 * Answer WordPress' update check for this plugin / theme.
		 *
		 * @param array|false $update Update data.
		 * @param array       $data   Headers.
		 * @param string      $id     Plugin file or theme stylesheet.
		 * @return array|false
		 */
		public function filter_update( $update, $data, $id ) {
			if ( $this->c['id'] !== $id ) {
				return $update;
			}
			$info = $this->info();
			if ( ! $info ) {
				return $update;
			}
			$out = array(
				'version'      => $info['version'],
				'url'          => 'https://mero.pw/',
				'package'      => $info['update'] ? $this->marker() . rawurlencode( $info['version'] ) : '',
				'tested'       => $info['tested'],
				'requires'     => $info['requires'],
				'requires_php' => $info['requires_php'],
			);
			$out[ 'theme' === $this->c['type'] ? 'theme' : 'slug' ] = $this->c['product'];
			if ( 'theme' === $this->c['type'] ) {
				$out['theme'] = $this->c['id'];
			}
			return $out;
		}

		/**
		 * Download and verify the package before WordPress unpacks it.
		 *
		 * @param bool|string|WP_Error $reply   Short-circuit value.
		 * @param string               $package Package URL.
		 * @return bool|string|WP_Error Path to the verified zip.
		 */
		public function download( $reply, $package ) {
			$marker = $this->marker();
			if ( false !== $reply || ! is_string( $package ) || 0 !== strpos( $package, $marker ) ) {
				return $reply;
			}
			$version = rawurldecode( substr( $package, strlen( $marker ) ) );
			$info    = $this->info( true );
			$auth    = $this->auth();
			if ( ! $info || ! $auth || ! $info['update'] || $info['version'] !== $version || '' === $info['sha256'] ) {
				return new WP_Error( 'license_required', $this->message( $this->is_active() ? 'updates_unavailable' : 'license_required' ) );
			}
			$tmp = wp_tempnam( $this->c['product'] . '.zip' );
			if ( ! $tmp ) {
				return new WP_Error( 'download_failed', $this->message( 'download_failed' ) );
			}
			$res = $this->request(
				'download',
				$auth + array( 'version' => $version ),
				array(
					'timeout'  => 120,
					'stream'   => true,
					'filename' => $tmp,
				)
			);
			if ( is_wp_error( $res ) ) {
				wp_delete_file( $tmp );
				$this->report( $version, 'failed', 'download_failed' );
				return $res;
			}
			if ( ! hash_equals( $info['sha256'], (string) hash_file( 'sha256', $tmp ) ) ) {
				wp_delete_file( $tmp );
				$this->report( $version, 'failed', 'package_invalid' );
				return new WP_Error( 'package_invalid', $this->message( 'package_invalid' ) );
			}
			return $tmp;
		}

		/* ----------------------------------------------------------------- update outcome */

		/**
		 * Result of unpacking and installing a package of this product. Runs in the version that is
		 * being replaced, so it only records what happened.
		 *
		 * @param array|WP_Error $result     Install result.
		 * @param array          $hook_extra Upgrade context.
		 * @return array|WP_Error The unchanged result.
		 */
		public function installed( $result, $hook_extra = array() ) {
			if ( ! is_array( $hook_extra ) || $this->c['id'] !== ( $hook_extra[ $this->c['type'] ] ?? '' ) ) {
				return $result;
			}
			if ( is_wp_error( $result ) ) {
				$cached = get_site_transient( $this->k( 'update_info' ) );
				$to     = is_array( $cached ) && is_array( $cached['info'] ?? null ) ? (string) ( $cached['info']['version'] ?? '' ) : '';
				$this->report( $to, 'failed', 'install_' . $result->get_error_code() );
				return $result;
			}
			$to = $this->disk_version();
			if ( '' !== $to && $this->c['version'] !== $to ) {
				$state            = $this->update_state();
				$state['pending'] = array(
					'from' => $this->c['version'],
					'to'   => $to,
					'at'   => time(),
				);
				update_option( $this->k( 'update_state' ), $state, true );
			}
			return $result;
		}

		/**
		 * Notice a version change and tell AHM how the update ended: the product now runs a newer
		 * version (it worked), or an update was installed but the site is back on the old files because
		 * WordPress restored them after an error (rolled back). A version that cannot load at all cannot
		 * report; AHM then simply hears nothing.
		 */
		public function track_version() {
			$state = $this->update_state();
			$seen  = (string) ( $state['seen'] ?? '' );
			$pend  = is_array( $state['pending'] ?? null ) ? $state['pending'] : null;
			$now   = (string) $this->c['version'];
			if ( $now !== $seen ) {
				if ( '' !== $seen && version_compare( $now, $seen, '>' ) ) {
					$this->report( $now, 'ok', '', $seen );
				}
				update_option(
					$this->k( 'update_state' ),
					array(
						'seen'    => $now,
						'pending' => null,
					),
					true
				);
				return;
			}
			if ( ! $pend || (string) ( $pend['from'] ?? '' ) !== $now || time() - (int) ( $pend['at'] ?? 0 ) < 10 * MINUTE_IN_SECONDS ) {
				return;
			}
			// Files on disk still carry the new version: only a stale code cache, not a rollback.
			if ( $this->disk_version() === (string) ( $pend['to'] ?? '' ) ) {
				return;
			}
			$state['pending'] = null;
			update_option( $this->k( 'update_state' ), $state, true );
			$this->report( (string) ( $pend['to'] ?? '' ), 'rolled_back', 'reverted' );
		}

		/**
		 * Version in the product's main file on disk (may differ from the loaded code during an update).
		 *
		 * @return string
		 */
		private function disk_version() {
			$file = 'theme' === $this->c['type'] ? get_theme_root( $this->c['id'] ) . '/' . $this->c['id'] . '/style.css' : WP_PLUGIN_DIR . '/' . $this->c['id'];
			if ( ! is_readable( $file ) ) {
				return '';
			}
			$data = get_file_data( $file, array( 'Version' => 'Version' ) );
			return isset( $data['Version'] ) && preg_match( '/^\d+(\.\d+){1,3}$/', (string) $data['Version'] ) ? (string) $data['Version'] : '';
		}

		/**
		 * Stored update state.
		 *
		 * @return array
		 */
		private function update_state() {
			$state = get_option( $this->k( 'update_state' ), array() );
			return is_array( $state ) ? $state : array();
		}

		/**
		 * Tell AHM the outcome of an update. Only the versions, the outcome and a short code are sent.
		 * The request does not wait for an answer and never blocks the site.
		 *
		 * @param string $version Version the update was for.
		 * @param string $outcome ok, failed or rolled_back.
		 * @param string $code    Short machine code of the reason.
		 * @param string $from    Version before the update (defaults to the running one).
		 */
		private function report( $version, $outcome, $code = '', $from = '' ) {
			$auth = $this->auth();
			if ( ! $auth || ! preg_match( '/^\d+(\.\d+){1,3}$/', (string) $version ) ) {
				return;
			}
			$this->request(
				'update-report',
				$auth + array(
					'version' => (string) $version,
					'from'    => '' !== $from ? (string) $from : (string) $this->c['version'],
					'outcome' => (string) $outcome,
					'code'    => substr( str_replace( '-', '_', sanitize_key( $code ) ), 0, 40 ),
				),
				array(
					'timeout'  => 5,
					'blocking' => false,
				)
			);
		}

		/* ----------------------------------------------------------------- admin form */

		/**
		 * Handle the license form (admin-post.php): capability + nonce, then activate / refresh / deactivate.
		 */
		public function handle_post() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( esc_html( 'غير مصرّح.' ), '', array( 'response' => 403 ) );
			}
			check_admin_referer( $this->k( 'license' ) );
			$do = sanitize_key( wp_unslash( $_POST['do'] ?? '' ) );
			if ( 'activate' === $do ) {
				$res = $this->activate( sanitize_text_field( wp_unslash( $_POST['license_key'] ?? '' ) ) );
			} elseif ( 'refresh' === $do ) {
				$res = $this->refresh();
			} elseif ( 'deactivate' === $do ) {
				$res = $this->deactivate();
			} else {
				$res = new WP_Error( 'bad_request', $this->message( 'bad_response' ) );
			}
			set_transient( $this->k( 'license_msg_' . get_current_user_id() ), is_wp_error( $res ) ? array( 'err', $res->get_error_message() ) : array( 'ok', 'تم.' ), 60 );
			wp_safe_redirect( $this->c['page'] );
			exit;
		}

		/**
		 * Print the license box (state + form). Call it inside an admin page, for administrators only.
		 */
		public function render_box() {
			if ( ! current_user_can( 'manage_options' ) ) {
				return;
			}
			$st    = $this->status();
			$state = $st['state'];
			$msg   = get_transient( $this->k( 'license_msg_' . get_current_user_id() ) );
			if ( $msg ) {
				delete_transient( $this->k( 'license_msg_' . get_current_user_id() ) );
				printf( '<div class="notice notice-%s inline"><p>%s</p></div>', 'ok' === $msg[0] ? 'success' : 'error', esc_html( $msg[1] ) );
			}
			echo '<table class="form-table" role="presentation"><tbody>';
			printf( '<tr><th scope="row">%s</th><td><strong>%s</strong></td></tr>', esc_html( 'حالة الترخيص' ), esc_html( $this->state_label( $state ) ) );
			if ( is_array( $st['claims'] ) && ! empty( $st['claims']['exp_lic'] ) ) {
				printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( 'ينتهي في' ), esc_html( wp_date( 'j F Y', (int) $st['claims']['exp_lic'] ) ) );
			}
			if ( '' !== $st['data']['key_hint'] ) {
				printf( '<tr><th scope="row">%s</th><td><code>…%s</code></td></tr>', esc_html( 'المفتاح' ), esc_html( $st['data']['key_hint'] ) );
			}
			if ( $st['data']['checked_at'] ) {
				printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( 'آخر تحقق' ), esc_html( wp_date( 'j F Y، H:i', (int) $st['data']['checked_at'] ) ) );
			}
			if ( '' !== $st['data']['error'] ) {
				printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( 'آخر خطأ' ), esc_html( $this->message( $st['data']['error'] ) ) );
			}
			echo '</tbody></table>';
			printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );
			printf( '<input type="hidden" name="action" value="%s">', esc_attr( $this->k( 'license' ) ) );
			wp_nonce_field( $this->k( 'license' ) );
			if ( '' === $st['data']['activation'] ) {
				printf( '<p><label for="%1$s">%2$s</label><br><input type="text" id="%1$s" name="license_key" class="regular-text" dir="ltr" autocomplete="off" required></p>', esc_attr( $this->k( 'key' ) ), esc_html( 'مفتاح الترخيص' ) );
				echo '<input type="hidden" name="do" value="activate">';
				submit_button( 'تفعيل الترخيص' );
			} else {
				echo '<p><button class="button button-primary" name="do" value="refresh">' . esc_html( 'تحقّق الآن' ) . '</button> ';
				echo '<button class="button" name="do" value="deactivate">' . esc_html( 'إلغاء تفعيل هذا الموقع' ) . '</button></p>';
			}
			echo '</form>';
		}

		/* ----------------------------------------------------------------- messages */

		/**
		 * Human message for an error code (whitelisted; server text is never echoed).
		 *
		 * @param string $code Code.
		 * @return string
		 */
		public function message( $code ) {
			$m = array(
				'invalid_license'     => 'مفتاح الترخيص غير صالح لهذا المنتج.',
				'license_expired'     => 'انتهت صلاحية الترخيص. يلزم تجديده.',
				'license_suspended'   => 'الترخيص موقوف. تواصل مع mero Tec.',
				'license_revoked'     => 'الترخيص ملغى.',
				'license_scheduled'   => 'الترخيص لم يبدأ بعد.',
				'activation_limit'    => 'الترخيص مفعّل على موقع آخر. ألغِ تفعيله هناك أولاً.',
				'activation_invalid'  => 'تفعيل هذا الموقع لم يعد صالحاً. أدخل مفتاح الترخيص من جديد.',
				'rate_limited'        => 'محاولات كثيرة. حاول لاحقاً.',
				'unreachable'         => 'تعذّر الوصول إلى خادم التراخيص. حاول لاحقاً.',
				'not_activated'       => 'لا يوجد ترخيص مفعّل على هذا الموقع.',
				'updates_unavailable' => 'التحديثات غير متاحة مؤقتاً.',
				'download_failed'     => 'تعذّر تنزيل حزمة التحديث.',
				'package_invalid'     => 'حزمة التحديث لم تجتز التحقق ولم تُثبَّت.',
				'license_required'    => 'يلزم ترخيص فعّال.',
			);
			return $m[ $code ] ?? 'ردّ غير متوقع من خادم التراخيص.';
		}

		/**
		 * Label for a state.
		 *
		 * @param string $state State.
		 * @return string
		 */
		public function state_label( $state ) {
			$l = array(
				'active'    => 'فعّال',
				'inactive'  => 'غير مفعّل',
				'expired'   => 'منتهٍ',
				'suspended' => 'موقوف',
				'revoked'   => 'ملغى',
				'scheduled' => 'لم يبدأ بعد',
				'stale'     => 'يحتاج تحققاً',
				'mismatch'  => 'يخص موقعاً آخر',
				'invalid'   => 'غير صالح',
			);
			return $l[ $state ] ?? $state;
		}
	}

endif;
