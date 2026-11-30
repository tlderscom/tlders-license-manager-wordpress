<?php
namespace TLDers\Licenses;

use TLDers\Core\Fields;
use TLDers\Core\Plugin;
use TLDers\Core\RateLimiter;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Public licensing API used by the client SDK: /wp-json/tlders/v1/license/{activate|deactivate|check|update|download}
 */
final class Api {

	public const PRODUCT = 'tlders_product';
	public const PREFIX  = '_tlders_lm_';

	public function __construct( private Module $module ) {}

	public function register(): void {
		$routes = array(
			'activate'   => array( 'POST', 'activate' ),
			'deactivate' => array( 'POST', 'deactivate' ),
			'check'      => array( 'GET,POST', 'check' ),
			'update'     => array( 'GET,POST', 'update' ),
			'download'   => array( 'GET', 'download' ),
		);
		foreach ( $routes as $route => [ $methods, $cb ] ) {
			register_rest_route(
				Plugin::REST_NAMESPACE,
				'/license/' . $route,
				array(
					'methods'             => $methods,
					'permission_callback' => '__return_true',
					'callback'            => function ( WP_REST_Request $r ) use ( $cb ) {
						if ( ! RateLimiter::allow( 'lm', 60, MINUTE_IN_SECONDS ) ) {
							return new WP_Error( 'tlders_lm_rate', __( 'Too many requests.', 'tlders-license-manager' ), array( 'status' => 429 ) );
						}
						return $this->$cb( $r );
					},
				)
			);
		}
	}

	/** "https://www.Shop.example/sub/" -> "shop.example/sub" (www and trailing slash ignored). */
	public static function site( string $url ): string {
		$url  = trim( $url );
		$url  = preg_match( '#^https?://#i', $url ) ? $url : 'https://' . $url;
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		$path = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$host = preg_replace( '/^www\./', '', $host );
		return '' === $host ? '' : mb_substr( $host . ( $path ? '/' . $path : '' ), 0, 191 );
	}

	/** Local and staging sites don't use up activations. */
	public static function is_dev( string $site ): bool {
		$host = explode( '/', $site )[0];
		if ( preg_match( '/^(localhost|127\.0\.0\.1|\[?::1\]?)(:\d+)?$|\.(local|test|localhost|invalid|example)$|\.(wpengine\.com|kinsta\.cloud|instawp\.xyz)$/i', $host ) ) {
			return true;
		}
		// "staging.shop.com" is a staging copy; "test.com", "dev.to" or "test.co.uk" is somebody's real website,
		// so a staging name only counts when it comes before the registered domain.
		$labels = explode( '.', strtolower( $host ) );
		$n      = count( $labels );
		$second = $n > 2 && 2 === strlen( $labels[ $n - 1 ] ) && preg_match( '/^(com|co|net|org|ac|gov|edu|or|ne|in|gen|ltd|plc|me|nom|nic|firm|ind|web)$/', $labels[ $n - 2 ] );
		$sub    = array_slice( $labels, 0, max( 0, $n - ( $second ? 3 : 2 ) ) );
		return $sub && ( in_array( $sub[0], array( 'staging', 'stage', 'dev', 'test' ), true ) || array_intersect( $sub, array( 'staging', 'stage' ) ) );
	}

	public function product( int $id ): ?array {
		$p = get_post( $id );
		return $p && self::PRODUCT === $p->post_type ? array( 'id' => $id, 'name' => get_the_title( $p ) ) + Fields::values( $id, self::PREFIX, Module::product_fields(), true ) : null;
	}

	/**
	 * Common validation. Failed lookups are throttled to slow down key guessing.
	 *
	 * @return array{0: array, 1: array, 2: string}|WP_Error [ license, product, site ]
	 */
	private function resolve( WP_REST_Request $r, bool $need_active = true ) {
		$site = self::site( (string) $r['site'] );
		if ( '' === $site ) {
			return new WP_Error( 'tlders_lm_site', __( 'Missing site URL.', 'tlders-license-manager' ), array( 'status' => 400 ) );
		}
		if ( ! RateLimiter::allow( 'lm-bad-check', 1000, HOUR_IN_SECONDS ) || (int) get_transient( 'tlders_lm_bad_' . RateLimiter::client_id() ) >= 20 ) {
			return new WP_Error( 'tlders_lm_blocked', __( 'Too many invalid license keys. Try again later.', 'tlders-license-manager' ), array( 'status' => 429 ) );
		}
		$license = Store::by_key( (string) $r['key'] );
		$product = $license ? $this->product( (int) $license['product_id'] ) : null;
		if ( ! $license || ! $product ) {
			$k = 'tlders_lm_bad_' . RateLimiter::client_id();
			set_transient( $k, (int) get_transient( $k ) + 1, HOUR_IN_SECONDS );
			return new WP_Error( 'tlders_lm_invalid', __( 'This license key is not valid.', 'tlders-license-manager' ), array( 'status' => 403 ) );
		}
		if ( '' !== (string) $r['slug'] && (string) $r['slug'] !== (string) $product['slug'] ) {
			return new WP_Error( 'tlders_lm_product', __( 'This license key is for a different product.', 'tlders-license-manager' ), array( 'status' => 403 ) );
		}
		$state = Store::state( $license );
		if ( $need_active && 'active' !== $state ) {
			return new WP_Error( 'tlders_lm_' . $state, 'expired' === $state ? __( 'This license has expired. Renew it to get updates.', 'tlders-license-manager' ) : __( 'This license has been disabled.', 'tlders-license-manager' ), array( 'status' => 403 ) );
		}
		return array( $license, $product, $site );
	}

	private function summary( array $license, array $product, string $site ): array {
		return array(
			'valid'       => 'active' === Store::state( $license ),
			'status'      => Store::state( $license ),
			'product'     => $product['name'],
			'expires'     => $license['expires_at'] ? substr( $license['expires_at'], 0, 10 ) : null,
			'activations' => Store::counted( (int) $license['id'] ),
			'limit'       => (int) $license['activation_limit'],
			'site'        => $site,
			'activated'   => null !== Store::find_site( (int) $license['id'], $site ),
		);
	}

	public function activate( WP_REST_Request $r ) {
		$res = $this->resolve( $r );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		[ $license, $product, $site ] = $res;
		$dev    = $this->module->setting( 'dev_free' ) && self::is_dev( $site );
		$limit  = (int) $license['activation_limit'];
		$result = Store::claim_site( (int) $license['id'], $site, (bool) $dev, $limit );
		if ( 'limit' === $result ) {
			/* translators: %d limit */
			return new WP_Error( 'tlders_lm_limit', sprintf( _n( 'This license is already active on %d site. Deactivate it there first.', 'This license is already active on %d sites. Deactivate one of them first.', $limit, 'tlders-license-manager' ), $limit ), array( 'status' => 409 ) );
		}
		if ( 'busy' === $result ) {
			return new WP_Error( 'tlders_lm_busy', __( 'The license server is busy. Please try again in a moment.', 'tlders-license-manager' ), array( 'status' => 503 ) );
		}
		do_action( 'tlders_lm_request', 'activate', $license, $product, $site, $r );
		return $this->summary( $license, $product, $site );
	}

	public function deactivate( WP_REST_Request $r ) {
		$res = $this->resolve( $r, false );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		[ $license, $product, $site ] = $res;
		Store::remove_site( (int) $license['id'], $site );
		return $this->summary( $license, $product, $site );
	}

	public function check( WP_REST_Request $r ) {
		$res = $this->resolve( $r, false );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		[ $license, $product, $site ] = $res;
		$a = Store::find_site( (int) $license['id'], $site );
		if ( $a ) {
			Store::touch_site( (int) $a['id'] );
		}
		do_action( 'tlders_lm_request', 'check', $license, $product, $site, $r );
		return $this->summary( $license, $product, $site );
	}

	public static function sign( string $key, string $site, int $exp ): string {
		return hash_hmac( 'sha256', $key . '|' . $site . '|' . $exp, (string) get_option( 'tlders_lm_secret' ) );
	}

	/** Update info. Without a valid, activated license the package URL is empty (the client shows "renew"). */
	public function update( WP_REST_Request $r ) {
		$res  = $this->resolve( $r, false );
		$slug = sanitize_key( (string) $r['slug'] );
		if ( is_wp_error( $res ) ) {
			$posts = $slug ? get_posts( array( 'post_type' => self::PRODUCT, 'post_status' => 'publish', 'numberposts' => 1, 'meta_key' => self::PREFIX . 'slug', 'meta_value' => $slug ) ) : array(); // phpcs:ignore WordPress.DB.SlowDBQuery
			if ( ! $posts ) {
				return $res;
			}
			$product = $this->product( $posts[0]->ID );
			return $this->info( $product, '', $res->get_error_message() );
		}
		[ $license, $product, $site ] = $res;
		do_action( 'tlders_lm_request', 'update', $license, $product, $site, $r );
		$ok = 'active' === Store::state( $license ) && null !== Store::find_site( (int) $license['id'], $site );
		$package = '';
		if ( $ok ) {
			$exp     = time() + 6 * HOUR_IN_SECONDS;
			$package = add_query_arg( array( 'key' => $license['license_key'], 'site' => $site, 'exp' => $exp, 'sig' => self::sign( $license['license_key'], $site, $exp ) ), rest_url( Plugin::REST_NAMESPACE . '/license/download' ) );
		}
		/** Update details for this license and site (TLDers Pro serves beta versions to opted-in licenses). */
		return apply_filters( 'tlders_lm_update_info', $this->info( $product, $package, $ok ? '' : __( 'Activate a valid license on this site to get updates.', 'tlders-license-manager' ) ), $license, $product, $site, $ok );
	}

	private function info( array $p, string $package, string $notice ): array {
		return array(
			'name'         => $p['name'],
			'slug'         => $p['slug'],
			'new_version'  => $p['version'],
			'package'      => $package,
			'requires'     => $p['requires_wp'],
			'requires_php' => $p['requires_php'],
			'tested'       => $p['tested'],
			'homepage'     => $p['homepage'],
			'changelog'    => $p['changelog'],
			'notice'       => $notice,
		);
	}

	public function download( WP_REST_Request $r ) {
		$key  = Store::clean_key( (string) $r['key'] );
		$site = self::site( (string) $r['site'] );
		$exp  = (int) $r['exp'];
		if ( $exp < time() || ! hash_equals( self::sign( $key, $site, $exp ), (string) $r['sig'] ) ) {
			return new WP_Error( 'tlders_lm_link', __( 'This download link has expired. Check for updates again.', 'tlders-license-manager' ), array( 'status' => 403 ) );
		}
		$license = Store::by_key( $key );
		$product = $license ? $this->product( (int) $license['product_id'] ) : null;
		if ( $license && $product ) {
			/** The ZIP to serve (TLDers Pro swaps in the beta package for opted-in licenses). */
			$product['package'] = (string) apply_filters( 'tlders_lm_download_package', (string) $product['package'], $license, $product, $r );
		}
		if ( ! $license || ! $product || 'active' !== Store::state( $license ) || '' === (string) $product['package'] ) {
			return new WP_Error( 'tlders_lm_invalid', __( 'Download not available.', 'tlders-license-manager' ), array( 'status' => 403 ) );
		}
		$attachment = attachment_url_to_postid( (string) $product['package'] );
		$file       = $attachment ? get_attached_file( $attachment ) : '';
		if ( $file && is_readable( $file ) ) {
			// Stream Media Library files so their URL is never revealed.
			if ( ! headers_sent() ) {
				nocache_headers();
				header( 'Content-Type: application/zip' );
				header( 'Content-Disposition: attachment; filename="' . sanitize_file_name( $product['slug'] . '-' . $product['version'] . '.zip' ) . '"' );
				header( 'Content-Length: ' . filesize( $file ) );
			}
			readfile( $file ); // phpcs:ignore WordPress.WP.AlternativeFunctions
			exit;
		}
		wp_redirect( (string) $product['package'], 302, 'TLDers' ); // phpcs:ignore WordPress.Security.SafeRedirect -- external storage (S3 etc.) by design.
		exit;
	}
}
