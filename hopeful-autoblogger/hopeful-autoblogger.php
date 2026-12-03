<?php
/**
 * Plugin Name: Hopeful AutoBlogger
 * Description: Researches topics for your site and publishes 3-5 SEO-optimised articles a day using the OpenAI API, with images, internal/external links and Rank Math integration.
 * Version: 1.3.1
 * Requires PHP: 7.4
 * Requires at least: 5.8
 * Author: Hopeful Life
 * License: GPL-2.0-or-later
 * Text Domain: hopeful-autoblogger
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'HAB_VERSION', '1.3.1' );
define( 'HAB_DIR', plugin_dir_path( __FILE__ ) );

require_once HAB_DIR . 'includes/class-hab-log.php';
require_once HAB_DIR . 'includes/class-hab-settings.php';
require_once HAB_DIR . 'includes/class-hab-openai.php';
require_once HAB_DIR . 'includes/class-hab-text.php';
require_once HAB_DIR . 'includes/class-hab-topics.php';
require_once HAB_DIR . 'includes/class-hab-links.php';
require_once HAB_DIR . 'includes/class-hab-images.php';
require_once HAB_DIR . 'includes/class-hab-pipeline.php';
require_once HAB_DIR . 'includes/class-hab-scheduler.php';
require_once HAB_DIR . 'includes/class-hab-admin.php';
require_once HAB_DIR . 'includes/class-hab-frontend.php';

add_filter( 'cron_schedules', function ( $schedules ) {
	$schedules['hab_five']   = array(
		'interval' => 300,
		'display'  => 'Every 5 minutes (AutoBlogger)',
	);
	$schedules['hab_minute'] = array(
		'interval' => 60,
		'display'  => 'Every minute (AutoBlogger)',
	);
	return $schedules;
} );

register_activation_hook( __FILE__, function () {
	if ( ! wp_next_scheduled( 'hab_tick' ) ) {
		wp_schedule_event( time() + 30, 'hab_minute', 'hab_tick' );
	}
} );

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'hab_tick' );
	wp_clear_scheduled_hook( 'hab_step' );
	delete_transient( 'hab_lock' );
} );

add_action( 'hab_tick', array( 'HAB_Scheduler', 'tick' ) );
add_action( 'hab_step', array( 'HAB_Scheduler', 'tick' ) );

// Self-heal if the recurring event was lost, and move older installs from the 5-minute to the 1-minute tick.
// The tick is cheap when idle; each minute it nudges a running article along if a chained step was missed.
add_action( 'init', function () {
	$ev = wp_get_scheduled_event( 'hab_tick' );
	if ( ! $ev || 'hab_minute' !== $ev->schedule ) {
		wp_clear_scheduled_hook( 'hab_tick' );
		wp_schedule_event( time() + 30, 'hab_minute', 'hab_tick' );
	}
} );

HAB_Admin::init();
HAB_Frontend::init();
