<?php
/**
 * Widgets that the site owner makes in ApiClay > Widgets and chooses by name in the block or the shortcode.
 *
 * A widget is public: it holds only what the page shows anyway. All widgets use the site's one public App ID.
 *
 * @package ApiClay
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keeps the saved widgets and the App ID that may call their routes.
 */
class ApiClay_Widgets {

	const OPTION      = 'apiclay_widgets';
	const MAX_WIDGETS = 50;
	const MODES       = array( 'template', 'list', 'kv' );
	const MIN_REFRESH = 15;

	/**
	 * Gateway client.
	 *
	 * @var ApiClay_Client
	 */
	private $client;

	/**
	 * Client for App IDs.
	 *
	 * @var ApiClay_MCP
	 */
	private $mcp;

	/**
	 * Constructor.
	 *
	 * @param ApiClay_Client $client Gateway client.
	 * @param ApiClay_MCP    $mcp    Client for App IDs.
	 */
	public function __construct( ApiClay_Client $client, ApiClay_MCP $mcp ) {
		$this->client = $client;
		$this->mcp    = $mcp;
	}

	/**
	 * All saved widgets by their ID.
	 *
	 * @return array
	 */
	public static function all() {
		$saved = get_option( self::OPTION, array() );
		return is_array( $saved ) ? $saved : array();
	}

	/**
	 * One saved widget.
	 *
	 * @param string $id Widget ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		$all = self::all();
		return isset( $all[ (string) $id ] ) ? $all[ (string) $id ] : null;
	}

	/**
	 * Read one text field.
	 *
	 * @param array  $input Submitted fields.
	 * @param string $key   Name of the field.
	 * @param int    $max   Most characters.
	 * @return string
	 */
	private static function text( $input, $key, $max ) {
		return isset( $input[ $key ] ) && is_scalar( $input[ $key ] ) ? mb_substr( sanitize_text_field( (string) $input[ $key ] ), 0, $max ) : '';
	}

	/**
	 * Check a submitted widget.
	 *
	 * @param array $input Submitted fields.
	 * @return array|WP_Error
	 */
	public static function clean( $input ) {
		$name = self::text( $input, 'name', 80 );
		if ( '' === $name ) {
			return new WP_Error( 'apiclay_widget', __( 'Give the widget a name.', 'apiclay' ) );
		}
		$route = ApiClay_Client::sanitize_full_route( self::text( $input, 'route', 500 ) );
		if ( is_wp_error( $route ) ) {
			return $route;
		}
		if ( preg_match( '/[{}]/', $route ) ) {
			return new WP_Error( 'apiclay_widget', __( 'This route cannot be used in a widget, because a part of its address changes. Use the shortcode or the ApiClay Data block.', 'apiclay' ) );
		}
		if ( 0 === stripos( $route, 'apiclay/' ) ) {
			return new WP_Error( 'apiclay_widget', __( 'A widget can use the APIs of the marketplace only.', 'apiclay' ) );
		}
		$method = strtoupper( self::text( $input, 'method', 10 ) );
		if ( ! in_array( $method, array( 'GET', 'POST' ), true ) ) {
			return new WP_Error( 'apiclay_widget', __( 'Only GET and POST routes work in a widget.', 'apiclay' ) );
		}
		$params = isset( $input['params'] ) && is_array( $input['params'] ) ? $input['params'] : array();
		$mode   = self::text( $input, 'mode', 20 );
		if ( ! in_array( $mode, self::MODES, true ) ) {
			return new WP_Error( 'apiclay_widget', __( 'Unknown way to show the data.', 'apiclay' ) );
		}
		$template = self::text( $input, 'template', 1000 );
		if ( 'template' === $mode && '' === $template ) {
			return new WP_Error( 'apiclay_widget', __( 'Write the text to show.', 'apiclay' ) );
		}
		$refresh = isset( $input['refresh'] ) ? absint( $input['refresh'] ) : 0;
		if ( $refresh > 0 ) {
			$refresh = max( self::MIN_REFRESH, min( DAY_IN_SECONDS, $refresh ) );
		}
		$widget = array(
			'name'     => $name,
			'title'    => self::text( $input, 'title', 200 ),
			'route'    => $route,
			'method'   => $method,
			'params'   => $params,
			'field'    => self::text( $input, 'field', 300 ),
			'mode'     => $mode,
			'template' => $template,
			'refresh'  => $refresh,
			'loading'  => self::text( $input, 'loading', 200 ),
			'empty'    => self::text( $input, 'empty', 200 ),
			'error'    => self::text( $input, 'error', 200 ),
		);
		$json   = (string) wp_json_encode( $widget );
		if ( strlen( $json ) > 15000 ) {
			return new WP_Error( 'apiclay_widget', __( 'The inputs are too long.', 'apiclay' ) );
		}
		// Every visitor can read these fields.
		if ( preg_match( '/apiclay_[A-Za-z0-9_-]{8}/i', $json ) ) {
			return new WP_Error( 'apiclay_widget', __( 'Visitors can see a widget. Take the ApiClay API key out of it.', 'apiclay' ) );
		}
		return $widget;
	}

	/**
	 * Route of a widget in the form that Client Apps use.
	 *
	 * @param array $widget Widget.
	 * @return array
	 */
	private static function route_of( $widget ) {
		$parts = explode( '/', $widget['route'], 2 );
		return array(
			'vendor' => $parts[0],
			'method' => $widget['method'],
			'path'   => $parts[1],
		);
	}

	/**
	 * Let the site's App ID call the route of this widget. Makes the App ID with the first widget.
	 *
	 * @param array $widget Widget to save.
	 * @param array $others The other saved widgets.
	 * @return array|WP_Error app_id and is_new.
	 */
	private function allow_route( $widget, $others ) {
		$origin  = ApiClay_MCP::detect_site_origin();
		$origins = '' !== $origin ? array( $origin ) : array();
		$app_id  = $this->client->get_client_app_id();
		if ( '' !== $app_id ) {
			$added = $this->mcp->add_client_app(
				$app_id,
				array(
					'routes'      => array( self::route_of( $widget ) ),
					'web_origins' => $origins,
				)
			);
			if ( ! is_wp_error( $added ) ) {
				return array(
					'app_id' => $app_id,
					'is_new' => false,
				);
			}
			// The App ID is of another ApiClay account, or its routes cannot be changed from here.
			if ( ! preg_match( '/(not_owner|group_shared|app_not_found)$/i', $added->get_error_code() ) ) {
				return $added;
			}
		}
		$routes = array();
		foreach ( array_merge( array_values( $others ), array( $widget ) ) as $one ) {
			$routes[ $one['method'] . ' ' . $one['route'] ] = self::route_of( $one );
		}
		$name = trim( (string) get_bloginfo( 'name' ) );
		$made = $this->mcp->create_client_app(
			array(
				'name'        => mb_substr( '' !== $name ? $name : 'WordPress site', 0, 80 ),
				'platform'    => 'web',
				'routes'      => array_values( $routes ),
				'web_origins' => $origins,
			)
		);
		if ( is_wp_error( $made ) ) {
			return $made;
		}
		$valid = ApiClay_Client::sanitize_app_id( isset( $made['app_id'] ) ? (string) $made['app_id'] : '' );
		if ( is_wp_error( $valid ) ) {
			return $valid;
		}
		$settings                  = $this->client->get_settings();
		$settings['client_app_id'] = $valid;
		update_option( APICLAY_OPTION_KEY, $settings, false );
		return array(
			'app_id' => $valid,
			'is_new' => '' !== $app_id,
		);
	}

	/**
	 * Save a new or changed widget.
	 *
	 * @param array $input Submitted fields, with id for a changed one.
	 * @return array|WP_Error
	 */
	public function save( $input ) {
		$widget = self::clean( $input );
		if ( is_wp_error( $widget ) ) {
			return $widget;
		}
		$all = self::all();
		$id  = self::text( $input, 'id', 40 );
		if ( '' !== $id && ! isset( $all[ $id ] ) ) {
			return new WP_Error( 'apiclay_widget', __( 'This widget was deleted. Save it as a new one.', 'apiclay' ) );
		}
		if ( '' === $id && count( $all ) >= self::MAX_WIDGETS ) {
			/* translators: %d: most widgets of one site. */
			return new WP_Error( 'apiclay_widget', sprintf( __( 'A site can have %d widgets. Delete one first.', 'apiclay' ), self::MAX_WIDGETS ) );
		}
		$others = $all;
		unset( $others[ $id ] );
		$app = $this->allow_route( $widget, $others );
		if ( is_wp_error( $app ) ) {
			return $app;
		}
		if ( '' === $id ) {
			$id = 'w' . strtolower( wp_generate_password( 8, false ) );
		}
		// Read again, because the call above can take some seconds.
		$all        = self::all();
		$all[ $id ] = $widget;
		update_option( self::OPTION, $all, false );
		return array(
			'id'      => $id,
			'widget'  => $widget,
			'app_id'  => $app['app_id'],
			'new_app' => $app['is_new'],
		);
	}

	/**
	 * Delete a widget.
	 *
	 * @param string $id Widget ID.
	 * @return array
	 */
	public static function delete( $id ) {
		$all = self::all();
		unset( $all[ (string) $id ] );
		update_option( self::OPTION, $all, false );
		return array( 'deleted' => true );
	}
}
