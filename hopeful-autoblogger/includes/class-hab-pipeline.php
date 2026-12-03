<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One article = a job that moves through stages: topic -> research -> draft -> edit -> publish.
 * Each stage runs in its own cron request so a slow API call never hits PHP time limits.
 */
class HAB_Pipeline {

	public static function run_stage( array &$job ) {
		switch ( $job['stage'] ) {
			case 'topic':
				return self::stage_topic( $job );
			case 'research':
				return self::stage_research( $job );
			case 'draft':
				return self::stage_draft( $job );
			case 'edit':
				return self::stage_edit( $job );
			case 'publish':
				return self::stage_publish( $job );
		}
		throw new Exception( 'Unknown stage ' . $job['stage'] );
	}

	/* ---------------------------------------------------------------- topic */

	private static function stage_topic( array &$job ) {
		$queue = get_option( 'hab_topics', array() );
		if ( ! $queue ) {
			$queue = HAB_Topics::refill();
		}
		$topic = null;
		while ( $queue ) {
			$cand = array_shift( $queue );
			if ( ! HAB_Topics::is_duplicate( $cand ) ) {
				$topic = $cand;
				break;
			}
		}
		update_option( 'hab_topics', $queue, false );
		if ( ! $topic ) {
			throw new Exception( 'Topic queue exhausted; will refill on the next attempt.' );
		}
		$topic['related'] = HAB_Topics::suggest( $topic['keyword'] );
		$job['topic']     = $topic;
		$job['pool']      = HAB_Links::internal_pool( $topic['keyword'] );
		$job['stage']     = HAB_Settings::get( 'research' ) ? 'research' : 'draft';
		HAB_Log::add( 'Topic chosen: ' . $topic['keyword'] );
	}

	/* ------------------------------------------------------------- research */

	/**
	 * Run one model call (research or JSON) and log how long it took. Each stage runs in its own
	 * cron request, which hosts let run for minutes, so a direct blocking call is both simplest and fastest.
	 * Returns decoded JSON, or array( 'notes', 'sources' ) for $mode 'research'. Throws on failure.
	 */
	private static function ask( $key, $system, $user, $max_tokens, $fast, $mode = 'json' ) {
		$started = time();
		$res     = 'research' === $mode ? HAB_OpenAI::research( $user ) : HAB_OpenAI::chat_json( $system, $user, $max_tokens, $fast );
		if ( is_wp_error( $res ) ) {
			throw new Exception( $res->get_error_message() );
		}
		HAB_Log::add( sprintf( '%s step took %ds.', ucfirst( $key ), time() - $started ) );
		return $res;
	}

	private static function stage_research( array &$job ) {
		$t = $job['topic'];
		try {
			$res = self::ask(
				'research',
				'',
				"Research for a blog article. Topic: \"{$t['title_idea']}\" (primary keyword: \"{$t['keyword']}\").\n"
				. "Search the web and report: (1) what searchers actually want to know, (2) 8-12 accurate, specific facts, figures or expert recommendations with their source, "
				. "(3) common mistakes or myths, (4) what the top-ranking pages tend to miss. Prefer authoritative sources (government, universities, major publications, established organisations). "
				. 'Be concise and factual. Do not invent anything.',
				4000,
				true,
				'research'
			);
		} catch ( Exception $e ) {
			$res = new WP_Error( 'hab_research', $e->getMessage() );
		}
		if ( is_wp_error( $res ) ) {
			// Research is an enhancement; continue without it.
			HAB_Log::add( 'Research skipped: ' . $res->get_error_message(), 'warn' );
			$job['research'] = array( 'notes' => '', 'sources' => array() );
		} else {
			$job['research'] = $res;
			HAB_Log::add( sprintf( 'Research done (%d sources).', count( $res['sources'] ) ) );
		}
		$job['stage'] = 'draft';
	}

	/** Page-style or catch-all categories that must never be used for generated articles. */
	private static function is_generic_category( $name ) {
		return (bool) preg_match( '/^\s*(start here|uncategori[sz]ed|welcome|blog|news|general|misc(ellaneous)?|featured|home)\s*$/i', $name );
	}

	/** Existing categories the writer may reuse (generic ones removed). */
	private static function topical_categories() {
		$names = wp_list_pluck( get_categories( array( 'hide_empty' => false ) ), 'name' );
		return array_values( array_filter( $names, function ( $n ) {
			return ! self::is_generic_category( $n );
		} ) );
	}

	/* ---------------------------------------------------------------- draft */

	private static function writer_system() {
		$bad = implode( '; ', array_slice( HAB_Text::cliches(), 0, 40 ) );
		return "You are an experienced human blogger and editor writing for a real audience. Your articles must be genuinely more useful than what already ranks, and must read like a person wrote them.\n\n"
			. "VOICE: " . HAB_Settings::get( 'tone' ) . "\n"
			. "LANGUAGE: " . HAB_Settings::get( 'language' ) . "\n\n"
			. "WRITING RULES (non-negotiable):\n"
			. "- Vary sentence length deliberately: mix short punchy sentences with longer ones. Use contractions. Address the reader as \"you\".\n"
			. "- Be specific: name concrete examples, steps, quantities, scenarios. Cut filler and generic claims.\n"
			. "- Never invent first-hand experiences, personal anecdotes, credentials, studies, statistics or quotes. Only state facts you are confident are true or that appear in the research notes; otherwise speak in hedged, honest general terms.\n"
			. "- Do not use em dashes. Avoid these stale phrases entirely: {$bad}.\n"
			. "- Do not open with a scene-setting cliche or a definition of the keyword. Open with something that earns attention and answers the core question quickly.\n"
			. "- Do not end with a heading called Conclusion or Final Thoughts and do not summarise what you just said. End with a practical next step or a short, human closing thought.\n"
			. "- Keep structure natural: not every section needs the same length or the same bullet pattern.\n"
			. "- For health, legal, money or safety topics: stay general, add a brief note to consult a qualified professional, never give diagnoses or guarantees.\n"
			. ( HAB_Settings::get( 'extra_rules' ) ? "- OWNER RULES: " . HAB_Settings::get( 'extra_rules' ) . "\n" : '' )
			. "\nOutput JSON only.";
	}

	private static function stage_draft( array &$job ) {
		$t       = $job['topic'];
		$min     = (int) HAB_Settings::get( 'min_words' );
		$max     = (int) HAB_Settings::get( 'max_words' );
		$inline  = (int) HAB_Settings::get( 'inline_images' );
		$cats    = self::topical_categories();
		$pool    = '';
		foreach ( $job['pool'] as $url => $title ) {
			$pool .= "- {$title} | {$url}\n";
		}
		$sources = '';
		foreach ( (array) ( $job['research']['sources'] ?? array() ) as $s ) {
			$sources .= "- {$s['title']} | {$s['url']}\n";
		}

		$user = "SITE\n" . HAB_Topics::site_context() . "\n"
			. "ARTICLE BRIEF\nPrimary keyword: {$t['keyword']}\nWorking title: {$t['title_idea']}\nSearch intent: {$t['intent']}\nAngle: {$t['angle']}\n"
			. ( $t['related'] ? 'Related real searches (work the useful ones into headings, body and FAQ naturally): ' . implode( '; ', $t['related'] ) . "\n" : '' )
			. "\nRESEARCH NOTES\n" . ( $job['research']['notes'] ?? '(none, rely on well-established knowledge only)' ) . "\n"
			. "\nSOURCES YOU MAY LINK TO (real, verified URLs; link only when it genuinely helps the reader, 0-" . HAB_Settings::get( 'external_max' ) . " external links, use descriptive anchor text, never 'click here'):\n" . ( $sources ?: "(none; you may link at most to the home page of a well-known authoritative organisation you are certain exists)\n" )
			. "\nOWN PAGES YOU MAY LINK TO (use only these exact URLs; add " . HAB_Settings::get( 'internal_min' ) . " or more links where relevant, with natural descriptive anchor text, no duplicates):\n{$pool}"
			. "\nSEO REQUIREMENTS\n"
			. "- Length {$min}-{$max} words in content_html.\n"
			. "- Title: under 60 characters, contains the primary keyword near the start, written for a human to click (no clickbait lies).\n"
			. "- meta_description: 140-155 characters, includes the keyword, promises a clear benefit.\n"
			. "- Put the primary keyword in the first 100 words and in at least one H2. Use semantic variations and related terms naturally; never stuff keywords.\n"
			. "- Start with a 2-3 sentence direct answer/summary a search engine could lift as a featured snippet, then expand.\n"
			. "- Use H2 sections (and H3 where useful) with descriptive headings; short paragraphs (max 3-4 lines); lists or a table where they help scanning.\n"
			. "- Do NOT include an H1, a FAQ section, or a table of contents in content_html (title and FAQ are handled separately).\n"
			. "- Include {$inline} image placeholders, each alone on its own line, exactly in the form <p>[[IMAGE: stock photo search query | descriptive alt text]]</p>, spread between sections (not before the first paragraph). Queries should be simple, concrete and photographable (e.g. 'woman journaling morning coffee').\n"
			. "- FAQ: 3-5 real questions people ask (use the related searches), each with a direct 40-70 word answer.\n"
			. "- Allowed HTML in content_html: p, h2, h3, ul, ol, li, strong, em, a, blockquote, table, thead, tbody, tr, th, td.\n"
			. "- category: " . ( $cats ? 'choose one of [' . implode( ', ', $cats ) . '] ONLY if it clearly fits this article\'s subject; otherwise' : 'choose' ) . " a short topical category name of 1-2 words that fits the site niche (e.g. Mindset, Wellbeing, Relationships, Habits). Never use generic names such as Blog, News, General or Start Here.\n\n"
			. 'Return JSON: {"title":"","slug":"","meta_description":"","focus_keyword":"","secondary_keywords":[""],"excerpt":"1-2 sentences","category":"","tags":["3-5 tags"],"featured_image_query":"","featured_image_alt":"","content_html":"","faq":[{"q":"","a":""}]}';

		$res = self::ask( 'draft', self::writer_system(), $user, 12000, false );
		foreach ( array( 'title', 'content_html', 'meta_description' ) as $k ) {
			if ( empty( $res[ $k ] ) ) {
				throw new Exception( "Draft missing {$k}." );
			}
		}
		$words = HAB_Text::word_count( $res['content_html'] );
		if ( $words < $min * 0.8 ) {
			throw new Exception( "Draft too short ({$words} words)." );
		}
		if ( preg_match( '/<h1\b/i', $res['content_html'] ) ) {
			$res['content_html'] = preg_replace( '/<\/?h1\b[^>]*>/i', '', $res['content_html'] );
		}
		$job['article'] = $res;
		$job['stage']   = HAB_Settings::get( 'editor_pass' ) ? 'edit' : 'publish';
		HAB_Log::add( "Draft written: \"{$res['title']}\" ({$words} words)." );
	}

	/* ----------------------------------------------------------------- edit */

	private static function stage_edit( array &$job ) {
		$a     = $job['article'];
		$found = HAB_Text::find_cliches( $a['content_html'] );
		$sys   = "You are a meticulous human line editor. Make the article sound like a thoughtful person wrote it, without changing facts, links, headings' meaning, image placeholders or the HTML structure.\n"
			. "Do: vary sentence rhythm; replace vague or generic sentences with concrete ones (but never add invented facts, anecdotes or statistics); remove filler, repetition and over-explaining; remove any stiff transitions; keep contractions and a direct 'you' voice.\n"
			. "Do not: use em dashes; add a conclusion/summary section; shorten the article by more than 5%; remove <a> tags or [[IMAGE: ...]] placeholders.\n"
			. 'Output JSON only: {"content_html":""}';
		$user  = ( $found ? 'These stale phrases appear and MUST be rewritten: ' . implode( '; ', $found ) . "\n\n" : '' )
			. "ARTICLE HTML:\n" . $a['content_html'];
		try {
			$res = self::ask( 'edit', $sys, $user, 12000, true );
		} catch ( Exception $e ) {
			$res = new WP_Error( 'hab_edit', $e->getMessage() );
		}
		if ( is_wp_error( $res ) || empty( $res['content_html'] ) ) {
			HAB_Log::add( 'Editor pass skipped: ' . ( is_wp_error( $res ) ? $res->get_error_message() : 'empty output' ), 'warn' );
		} elseif ( HAB_Text::word_count( $res['content_html'] ) >= HAB_Text::word_count( $a['content_html'] ) * 0.85 ) {
			$job['article']['content_html'] = $res['content_html'];
			HAB_Log::add( 'Editor pass applied.' );
		} else {
			HAB_Log::add( 'Editor pass discarded (too much text lost).', 'warn' );
		}
		$job['stage'] = 'publish';
	}

	/* -------------------------------------------------------------- publish */

	private static function stage_publish( array &$job ) {
		$a    = $job['article'];
		$t    = $job['topic'];
		$html = HAB_Text::polish( $a['content_html'] );
		$html = HAB_Links::clean( $html, $job['pool'], $job['research']['sources'] ?? array() );

		// FAQ.
		$faq = array();
		foreach ( (array) ( $a['faq'] ?? array() ) as $f ) {
			if ( ! empty( $f['q'] ) && ! empty( $f['a'] ) ) {
				$faq[] = array( 'q' => sanitize_text_field( $f['q'] ), 'a' => sanitize_text_field( $f['a'] ) );
			}
		}
		if ( $faq ) {
			$html .= '<h2>Frequently Asked Questions</h2>';
			foreach ( $faq as $f ) {
				$html .= '<h3>' . esc_html( $f['q'] ) . '</h3><p>' . esc_html( $f['a'] ) . '</p>';
			}
		}

		$author = (int) HAB_Settings::get( 'author_id' );
		if ( ! $author ) {
			$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
			$author = $admins ? (int) $admins[0] : 1;
		}

		$post_id = wp_insert_post( array(
			'post_title'   => sanitize_text_field( $a['title'] ),
			'post_name'    => sanitize_title( $a['slug'] ?? $a['title'] ),
			'post_content' => '',
			'post_excerpt' => sanitize_text_field( $a['excerpt'] ?? '' ),
			'post_status'  => 'draft',
			'post_author'  => $author,
			'post_type'    => 'post',
		), true );
		if ( is_wp_error( $post_id ) ) {
			throw new Exception( $post_id->get_error_message() );
		}

		// Images.
		$limit = (int) HAB_Settings::get( 'inline_images' );
		$html  = preg_replace_callback(
			'/(?:<p>\s*)?\[\[IMAGE:\s*(.*?)\s*\|\s*(.*?)\s*\]\](?:\s*<\/p>)?/s',
			function ( $m ) use ( &$limit, $post_id ) {
				if ( $limit <= 0 ) {
					return '';
				}
				$img = HAB_Images::fetch( $m[1], $m[2], $post_id );
				if ( ! $img ) {
					return '';
				}
				$limit--;
				return HAB_Images::figure( $img['id'], $m[2], $img['credit'] );
			},
			$html
		);
		$html = preg_replace( '/\[\[IMAGE:.*?\]\]/s', '', $html );

		$thumb_q = $a['featured_image_query'] ?? $t['keyword'];
		$thumb_a = $a['featured_image_alt'] ?? $a['title'];
		if ( 'none' !== HAB_Settings::get( 'image_provider' ) ) {
			$feat = HAB_Images::fetch( $thumb_q, $thumb_a, $post_id );
			if ( $feat ) {
				set_post_thumbnail( $post_id, $feat['id'] );
			}
		}

		// Taxonomy.
		$cat_name = sanitize_text_field( $a['category'] ?? '' );
		if ( ! $cat_name || self::is_generic_category( $cat_name ) ) {
			$cat_name = sanitize_text_field( $t['category'] ?? '' );
		}
		if ( $cat_name && self::is_generic_category( $cat_name ) ) {
			$cat_name = '';
		}
		if ( $cat_name ) {
			$term = term_exists( $cat_name, 'category' );
			if ( ! $term ) {
				$term = wp_insert_term( $cat_name, 'category' );
			}
			if ( ! is_wp_error( $term ) ) {
				wp_set_post_categories( $post_id, array( (int) ( is_array( $term ) ? $term['term_id'] : $term ) ) );
			}
		}
		if ( ! empty( $a['tags'] ) ) {
			wp_set_post_tags( $post_id, array_map( 'sanitize_text_field', array_slice( (array) $a['tags'], 0, 5 ) ) );
		}

		// SEO meta (Rank Math, Yoast, and our own fallback).
		$kw   = sanitize_text_field( $a['focus_keyword'] ?? $t['keyword'] );
		$desc = sanitize_text_field( $a['meta_description'] );
		update_post_meta( $post_id, 'rank_math_focus_keyword', $kw );
		update_post_meta( $post_id, 'rank_math_description', $desc );
		update_post_meta( $post_id, '_yoast_wpseo_focuskw', $kw );
		update_post_meta( $post_id, '_yoast_wpseo_metadesc', $desc );
		update_post_meta( $post_id, '_hab_description', $desc );
		update_post_meta( $post_id, '_hab_generated', 1 );
		update_post_meta( $post_id, '_hab_keyword', $t['keyword'] );
		if ( $faq ) {
			update_post_meta( $post_id, '_hab_faq', wp_json_encode( $faq ) );
		}

		$status = HAB_Settings::get( 'post_status' );
		wp_update_post( array(
			'ID'           => $post_id,
			'post_content' => wp_slash( HAB_Text::to_blocks( $html ) ),
			'post_status'  => $status,
		) );

		HAB_Log::add( sprintf( 'Saved (%s): "%s" -> %s', $status, $a['title'], get_permalink( $post_id ) ), 'ok' );
		$job['post_id'] = $post_id;
		$job['stage']   = 'done';
	}
}
