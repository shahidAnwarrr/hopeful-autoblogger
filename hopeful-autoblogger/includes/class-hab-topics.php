<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Understands the site and finds topics worth writing about. */
class HAB_Topics {

	public static function site_context() {
		$cached = get_transient( 'hab_site_context' );
		if ( $cached ) {
			return $cached;
		}
		$ctx   = 'Site name: ' . get_bloginfo( 'name' ) . "\nTagline: " . get_bloginfo( 'description' ) . "\nURL: " . home_url() . "\n";
		$niche = trim( (string) HAB_Settings::get( 'niche' ) );
		if ( $niche ) {
			$ctx .= "Owner's description of the site:\n" . $niche . "\n";
		}
		$about = get_page_by_path( 'about' );
		if ( $about ) {
			$ctx .= "About page excerpt:\n" . wp_trim_words( wp_strip_all_tags( $about->post_content ), 150 ) . "\n";
		}
		$cats = get_categories( array( 'hide_empty' => false, 'exclude' => array( 1 ) ) );
		if ( $cats ) {
			$ctx .= 'Existing categories: ' . implode( ', ', wp_list_pluck( $cats, 'name' ) ) . "\n";
		}
		set_transient( 'hab_site_context', $ctx, 6 * HOUR_IN_SECONDS );
		return $ctx;
	}

	public static function existing_titles( $limit = 150 ) {
		$ids = get_posts( array(
			'post_type'      => 'post',
			'post_status'    => array( 'publish', 'draft', 'pending', 'future' ),
			'posts_per_page' => $limit,
			'fields'         => 'ids',
			'orderby'        => 'date',
			'order'          => 'DESC',
		) );
		return array_map( 'get_the_title', $ids );
	}

	/** Ask the model for a fresh batch of topics and store them in the queue. */
	public static function refill() {
		$cats  = wp_list_pluck( get_categories( array( 'hide_empty' => false, 'exclude' => array( 1 ) ) ), 'name' );
		$sys   = 'You are a senior SEO strategist and editor. You find search topics that real people type into Google, that a small new site can realistically rank for, and that deserve a genuinely helpful article. Respond with JSON only.';
		$user  = "SITE CONTEXT\n" . self::site_context() . "\n"
			. "ALREADY PUBLISHED (do not repeat or closely overlap):\n- " . implode( "\n- ", self::existing_titles() ) . "\n\n"
			. 'TODAY: ' . wp_date( 'F j, Y' ) . " (consider seasonality for the next 4-8 weeks).\n"
			. 'LANGUAGE: ' . HAB_Settings::get( 'language' ) . "\n\n"
			. "Propose 30 article topics. Prefer long-tail, low-competition queries with clear search intent (how-to, lists, comparisons, beginner guides, problem/solution, questions). Mix evergreen and seasonal. Stay inside the site's niche and avoid anything the owner said to avoid. Each topic must target a distinct primary keyword.\n"
			. 'Categories should come from this list when one fits: ' . ( $cats ? implode( ', ', $cats ) : '(none yet, propose 4-6 broad category names and reuse them)' ) . ".\n\n"
			. 'Return: {"topics":[{"keyword":"primary keyword phrase","title_idea":"working title","intent":"informational|commercial|how-to|list","category":"category name","angle":"what makes this article more useful than what already ranks"}]}';

		$res = HAB_OpenAI::chat_json( $sys, $user, 6000 );
		if ( is_wp_error( $res ) ) {
			throw new Exception( 'Topic discovery failed: ' . $res->get_error_message() );
		}
		$topics = array();
		foreach ( (array) ( $res['topics'] ?? array() ) as $t ) {
			if ( empty( $t['keyword'] ) || empty( $t['title_idea'] ) ) {
				continue;
			}
			if ( self::is_duplicate( $t ) ) {
				continue;
			}
			$topics[] = array(
				'keyword'    => sanitize_text_field( $t['keyword'] ),
				'title_idea' => sanitize_text_field( $t['title_idea'] ),
				'intent'     => sanitize_text_field( $t['intent'] ?? 'informational' ),
				'category'   => sanitize_text_field( $t['category'] ?? '' ),
				'angle'      => sanitize_text_field( $t['angle'] ?? '' ),
			);
		}
		if ( ! $topics ) {
			throw new Exception( 'Topic discovery returned no new topics.' );
		}
		update_option( 'hab_topics', $topics, false );
		HAB_Log::add( 'Topic queue refilled with ' . count( $topics ) . ' ideas.' );
		return $topics;
	}

	public static function is_duplicate( $t ) {
		global $wpdb;
		$kw = strtolower( $t['keyword'] );
		$hit = $wpdb->get_var( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_hab_keyword' AND LOWER(meta_value) = %s LIMIT 1",
			$kw
		) );
		if ( $hit ) {
			return true;
		}
		foreach ( self::existing_titles() as $title ) {
			similar_text( strtolower( $title ), strtolower( $t['title_idea'] ), $pct );
			if ( $pct > 72 ) {
				return true;
			}
		}
		return false;
	}

	/** Real long-tail queries from Google Autocomplete (no key required). */
	public static function suggest( $keyword ) {
		$out = array();
		foreach ( array( $keyword, $keyword . ' how', $keyword . ' best' ) as $q ) {
			$r = wp_remote_get( 'https://suggestqueries.google.com/complete/search?client=firefox&q=' . rawurlencode( $q ), array( 'timeout' => 8 ) );
			if ( is_wp_error( $r ) ) {
				continue;
			}
			$data = json_decode( wp_remote_retrieve_body( $r ), true );
			if ( isset( $data[1] ) && is_array( $data[1] ) ) {
				$out = array_merge( $out, $data[1] );
			}
		}
		$out = array_values( array_unique( array_filter( $out, function ( $s ) use ( $keyword ) {
			return strtolower( $s ) !== strtolower( $keyword );
		} ) ) );
		return array_slice( $out, 0, 12 );
	}
}
