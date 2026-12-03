<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HAB_Settings {
	const OPTION = 'hab_settings';

	public static function fields() {
		return array(
			'General' => array(
				'enabled'     => array( 'Enable automatic publishing', 'checkbox', 'Master switch. Nothing is generated on a schedule until this is ticked.' ),
				'per_day'     => array( 'Articles per day', 'number', '3 to 5. Posts are spread evenly through the publishing window.', array( 'min' => 1, 'max' => 5 ) ),
				'start_hour'  => array( 'Window starts (hour, site time)', 'number', '0-23', array( 'min' => 0, 'max' => 23 ) ),
				'end_hour'    => array( 'Window ends (hour, site time)', 'number', '1-24', array( 'min' => 1, 'max' => 24 ) ),
				'post_status' => array( 'New posts are saved as', 'select', 'Use "Draft" for the first few days so you can check quality before going fully hands-off.', array(
					'publish' => 'Published (fully automatic)',
					'draft'   => 'Draft (review first)',
					'pending' => 'Pending review',
				) ),
				'author_id'   => array( 'Author user ID', 'number', 'Leave 0 to use the first administrator. Use a real author profile with a bio: it helps E-E-A-T.', array( 'min' => 0 ) ),
			),
			'OpenAI'  => array(
				'openai_key'   => array( 'OpenAI API key', 'password', 'Better: define HAB_OPENAI_KEY in wp-config.php so the key is never stored in the database.' ),
				'model'        => array( 'Model', 'model', 'Any chat-capable model your account can use. Use "Load my models" below the form to see the list.' ),
				'fast_model'   => array( 'Faster model for research and editing', 'text', 'Optional, e.g. gpt-5.4-mini. Used for the research and editor steps; the main model above writes the draft. Leave empty to use the main model everywhere.' ),
				'reasoning'    => array( 'Reasoning effort', 'select', 'Lower is much faster and cheaper. Ignored automatically by models that do not support it.', array(
					''       => 'Model default',
					'low'    => 'Low (fastest, recommended)',
					'medium' => 'Medium',
					'high'   => 'High (slowest)',
				) ),
				'research'     => array( 'Use live web research', 'checkbox', 'Uses OpenAI web search to gather current facts and real source URLs before writing. Recommended.' ),
				'editor_pass'  => array( 'Second "human editor" pass', 'checkbox', 'A second call rewrites stiff or repetitive passages. Costs more, reads better.' ),
			),
			'Content' => array(
				'niche'       => array( 'Site niche, audience and goals', 'textarea', 'Describe the site in 3-6 sentences: topic areas, who reads it, what you want to be known for, and topics to AVOID. If empty, the plugin infers this from your tagline, About page and categories.' ),
				'language'    => array( 'Language', 'text', 'e.g. English' ),
				'tone'        => array( 'Voice and tone', 'textarea', 'Guides the writing style.' ),
				'min_words'   => array( 'Minimum words', 'number', 'Articles shorter than 80% of this are rejected and retried.', array( 'min' => 600 ) ),
				'max_words'   => array( 'Target maximum words', 'number', '', array( 'min' => 800 ) ),
				'extra_rules' => array( 'Extra rules', 'textarea', 'Anything else the writer must follow (e.g. "never give medical advice", "always mention our newsletter").' ),
			),
			'Images'  => array(
				'image_provider'     => array( 'Image source', 'select', 'Pexels is free and returns real photos. OpenAI generates original images (costs per image).', array(
					'pexels' => 'Pexels stock photos (recommended)',
					'openai' => 'OpenAI generated images',
					'none'   => 'No images',
				) ),
				'pexels_key'         => array( 'Pexels API key', 'password', 'Free at pexels.com/api' ),
				'openai_image_model' => array( 'OpenAI image model', 'text', 'e.g. gpt-image-1' ),
				'image_quality'      => array( 'OpenAI image quality', 'select', 'Lower is faster and cheaper. Medium is a good balance for blog photos.', array(
					'low'    => 'Low (fastest)',
					'medium' => 'Medium (recommended)',
					'high'   => 'High (slowest)',
					'auto'   => 'Auto',
				) ),
				'inline_images'      => array( 'Images inside each article', 'number', 'In addition to the featured image.', array( 'min' => 0, 'max' => 5 ) ),
			),
			'Links'   => array(
				'internal_min'   => array( 'Internal links per article (target)', 'number', 'Links to your own posts, pages and categories.', array( 'min' => 0, 'max' => 10 ) ),
				'external_max'   => array( 'External links per article (max)', 'number', 'Only live, https links are kept. Dead links are removed automatically.', array( 'min' => 0, 'max' => 6 ) ),
				'banned_domains' => array( 'Never link to these domains', 'textarea', 'One per line (competitors, low quality sites).' ),
			),
		);
	}

	public static function defaults() {
		return array(
			'enabled'            => 0,
			'per_day'            => 4,
			'start_hour'         => 7,
			'end_hour'           => 21,
			'post_status'        => 'publish',
			'author_id'          => 0,
			'openai_key'         => '',
			'model'              => 'gpt-4.1',
			'fast_model'         => '',
			'reasoning'          => 'low',
			'research'           => 1,
			'editor_pass'        => 1,
			'niche'              => '',
			'language'           => 'English',
			'tone'               => 'Warm, practical and encouraging. Write like a thoughtful friend who knows the subject: plain words, short paragraphs, occasional rhetorical questions, concrete examples. No hype, no preaching.',
			'min_words'          => 1400,
			'max_words'          => 2000,
			'extra_rules'        => '',
			'image_provider'     => 'pexels',
			'pexels_key'         => '',
			'openai_image_model' => 'gpt-image-1',
			'image_quality'      => 'medium',
			'inline_images'      => 2,
			'internal_min'       => 3,
			'external_max'       => 3,
			'banned_domains'     => '',
		);
	}

	public static function all() {
		return wp_parse_args( get_option( self::OPTION, array() ), self::defaults() );
	}

	public static function get( $key ) {
		$all = self::all();
		if ( 'openai_key' === $key && defined( 'HAB_OPENAI_KEY' ) && HAB_OPENAI_KEY ) {
			return HAB_OPENAI_KEY;
		}
		if ( 'pexels_key' === $key && defined( 'HAB_PEXELS_KEY' ) && HAB_PEXELS_KEY ) {
			return HAB_PEXELS_KEY;
		}
		return isset( $all[ $key ] ) ? $all[ $key ] : null;
	}

	public static function sanitize( $input ) {
		$old = self::all();
		$out = array();
		foreach ( self::fields() as $group ) {
			foreach ( $group as $key => $f ) {
				$type = $f[1];
				$val  = isset( $input[ $key ] ) ? $input[ $key ] : null;
				switch ( $type ) {
					case 'checkbox':
						$out[ $key ] = empty( $val ) ? 0 : 1;
						break;
					case 'number':
						$out[ $key ] = (int) $val;
						if ( isset( $f[3]['min'] ) ) {
							$out[ $key ] = max( $f[3]['min'], $out[ $key ] );
						}
						if ( isset( $f[3]['max'] ) ) {
							$out[ $key ] = min( $f[3]['max'], $out[ $key ] );
						}
						break;
					case 'select':
						$out[ $key ] = isset( $f[3][ $val ] ) ? $val : $old[ $key ];
						break;
					case 'password':
						$val         = is_string( $val ) ? trim( $val ) : '';
						$out[ $key ] = '' === $val ? $old[ $key ] : sanitize_text_field( $val );
						break;
					case 'textarea':
						$out[ $key ] = sanitize_textarea_field( (string) $val );
						break;
					default:
						$out[ $key ] = sanitize_text_field( (string) $val );
				}
			}
		}
		if ( $out['end_hour'] <= $out['start_hour'] ) {
			$out['end_hour'] = min( 24, $out['start_hour'] + 1 );
		}
		if ( $out['max_words'] < $out['min_words'] ) {
			$out['max_words'] = $out['min_words'] + 300;
		}
		delete_transient( 'hab_site_context' );
		return $out;
	}
}
