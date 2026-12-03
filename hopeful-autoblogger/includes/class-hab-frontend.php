<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HAB_Frontend {

	public static function init() {
		add_action( 'wp_head', array( __CLASS__, 'head' ), 5 );
	}

	public static function head() {
		if ( ! is_singular( 'post' ) ) {
			return;
		}
		$id = get_queried_object_id();

		// Meta description fallback only if no SEO plugin is handling it.
		$seo_plugin = defined( 'RANK_MATH_VERSION' ) || defined( 'WPSEO_VERSION' );
		$desc       = get_post_meta( $id, '_hab_description', true );
		if ( $desc && ! $seo_plugin ) {
			echo '<meta name="description" content="' . esc_attr( $desc ) . "\">\n";
		}

		// FAQPage schema for generated articles.
		$faq = json_decode( (string) get_post_meta( $id, '_hab_faq', true ), true );
		if ( $faq ) {
			$entities = array();
			foreach ( $faq as $f ) {
				$entities[] = array(
					'@type'          => 'Question',
					'name'           => $f['q'],
					'acceptedAnswer' => array( '@type' => 'Answer', 'text' => $f['a'] ),
				);
			}
			echo '<script type="application/ld+json">' . wp_json_encode( array(
				'@context'   => 'https://schema.org',
				'@type'      => 'FAQPage',
				'mainEntity' => $entities,
			), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "</script>\n";
		}
	}
}
