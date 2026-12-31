<?php
/**
 * Monitors: ApiClay calls an API on a schedule and tells this site when the answer changes.
 *
 * The message is signed. Nothing is done with a message before its signature, age and number are checked.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Creates monitors, receives their messages, and does what the owner chose.
 */
class ApiClay_Monitors {

	const RULES_OPTION  = 'apiclay_monitor_rules';
	const NOTES_OPTION  = 'apiclay_monitor_notes';
	const SECRET_OPTION = 'apiclay_monitor_secret';
	const SEEN_PREFIX   = 'apiclay_seen_';
	const MAX_AGE       = 300;
	const MAX_BODY      = 262144;
	const INTERVALS     = array( 300, 900, 3600, 21600, 86400, 604800 );
	const ACTIONS       = array( 'note', 'email', 'price', 'detail' );

	/**
	 * Gateway client.
	 *
	 * @var ApiClay_Client
	 */
	private $client;

	/**
	 * Constructor.
	 *
	 * @param ApiClay_Client $client Gateway client.
	 */
	public function __construct( ApiClay_Client $client ) {
		$this->client = $client;
	}

	/**
	 * Register the address that receives the messages.
	 *
	 * @return void
	 */
	public function register_hooks() {
		add_action( 'rest_api_init', array( $this, 'register_route' ) );
	}

	/**
	 * Register POST /wp-json/apiclay/v1/monitor.
	 *
	 * @return void
	 */
	public function register_route() {
		register_rest_route(
			'apiclay/v1',
			'/monitor',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'receive' ),
				'permission_callback' => array( $this, 'check_signature' ),
			)
		);
	}

	/**
	 * Rules by monitor ID.
	 *
	 * @return array
	 */
	private static function rules() {
		$rules = get_option( self::RULES_OPTION, array() );
		return is_array( $rules ) ? $rules : array();
	}

	/**
	 * Address for the messages, or an error when ApiClay cannot reach this site.
	 *
	 * @return string|WP_Error
	 */
	public static function webhook_url() {
		$url  = rest_url( 'apiclay/v1/monitor' );
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) || 'localhost' === $host || preg_match( '/\.(local|localhost|test|internal)$/', $host ) || preg_match( '/^(10|127|192\.168|172\.(1[6-9]|2\d|3[01]))\./', $host ) ) {
			return new WP_Error( 'apiclay_not_public', __( 'Monitors need a public https:// address, because ApiClay sends a message to this site when something changes.', 'apiclay' ) );
		}
		return $url;
	}

	/**
	 * The secret that signs the messages. Made here, never shown.
	 *
	 * @return string
	 */
	private static function secret() {
		$secret = (string) get_option( self::SECRET_OPTION, '' );
		if ( '' === $secret ) {
			$secret = 'whsec_' . bin2hex( random_bytes( 24 ) );
			update_option( self::SECRET_OPTION, $secret, false );
		}
		return $secret;
	}

	/**
	 * Let a message in only with a right signature that is not old.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function check_signature( $request ) {
		$secret    = (string) get_option( self::SECRET_OPTION, '' );
		$signature = trim( (string) $request->get_header( 'x_apiclay_signature_256' ) );
		$sent_at   = trim( (string) $request->get_header( 'x_apiclay_timestamp' ) );
		$body      = (string) $request->get_body();
		$refused   = new WP_Error( 'apiclay_bad_signature', __( 'The message is not signed by ApiClay.', 'apiclay' ), array( 'status' => 401 ) );
		if ( '' === $secret || strlen( $body ) > self::MAX_BODY || ! preg_match( '/^\d{1,12}(\.\d+)?$/', $sent_at ) ) {
			return $refused;
		}
		$age = time() - (int) $sent_at;
		if ( $age > self::MAX_AGE || $age < -60 ) {
			return $refused;
		}
		return hash_equals( 'sha256=' . hash_hmac( 'sha256', $sent_at . '.' . $body, $secret ), $signature ) ? true : $refused;
	}

	/**
	 * Take a delivery for this request. False when it was handled before.
	 *
	 * @param string $name Option name.
	 * @return bool
	 */
	private static function take_delivery( $name ) {
		global $wpdb;
		// An old message is refused by its age, so its number is not needed any more.
		// phpcs:disable WordPress.DB.DirectDatabaseQuery
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_value < %d", $wpdb->esc_like( self::SEEN_PREFIX ) . '%', time() - 2 * self::MAX_AGE ) );
		// One statement, so two copies that arrive together cannot both be handled.
		$added = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %d, 'no')", $name, time() ) );
		// phpcs:enable
		return 1 === (int) $added;
	}

	/**
	 * Handle a message with a right signature.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function receive( $request ) {
		$payload = json_decode( (string) $request->get_body(), true );
		if ( ! is_array( $payload ) ) {
			return new WP_REST_Response( array( 'ok' => false ), 400 );
		}
		$delivery = trim( (string) $request->get_header( 'x_apiclay_delivery' ) );
		$seen     = self::SEEN_PREFIX . substr( hash( 'sha256', '' !== $delivery ? $delivery : (string) $request->get_body() ), 0, 40 );
		if ( ! self::take_delivery( $seen ) ) {
			return new WP_REST_Response(
				array(
					'ok'        => true,
					'duplicate' => true,
				),
				200
			);
		}

		$id     = isset( $payload['monitor_id'] ) ? (string) $payload['monitor_id'] : '';
		$rules  = self::rules();
		$rule   = isset( $rules[ $id ] ) ? $rules[ $id ] : null;
		$failed = isset( $payload['event'] ) && 'monitor.failed' === $payload['event'];
		$value  = self::watched_value( $payload, $rule ? $rule['path'] : '' );
		try {
			$note = $rule && ! $failed ? $this->act( $rule, $payload, $value ) : ( $failed ? __( 'The API could not be checked.', 'apiclay' ) : __( 'The answer changed.', 'apiclay' ) );
			/**
			 * Fires after a monitor of this site reported a change.
			 *
			 * @param array      $payload Message of ApiClay.
			 * @param mixed      $value   Watched value.
			 * @param array|null $rule    What the owner chose.
			 */
			do_action( 'apiclay_monitor_changed', $payload, $value, $rule );
		} catch ( Throwable $error ) {
			// Forgotten again, so that ApiClay's next try is handled.
			global $wpdb;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->delete( $wpdb->options, array( 'option_name' => $seen ) );
			return new WP_REST_Response( array( 'ok' => false ), 500 );
		}
		self::add_note( isset( $payload['name'] ) ? (string) $payload['name'] : '', $note );
		return new WP_REST_Response( array( 'ok' => true ), 200 );
	}

	/**
	 * Read the watched value from a message.
	 *
	 * @param array  $payload Message.
	 * @param string $path    Watched path, or an empty text for the whole answer.
	 * @return mixed
	 */
	public static function watched_value( $payload, $path ) {
		$sample = isset( $payload['sample'] ) ? $payload['sample'] : null;
		if ( is_string( $sample ) ) {
			$decoded = json_decode( $sample, true );
			$sample  = null === $decoded ? $sample : $decoded;
		}
		if ( '' === $path ) {
			return $sample;
		}
		// A monitor of one value sends {"price.amount": 89.5}.
		$value = is_array( $sample ) && array_key_exists( $path, $sample ) ? $sample[ $path ] : ApiClay_Store::value_at( $sample, $path );
		return is_array( $value ) && ! empty( $value['$missing'] ) ? null : $value;
	}

	/**
	 * Do what the owner chose.
	 *
	 * @param array $rule    Rule.
	 * @param array $payload Message.
	 * @param mixed $value   Watched value.
	 * @return string What was done, for the list on the page.
	 */
	private function act( $rule, $payload, $value ) {
		$text = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
		$text = mb_substr( sanitize_text_field( $text ), 0, 200 );
		if ( 'price' === $rule['action'] || 'detail' === $rule['action'] ) {
			if ( ! class_exists( 'WooCommerce' ) ) {
				return __( 'Not saved, because WooCommerce is not active.', 'apiclay' );
			}
			if ( null === $value ) {
				return __( 'Not saved, because the watched value is missing in the answer.', 'apiclay' );
			}
			$store = new ApiClay_Store( $this->client );
			$done  = $store->apply_from_monitor( $rule['product_id'], $rule['action'], $rule['key'], $value, $rule['rule'] );
			if ( is_wp_error( $done ) ) {
				return $done->get_error_message();
			}
			/* translators: 1: product, 2: old value, 3: new value. */
			return sprintf( __( '%1$s: "%2$s" is now "%3$s".', 'apiclay' ), $done['title'], $done['old'], $done['new'] );
		}
		if ( 'email' === $rule['action'] ) {
			$name = isset( $payload['name'] ) ? sanitize_text_field( (string) $payload['name'] ) : '';
			$why  = '';
			$note = function ( $error ) use ( &$why ) {
				$why = mb_substr( sanitize_text_field( $error->get_error_message() ), 0, 200 );
			};
			add_action( 'wp_mail_failed', $note );
			$to   = get_option( 'admin_email' );
			/* translators: 1: site name, 2: monitor name. */
			$subject = sprintf( __( '[%1$s] %2$s changed', 'apiclay' ), wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES ), $name );
			/* translators: 1: monitor name, 2: new value. */
			$body = sprintf( __( 'Your ApiClay monitor "%1$s" found a change. New value: %2$s', 'apiclay' ), $name, $text );
			// Some hosts refuse WordPress's usual sender, wordpress@ the site's address, so try the admin address next.
			$sent = wp_mail( $to, $subject, $body ) || wp_mail( $to, $subject, $body, array( 'From: ' . $to ) );
			remove_action( 'wp_mail_failed', $note );
			if ( $sent ) {
				/* translators: %s: new value. */
				return sprintf( __( 'Email sent. New value: %s', 'apiclay' ), $text );
			}
			/* translators: 1: new value, 2: reason given by WordPress. */
			return trim( sprintf( __( 'WordPress could not send the email. New value: %1$s. %2$s', 'apiclay' ), $text, $why ) );
		}
		/* translators: %s: new value. */
		return sprintf( __( 'New value: %s', 'apiclay' ), $text );
	}

	/**
	 * Remember what happened, for the list on the page.
	 *
	 * @param string $name Monitor name.
	 * @param string $text What happened.
	 * @return void
	 */
	private static function add_note( $name, $text ) {
		$notes = get_option( self::NOTES_OPTION, array() );
		$notes = is_array( $notes ) ? $notes : array();
		array_unshift(
			$notes,
			array(
				'time' => time(),
				'name' => mb_substr( sanitize_text_field( $name ), 0, 80 ),
				'text' => mb_substr( $text, 0, 500 ),
			)
		);
		update_option( self::NOTES_OPTION, array_slice( $notes, 0, 30 ), false );
	}

	/**
	 * All monitors of the account, with what this site does for each.
	 *
	 * @return array|WP_Error
	 */
	public function all() {
		$answer = $this->client->list_monitors();
		if ( is_wp_error( $answer ) ) {
			return $answer;
		}
		$list  = isset( $answer['data']['monitors'] ) && is_array( $answer['data']['monitors'] ) ? $answer['data']['monitors'] : array();
		$rules = self::rules();
		$out   = array();
		foreach ( $list as $monitor ) {
			$id    = isset( $monitor['monitor_id'] ) ? (string) $monitor['monitor_id'] : ( isset( $monitor['id'] ) ? (string) $monitor['id'] : '' );
			$rule  = isset( $rules[ $id ] ) ? $rules[ $id ] : null;
			$state = isset( $monitor['state'] ) && is_array( $monitor['state'] ) ? $monitor['state'] : array();
			$out[] = array(
				'id'       => $id,
				'name'     => isset( $monitor['name'] ) ? (string) $monitor['name'] : '',
				'route'    => isset( $monitor['target']['vendor'], $monitor['target']['path'] ) ? $monitor['target']['vendor'] . '/' . ltrim( (string) $monitor['target']['path'], '/' ) : '',
				'interval' => isset( $monitor['schedule']['interval_seconds'] ) ? (int) $monitor['schedule']['interval_seconds'] : 0,
				'active'   => ! empty( $monitor['active'] ),
				'checked'  => isset( $state['last_run_at'] ) ? (int) $state['last_run_at'] : 0,
				'changed'  => isset( $state['last_change_at'] ) ? (int) $state['last_change_at'] : 0,
				'error'    => isset( $state['last_error'] ) && is_string( $state['last_error'] ) ? mb_substr( $state['last_error'], 0, 200 ) : '',
				'here'     => null !== $rule,
				'action'   => $rule ? $rule['action'] : '',
				'product'  => $rule && $rule['product_id'] ? wp_strip_all_tags( get_the_title( $rule['product_id'] ) ) : '',
				'paused'   => $rule && ! empty( $rule['paused'] ),
			);
		}
		return array(
			'monitors' => $out,
			'notes'    => get_option( self::NOTES_OPTION, array() ),
		);
	}

	/**
	 * Create a monitor. The first check runs at once and uses credits.
	 *
	 * @param array $input name, route, method, params, interval, path, action, product_id, key, price_rule.
	 * @return array|WP_Error
	 */
	public function create( $input ) {
		$url = self::webhook_url();
		if ( is_wp_error( $url ) ) {
			return $url;
		}
		$get   = function ( $key ) use ( $input ) {
			return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? sanitize_text_field( (string) $input[ $key ] ) : '';
		};
		$route = ApiClay_Client::sanitize_full_route( $get( 'route' ) );
		if ( is_wp_error( $route ) ) {
			return $route;
		}
		list( $vendor, $path ) = explode( '/', $route, 2 );
		if ( ! $this->client->is_route_allowed( $vendor, $path ) ) {
			return new WP_Error( 'apiclay_route_not_allowed', __( 'This ApiClay route is not permitted by the site Allowed Routes configuration.', 'apiclay' ) );
		}
		$name = mb_substr( $get( 'name' ), 0, 80 );
		if ( '' === $name ) {
			return new WP_Error( 'apiclay_monitor', __( 'Give the monitor a name.', 'apiclay' ) );
		}
		$interval = absint( $get( 'interval' ) );
		$action   = $get( 'action' );
		$watch    = $get( 'path' );
		if ( ! in_array( $interval, self::INTERVALS, true ) || ! in_array( $action, self::ACTIONS, true ) ) {
			return new WP_Error( 'apiclay_monitor', __( 'Choose how often to check and what to do.', 'apiclay' ) );
		}
		if ( '' !== $watch && ! preg_match( '/^[A-Za-z0-9_-]+(\[\d+\])*(\.[A-Za-z0-9_-]+(\[\d+\])*)*$/', $watch ) ) {
			return new WP_Error( 'apiclay_monitor', __( 'This value cannot be watched, because its name has special characters.', 'apiclay' ) );
		}
		$product_id = 0;
		$rule       = ApiClay_Pricing::validate_rule( isset( $input['price_rule'] ) ? $input['price_rule'] : array() );
		if ( is_wp_error( $rule ) ) {
			return $rule;
		}
		if ( 'price' === $action || 'detail' === $action ) {
			$product_id = absint( $get( 'product_id' ) );
			if ( ! class_exists( 'WooCommerce' ) || ! wc_get_product( $product_id ) || ! current_user_can( 'edit_post', $product_id ) ) {
				return new WP_Error( 'apiclay_monitor', __( 'Choose a product.', 'apiclay' ) );
			}
			if ( '' === $watch ) {
				return new WP_Error( 'apiclay_monitor', __( 'Choose the value to watch.', 'apiclay' ) );
			}
			if ( 'detail' === $action && '' === $get( 'key' ) ) {
				return new WP_Error( 'apiclay_monitor', __( 'Give the product detail a name.', 'apiclay' ) );
			}
		}

		$post   = 'POST' === strtoupper( $get( 'method' ) );
		$params = isset( $input['params'] ) && is_array( $input['params'] ) ? $input['params'] : array();
		$target = array(
			'vendor' => $vendor,
			'path'   => ApiClay_Client::encode_path( $path ),
			'method' => $post ? 'POST' : 'GET',
		);
		if ( $params && $post ) {
			$target['body'] = $params;
		} elseif ( $params ) {
			$target['query'] = array();
			foreach ( $params as $key => $value ) {
				$target['query'][ (string) $key ] = is_scalar( $value ) ? (string) $value : (string) wp_json_encode( $value );
			}
		}
		$payload = array(
			'name'     => $name,
			'target'   => $target,
			'schedule' => array( 'interval_seconds' => $interval ),
			'webhook'  => array(
				'url'    => $url,
				'secret' => self::secret(),
			),
			'active'   => true,
		);
		if ( '' !== $watch ) {
			$payload['diff'] = array(
				'mode'  => 'jsonpath',
				'paths' => array( $watch ),
			);
		}
		$made = $this->client->create_monitor( $payload );
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		$data = is_array( $made['data'] ) ? $made['data'] : array();
		$id   = isset( $data['monitor_id'] ) ? $data['monitor_id'] : ( isset( $data['monitor']['monitor_id'] ) ? $data['monitor']['monitor_id'] : ( isset( $data['monitor']['id'] ) ? $data['monitor']['id'] : '' ) );
		if ( '' === (string) $id ) {
			return new WP_Error( 'apiclay_monitor', __( 'ApiClay did not confirm the monitor. Look in the list before you try again.', 'apiclay' ) );
		}
		$rules                 = self::rules();
		$rules[ (string) $id ] = array(
			'action'     => $action,
			'path'       => $watch,
			'product_id' => $product_id,
			'key'        => mb_substr( $get( 'key' ), 0, 100 ),
			'rule'       => $rule,
		);
		update_option( self::RULES_OPTION, $rules, false );
		return array( 'id' => (string) $id );
	}

	/**
	 * Run, pause, continue or delete a monitor, or read its messages.
	 *
	 * @param array $input id, act.
	 * @return array|WP_Error
	 */
	public function control( $input ) {
		$id  = isset( $input['id'] ) ? (string) $input['id'] : '';
		$act = isset( $input['act'] ) ? sanitize_key( (string) $input['act'] ) : '';
		if ( 'run' === $act ) {
			$done = $this->client->run_monitor( $id );
		} elseif ( 'pause' === $act || 'resume' === $act ) {
			$done = $this->client->set_monitor_active( $id, 'resume' === $act );
		} elseif ( 'delete' === $act ) {
			$done = $this->client->delete_monitor( $id );
		} elseif ( 'messages' === $act ) {
			$done = $this->client->list_monitor_deliveries( $id );
			return is_wp_error( $done ) ? $done : array( 'messages' => isset( $done['data']['deliveries'] ) ? $done['data']['deliveries'] : array() );
		} else {
			return new WP_Error( 'apiclay_monitor', __( 'Unknown action.', 'apiclay' ) );
		}
		if ( is_wp_error( $done ) ) {
			return $done;
		}
		$rules = self::rules();
		if ( isset( $rules[ $id ] ) ) {
			if ( 'delete' === $act ) {
				unset( $rules[ $id ] );
			} else {
				unset( $rules[ $id ]['paused'] );
			}
			update_option( self::RULES_OPTION, $rules, false );
		}
		return array( 'ok' => true );
	}

	/**
	 * Pause the monitors of this site, so a switched-off plugin does not use credits.
	 *
	 * WordPress always switches a plugin off before it deletes it, so this also covers deleting.
	 *
	 * @return void
	 */
	public static function pause_all() {
		$rules = self::rules();
		if ( empty( $rules ) ) {
			return;
		}
		$client = new ApiClay_Client();
		$answer = $client->list_monitors();
		if ( is_wp_error( $answer ) || empty( $answer['data']['monitors'] ) || ! is_array( $answer['data']['monitors'] ) ) {
			return;
		}
		$until = time() + 60;
		foreach ( $answer['data']['monitors'] as $monitor ) {
			$id = isset( $monitor['monitor_id'] ) ? (string) $monitor['monitor_id'] : '';
			if ( ! isset( $rules[ $id ] ) || empty( $monitor['active'] ) || time() > $until ) {
				continue;
			}
			if ( ! is_wp_error( $client->set_monitor_active( $id, false ) ) ) {
				$rules[ $id ]['paused'] = true;
			}
		}
		update_option( self::RULES_OPTION, $rules, false );
	}
}
