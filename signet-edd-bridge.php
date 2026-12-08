<?php
/**
 * Plugin Name: Signet for Easy Digital Downloads
 * Plugin URI: https://signetzero.com/stores/
 * Description: Sends paid, refunded and renewed EDD orders to your Signet account, which issues, revokes and extends the licenses and emails the keys to the buyer.
 * Version: 1.2.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Author: Signet
 * Author URI: https://signetzero.com
 * Requires Plugins: easy-digital-downloads
 * Text Domain: signet-edd
 * Update URI: https://app.signetzero.com/kit/bridge/edd/update
 *
 * The store only reports what happened. Mapping downloads to plans, issuing,
 * refunds that arrive before their payment, and the key emails all live in the
 * Signet console (Connections → Easy Digital Downloads), so there is nothing
 * to configure here beyond where to send the events (Downloads → Signet).
 *
 * Needs EDD 3.0+. Renewals need EDD Recurring Payments.
 */

defined( 'ABSPATH' ) || exit;

require_once __DIR__ . '/includes/releases.php';
require_once __DIR__ . '/includes/releases-edd.php';

register_deactivation_hook( __FILE__, function () {
	wp_clear_scheduled_hook( 'signet_edd_releases_look' );
} );
register_activation_hook( __FILE__, function () {
	signet_edd_rel_schedule();
} );

/* ---- updates ----------------------------------------------------------------
 * New versions come from the Signet server this copy was downloaded from: the
 * server writes its own address into the Update URI header when it hands the
 * plugin out. Because of that header WordPress.org is never asked about this
 * plugin, so a same-named plugin there can never be offered in its place, and
 * WordPress calls the filter below instead. Nothing installs by itself: the
 * admin clicks Update on the Plugins screen, or turns on auto-updates there.
 */
add_action( 'init', function () {
	// Only where WordPress looks for updates: the admin, cron and WP-CLI.
	if ( ! is_admin() && ! wp_doing_cron() && ! ( defined( 'WP_CLI' ) && WP_CLI ) ) {
		return;
	}
	$header = get_file_data( __FILE__, array( 'uri' => 'Update URI' ) );
	$host   = wp_parse_url( $header['uri'], PHP_URL_HOST );
	if ( $host ) {
		add_filter( 'update_plugins_' . $host, 'signet_edd_check_update', 10, 3 );
		add_filter( 'plugins_api', 'signet_edd_details', 10, 3 );
	}
} );

function signet_edd_check_update( $update, $data, $file ) {
	if ( plugin_basename( __FILE__ ) !== $file ) {
		return $update;
	}
	$info = signet_edd_info( $data['UpdateURI'] );
	if ( ! $info ) {
		return $update;
	}
	$offer = array(
		'slug'         => 'signet-edd-bridge', // WordPress asks signet_edd_details() for "View details" with it
		'version'      => (string) $info['version'],
		'package'      => (string) $info['package'],
		'url'          => (string) ( $info['url'] ?? '' ),
		'requires'     => (string) ( $info['requires'] ?? '' ),
		'requires_php' => (string) ( $info['requires_php'] ?? '' ),
		'tested'       => signet_edd_tested( $info ),
	);
	foreach ( array( 'icons', 'banners' ) as $field ) {
		if ( ! empty( $info[ $field ] ) && is_array( $info[ $field ] ) ) {
			$offer[ $field ] = array_map( 'esc_url_raw', array_filter( $info[ $field ], 'is_string' ) );
		}
	}
	return $offer;
}

/** What the server says about this plugin, or null. */
function signet_edd_info( $url ) {
	$res = wp_remote_get( $url, array( 'timeout' => 10 ) );
	if ( is_wp_error( $res ) || 200 !== wp_remote_retrieve_response_code( $res ) ) {
		return null;
	}
	$info = json_decode( wp_remote_retrieve_body( $res ), true );
	return is_array( $info ) && ! empty( $info['version'] ) && ! empty( $info['package'] ) ? $info : null;
}

/**
 * WordPress compares "Tested up to" with its full version (7.1.5) and calls 7.1 "not tested". WordPress.org lets a
 * version stand for all its point releases; so does this, with the version that runs here.
 */
function signet_edd_tested( $info ) {
	$tested = (string) ( $info['tested'] ?? '' );
	$here   = get_bloginfo( 'version' );
	return $tested && 0 === strpos( $here, $tested . '.' ) ? $here : $tested;
}

/**
 * The "View details" window. WordPress.org knows nothing about this plugin, so the server describes it. A failure is
 * an error and not a pass: WordPress would ask WordPress.org about a plugin of the same name.
 */
function signet_edd_details( $result, $action, $args ) {
	if ( 'plugin_information' !== $action || empty( $args->slug ) || 'signet-edd-bridge' !== $args->slug ) {
		return $result;
	}
	$header = get_file_data( __FILE__, array( 'uri' => 'Update URI' ) );
	$info   = signet_edd_info( $header['uri'] );
	if ( ! $info ) {
		return new WP_Error( 'signet-edd-bridge', __( 'The Signet server could not be reached for this plugin\'s details. Try again in a moment.', 'signet-edd' ) );
	}
	$author = esc_html( (string) ( $info['author'] ?? '' ) );
	$list   = function ( $field, $clean ) use ( $info ) {
		return array_map( $clean, array_filter( (array) ( $info[ $field ] ?? array() ), 'is_string' ) );
	};
	return (object) array(
		'name'          => sanitize_text_field( (string) ( $info['name'] ?? '' ) ),
		'slug'          => 'signet-edd-bridge',
		'version'       => sanitize_text_field( (string) $info['version'] ),
		// WordPress prints the author as HTML and expects a link.
		'author'        => empty( $info['author_url'] ) ? $author : sprintf( '<a href="%s">%s</a>', esc_url( (string) $info['author_url'] ), $author ),
		'homepage'      => esc_url_raw( (string) ( $info['homepage'] ?? '' ) ),
		'requires'      => sanitize_text_field( (string) ( $info['requires'] ?? '' ) ),
		'requires_php'  => sanitize_text_field( (string) ( $info['requires_php'] ?? '' ) ),
		'tested'        => sanitize_text_field( signet_edd_tested( $info ) ),
		'download_link' => esc_url_raw( (string) $info['package'] ),
		'banners'       => $list( 'banners', 'esc_url_raw' ),
		'sections'      => $list( 'sections', 'wp_kses_post' ),
	);
}

/* ---- settings: Downloads → Signet ------------------------------------------ */

/*
 * Its own page, in the same design as the WooCommerce bridge's.
 *
 * The two values live in options of their own. Up to 1.0.x they sat in EDD's
 * settings array as fields on Settings → Extensions → Signet, and EDD keeps a
 * value verbatim only while it is declared there as a password field; off that
 * screen its sanitiser would strip a "%ab" from a secret and break every
 * signature. Until the first save here, the old values are still read.
 */
function signet_edd_get( $name ) {
	$value = get_option( 'signet_edd_' . $name, null );
	if ( null === $value && function_exists( 'edd_get_option' ) ) {
		$value = edd_get_option( 'webhook_url' === $name ? 'signet_webhook_url' : 'signet_secret', '' );
	}
	return trim( (string) $value );
}

add_action( 'admin_menu', function () {
	$hook = add_submenu_page(
		'edit.php?post_type=download',
		__( 'Signet', 'signet-edd' ),
		__( 'Signet', 'signet-edd' ),
		'manage_shop_settings',
		'signet-edd',
		'signet_edd_settings_page'
	);
	if ( ! $hook ) {
		return;
	}
	// Styles on this page only, cache-busted by file time.
	add_action( 'load-' . $hook, function () {
		add_action( 'admin_enqueue_scripts', function () {
			$deps = array( 'dashicons' );
			foreach ( array( 'seb-tokens', 'seb-admin' ) as $handle ) {
				$file = 'assets/css/' . $handle . '.css';
				wp_enqueue_style( $handle, plugins_url( $file, __FILE__ ), $deps, (string) filemtime( __DIR__ . '/' . $file ) );
				$deps = array( $handle );
			}
		} );
	} );
} );

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	array_unshift( $links, '<a href="' . esc_url( admin_url( 'edit.php?post_type=download&page=signet-edd' ) ) . '">'
		. esc_html__( 'Settings', 'signet-edd' ) . '</a>' );
	return $links;
} );

// EDD draws its own bar over every Downloads page and titles an unknown
// page from its slug, which read "Signet-edd".
add_filter( 'edd_settings_page_title', function ( $title, $page ) {
	return 'signet-edd' === $page ? __( 'Signet', 'signet-edd' ) : $title;
}, 10, 2 );

add_action( 'admin_post_signet_edd_save', function () {
	if ( ! current_user_can( 'manage_shop_settings' ) ) {
		wp_die( esc_html__( 'You are not allowed to change these settings.', 'signet-edd' ), 403 );
	}
	check_admin_referer( 'signet_edd_save' );
	$url   = trim( (string) wp_unslash( $_POST['signet_webhook_url'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- checked by esc_url_raw below
	$clean = esc_url_raw( $url, array( 'http', 'https' ) );
	// Printable ASCII only, nothing else touched: sanitize_text_field() would
	// strip a "%ab" in a secret a seller chose and break every signature.
	$secret = preg_replace( '/[^\x21-\x7E]/', '', (string) wp_unslash( $_POST['signet_secret'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- filtered to printable ASCII
	$result = 'saved';
	if ( '' !== $url && '' === $clean ) {
		$result = 'bad-url'; // keep the old URL rather than store one that can never work
		update_option( 'signet_edd_webhook_url', signet_edd_get( 'webhook_url' ) );
	} else {
		update_option( 'signet_edd_webhook_url', $clean );
	}
	update_option( 'signet_edd_secret', $secret );
	// The 1.0.x copies, so the secret does not live in two places.
	if ( function_exists( 'edd_delete_option' ) ) {
		edd_delete_option( 'signet_webhook_url' );
		edd_delete_option( 'signet_secret' );
	}
	wp_safe_redirect( add_query_arg( 'signet-edd', $result, admin_url( 'edit.php?post_type=download&page=signet-edd' ) ) );
	exit;
} );

function signet_edd_settings_page() {
	$url    = signet_edd_get( 'webhook_url' );
	$secret = signet_edd_get( 'secret' );
	$plugin = get_file_data( __FILE__, array( 'version' => 'Version' ) );
	$result = isset( $_GET['signet-edd'] ) ? sanitize_key( $_GET['signet-edd'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
	?>
	<div class="wrap seb-settings-wrap">
		<div class="seb-settings-header">
			<div class="seb-settings-header-content">
				<div class="seb-settings-header-left">
					<span class="seb-settings-icon"><span class="dashicons dashicons-admin-network" aria-hidden="true"></span></span>
					<div>
						<h1><?php esc_html_e( 'Signet for Easy Digital Downloads', 'signet-edd' ); ?></h1>
						<p class="seb-settings-subtitle"><?php esc_html_e( 'Sends paid, refunded and renewed orders to Signet, which issues, revokes and extends the licenses.', 'signet-edd' ); ?></p>
					</div>
				</div>
				<span class="seb-version-badge"><?php echo esc_html( 'v' . $plugin['version'] ); ?></span>
			</div>
		</div>
		<hr class="wp-header-end">
		<?php if ( 'saved' === $result ) : ?>
			<div class="notice notice-success is-dismissible"><p><?php esc_html_e( 'Settings saved.', 'signet-edd' ); ?></p></div>
		<?php elseif ( 'bad-url' === $result ) : ?>
			<div class="notice notice-error is-dismissible"><p><?php esc_html_e( 'Webhook URL must be a valid http(s) URL. The previous value was kept.', 'signet-edd' ); ?></p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="seb-settings-content">
			<input type="hidden" name="action" value="signet_edd_save">
			<?php
			// No referer field: EDD reads a posted _wp_http_referer as a save of
			// one of its own settings sections.
			wp_nonce_field( 'signet_edd_save', '_wpnonce', false );
			?>
			<div class="seb-settings-grid">

				<section class="seb-settings-card">
					<div class="seb-card-header">
						<span class="dashicons dashicons-admin-links" aria-hidden="true"></span>
						<h2><?php esc_html_e( 'Connection', 'signet-edd' ); ?></h2>
						<?php if ( '' !== $url && '' !== $secret ) : ?>
							<span class="seb-pill seb-pill--on"><?php esc_html_e( 'Set up', 'signet-edd' ); ?></span>
						<?php else : ?>
							<span class="seb-pill seb-pill--warning"><?php esc_html_e( 'Not set up', 'signet-edd' ); ?></span>
						<?php endif; ?>
					</div>
					<div class="seb-card-body">
						<p class="seb-card-description"><?php esc_html_e( 'Copy both values from the Signet console: Connections, then Easy Digital Downloads. Until both are saved, this store sends nothing.', 'signet-edd' ); ?></p>
						<div class="seb-field">
							<label class="seb-field__label" for="seb-webhook-url"><?php esc_html_e( 'Webhook URL', 'signet-edd' ); ?></label>
							<input type="url" id="seb-webhook-url" name="signet_webhook_url" class="seb-field__input seb-field__input--code"
								value="<?php echo esc_attr( $url ); ?>">
						</div>
						<div class="seb-field">
							<label class="seb-field__label" for="seb-secret"><?php esc_html_e( 'Connection secret', 'signet-edd' ); ?></label>
							<input type="text" id="seb-secret" name="signet_secret" class="seb-field__input seb-field__input--code seb-field__input--secret"
								autocomplete="off" autocapitalize="none" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore value="<?php echo esc_attr( $secret ); ?>">
							<p class="seb-field__help"><?php esc_html_e( 'Shown once when you add the connection. Signs every event this store sends.', 'signet-edd' ); ?></p>
						</div>
					</div>
				</section>

				<section class="seb-settings-card">
					<div class="seb-card-header">
						<span class="dashicons dashicons-cart" aria-hidden="true"></span>
						<h2><?php esc_html_e( 'What this store sends', 'signet-edd' ); ?></h2>
					</div>
					<div class="seb-card-body">
						<p class="seb-card-description"><?php esc_html_e( 'This store only reports what happened. Mapping downloads to plans, issuing the licenses and emailing the keys all happen in your Signet console.', 'signet-edd' ); ?></p>
						<ul class="seb-events">
							<li>
								<span class="dashicons dashicons-yes-alt" aria-hidden="true"></span>
								<span class="seb-events__text">
									<strong><?php esc_html_e( 'Paid orders', 'signet-edd' ); ?></strong>
									<span><?php esc_html_e( 'Signet issues a license for each mapped download.', 'signet-edd' ); ?></span>
								</span>
							</li>
							<li>
								<span class="dashicons dashicons-undo" aria-hidden="true"></span>
								<span class="seb-events__text">
									<strong><?php esc_html_e( 'Refunds', 'signet-edd' ); ?></strong>
									<span><?php esc_html_e( 'A full refund revokes the licenses on the order. A partial refund revokes only the refunded items, if your connection in Signet is set to.', 'signet-edd' ); ?></span>
								</span>
							</li>
							<li>
								<span class="dashicons dashicons-update" aria-hidden="true"></span>
								<span class="seb-events__text">
									<strong><?php esc_html_e( 'Renewals', 'signet-edd' ); ?></strong>
									<span><?php esc_html_e( 'Signet extends the license. Needs EDD Recurring Payments.', 'signet-edd' ); ?></span>
								</span>
								<?php if ( class_exists( 'EDD_Recurring' ) ) : ?>
									<span class="seb-pill seb-pill--on"><?php esc_html_e( 'Active', 'signet-edd' ); ?></span>
								<?php else : ?>
									<span class="seb-pill"><?php esc_html_e( 'Not active', 'signet-edd' ); ?></span>
								<?php endif; ?>
							</li>
						</ul>
						<div class="seb-notice-info">
							<span class="dashicons dashicons-info-outline" aria-hidden="true"></span>
							<p><?php esc_html_e( 'Each order gets a note saying what Signet did with it. If Signet cannot be reached, the event is sent again every hour for a day.', 'signet-edd' ); ?></p>
						</div>
					</div>
				</section>

			</div>
			<div class="seb-settings-footer">
				<?php submit_button( __( 'Save changes', 'signet-edd' ), 'seb-button-primary', 'submit', false ); ?>
			</div>
		</form>
	</div>
	<?php
}

/* ---- what happened -------------------------------------------------------- */

// Fires once per order, when it first becomes complete, for sales only:
// EDD Recurring's renewal orders never reach it.
add_action( 'edd_complete_purchase', function ( $order_id ) {
	$order = edd_get_order( $order_id );
	if ( ! $order ) {
		return;
	}
	$customer = edd_get_customer( $order->customer_id );
	signet_edd_send( array(
		'event'    => 'order.paid',
		'id'       => 'edd-paid-' . $order->id,
		'order_id' => (string) $order->id,
		'email'    => (string) $order->email,
		'name'     => $customer ? (string) $customer->name : '',
		'items'    => signet_edd_items( $order ),
		'test'     => 'test' === $order->mode,
	), (int) $order->id );
} );

// The refund is an order of its own holding the refunded items, so a partial
// refund tells Signet which licenses to take back.
add_action( 'edd_refund_order', function ( $order_id, $refund_id, $all_refunded ) {
	$order  = edd_get_order( $order_id );
	$refund = edd_get_order( $refund_id );
	signet_edd_send( array(
		'event'    => $all_refunded ? 'order.refunded' : 'order.partially_refunded',
		'id'       => 'edd-refund-' . $refund_id,
		'order_id' => (string) $order_id,
		'items'    => $refund ? signet_edd_items( $refund ) : array(),
		'test'     => $order && 'test' === $order->mode,
	), (int) $order_id );
}, 10, 3 );

function signet_edd_items( $order ) {
	$items = array();
	foreach ( $order->get_items() as $item ) {
		$download = (string) $item->product_id;
		// A price option first, then the download: map one option to its own
		// plan, or the download once for all of its options.
		$sku     = is_numeric( $item->price_id ) ? array( $download . ':' . $item->price_id, $download ) : array( $download );
		$items[] = array(
			'sku'      => $sku,
			'quantity' => max( 1, abs( (int) $item->quantity ) ), // a refund's quantities are negative
			'name'     => (string) $item->product_name,
		);
	}
	return $items;
}

// EDD Recurring. $expiration is the new paid-through date in the site's time
// zone; $payment_id is the renewal order, so refunding it finds the license.
add_action( 'edd_subscription_post_renew', function ( $subscription_id, $expiration, $subscription, $payment_id = 0 ) {
	$parent = (int) $subscription->parent_payment_id;
	$order  = edd_get_order( $parent );
	signet_edd_send( array(
		'event'      => 'subscription.renewed',
		'id'         => 'edd-renew-' . $subscription_id . '-' . ( $payment_id ? $payment_id : $expiration ),
		'order_id'   => (string) $parent,
		'payment_id' => $payment_id ? (string) $payment_id : '',
		'expires_at' => (int) get_gmt_from_date( $expiration, 'U' ),
		'test'       => $order && 'test' === $order->mode,
	), (int) ( $payment_id ? $payment_id : $parent ) );
}, 10, 4 );

/* ---- delivery ----------------------------------------------------------------- */

add_action( 'signet_edd_retry', 'signet_edd_send', 10, 3 );

/**
 * Posts one event, signed with the connection secret. A failure Signet can
 * recover from (network, 429, 5xx) is retried hourly for a day: a buyer who
 * paid must not lose their key to a blip. Signet answers a repeat as a
 * duplicate, so a retry never issues twice.
 */
function signet_edd_send( $event, $order_id, $attempt = 1 ) {
	$url    = signet_edd_get( 'webhook_url' );
	$secret = signet_edd_get( 'secret' );
	if ( '' === $url || '' === $secret ) {
		return;
	}
	$body = wp_json_encode( $event );
	$ts   = (string) time();
	$res  = wp_remote_post( $url, array(
		'timeout' => 5, // inside the buyer's checkout: a slow Signet is retried later instead
		'headers' => array(
			'Content-Type'       => 'application/json',
			'X-Signet-Timestamp' => $ts,
			'X-Signet-Signature' => 'sha256=' . hash_hmac( 'sha256', $ts . '.' . $body, $secret ),
		),
		'body'    => $body,
	) );
	$code   = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
	$answer = is_wp_error( $res ) ? $res->get_error_message() : wp_remote_retrieve_body( $res );

	$why = $code ? $code . ' ' . wp_strip_all_tags( substr( (string) $answer, 0, 200 ) ) : $answer;
	if ( 200 === $code ) {
		// The status, and why (e.g. which download still needs mapping in Signet).
		$status = (array) json_decode( $answer, true );
		$detail = empty( $status['detail'] ) ? '' : ': ' . wp_strip_all_tags( substr( (string) $status['detail'], 0, 300 ) );
		$note   = sprintf( 'Signet: %s → %s%s.', $event['event'], isset( $status['status'] ) ? $status['status'] : 'ok', $detail );
	} elseif ( 400 !== $code && $attempt < 24 ) {
		// Also on 401/404 (a wrong URL or secret): once the setting is fixed,
		// the next retry gets through.
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'signet_edd_retry', array( $event, $order_id, $attempt + 1 ) );
		$note = sprintf( 'Signet: %s not delivered (%s), retrying in an hour.', $event['event'], $why );
	} else {
		$note = sprintf( 'Signet: %s not delivered (%s). Gave up.', $event['event'], $why );
	}
	if ( $order_id && function_exists( 'edd_add_note' ) ) {
		edd_add_note( array(
			'object_id'   => $order_id,
			'object_type' => 'order',
			'content'     => $note,
		) );
	}
}
