<?php
/**
 * TLDers License Client: drop this file into the plugin you sell.
 *
 * Usage (in your main plugin file):
 *
 *     require_once __DIR__ . '/includes/class-tlders-license-client.php';
 *     new TLDers_License_Client( array(
 *         'store'   => 'https://your-store.com',  // Site running TLDers License Manager.
 *         // Or, for a license server of your own that follows the same API:
 *         // 'api'  => 'https://licenses.example.com/api/license',  // Endpoints are {api}/activate, /deactivate, /check, /update.
 *         'file'    => __FILE__,                  // Your main plugin file.
 *         'slug'    => 'my-plugin',               // Must match the product's slug in the store.
 *         'version' => '1.2.0',                   // Your plugin's current version.
 *         'name'    => 'My Plugin',
 *     ) );
 *
 * It adds Settings → "My Plugin License", activates and deactivates the key with your store,
 * and makes your updates appear in Dashboard → Updates like any wordpress.org plugin.
 *
 * Standalone: needs nothing but WordPress. Safe to bundle in several plugins (one class, many instances).
 *
 * @license GPL-2.0-or-later
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'TLDers_License_Client' ) ) {

	class TLDers_License_Client {

		const CLIENT_VERSION = '1.2.0';

		/** @var array{store:string,file:string,slug:string,version:string,name:string,menu:bool} */
		protected $args;

		/** @var string plugin_basename(), e.g. my-plugin/my-plugin.php */
		protected $basename;

		public function __construct( array $args ) {
			$this->args     = wp_parse_args( $args, array( 'store' => '', 'api' => '', 'file' => '', 'slug' => '', 'version' => '0', 'name' => '', 'menu' => true ) );
			$this->basename = plugin_basename( $this->args['file'] );
			$this->args['slug']  = $this->args['slug'] ? $this->args['slug'] : dirname( $this->basename );
			$this->args['name']  = $this->args['name'] ? $this->args['name'] : $this->args['slug'];
			$this->args['store'] = untrailingslashit( $this->args['store'] );
			// Base URL of the license endpoints. Default: a TLDers License Manager store's REST API.
			$this->args['api'] = untrailingslashit( $this->args['api'] ? $this->args['api'] : ( $this->args['store'] ? $this->args['store'] . '/wp-json/tlders/v1/license' : '' ) );

			add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject_update' ) );
			add_filter( 'plugins_api', array( $this, 'plugin_info' ), 20, 3 );
			add_action( 'upgrader_process_complete', array( $this, 'flush' ), 10, 0 );
			add_action( 'admin_post_' . $this->key( 'license' ), array( $this, 'handle_form' ) );
			add_filter( 'plugin_action_links_' . $this->basename, array( $this, 'action_link' ) );
			add_action( 'in_plugin_update_message-' . $this->basename, array( $this, 'update_message' ), 10, 2 );
			if ( $this->args['menu'] ) {
				add_action( 'admin_menu', array( $this, 'menu' ) );
			}
		}

		/* ------------------------------------------------------------------ Public helpers */

		/** The stored license key ('' if none). */
		public function license_key() {
			return (string) get_option( $this->key( 'key' ), '' );
		}

		/** Last known license state: valid, status (active|expired|disabled), expires, activations, limit… */
		public function status() {
			$s = get_option( $this->key( 'status' ), array() );
			return is_array( $s ) ? $s : array();
		}

		public function is_valid() {
			$s = $this->status();
			return ! empty( $s['valid'] ) && ! empty( $s['activated'] );
		}

		/** @return array|WP_Error */
		public function activate( $key ) {
			$res = $this->request( 'activate', array( 'key' => $key ), 'POST' );
			if ( ! is_wp_error( $res ) ) {
				update_option( $this->key( 'key' ), $key, false );
				update_option( $this->key( 'status' ), $res + array( 'checked' => time() ), false );
				$this->flush();
			}
			return $res;
		}

		/** @return array|WP_Error */
		public function deactivate() {
			$res = $this->request( 'deactivate', array( 'key' => $this->license_key() ), 'POST' );
			// Forget the key locally even if the store can't be reached, so the customer is never stuck.
			delete_option( $this->key( 'key' ) );
			delete_option( $this->key( 'status' ) );
			$this->flush();
			return $res;
		}

		/**
		 * Re-check the license with the store, e.g. once a day. A network failure keeps the last
		 * known status; a key the store no longer knows is marked invalid.
		 *
		 * @return array|WP_Error
		 */
		public function check() {
			$key = $this->license_key();
			if ( '' === $key ) {
				return new WP_Error( 'tlders_lc_no_key', 'No license key.' );
			}
			$res = $this->request( 'check', array( 'key' => $key ), 'POST' );
			if ( is_wp_error( $res ) ) {
				if ( 'tlders_lm_invalid' === $res->get_error_code() ) {
					update_option( $this->key( 'status' ), array( 'valid' => false, 'status' => 'invalid', 'activated' => false, 'checked' => time() ), false );
				}
				return $res;
			}
			$res['checked'] = time();
			update_option( $this->key( 'status' ), $res, false );
			return $res;
		}

		/** This site's address as sent to the store. Filterable for multisite and reverse-proxy setups. */
		public function site() {
			return (string) apply_filters( 'tlders_license_client_site', home_url(), $this->args['slug'] );
		}

		/** The store this client talks to. */
		public function store() {
			return $this->args['store'];
		}

		/** Base URL of the license endpoints. */
		public function api() {
			return $this->args['api'];
		}

		/* ------------------------------------------------------------------ Updates */

		protected function key( $what ) {
			return 'tlders_lc_' . substr( md5( $this->args['slug'] ), 0, 10 ) . '_' . $what;
		}

		/** @return array|WP_Error */
		protected function request( $endpoint, array $body = array(), $method = 'GET' ) {
			if ( '' === $this->args['api'] ) {
				return new WP_Error( 'tlders_lc_store', 'No store URL configured.' );
			}
			$body = array_merge( array( 'slug' => $this->args['slug'], 'site' => $this->site(), 'version' => $this->args['version'] ), $body );
			$url  = $this->args['api'] . '/' . $endpoint;
			$opts = array( 'timeout' => 15, 'headers' => array( 'Accept' => 'application/json' ), 'user-agent' => 'TLDers-License-Client/' . self::CLIENT_VERSION . '; ' . home_url() );
			$res  = 'POST' === $method ? wp_remote_post( $url, $opts + array( 'body' => $body ) ) : wp_remote_get( add_query_arg( array_map( 'rawurlencode', $body ), $url ), $opts );
			if ( is_wp_error( $res ) ) {
				return $res;
			}
			$code = (int) wp_remote_retrieve_response_code( $res );
			$data = json_decode( (string) wp_remote_retrieve_body( $res ), true );
			if ( ! is_array( $data ) ) {
				return new WP_Error( 'tlders_lc_response', sprintf( 'Unexpected response from the license server (HTTP %d).', $code ) );
			}
			if ( $code >= 400 ) {
				return new WP_Error( isset( $data['code'] ) ? (string) $data['code'] : 'tlders_lc_error', isset( $data['message'] ) ? (string) $data['message'] : 'License server error.', array( 'status' => $code ) );
			}
			return $data;
		}

		/** Update info from the store, cached for 12 hours (1 hour after an error). */
		protected function remote_info( $force = false ) {
			$cache = $this->key( 'info' );
			$info  = $force ? false : get_transient( $cache );
			if ( false === $info ) {
				$info = $this->request( 'update', array( 'key' => $this->license_key() ), 'POST' );
				if ( is_wp_error( $info ) ) {
					set_transient( $cache, array( 'error' => $info->get_error_message() ), HOUR_IN_SECONDS );
					return null;
				}
				set_transient( $cache, $info, 12 * HOUR_IN_SECONDS );
			}
			return is_array( $info ) && ! empty( $info['new_version'] ) ? $info : null;
		}

		public function flush() {
			delete_transient( $this->key( 'info' ) );
		}

		public function inject_update( $transient ) {
			if ( ! is_object( $transient ) ) {
				$transient = new stdClass();
			}
			$info = $this->remote_info();
			if ( ! $info ) {
				return $transient;
			}
			$item = (object) array(
				'id'           => $this->basename,
				'slug'         => $this->args['slug'],
				'plugin'       => $this->basename,
				'new_version'  => $info['new_version'],
				'url'          => isset( $info['homepage'] ) ? $info['homepage'] : '',
				'package'      => isset( $info['package'] ) ? $info['package'] : '',
				'requires'     => isset( $info['requires'] ) ? $info['requires'] : '',
				'requires_php' => isset( $info['requires_php'] ) ? $info['requires_php'] : '',
				'tested'       => isset( $info['tested'] ) ? $info['tested'] : '',
				'icons'        => array(),
				'banners'      => array(),
			);
			if ( version_compare( $this->args['version'], $info['new_version'], '<' ) ) {
				$transient->response[ $this->basename ] = $item;
				unset( $transient->no_update[ $this->basename ] );
			} else {
				$transient->no_update[ $this->basename ] = $item;
				unset( $transient->response[ $this->basename ] );
			}
			return $transient;
		}

		public function plugin_info( $result, $action, $args ) {
			if ( 'plugin_information' !== $action || empty( $args->slug ) || $args->slug !== $this->args['slug'] ) {
				return $result;
			}
			$info = $this->remote_info();
			if ( ! $info ) {
				return $result;
			}
			$changelog = '';
			foreach ( preg_split( '/\R/', (string) ( isset( $info['changelog'] ) ? $info['changelog'] : '' ) ) as $line ) {
				$line = trim( $line );
				if ( '' !== $line ) {
					$changelog .= '<li>' . esc_html( ltrim( $line, "-*• \t" ) ) . '</li>';
				}
			}
			return (object) array(
				'name'          => isset( $info['name'] ) ? $info['name'] : $this->args['name'],
				'slug'          => $this->args['slug'],
				'version'       => $info['new_version'],
				'requires'      => isset( $info['requires'] ) ? $info['requires'] : '',
				'requires_php'  => isset( $info['requires_php'] ) ? $info['requires_php'] : '',
				'tested'        => isset( $info['tested'] ) ? $info['tested'] : '',
				'homepage'      => isset( $info['homepage'] ) ? $info['homepage'] : '',
				'download_link' => isset( $info['package'] ) ? $info['package'] : '',
				'sections'      => array( 'changelog' => $changelog ? '<ul>' . $changelog . '</ul>' : '' ),
			);
		}

		/** Explain an update without a package ("activate your license to update"). */
		public function update_message( $plugin_data, $response ) {
			if ( empty( $response->package ) ) {
				$info = get_transient( $this->key( 'info' ) );
				$msg  = is_array( $info ) && ! empty( $info['notice'] ) ? $info['notice'] : 'Activate your license to enable automatic updates.';
				echo ' <strong>' . esc_html( $msg ) . '</strong>';
				if ( $this->args['menu'] ) {
					echo ' <a href="' . esc_url( $this->page_url() ) . '">' . esc_html( 'Enter license key' ) . '</a>';
				}
			}
		}

		/* ------------------------------------------------------------------ Settings page */

		protected function page_slug() {
			return $this->args['slug'] . '-license';
		}

		protected function page_url() {
			return admin_url( 'options-general.php?page=' . $this->page_slug() );
		}

		public function menu() {
			/* translators: %s plugin name */
			$title = sprintf( '%s License', $this->args['name'] );
			add_options_page( $title, $title, 'manage_options', $this->page_slug(), array( $this, 'render' ) );
		}

		public function action_link( $links ) {
			if ( $this->args['menu'] ) {
				array_unshift( $links, '<a href="' . esc_url( $this->page_url() ) . '">License</a>' );
			}
			return $links;
		}

		public function handle_form() {
			if ( ! current_user_can( 'manage_options' ) ) {
				wp_die( 'Not allowed.', 403 );
			}
			check_admin_referer( $this->key( 'license' ) );
			$do  = isset( $_POST['do'] ) ? sanitize_key( $_POST['do'] ) : '';
			$res = 'deactivate' === $do ? $this->deactivate() : $this->activate( sanitize_text_field( wp_unslash( isset( $_POST['license_key'] ) ? $_POST['license_key'] : '' ) ) );
			set_transient( $this->key( 'msg' ), is_wp_error( $res ) && 'deactivate' !== $do ? array( 'error', $res->get_error_message() ) : array( 'success', 'deactivate' === $do ? 'License deactivated on this site.' : 'License activated. Updates are enabled.' ), 60 );
			wp_safe_redirect( $this->page_url() );
			exit;
		}

		public function render() {
			$key    = $this->license_key();
			$status = $this->status();
			$msg    = get_transient( $this->key( 'msg' ) );
			delete_transient( $this->key( 'msg' ) );
			echo '<div class="wrap"><h1>' . esc_html( $this->args['name'] ) . ' License</h1>';
			if ( is_array( $msg ) ) {
				printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $msg[0] ), esc_html( $msg[1] ) );
			}
			echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
			echo '<input type="hidden" name="action" value="' . esc_attr( $this->key( 'license' ) ) . '">';
			wp_nonce_field( $this->key( 'license' ) );
			echo '<table class="form-table" role="presentation"><tr><th><label for="tlders-lc-key">License key</label></th><td>';
			if ( $key ) {
				$masked = substr( $key, 0, 5 ) . str_repeat( '•', max( 0, strlen( $key ) - 10 ) ) . substr( $key, -5 );
				echo '<code>' . esc_html( $masked ) . '</code>';
				if ( $status ) {
					$state = isset( $status['status'] ) ? $status['status'] : '';
					echo '<p>' . esc_html( 'active' === $state ? '✓ Active' : ucfirst( $state ) );
					if ( ! empty( $status['expires'] ) ) {
						echo esc_html( ' · ' . ( 'expired' === $state ? 'expired ' : 'renews ' ) . $status['expires'] );
					}
					if ( isset( $status['activations'], $status['limit'] ) ) {
						echo esc_html( ' · ' . $status['activations'] . ' of ' . ( $status['limit'] ? $status['limit'] : '∞' ) . ' sites' );
					}
					echo '</p>';
				}
				echo '<input type="hidden" name="do" value="deactivate"></td></tr></table>';
				submit_button( 'Deactivate license', 'secondary' );
			} else {
				echo '<input type="text" id="tlders-lc-key" name="license_key" class="regular-text" placeholder="XXXXX-XXXXX-XXXXX-XXXXX" autocomplete="off" required>';
				echo '<p class="description">Find your key in your purchase email.</p></td></tr></table>';
				submit_button( 'Activate license' );
			}
			echo '</form></div>';
		}
	}
}
