<?php
/**
 * Uninstall routine for the ApiClay WordPress plugin.
 *
 * Removes all plugin options and cached ApiClay transients cleanly when the
 * plugin is deleted from WordPress.
 *
 * @package ApiClay
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

/**
 * Clean up all ApiClay options and transients for the current site.
 *
 * @return void
 */
function apiclay_uninstall_cleanup_site() {
	global $wpdb;

	delete_option( 'apiclay_settings' );
	delete_option( 'apiclay_publisher_settings' );
	delete_option( 'apiclay_cache_version' );
	delete_option( 'apiclay_widgets' );
	delete_option( 'apiclay_price_undo' );
	delete_option( 'apiclay_fill_jobs' );
	delete_option( 'apiclay_update_run' );
	delete_post_meta_by_key( '_apiclay_update_undo' );
	delete_option( 'apiclay_monitor_rules' );
	delete_option( 'apiclay_monitor_notes' );
	delete_option( 'apiclay_monitor_secret' );

	if ( isset( $wpdb ) && is_object( $wpdb ) && isset( $wpdb->options ) ) {
		$transient_like         = $wpdb->esc_like( '_transient_apiclay_' ) . '%';
		$transient_timeout_like = $wpdb->esc_like( '_transient_timeout_apiclay_' ) . '%';

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s",
				$transient_like,
				$transient_timeout_like,
				$wpdb->esc_like( 'apiclay_seen_' ) . '%'
			)
		);
	}
}

if ( is_multisite() ) {
	$apiclay_site_ids = get_sites( array( 'fields' => 'ids' ) );
	foreach ( $apiclay_site_ids as $apiclay_site_id ) {
		switch_to_blog( (int) $apiclay_site_id );
		apiclay_uninstall_cleanup_site();
		restore_current_blog();
	}
} else {
	apiclay_uninstall_cleanup_site();
}
