<?php
/**
 * Environnement de test autonome : simule le strict nécessaire de WordPress
 * (options, métadonnées, hooks, HTTP) pour exécuter la logique métier du plugin
 * sans installation WordPress. Usage : php tests/run.php
 *
 * @package G2RD\WPJMGeo
 */

// phpcs:disable -- fichier de test, hors conventions de production.

namespace {

	if ( 'cli' !== PHP_SAPI ) {
		exit;
	}

	define( 'ABSPATH', __DIR__ . '/' );
	define( 'G2RD_WPJM_GEO_VERSION', 'test' );
	define( 'G2RD_WPJM_GEO_FILE', dirname( __DIR__ ) . '/g2rd-wpjm-geo.php' );
	define( 'G2RD_WPJM_GEO_DIR', dirname( __DIR__ ) . '/' );
	define( 'G2RD_WPJM_GEO_URL', 'https://example.test/wp-content/plugins/g2rd-wpjm-geo/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'HOUR_IN_SECONDS', 3600 );
	define( 'DAY_IN_SECONDS', 86400 );

	final class G2RD_Test_State {
		public static $options    = array();
		public static $meta       = array();
		public static $post_types = array();
		public static $hooks      = array();
		public static $transients = array();
		public static $errors     = array();
		public static $http       = array(); // url => array( 'HEAD' => response, 'GET' => response ).
		public static $http_calls = array();
		public static $http_args  = array(); // Arguments du dernier wp_safe_remote_get().
		public static $dns        = array(); // host => ip|false.
		public static $dns6       = array(); // host => bool (AAAA).
		public static $scheduled  = array();
		public static $log_rows   = array();
		public static $http_responder = null; // callable( $method, $url ) : réponse, ou null pour la réponse par défaut.
		public static $doing_cron     = false;
		public static $locale         = 'fr_FR';
		public static $user_locale    = null;
		public static $menus         = array();
		public static $wpjm_geocode   = array(); // texte => tableau d'adresse renvoyé par WP_Job_Manager_Geocode::get_location_data().
		public static $cache_bumps = 0;
		public static $enqueued = array();
		public static $translations = array(); // texte source => traduction simulée (paquet de langue).

		public static function reset() {
			self::$options    = array();
			self::$meta       = array();
			self::$post_types = array();
			self::$hooks      = array();
			self::$transients = array();
			self::$errors     = array();
			self::$http       = array();
			self::$http_calls = array();
			self::$dns        = array();
			self::$dns6       = array();
			self::$scheduled  = array();
			self::$log_rows   = array();
			self::$http_responder = null;
			self::$doing_cron     = false;
			self::$locale         = 'fr_FR';
			self::$user_locale    = null;
			self::$menus         = array();
			self::$wpjm_geocode   = array();
			self::$cache_bumps = 0;
			self::$enqueued = array();
			self::$translations = array();
		}
	}

	class WP_Error {
		private $code;
		private $message;
		private $data = array();
		public function __construct( $code = '', $message = '', $data = '' ) {
			$this->code    = $code;
			$this->message = $message;
			if ( '' !== $data ) {
				$this->data = $data;
			}
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
		public function add_data( $data ) {
			$this->data = $data;
		}
	}

	class G2RD_Test_Wpdb {
		public $prefix   = 'wp_';
		public $posts    = 'wp_posts';
		public $postmeta = 'wp_postmeta';
		public function prepare( $query, ...$args ) {
			return $query;
		}
		public function get_results( $query, $output = null ) {
			return array();
		}
		public function get_var( $query ) {
			return 0;
		}
		public function insert( $table, $data ) {
			G2RD_Test_State::$log_rows[] = $data;
			return 1;
		}
	}
	class WP_Job_Manager_Geocode {
		public static function clear_location_data( $job_id ) {
			foreach ( array_keys( isset( G2RD_Test_State::$meta[ $job_id ] ) ? G2RD_Test_State::$meta[ $job_id ] : array() ) as $key ) {
				if ( 'geolocated' === $key || 0 === strpos( $key, 'geolocation_' ) ) {
					delete_post_meta( $job_id, $key );
				}
			}
		}
		public static function save_location_data( $job_id, $address_data ) {
			if ( is_array( $address_data ) && $address_data ) {
				update_post_meta( $job_id, 'geolocated', 1 );
				foreach ( $address_data as $key => $value ) {
					if ( $value ) {
						update_post_meta( $job_id, 'geolocation_' . $key, $value );
					}
				}
			}
		}
		public static function get_location_data( $raw_address ) {
			return array_key_exists( $raw_address, G2RD_Test_State::$wpjm_geocode ) ? G2RD_Test_State::$wpjm_geocode[ $raw_address ] : new WP_Error( 'error', 'No results found' );
		}
	}
	class WP_Job_Manager_Cache_Helper {
		public static function get_transient_version( $group, $refresh = false ) {
			if ( $refresh ) {
				G2RD_Test_State::$cache_bumps++;
			}
			return (string) G2RD_Test_State::$cache_bumps;
		}
	}
	$GLOBALS['wpdb'] = new G2RD_Test_Wpdb();

	// --- Options.
	function get_option( $name, $default = false ) {
		return array_key_exists( $name, G2RD_Test_State::$options ) ? G2RD_Test_State::$options[ $name ] : $default;
	}
	function update_option( $name, $value ) {
		G2RD_Test_State::$options[ $name ] = $value;
		return true;
	}
	function add_option( $name, $value ) {
		if ( array_key_exists( $name, G2RD_Test_State::$options ) ) {
			return false;
		}
		G2RD_Test_State::$options[ $name ] = $value;
		return true;
	}

	// --- Métadonnées et contenus.
	function get_post_meta( $id, $key, $single = false ) {
		return isset( G2RD_Test_State::$meta[ $id ][ $key ] ) ? G2RD_Test_State::$meta[ $id ][ $key ] : '';
	}
	function update_post_meta( $id, $key, $value ) {
		if ( isset( G2RD_Test_State::$meta[ $id ][ $key ] ) && G2RD_Test_State::$meta[ $id ][ $key ] === $value ) {
			return false;
		}
		$added                                = ! isset( G2RD_Test_State::$meta[ $id ][ $key ] );
		G2RD_Test_State::$meta[ $id ][ $key ] = $value;
		do_action( $added ? 'added_post_meta' : 'updated_post_meta', 0, $id, $key, $value );
		return true;
	}
	function get_post_type( $id ) {
		return isset( G2RD_Test_State::$post_types[ $id ] ) ? G2RD_Test_State::$post_types[ $id ] : false;
	}

	// --- Hooks (implémentation minimale mais réelle : priorité et nombre d'arguments).
	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		if ( isset( G2RD_Test_State::$hooks[ $hook ][ $priority ] ) ) {
			foreach ( G2RD_Test_State::$hooks[ $hook ][ $priority ] as $i => $entry ) {
				if ( $entry[0] === $callback ) {
					G2RD_Test_State::$hooks[ $hook ][ $priority ][ $i ] = array( $callback, $args );
					return true;
				}
			}
		}
		G2RD_Test_State::$hooks[ $hook ][ $priority ][] = array( $callback, $args );
		return true;
	}
	function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
		return add_filter( $hook, $callback, $priority, $args );
	}
	function apply_filters( $hook, $value, ...$rest ) {
		if ( empty( G2RD_Test_State::$hooks[ $hook ] ) ) {
			return $value;
		}
		ksort( G2RD_Test_State::$hooks[ $hook ] );
		foreach ( G2RD_Test_State::$hooks[ $hook ] as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$value = call_user_func_array( $entry[0], array_slice( array_merge( array( $value ), $rest ), 0, $entry[1] ) );
			}
		}
		return $value;
	}
	function do_action( $hook, ...$params ) {
		if ( empty( G2RD_Test_State::$hooks[ $hook ] ) ) {
			return;
		}
		ksort( G2RD_Test_State::$hooks[ $hook ] );
		foreach ( G2RD_Test_State::$hooks[ $hook ] as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				call_user_func_array( $entry[0], array_slice( $params, 0, $entry[1] ) );
			}
		}
	}

	// --- Assainissement (comportement aligné sur WordPress pour les cas testés).
	function is_email( $email ) {
		if ( strlen( $email ) < 6 || false === strpos( $email, '@', 1 ) ) {
			return false;
		}
		list( $local, $domain ) = explode( '@', $email, 2 );
		if ( ! preg_match( '/^[a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]+$/', $local ) ) {
			return false;
		}
		if ( preg_match( '/\.{2,}/', $domain ) || trim( $domain, " \t\n\r\0\x0B." ) !== $domain ) {
			return false;
		}
		$subs = explode( '.', $domain );
		if ( count( $subs ) < 2 ) {
			return false;
		}
		foreach ( $subs as $sub ) {
			if ( trim( $sub, " \t\n\r\0\x0B-" ) !== $sub || ! preg_match( '/^[a-z0-9-]+$/i', $sub ) ) {
				return false;
			}
		}
		return $email;
	}
	function sanitize_email( $email ) {
		$email = trim( (string) $email );
		if ( strlen( $email ) < 6 || false === strpos( $email, '@', 1 ) ) {
			return '';
		}
		list( $local, $domain ) = explode( '@', $email, 2 );
		$local  = preg_replace( '/[^a-zA-Z0-9!#$%&\'*+\/=?^_`{|}~\.-]/', '', $local );
		$domain = preg_replace( '/[^a-z0-9\-\.]/i', '', $domain );
		if ( '' === $local || '' === $domain || false === strpos( $domain, '.' ) ) {
			return '';
		}
		return $local . '@' . $domain;
	}
	function sanitize_text_field( $value ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
	}
	function wp_strip_all_tags( $text, $remove_breaks = false ) {
		$text = strip_tags( preg_replace( '@<(script|style)[^>]*?>.*?</\1>@si', '', (string) $text ) );
		if ( $remove_breaks ) {
			$text = preg_replace( '/[\r\n\t ]+/', ' ', $text );
		}
		return trim( $text );
	}
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
	function absint( $value ) {
		return abs( (int) $value );
	}
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
	function wp_parse_args( $args, $defaults = array() ) {
		return array_merge( $defaults, (array) $args );
	}
	function __( $text ) {
		return isset( G2RD_Test_State::$translations[ $text ] ) ? G2RD_Test_State::$translations[ $text ] : $text;
	}
	function current_time( $type, $gmt = 0 ) {
		return gmdate( 'Y-m-d H:i:s' );
	}
	function home_url( $path = '' ) {
		return 'https://example.test' . $path;
	}
	function rest_url( $path = '', $scheme = 'rest' ) {
		return 'https://example.test/wp-json/' . ltrim( (string) $path, '/' );
	}
	function rest_ensure_response( $data ) {
		return $data;
	}
	function add_settings_error( $setting, $code, $message, $type = 'error' ) {
		G2RD_Test_State::$errors[] = array( 'code' => $code, 'type' => $type, 'message' => $message );
	}
	function remove_accents( $text ) {
		return strtr(
			(string) $text,
			array(
				'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ã' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e',
				'ê' => 'e', 'ë' => 'e', 'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o',
				'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u', 'ÿ' => 'y', 'ñ' => 'n', 'À' => 'A', 'Â' => 'A',
				'Ç' => 'C', 'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Î' => 'I', 'Ô' => 'O', 'Û' => 'U', 'Ü' => 'U',
			)
		);
	}
	function wp_remote_retrieve_body( $response ) {
		return isset( $response['body'] ) ? $response['body'] : '';
	}
	function wp_unslash( $value ) {
		return $value;
	}
	function plugin_basename( $file ) {
		return basename( dirname( $file ) ) . '/' . basename( $file );
	}
	function delete_post_meta( $id, $key ) {
		if ( ! isset( G2RD_Test_State::$meta[ $id ][ $key ] ) ) {
			return false;
		}
		$value = G2RD_Test_State::$meta[ $id ][ $key ];
		unset( G2RD_Test_State::$meta[ $id ][ $key ] );
		do_action( 'deleted_post_meta', array(), $id, $key, $value );
		return true;
	}
	function wp_doing_cron() {
		return G2RD_Test_State::$doing_cron;
	}
	function determine_locale() {
		return null !== G2RD_Test_State::$user_locale ? G2RD_Test_State::$user_locale : G2RD_Test_State::$locale;
	}
	function get_locale() {
		return G2RD_Test_State::$locale;
	}
	function wp_check_invalid_utf8( $text, $strip = false ) {
		$text = (string) $text;
		return ( '' === $text || 1 === preg_match( '/^./us', $text ) ) ? $text : '';
	}
	function esc_url_raw( $url, $protocols = null ) {
		$url = trim( (string) $url );
		if ( '' === $url ) {
			return '';
		}
		$scheme = strtolower( (string) parse_url( $url, PHP_URL_SCHEME ) );
		if ( is_array( $protocols ) && ! in_array( $scheme, $protocols, true ) ) {
			return '';
		}
		return str_replace( ' ', '%20', $url );
	}
	function remove_filter( $hook, $callback, $priority = 10 ) {
		if ( isset( G2RD_Test_State::$hooks[ $hook ][ $priority ] ) ) {
			foreach ( G2RD_Test_State::$hooks[ $hook ][ $priority ] as $i => $entry ) {
				if ( $entry[0] === $callback ) {
					unset( G2RD_Test_State::$hooks[ $hook ][ $priority ][ $i ] );
				}
			}
		}
		return true;
	}
	function __return_true() {
		return true;
	}
	function __return_false() {
		return false;
	}
	function admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/' . $path;
	}
	function get_edit_post_link( $id, $context = 'display' ) {
		return 'https://example.test/wp-admin/post.php?post=' . (int) $id . '&action=edit';
	}
	function add_menu_page( $page_title, $menu_title, $capability, $slug, $callback = '', $icon = '', $position = null ) {
		G2RD_Test_State::$menus[] = array( 'type' => 'top', 'slug' => $slug, 'title' => $menu_title, 'icon' => $icon, 'position' => $position );
		return 'toplevel_page_' . $slug;
	}
	function add_submenu_page( $parent, $page_title, $menu_title, $capability, $slug, $callback = '' ) {
		G2RD_Test_State::$menus[] = array( 'type' => 'sub', 'parent' => $parent, 'slug' => $slug, 'title' => $menu_title );
		return $parent . '_page_' . $slug;
	}
	function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
		G2RD_Test_State::$enqueued[ 'style:' . $handle ] = $src;
	}
	function wp_enqueue_script( $handle, $src = '', $deps = array(), $ver = false, $in_footer = false ) {
		G2RD_Test_State::$enqueued[ 'script:' . $handle ] = $src;
	}
	function wp_script_is( $handle, $list = 'enqueued' ) {
		if ( 'registered' === $list ) {
			return isset( G2RD_Test_State::$enqueued[ 'register:' . $handle ] );
		}
		return isset( G2RD_Test_State::$enqueued[ 'script:' . $handle ] );
	}
	function wp_register_script( $handle, $src, $deps = array(), $ver = false, $in_footer = false ) {
		G2RD_Test_State::$enqueued[ 'register:' . $handle ] = $deps;
		return true;
	}
	function wp_register_style( $handle, $src, $deps = array(), $ver = false, $media = 'all' ) {
		return true;
	}
	function wp_add_inline_script( $handle, $data, $position = 'after' ) {
		G2RD_Test_State::$enqueued[ 'inline:' . $handle ] = $data;
		return true;
	}
	function wp_add_inline_style( $handle, $data ) {
		G2RD_Test_State::$enqueued[ 'inline:' . $handle ] = $data;
		return true;
	}
	function esc_url( $url, $protocols = null, $_context = 'display' ) {
		return str_replace( '&', '&#038;', esc_url_raw( $url, $protocols ) );
	}

	// --- Rendu de la page d'administration.
	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}
	function esc_attr( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
	function wp_create_nonce( $action = -1 ) {
		return 'nonce';
	}
	function wp_json_encode( $data, $options = 0, $depth = 512 ) {
		return json_encode( $data, $options, $depth );
	}
	function esc_html_e( $text, $domain = 'default' ) {
		echo esc_html( $text );
	}
	function get_date_from_gmt( $date, $format = 'Y-m-d H:i:s' ) {
		return $date;
	}
	function esc_attr__( $text ) {
		return esc_attr( $text );
	}
	function esc_html__( $text ) {
		return esc_html( __( $text ) );
	}
	function _n( $single, $plural, $number ) {
		return 1 === (int) $number ? $single : $plural;
	}
	function checked( $checked, $current = true, $echo = true ) {
		$result = (string) $checked === (string) $current ? " checked='checked'" : '';
		if ( $echo ) {
			echo $result;
		}
		return $result;
	}
	function current_user_can( $capability ) {
		return true;
	}
	function wp_die( $message = '' ) {
		throw new RuntimeException( (string) $message );
	}
	function settings_errors() {
		echo '<!-- settings_errors -->';
	}
	function settings_fields( $group ) {
		echo '<input type="hidden" name="option_page" value="' . esc_attr( $group ) . '" />';
	}

	// --- Transients et cron.
	function get_transient( $key ) {
		return isset( G2RD_Test_State::$transients[ $key ] ) ? G2RD_Test_State::$transients[ $key ] : false;
	}
	function set_transient( $key, $value, $ttl = 0 ) {
		G2RD_Test_State::$transients[ $key ] = $value;
		return true;
	}
	function delete_transient( $key ) {
		unset( G2RD_Test_State::$transients[ $key ] );
		return true;
	}
	function wp_next_scheduled( $hook ) {
		return isset( G2RD_Test_State::$scheduled[ $hook ] ) ? G2RD_Test_State::$scheduled[ $hook ] : false;
	}
	function wp_schedule_single_event( $time, $hook ) {
		G2RD_Test_State::$scheduled[ $hook ] = $time;
		return true;
	}
	function wp_clear_scheduled_hook( $hook ) {
		$had = isset( G2RD_Test_State::$scheduled[ $hook ] );
		unset( G2RD_Test_State::$scheduled[ $hook ] );
		return $had ? 1 : 0;
	}
	function wp_cache_delete( $key, $group = '' ) {
		return true;
	}

	// --- HTTP simulé.
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function wp_http_validate_url( $url ) {
		$host = parse_url( $url, PHP_URL_HOST );
		if ( preg_match( '/^(127\.|10\.|192\.168\.|169\.254\.)/', (string) $host ) || 'localhost' === $host ) {
			return false;
		}
		// Comme WordPress : un hôte non résoluble en IPv4 est refusé.
		if ( ! filter_var( $host, FILTER_VALIDATE_IP ) && \G2RD\WPJMGeo\gethostbyname( $host ) === $host ) {
			return false;
		}
		return $url;
	}
	function g2rd_test_http( $method, $url ) {
		G2RD_Test_State::$http_calls[] = $method . ' ' . $url;
		if ( is_callable( G2RD_Test_State::$http_responder ) ) {
			$reply = call_user_func( G2RD_Test_State::$http_responder, $method, $url );
			if ( null !== $reply ) {
				return $reply;
			}
		}
		if ( isset( G2RD_Test_State::$http[ $url ][ $method ] ) ) {
			return G2RD_Test_State::$http[ $url ][ $method ];
		}
		return array( 'response' => array( 'code' => 200 ) );
	}
	function wp_safe_remote_head( $url, $args = array() ) {
		return g2rd_test_http( 'HEAD', $url );
	}
	function wp_safe_remote_get( $url, $args = array() ) {
		G2RD_Test_State::$http_args = $args;
		return g2rd_test_http( 'GET', $url );
	}
	function wp_remote_retrieve_response_code( $response ) {
		return isset( $response['response']['code'] ) ? $response['response']['code'] : '';
	}
}

namespace G2RD\WPJMGeo {
	// Remplace la résolution DNS réelle : le code appelle gethostbyname() sans préfixe depuis ce namespace.
	function gethostbyname( $host ) {
		if ( array_key_exists( $host, \G2RD_Test_State::$dns ) ) {
			return false === \G2RD_Test_State::$dns[ $host ] ? $host : \G2RD_Test_State::$dns[ $host ];
		}
		return '93.184.216.34';
	}
	function checkdnsrr( $host, $type = 'MX' ) {
		return 'AAAA' === $type && ! empty( \G2RD_Test_State::$dns6[ $host ] );
	}
}

namespace {
	foreach ( array( 'Settings', 'Logger', 'UrlChecker', 'ApplicationNormalizer', 'JobQueue', 'UrlCheckQueue', 'GoFetchIntegration', 'PhotonGeocoder', 'Regions', 'Departments', 'PlaceParser', 'PlaceLocator', 'GeocodingIntegration', 'GeocodeQueue', 'RestController', 'AdminMenu', 'RegeocodeTool', 'AdminScreen', 'Dependencies', 'GoogleAssets', 'OsmAssets', 'SettingsPage', 'MigrationTool', 'LocationAutocomplete', 'AdminLocation', 'AdminListColumn', 'LocationHelp', 'PrivacyPolicy', 'Updater' ) as $class ) {
		require_once dirname( __DIR__ ) . '/includes/' . $class . '.php';
	}
}
