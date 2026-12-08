<?php
/**
 * Releases into the store: what Easy Digital Downloads does its own way. The rest is includes/releases.php, the same in
 * every Signet store plugin, each copy with its own names.
 *
 * This store has no API key and no map of its own: it asks the address it sends its orders to, signs with the
 * connection's secret, and learns there which of its downloads sell which product. Each look asks once for the whole
 * list and keeps the map for the screen; a click asks again about its one product.
 *
 * A file row of a download may also name an attachment, and then buyers get the attachment's file, not the address. A
 * publish takes the attachment off the row, and putting back gives it back.
 *
 * @package Signet for Easy Digital Downloads
 * @since   1.2.0
 */

defined( 'ABSPATH' ) || exit;

const SIGNET_EDD_REL_MAP = 'signet_edd_releases_map';

/** True, or why this store can't take releases now. */
function signet_edd_rel_ready() {
	return function_exists( 'edd_get_download' ) && function_exists( 'edd_get_upload_dir' ) ? true : new WP_Error( 'edd', __( 'Easy Digital Downloads is not active.', 'signet-edd' ) );
}

/** Who may look, publish and put back: who may change the shop's settings. */
function signet_edd_rel_cap() {
	return 'manage_shop_settings';
}

/** The folder in uploads that Easy Digital Downloads keeps from being fetched directly. */
function signet_edd_rel_base() {
	return 'edd';
}

/** The Releases screen. */
function signet_edd_rel_screen() {
	return admin_url( 'edit.php?post_type=download&page=signet-edd-releases' );
}

/** What the screen says to do before anything comes. */
function signet_edd_rel_allow() {
	return __( 'This store then fetches it, checks it, and puts it in place of the old download when you click. It starts with "Look now", and needs "Let this store fetch releases" on the Easy Digital Downloads connection in Signet.', 'signet-edd' );
}

function signet_edd_rel_log( $message, $level = 'info' ) {
	if ( function_exists( 'edd_debug_log' ) ) {
		edd_debug_log( 'Signet releases (' . $level . '): ' . $message, 'error' === $level );
	}
}

/** Does any download hold a file whose address contains this? Unsure counts as yes: then nothing is deleted. */
function signet_edd_rel_held( $needle ) {
	global $wpdb;
	$used = $wpdb->get_var( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'edd_download_files' AND meta_value LIKE %s LIMIT 1", '%' . $wpdb->esc_like( $needle ) . '%' ) );
	return (bool) $used || '' !== $wpdb->last_error;
}

/** Which Signet and which secret: a run that started with others doesn't write its result. */
function signet_edd_rel_who() {
	wp_cache_delete( 'alloptions', 'options' );
	wp_cache_delete( 'signet_edd_webhook_url', 'options' );
	wp_cache_delete( 'signet_edd_secret', 'options' );
	return md5( signet_edd_get( 'webhook_url' ) . "\n" . signet_edd_get( 'secret' ) );
}

// Another address or secret: what it may is asked again, by hand. A look that runs meanwhile notices and writes nothing.
add_action( 'update_option_signet_edd_webhook_url', 'signet_edd_rel_off' );
add_action( 'update_option_signet_edd_secret', 'signet_edd_rel_off' );

/* ---- Signet --------------------------------------------------------------- */

/**
 * One request to the connection's address, signed with its secret as an order is. Never follows a redirect. The answer,
 * or WP_Error with Signet's own reason.
 */
function signet_edd_rel_ask( $event, $body = array(), $args = array() ) {
	$url    = signet_edd_get( 'webhook_url' );
	$secret = signet_edd_get( 'secret' );
	$host   = (string) wp_parse_url( $url, PHP_URL_HOST );
	$local  = in_array( $host, array( 'localhost', '127.0.0.1' ), true ) || preg_match( '/\.(test|localhost)$/', $host );
	if ( '' === $url || '' === $secret ) {
		return new WP_Error( 'signet_key', __( 'No webhook URL or connection secret yet. Enter both under Downloads, Signet.', 'signet-edd' ) );
	}
	if ( 'https' !== wp_parse_url( $url, PHP_URL_SCHEME ) && ! $local ) {
		return new WP_Error( 'signet_http', __( 'The webhook URL has to start with https.', 'signet-edd' ) );
	}
	$raw = wp_json_encode( array_merge( array( 'event' => $event ), $body ) );
	$ts  = (string) time();
	$res = wp_remote_request( $url, array_merge( array(
		'method'              => 'POST',
		'timeout'             => 30,
		'redirection'         => 0,
		'limit_response_size' => MB_IN_BYTES, // an answer without an end must not fill the memory
		'headers'             => array(
			'Content-Type'       => 'application/json',
			'X-Signet-Timestamp' => $ts,
			'X-Signet-Signature' => 'sha256=' . hash_hmac( 'sha256', $ts . '.' . $raw, $secret ),
		),
		'body'                => $raw,
	), $args ) );
	if ( is_wp_error( $res ) ) {
		return new WP_Error( 'signet_down', __( 'Signet could not be reached. It is tried again in an hour.', 'signet-edd' ) );
	}
	$code   = (int) wp_remote_retrieve_response_code( $res );
	$said   = 200 === $code ? null : json_decode( (string) wp_remote_retrieve_body( $res ), true );
	$detail = is_array( $said ) && isset( $said['detail'] ) && is_string( $said['detail'] ) ? $said['detail'] : '';
	// Only Signet's own words count: a firewall's page with the same number says nothing about the connection.
	if ( 403 === $code && 'This connection may not fetch releases' === $detail ) {
		return new WP_Error( 'signet_denied', __( 'This store may not fetch releases. In Signet, open the Easy Digital Downloads connection and choose "Let this store fetch releases".', 'signet-edd' ), $code );
	}
	if ( 401 === $code && '' !== $detail ) {
		return new WP_Error( 'signet_denied', __( 'Signet does not take this store\'s signature: the connection secret here is not the one Signet has. In Signet, open the connection, select Edit and paste a new secret, then paste the same one here, under Downloads, Signet.', 'signet-edd' ), $code );
	}
	if ( 404 === $code && 'Unknown release' === $detail ) {
		return new WP_Error( 'signet_unknown', __( 'Signet has no such release for this connection.', 'signet-edd' ), $code );
	}
	if ( 400 === $code && false !== strpos( $detail, 'event must be one of' ) ) {
		return new WP_Error( 'signet_code', __( 'This Signet server does not send releases to stores yet.', 'signet-edd' ), $code );
	}
	if ( 200 !== $code ) {
		/* translators: %d: an HTTP status code. */
		return new WP_Error( 429 === $code ? 'signet_busy' : 'signet_code', sprintf( __( 'Signet answered %d. It is tried again in an hour.', 'signet-edd' ), $code ), $code );
	}
	return $res;
}

/** The products Signet maps on this connection, each with its release and the store's items: a list, or WP_Error. */
function signet_edd_rel_list( $product = null ) {
	$res = signet_edd_rel_ask( 'store.releases', null === $product ? array() : array( 'product' => (string) $product ) );
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	$said = json_decode( wp_remote_retrieve_body( $res ), true );
	if ( ! is_array( $said ) || ! isset( $said['products'] ) || ! is_array( $said['products'] ) ) {
		return new WP_Error( 'signet_said', __( 'Signet\'s answer could not be read. It is tried again in an hour.', 'signet-edd' ) );
	}
	$out = array();
	foreach ( $said['products'] as $p ) {
		if ( is_array( $p ) && isset( $p['product'] ) && is_string( $p['product'] ) && preg_match( '/^[a-z0-9][a-z0-9-]{0,99}$/', $p['product'] ) && array_key_exists( 'release', $p ) ) {
			$out[ $p['product'] ] = $p;
		}
	}
	return $out;
}

/**
 * The look's one question: every mapped product at once. The map is kept for the screen and the click, the answers for
 * signet_edd_rel_said() in this look.
 */
function signet_edd_rel_begin() {
	$list                           = signet_edd_rel_list();
	$GLOBALS['signet_edd_rel_said'] = $list;
	if ( is_wp_error( $list ) ) {
		return $list; // the map stays as the last look learnt it, and each product says the error
	}
	$map = array();
	foreach ( $list as $slug => $p ) {
		foreach ( (array) ( $p['items'] ?? array() ) as $item ) {
			if ( preg_match( '/^(\d+)(?::\d+)?$/', (string) $item, $m ) && (int) $m[1] > 0 ) {
				$map[ $slug ][ (int) $m[1] ] = (int) $m[1];
			}
		}
	}
	update_option( SIGNET_EDD_REL_MAP, array_map( 'array_values', $map ), false );
	return null;
}

/** What Signet says about one product: its answer, or WP_Error. In a look what the look heard; a click asks now. */
function signet_edd_rel_said( $slug, $fresh = false ) {
	$got = $fresh ? null : ( $GLOBALS['signet_edd_rel_said'] ?? null );
	if ( null === $got ) {
		$got = signet_edd_rel_list( $slug );
	}
	if ( is_wp_error( $got ) ) {
		return $got;
	}
	return $got[ $slug ] ?? new WP_Error( 'signet_unknown', __( 'Signet has no such product for this connection.', 'signet-edd' ), 404 );
}

/** Tells Signet which version each product sells here and what waits for a click, for its release page. */
function signet_edd_rel_report( $state ) {
	$waiting = array();
	foreach ( $state['cards'] as $slug => $card ) {
		$waiting[ $slug ] = $card['version'];
	}
	signet_edd_rel_ask( 'store.report', array(
		'site'     => home_url(),
		'platform' => 'edd',
		'products' => (object) array_slice( $state['versions'], 0, 200, true ),
		'waiting'  => (object) array_slice( $waiting, 0, 200, true ),
		'files'    => (object) array_slice( $state['files'], 0, 200, true ),
	) );
}

/** The package of a release, into the file the arguments name. */
function signet_edd_rel_package( $release, $args ) {
	return signet_edd_rel_ask( 'store.package', array( 'release' => (int) $release['id'] ), $args );
}

/* ---- what this store sells ------------------------------------------------ */

/** Signet product => the downloads that hold its file, as the last look learnt it. A bundle has no file of its own. */
function signet_edd_rel_products() {
	$out = array();
	foreach ( (array) get_option( SIGNET_EDD_REL_MAP, array() ) as $slug => $ids ) {
		foreach ( (array) $ids as $id ) {
			$post = get_post( (int) $id );
			if ( $post && 'download' === $post->post_type && 'trash' !== $post->post_status ) {
				$out[ (string) $slug ][] = (int) $id;
			}
		}
	}
	return $out;
}

/**
 * A download's file rows as they are stored, read now: another process may have changed them, and what a filter makes of
 * them is not what is sold.
 */
function signet_edd_rel_stored( $id ) {
	wp_cache_delete( $id, 'post_meta' );
	$list = get_post_meta( $id, 'edd_download_files', true );
	return is_array( $list ) ? $list : array();
}

/** The file row's own key of each ZIP. */
function signet_edd_rel_zips( $id ) {
	$out = array();
	foreach ( signet_edd_rel_stored( $id ) as $key => $row ) {
		if ( is_array( $row ) && isset( $row['file'] ) && preg_match( '/\.zip$/i', (string) wp_parse_url( strtok( (string) $row['file'], '?' ), PHP_URL_PATH ) ) ) {
			$out[] = $key;
		}
	}
	return $out;
}

/** The one ZIP a download sells: where it is and what is in it, or why this part leaves it alone. */
function signet_edd_rel_target( $id ) {
	$post = get_post( $id );
	$out  = array( 'id' => (int) $id, 'name' => '', 'price' => '', 'download' => '', 'label' => '', 'file' => '', 'version' => '', 'folder' => '', 'kind' => '', 'error' => '' );
	if ( ! $post || 'download' !== $post->post_type || 'trash' === $post->post_status ) {
		return array_merge( $out, array( 'name' => '#' . $id, 'error' => __( 'the download is gone', 'signet-edd' ) ) );
	}
	$out['name']  = get_the_title( $post );
	$money        = function ( $amount ) {
		return html_entity_decode( edd_currency_filter( edd_format_amount( $amount ) ), ENT_QUOTES, 'UTF-8' );
	};
	$out['price'] = edd_has_variable_prices( $id )
		/* translators: 1: the lowest price, 2: the highest. */
		? sprintf( __( '%1$s to %2$s', 'signet-edd' ), $money( edd_get_lowest_price_option( $id ) ), $money( edd_get_highest_price_option( $id ) ) )
		: $money( edd_get_download_price( $id ) );
	if ( function_exists( 'edd_is_bundled_product' ) && edd_is_bundled_product( $id ) ) {
		return array_merge( $out, array( 'error' => __( 'is a bundle, which has no file of its own', 'signet-edd' ) ) );
	}
	$zips = signet_edd_rel_zips( $id );
	if ( 1 !== count( $zips ) ) {
		$out['error'] = $zips
			/* translators: %d: how many ZIP files the download has. */
			? sprintf( __( 'holds %d ZIP files, so this one is not touched', 'signet-edd' ), count( $zips ) )
			: __( 'has no ZIP to replace yet', 'signet-edd' );
		return $out;
	}
	$row             = signet_edd_rel_stored( $id )[ $zips[0] ];
	$out['download'] = $zips[0];
	$out['label']    = (string) ( $row['name'] ?? '' );
	$out['file']     = (string) $row['file'];
	$path            = signet_edd_rel_served( $row );
	if ( '' === $path ) {
		$out['error'] = __( 'its ZIP is not on this site, so it can not be compared', 'signet-edd' );
		return $out;
	}
	$zip = signet_edd_rel_zip( $path );
	if ( is_wp_error( $zip ) ) {
		/* translators: %s: what is wrong with the ZIP. */
		$out['error'] = sprintf( __( 'the ZIP it sells can not be read: %s', 'signet-edd' ), $zip->get_error_message() );
		return $out;
	}
	return array_merge( $out, array( 'version' => $zip['version'], 'folder' => $zip['folder'], 'kind' => $zip['kind'] ) );
}

/** The file buyers get from a row: its attachment's when it names one, else its address's. */
function signet_edd_rel_served( $row ) {
	$att = absint( $row['attachment_id'] ?? 0 );
	if ( $att && 'attachment' === get_post_type( $att ) && empty( $row['thumbnail_size'] ) ) {
		$file = get_attached_file( $att, false );
		return $file && is_file( $file ) ? (string) realpath( $file ) : '';
	}
	return signet_edd_rel_path( (string) ( $row['file'] ?? '' ) );
}

/** The path of a file address on this server, or '' when it is somewhere else or missing. */
function signet_edd_rel_path( $file ) {
	$file    = (string) strtok( (string) $file, '?' ); // without the query some stores add
	$uploads = wp_upload_dir( null, false );
	$path    = '';
	foreach ( array( $uploads['baseurl'] => $uploads['basedir'], content_url() => WP_CONTENT_DIR, site_url() => untrailingslashit( ABSPATH ) ) as $url => $dir ) {
		foreach ( array( set_url_scheme( $url, 'http' ), set_url_scheme( $url, 'https' ) ) as $u ) {
			if ( '' === $path && 0 === strpos( $file, trailingslashit( $u ) ) ) {
				$path = $dir . '/' . rawurldecode( substr( $file, strlen( trailingslashit( $u ) ) ) );
			}
		}
	}
	if ( '' === $path && preg_match( '#^(?:[a-zA-Z]:)?[/\\\\]#', $file ) ) { // a path, also C:/ that path_is_absolute() misses
		$path = $file;
	}
	$path = '' === $path ? false : realpath( $path );
	$in   = $path && ( 0 === strpos( wp_normalize_path( $path ), trailingslashit( wp_normalize_path( (string) realpath( $uploads['basedir'] ) ) ) ) || 0 === strpos( wp_normalize_path( $path ), trailingslashit( wp_normalize_path( (string) realpath( WP_CONTENT_DIR ) ) ) ) );
	return $in && is_file( $path ) && is_readable( $path ) ? $path : '';
}

/**
 * Downloads that hold the same plugin and that the click does not change, for the card to name: any download with the
 * very file. Bundles hold no file.
 */
function signet_edd_rel_also( $targets ) {
	global $wpdb;
	$out  = array();
	$good = signet_edd_rel_good( $targets );
	foreach ( array_unique( wp_list_pluck( $good, 'file' ) ) as $file ) {
		$ids = $wpdb->get_col( $wpdb->prepare( "SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = 'edd_download_files' AND meta_value LIKE %s LIMIT 20", '%' . $wpdb->esc_like( basename( $file ) ) . '%' ) );
		foreach ( $ids as $id ) {
			$post = isset( $targets[ (int) $id ] ) ? null : get_post( (int) $id );
			if ( $post && 'download' === $post->post_type && 'trash' !== $post->post_status && in_array( $file, array_column( signet_edd_rel_stored( $id ), 'file' ), true ) ) {
				$out[ (int) $id ] = get_the_title( $post );
			}
		}
	}
	return array_values( array_slice( $out, 0, 20, true ) );
}

/**
 * Gives one download's file row another file, when it still has the one it should have (a person may have changed the
 * download meanwhile). The row keeps its key, so every buyer's link does. A row's attachment is kept aside while our file
 * is there, and comes back with the file it belonged to. What is then stored is read back.
 */
function signet_edd_rel_set( $id, $download_id, $label, $file, $from ) {
	if ( ! get_post( $id ) ) {
		return new WP_Error( 'gone', __( 'the download is gone', 'signet-edd' ) );
	}
	$rows = signet_edd_rel_stored( $id );
	if ( ! isset( $rows[ $download_id ]['file'] ) ) {
		return new WP_Error( 'gone', __( 'its file was removed meanwhile', 'signet-edd' ) );
	}
	$now = (string) $rows[ $download_id ]['file'];
	if ( $now !== $from && $now !== $file ) {
		return new WP_Error( 'other', __( 'it got another file meanwhile', 'signet-edd' ) );
	}
	$aside = (array) get_post_meta( $id, '_signet_edd_attachments', true );
	$row   = $rows[ $download_id ];
	if ( ! empty( $row['attachment_id'] ) ) {
		$aside[ md5( $now ) ] = absint( $row['attachment_id'] );
		$row['attachment_id'] = 0; // EDD would give buyers the attachment's file, not ours
	}
	$back = $aside[ md5( $file ) ] ?? 0;
	if ( $back && array_key_exists( 'attachment_id', $row ) && 'attachment' === get_post_type( $back ) ) {
		$row['attachment_id'] = $back; // the file it belonged to is back
	}
	$row['file']          = $file;
	$row['name']          = $label;
	$rows[ $download_id ] = $row;
	try {
		update_post_meta( $id, '_signet_edd_attachments', array_slice( $aside, -20, 20, true ) );
		update_post_meta( $id, 'edd_download_files', $rows );
	} catch ( Throwable $e ) { // an Error too: another plugin's hook on the save must not leave the store half changed
		return new WP_Error( 'save', wp_strip_all_tags( $e->getMessage() ) );
	}
	return signet_edd_rel_now( $id, $download_id ) === $file ? true : new WP_Error( 'saved', __( 'Easy Digital Downloads did not keep the new file', 'signet-edd' ) );
}

/** The file a download's row has now, as it is stored, or null when the download or the row is gone. */
function signet_edd_rel_now( $id, $download_id ) {
	$file = signet_edd_rel_stored( $id )[ $download_id ]['file'] ?? null;
	return null === $file || ! get_post( $id ) ? null : (string) $file;
}

/** Easy Digital Downloads serves files from the uploads folder; our folder is in it. */
function signet_edd_rel_approved( $url ) {
	$uploads = wp_upload_dir( null, false );
	return empty( $uploads['error'] ) && 0 === strpos( $url, $uploads['baseurl'] . '/edd/' )
		? true
		: new WP_Error( 'approved', __( 'The uploads folder can not take the release. Nothing was changed.', 'signet-edd' ) );
}

/* ---- the screen ------------------------------------------------------------ */

add_action( 'admin_menu', function () {
	if ( true !== signet_edd_rel_ready() ) {
		return;
	}
	$waiting = count( signet_edd_rel_state()['cards'] );
	$bubble  = $waiting ? ' <span class="awaiting-mod count-' . $waiting . '"><span class="pending-count">' . number_format_i18n( $waiting ) . '</span></span>' : '';
	$hook    = add_submenu_page( 'edit.php?post_type=download', __( 'Releases', 'signet-edd' ), __( 'Releases', 'signet-edd' ) . $bubble, signet_edd_rel_cap(), 'signet-edd-releases', 'signet_edd_rel_page' );
	if ( $hook ) {
		add_action( 'load-' . $hook, function () {
			add_action( 'admin_enqueue_scripts', function () {
				$deps = array( 'dashicons' );
				foreach ( array( 'seb-tokens', 'seb-admin', 'seb-releases' ) as $handle ) {
					$file = 'assets/css/' . $handle . '.css';
					wp_enqueue_style( $handle, plugins_url( $file, dirname( __DIR__ ) . '/signet-edd-bridge.php' ), $deps, (string) filemtime( dirname( __DIR__ ) . '/' . $file ) );
					$deps = array( $handle );
				}
			} );
		} );
	}
}, 11 );

// EDD titles an unknown page of its own from the slug.
add_filter( 'edd_settings_page_title', function ( $title, $page ) {
	return 'signet-edd-releases' === $page ? __( 'Releases', 'signet-edd' ) : $title;
}, 10, 2 );
