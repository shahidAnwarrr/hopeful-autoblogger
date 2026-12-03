<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HAB_Links {

	/** Pool of own URLs the writer is allowed to link to. Returns array( url => title ). */
	public static function internal_pool( $keyword ) {
		$pool  = array();
		$posts = array_merge(
			get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 's' => $keyword, 'posts_per_page' => 15 ) ),
			get_posts( array( 'post_type' => 'post', 'post_status' => 'publish', 'posts_per_page' => 40, 'orderby' => 'date', 'order' => 'DESC' ) )
		);
		foreach ( $posts as $p ) {
			$pool[ get_permalink( $p ) ] = $p->post_title;
		}
		foreach ( get_categories( array( 'hide_empty' => false, 'exclude' => array( 1 ) ) ) as $c ) {
			$pool[ get_category_link( $c ) ] = 'Category: ' . $c->name;
		}
		$about = get_page_by_path( 'about' );
		if ( $about ) {
			$pool[ get_permalink( $about ) ] = 'About ' . get_bloginfo( 'name' );
		}
		return $pool;
	}

	/** Strip links that are not allowed, dead, or over the cap. */
	public static function clean( $html, $internal_pool, $research_sources ) {
		list( $doc, $root ) = HAB_Text::load( $html );
		if ( ! $root ) {
			return $html;
		}
		$home    = wp_parse_url( home_url(), PHP_URL_HOST );
		$banned  = array_filter( array_map( 'strtolower', array_map( 'trim', explode( "\n", (string) HAB_Settings::get( 'banned_domains' ) ) ) ) );
		$max_ext = (int) HAB_Settings::get( 'external_max' );
		$ext     = 0;
		$int     = array();
		$allowed = array_map( 'untrailingslashit', array_keys( $internal_pool ) );
		$cited   = array();
		foreach ( (array) $research_sources as $s ) {
			$cited[ untrailingslashit( $s['url'] ) ] = true;
		}

		foreach ( iterator_to_array( $root->getElementsByTagName( 'a' ) ) as $a ) {
			$href = trim( $a->getAttribute( 'href' ) );
			$host = wp_parse_url( $href, PHP_URL_HOST );
			if ( ! $href || ! $host ) {
				HAB_Text::unwrap( $a );
				continue;
			}
			if ( $host === $home ) {
				$norm = untrailingslashit( strtok( $href, '#' ) );
				if ( ! in_array( $norm, $allowed, true ) || isset( $int[ $norm ] ) ) {
					HAB_Text::unwrap( $a );
				} else {
					$int[ $norm ] = true;
					$a->removeAttribute( 'target' );
				}
				continue;
			}
			// External.
			$bad = 0 !== strpos( $href, 'https://' ) || $ext >= $max_ext;
			foreach ( $banned as $b ) {
				if ( false !== strpos( $host, $b ) ) {
					$bad = true;
				}
			}
			if ( ! $bad && ! isset( $cited[ untrailingslashit( $href ) ] ) && ! self::is_live( $href ) ) {
				$bad = true;
			}
			if ( $bad ) {
				HAB_Text::unwrap( $a );
				continue;
			}
			$ext++;
			$a->setAttribute( 'target', '_blank' );
			$a->setAttribute( 'rel', 'noopener' );
		}
		return HAB_Text::inner( $root );
	}

	private static function is_live( $url ) {
		$args = array(
			'timeout'     => 8,
			'redirection' => 4,
			'user-agent'  => 'Mozilla/5.0 (compatible; HopefulAutoBlogger/1.0; +' . home_url() . ')',
		);
		$r = wp_remote_head( $url, $args );
		if ( is_wp_error( $r ) || in_array( wp_remote_retrieve_response_code( $r ), array( 405, 501 ), true ) ) {
			$r = wp_remote_get( $url, $args + array( 'limit_response_size' => 20000 ) );
		}
		if ( is_wp_error( $r ) ) {
			return false;
		}
		$code = (int) wp_remote_retrieve_response_code( $r );
		return ( $code >= 200 && $code < 400 ) || in_array( $code, array( 401, 403, 429, 999 ), true );
	}
}
