<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HAB_Images {

	private static function load_wp_media() {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	/**
	 * Fetch an image for $query, attach to $post_id.
	 * @return array|null array( id, url, credit_html )
	 */
	public static function fetch( $query, $alt, $post_id ) {
		self::load_wp_media();
		$provider = HAB_Settings::get( 'image_provider' );
		try {
			if ( 'pexels' === $provider && HAB_Settings::get( 'pexels_key' ) ) {
				return self::from_pexels( $query, $alt, $post_id );
			}
			if ( 'openai' === $provider ) {
				return self::from_openai( $query, $alt, $post_id );
			}
		} catch ( Exception $e ) {
			HAB_Log::add( 'Image failed (' . $query . '): ' . $e->getMessage(), 'warn' );
		}
		return null;
	}

	private static function from_pexels( $query, $alt, $post_id ) {
		$r = wp_remote_get( 'https://api.pexels.com/v1/search?per_page=12&orientation=landscape&query=' . rawurlencode( $query ), array(
			'timeout' => 20,
			'headers' => array( 'Authorization' => HAB_Settings::get( 'pexels_key' ) ),
		) );
		if ( is_wp_error( $r ) ) {
			throw new Exception( $r->get_error_message() );
		}
		$data = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( empty( $data['photos'] ) ) {
			throw new Exception( 'No Pexels results' );
		}
		$used  = get_option( 'hab_used_images', array() );
		$photo = null;
		foreach ( $data['photos'] as $p ) {
			if ( ! in_array( $p['id'], $used, true ) ) {
				$photo = $p;
				break;
			}
		}
		if ( ! $photo ) {
			$photo = $data['photos'][0];
		}
		$tmp = download_url( $photo['src']['large2x'] ?? $photo['src']['large'] );
		if ( is_wp_error( $tmp ) ) {
			throw new Exception( $tmp->get_error_message() );
		}
		$id = media_handle_sideload( array( 'name' => sanitize_title( $alt ?: $query ) . '.jpg', 'tmp_name' => $tmp ), $post_id, $alt );
		if ( is_wp_error( $id ) ) {
			@unlink( $tmp );
			throw new Exception( $id->get_error_message() );
		}
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		$used[] = $photo['id'];
		update_option( 'hab_used_images', array_slice( $used, -500 ), false );
		$credit = sprintf(
			'Photo by <a href="%s" target="_blank" rel="noopener nofollow">%s</a> on <a href="https://www.pexels.com" target="_blank" rel="noopener nofollow">Pexels</a>',
			esc_url( $photo['photographer_url'] ?? 'https://www.pexels.com' ),
			esc_html( $photo['photographer'] ?? 'Pexels' )
		);
		return array( 'id' => $id, 'credit' => $credit );
	}

	private static function from_openai( $query, $alt, $post_id ) {
		$bin = HAB_OpenAI::image( 'Natural, editorial-quality photograph, soft daylight, no text or logos, no people looking at camera. Subject: ' . ( $alt ?: $query ) );
		if ( is_wp_error( $bin ) ) {
			throw new Exception( $bin->get_error_message() );
		}
		$upload = wp_upload_bits( sanitize_title( $alt ?: $query ) . '-' . wp_rand( 100, 999 ) . '.png', null, $bin );
		if ( ! empty( $upload['error'] ) ) {
			throw new Exception( $upload['error'] );
		}
		$id = wp_insert_attachment( array(
			'post_mime_type' => 'image/png',
			'post_title'     => $alt ?: $query,
			'post_status'    => 'inherit',
		), $upload['file'], $post_id );
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $upload['file'] ) );
		update_post_meta( $id, '_wp_attachment_image_alt', $alt );
		return array( 'id' => $id, 'credit' => '' );
	}

	/** Build a <figure> for an attachment. */
	public static function figure( $att_id, $alt, $credit ) {
		$img = wp_get_attachment_image( $att_id, 'large', false, array( 'class' => 'wp-image-' . $att_id, 'alt' => $alt, 'loading' => 'lazy' ) );
		$cap = $credit ? '<figcaption class="wp-element-caption">' . $credit . '</figcaption>' : '';
		return '<figure class="wp-block-image size-large">' . $img . $cap . '</figure>';
	}
}
