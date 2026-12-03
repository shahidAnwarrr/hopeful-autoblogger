<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HAB_Log {
	const MAX = 150;

	public static function add( $msg, $level = 'info' ) {
		$log = get_option( 'hab_log', array() );
		array_unshift( $log, array(
			't'     => time(),
			'level' => $level,
			'msg'   => wp_strip_all_tags( (string) $msg ),
		) );
		update_option( 'hab_log', array_slice( $log, 0, self::MAX ), false );
	}

	public static function all() {
		return get_option( 'hab_log', array() );
	}

	public static function clear() {
		update_option( 'hab_log', array(), false );
	}
}
