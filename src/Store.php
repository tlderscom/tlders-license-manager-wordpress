<?php
namespace TLDers\Licenses;

defined( 'ABSPATH' ) || exit;

/**
 * License and activation storage.
 */
final class Store {

	private const DB_VERSION = '1';
	private const ALPHABET   = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // No 0/O/1/I to avoid typos.

	public static function licenses(): string {
		global $wpdb;
		return $wpdb->prefix . 'tlders_licenses';
	}

	public static function activations(): string {
		global $wpdb;
		return $wpdb->prefix . 'tlders_activations';
	}

	public static function install(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$c = $wpdb->get_charset_collate();
		dbDelta(
			'CREATE TABLE ' . self::licenses() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				license_key varchar(40) NOT NULL,
				product_id bigint(20) unsigned NOT NULL,
				email varchar(190) NOT NULL DEFAULT '',
				name varchar(190) NOT NULL DEFAULT '',
				status varchar(12) NOT NULL DEFAULT 'active',
				activation_limit int(10) unsigned NOT NULL DEFAULT 1,
				expires_at datetime DEFAULT NULL,
				created_at datetime NOT NULL,
				notes text,
				PRIMARY KEY  (id),
				UNIQUE KEY license_key (license_key),
				KEY email (email)
			) {$c};"
		);
		dbDelta(
			'CREATE TABLE ' . self::activations() . " (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				license_id bigint(20) unsigned NOT NULL,
				site varchar(191) NOT NULL,
				dev tinyint(1) NOT NULL DEFAULT 0,
				activated_at datetime NOT NULL,
				last_seen datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY license_site (license_id, site)
			) {$c};"
		);
		update_option( 'tlders_licenses_db', self::DB_VERSION );
		if ( strlen( (string) get_option( 'tlders_lm_secret' ) ) < 64 ) {
			update_option( 'tlders_lm_secret', wp_generate_password( 64, true, true ), false );
		}
	}

	public static function maybe_upgrade(): void {
		if ( get_option( 'tlders_licenses_db' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function new_key(): string {
		$groups = array();
		for ( $g = 0; $g < 4; $g++ ) {
			$s = '';
			for ( $i = 0; $i < 5; $i++ ) {
				$s .= self::ALPHABET[ random_int( 0, strlen( self::ALPHABET ) - 1 ) ];
			}
			$groups[] = $s;
		}
		return implode( '-', $groups );
	}

	/** "abcde fghjk-…" -> "ABCDE-FGHJK-…" (tolerates spaces and lower case from customers). */
	public static function clean_key( string $key ): string {
		$k = strtoupper( (string) preg_replace( '/[^A-Za-z0-9]/', '', $key ) );
		return 20 === strlen( $k ) ? implode( '-', str_split( $k, 5 ) ) : '';
	}

	/** @return int|false New license ID. */
	public static function create( int $product_id, string $email, string $name, int $limit, ?string $expires, string $notes = '' ) {
		global $wpdb;
		for ( $try = 0; $try < 5; $try++ ) {
			$ok = $wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				self::licenses(),
				array(
					'license_key'      => self::new_key(),
					'product_id'       => $product_id,
					'email'            => sanitize_email( $email ),
					'name'             => sanitize_text_field( $name ),
					'status'           => 'active',
					'activation_limit' => max( 0, $limit ),
					'expires_at'       => $expires,
					'created_at'       => gmdate( 'Y-m-d H:i:s' ),
					'notes'            => sanitize_textarea_field( $notes ),
				)
			);
			if ( $ok ) {
				return (int) $wpdb->insert_id;
			}
		}
		return false;
	}

	public static function get( int $id ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::licenses() . ' WHERE id = %d', $id ), ARRAY_A ); // phpcs:ignore
		return $row ?: null;
	}

	public static function by_key( string $key ): ?array {
		global $wpdb;
		$key = self::clean_key( $key );
		if ( '' === $key ) {
			return null;
		}
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::licenses() . ' WHERE license_key = %s', $key ), ARRAY_A ); // phpcs:ignore
		return $row ?: null;
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( self::licenses(), $data, array( 'id' => $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function search( string $q = '', int $limit = 100 ): array {
		global $wpdb;
		$t = self::licenses();
		if ( '' === $q ) {
			return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} ORDER BY id DESC LIMIT %d", $limit ), ARRAY_A ); // phpcs:ignore
		}
		$like = '%' . $wpdb->esc_like( $q ) . '%';
		return (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$t} WHERE license_key LIKE %s OR email LIKE %s OR name LIKE %s ORDER BY id DESC LIMIT %d", $like, $like, $like, $limit ), ARRAY_A ); // phpcs:ignore
	}

	public static function sites( int $license_id ): array {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::activations() . ' WHERE license_id = %d ORDER BY activated_at ASC', $license_id ), ARRAY_A ); // phpcs:ignore
	}

	/** Activations that count toward the limit (development sites do not). */
	public static function counted( int $license_id ): int {
		global $wpdb;
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . self::activations() . ' WHERE license_id = %d AND dev = 0', $license_id ) ); // phpcs:ignore
	}

	public static function find_site( int $license_id, string $site ): ?array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::activations() . ' WHERE license_id = %d AND site = %s', $license_id, $site ), ARRAY_A ); // phpcs:ignore
		return $row ?: null;
	}

	public static function add_site( int $license_id, string $site, bool $dev ): void {
		global $wpdb;
		$now = gmdate( 'Y-m-d H:i:s' );
		$wpdb->insert( self::activations(), array( 'license_id' => $license_id, 'site' => $site, 'dev' => $dev ? 1 : 0, 'activated_at' => $now, 'last_seen' => $now ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Activate a site unless that would pass the limit. A named database lock per license stops
	 * two sites that activate at the same moment from both taking the last place.
	 *
	 * @return string added|limit|busy
	 */
	public static function claim_site( int $license_id, string $site, bool $dev, int $limit ): string {
		global $wpdb;
		$lock   = 'tlders_lm_' . md5( DB_NAME . self::licenses() ) . '_' . $license_id;
		$quiet  = $wpdb->suppress_errors( true );
		$locked = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $quiet );
		if ( '0' === (string) $locked ) {
			return 'busy'; // NULL means the database has no named locks (SQLite): carry on without one.
		}
		try {
			$existing = self::find_site( $license_id, $site );
			if ( $existing ) {
				self::touch_site( (int) $existing['id'] );
				return 'added';
			}
			if ( ! $dev && $limit > 0 && self::counted( $license_id ) >= $limit ) {
				return 'limit';
			}
			self::add_site( $license_id, $site, $dev );
			return 'added';
		} finally {
			if ( $locked ) {
				$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	public static function touch_site( int $activation_id ): void {
		global $wpdb;
		$wpdb->update( self::activations(), array( 'last_seen' => gmdate( 'Y-m-d H:i:s' ) ), array( 'id' => $activation_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function remove_site( int $license_id, string $site ): bool {
		global $wpdb;
		return (bool) $wpdb->delete( self::activations(), array( 'license_id' => $license_id, 'site' => $site ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/** active | expired | disabled */
	public static function state( array $license ): string {
		if ( 'disabled' === $license['status'] ) {
			return 'disabled';
		}
		if ( ! empty( $license['expires_at'] ) && strtotime( $license['expires_at'] . ' UTC' ) < time() ) {
			return 'expired';
		}
		return 'active';
	}
}
