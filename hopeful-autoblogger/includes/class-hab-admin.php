<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HAB_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_init', function () {
			register_setting( 'hab_group', HAB_Settings::OPTION, array( 'sanitize_callback' => array( 'HAB_Settings', 'sanitize' ) ) );
		} );
		add_action( 'admin_post_hab_action', array( __CLASS__, 'handle_action' ) );
	}

	public static function menu() {
		add_menu_page( 'AutoBlogger', 'AutoBlogger', 'manage_options', 'hab', array( __CLASS__, 'page' ), 'dashicons-edit-large', 58 );
	}

	public static function handle_action() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'Not allowed' );
		}
		check_admin_referer( 'hab_action' );
		$do  = sanitize_key( $_POST['do'] ?? '' );
		$msg = '';
		switch ( $do ) {
			case 'run':
				$msg = HAB_Scheduler::start_manual() ? 'Article started. Its steps run back to back; refresh in a minute and watch the activity log.' : 'An article is already in progress.';
				if ( function_exists( 'spawn_cron' ) ) {
					spawn_cron();
				}
				break;
			case 'topics':
				try {
					$n   = count( HAB_Topics::refill() );
					$msg = "Topic queue refilled ({$n} ideas).";
				} catch ( Exception $e ) {
					$msg = 'Failed: ' . $e->getMessage();
				}
				break;
			case 'reset':
				delete_option( 'hab_job' );
				delete_transient( 'hab_lock' );
				$msg = 'Current job and lock cleared.';
				break;
			case 'clearlog':
				HAB_Log::clear();
				$msg = 'Log cleared.';
				break;
			case 'models':
				$m   = HAB_OpenAI::models();
				$msg = is_wp_error( $m ) ? 'Failed: ' . $m->get_error_message() : 'API key works. Models: ' . implode( ', ', $m );
				break;
		}
		wp_safe_redirect( add_query_arg( array( 'page' => 'hab', 'hab_msg' => rawurlencode( $msg ) ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private static function button( $do, $label, $class = 'secondary' ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin:0 8px 8px 0">';
		wp_nonce_field( 'hab_action' );
		echo '<input type="hidden" name="action" value="hab_action"><input type="hidden" name="do" value="' . esc_attr( $do ) . '">';
		submit_button( $label, $class, 'submit', false );
		echo '</form>';
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s     = HAB_Settings::all();
		$state = get_option( 'hab_state', array() );
		$job   = get_option( 'hab_job' );
		$topics = get_option( 'hab_topics', array() );
		$next  = HAB_Scheduler::next_due();
		echo '<div class="wrap"><h1>Hopeful AutoBlogger</h1>';
		if ( ! empty( $_GET['hab_msg'] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html( rawurldecode( wp_unslash( $_GET['hab_msg'] ) ) ) . '</p></div>';
		}

		echo '<h2>Status</h2><table class="widefat striped" style="max-width:760px"><tbody>';
		printf( '<tr><td>Automatic publishing</td><td><strong>%s</strong></td></tr>', $s['enabled'] ? 'ON' : 'OFF' );
		printf( '<tr><td>Today (%s)</td><td>%d of %d articles done, %d failures</td></tr>', esc_html( wp_date( 'D j M' ) ), (int) ( $state['done'] ?? 0 ), (int) $s['per_day'], (int) ( $state['fails'] ?? 0 ) );
		printf( '<tr><td>Next article due</td><td>%s</td></tr>', $next ? esc_html( wp_date( 'H:i', $next ) ) : 'Done for today' );
		printf( '<tr><td>Current job</td><td>%s</td></tr>', $job ? 'Stage: ' . esc_html( $job['stage'] ) : 'Idle' );
		printf( '<tr><td>Topics queued</td><td>%d</td></tr>', count( $topics ) );
		printf( '<tr><td>OpenAI key</td><td>%s</td></tr>', HAB_Settings::get( 'openai_key' ) ? 'Set' : '<span style="color:#b32d2e">Missing</span>' );
		printf( '<tr><td>WP-Cron</td><td>%s</td></tr>', ( defined( 'DISABLE_WP_CRON' ) && DISABLE_WP_CRON ) ? 'Disabled in wp-config (make sure a server cron calls wp-cron.php every 5 min)' : 'Runs on site visits. For reliable timing on a low-traffic site, set up a server cron (see below).' );
		echo '</tbody></table><p>';
		self::button( 'run', 'Write one article now', 'primary' );
		self::button( 'topics', 'Refresh topic ideas' );
		self::button( 'models', 'Test API key / load my models' );
		self::button( 'reset', 'Reset stuck job' );
		echo '</p>';

		echo '<form method="post" action="options.php">';
		settings_fields( 'hab_group' );
		foreach ( HAB_Settings::fields() as $group => $fields ) {
			echo '<h2>' . esc_html( $group ) . '</h2><table class="form-table" role="presentation">';
			foreach ( $fields as $key => $f ) {
				list( $label, $type, $help ) = $f;
				$name = HAB_Settings::OPTION . '[' . $key . ']';
				$val  = $s[ $key ];
				echo '<tr><th scope="row"><label for="hab_' . esc_attr( $key ) . '">' . esc_html( $label ) . '</label></th><td>';
				switch ( $type ) {
					case 'checkbox':
						printf( '<input type="checkbox" id="hab_%1$s" name="%2$s" value="1" %3$s>', esc_attr( $key ), esc_attr( $name ), checked( $val, 1, false ) );
						break;
					case 'number':
						printf( '<input type="number" class="small-text" id="hab_%1$s" name="%2$s" value="%3$s" %4$s %5$s>', esc_attr( $key ), esc_attr( $name ), esc_attr( $val ), isset( $f[3]['min'] ) ? 'min="' . (int) $f[3]['min'] . '"' : '', isset( $f[3]['max'] ) ? 'max="' . (int) $f[3]['max'] . '"' : '' );
						break;
					case 'select':
						echo '<select id="hab_' . esc_attr( $key ) . '" name="' . esc_attr( $name ) . '">';
						foreach ( $f[3] as $v => $l ) {
							printf( '<option value="%s" %s>%s</option>', esc_attr( $v ), selected( $val, $v, false ), esc_html( $l ) );
						}
						echo '</select>';
						break;
					case 'password':
						printf( '<input type="password" class="regular-text" id="hab_%1$s" name="%2$s" value="" placeholder="%3$s" autocomplete="new-password">', esc_attr( $key ), esc_attr( $name ), $val ? 'Saved (leave blank to keep)' : 'Paste key' );
						break;
					case 'textarea':
						printf( '<textarea class="large-text" rows="4" id="hab_%1$s" name="%2$s">%3$s</textarea>', esc_attr( $key ), esc_attr( $name ), esc_textarea( $val ) );
						break;
					default:
						printf( '<input type="text" class="regular-text" id="hab_%1$s" name="%2$s" value="%3$s">', esc_attr( $key ), esc_attr( $name ), esc_attr( $val ) );
				}
				if ( $help ) {
					echo '<p class="description">' . esc_html( $help ) . '</p>';
				}
				echo '</td></tr>';
			}
			echo '</table>';
		}
		submit_button();
		echo '</form>';

		echo '<h2>Reliable scheduling (recommended on Hostinger)</h2><p>Once an article starts, its steps chain automatically. But the daily schedule still relies on WP-Cron, which only fires when someone visits the site. In hPanel &rarr; Advanced &rarr; Cron Jobs add a job every minute running:</p><code>wget -q -O - ' . esc_html( site_url( 'wp-cron.php?doing_wp_cron' ) ) . ' &gt;/dev/null 2&gt;&amp;1</code><p>then add <code>define(\'DISABLE_WP_CRON\', true);</code> to wp-config.php.</p>';

		echo '<h2>Upcoming topics</h2>';
		if ( $topics ) {
			echo '<ol>';
			foreach ( array_slice( $topics, 0, 10 ) as $t ) {
				echo '<li>' . esc_html( $t['title_idea'] ) . ' <em>(' . esc_html( $t['keyword'] ) . ')</em></li>';
			}
			echo '</ol>';
		} else {
			echo '<p>None yet; the queue fills automatically on the first run.</p>';
		}

		echo '<h2>Activity log</h2>';
		self::button( 'clearlog', 'Clear log' );
		echo '<table class="widefat striped" style="max-width:1000px"><tbody>';
		foreach ( array_slice( HAB_Log::all(), 0, 60 ) as $row ) {
			printf( '<tr><td style="width:150px">%s</td><td style="width:60px">%s</td><td>%s</td></tr>', esc_html( wp_date( 'j M H:i:s', $row['t'] ) ), esc_html( $row['level'] ), esc_html( $row['msg'] ) );
		}
		echo '</tbody></table></div>';
	}
}
