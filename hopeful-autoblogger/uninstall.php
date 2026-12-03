<?php
if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}
wp_clear_scheduled_hook( 'hab_tick' );
foreach ( array( 'hab_settings', 'hab_state', 'hab_job', 'hab_topics', 'hab_log', 'hab_used_images' ) as $opt ) {
	delete_option( $opt );
}
delete_transient( 'hab_lock' );
delete_transient( 'hab_site_context' );
