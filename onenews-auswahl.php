<?php
/**
 * Plugin Name: OneNews Nachrichten-Auswahl
 * Description: Holt automatisch Nachrichten aus RSS-Feeds. Im Dashboard (OneNews-Auswahl) per Klick auswählen, welche Meldungen als Beitrag in OneNews erscheinen.
 * Version: 1.0.0
 * Author: OneBerlin Media
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'ONNA_OPT_FEEDS', 'onna_feeds' );
define( 'ONNA_OPT_ITEMS', 'onna_items' );
define( 'ONNA_OPT_TIME', 'onna_fetched' );
define( 'ONNA_CPT', 'onenews_story' );

function onna_default_feeds() {
	return array(
		'tagesschau.de|https://www.tagesschau.de/index~rss2.xml',
		'rbb24|https://www.rbb24.de/aktuell/index.xml/feed=rss.xml',
		'ZDFheute|https://www.zdfheute.de/rss/zdf/nachrichten',
	);
}

function onna_get_feeds() {
	$raw = get_option( ONNA_OPT_FEEDS, '' );
	$lines = $raw === '' ? onna_default_feeds() : preg_split( '/\r\n|\r|\n/', $raw );
	$out = array();
	foreach ( $lines as $l ) {
		$l = trim( $l );
		if ( $l === '' ) { continue; }
		$p = explode( '|', $l, 2 );
		if ( count( $p ) === 2 && preg_match( '#^https?://#i', trim( $p[1] ) ) ) {
			$out[] = array( trim( $p[0] ), trim( $p[1] ) );
		} elseif ( count( $p ) === 1 && preg_match( '#^https?://#i', $l ) ) {
			// Nur Adresse ohne Namen: Name aus der Domain bilden.
			$host  = wp_parse_url( $l, PHP_URL_HOST );
			$out[] = array( $host ? preg_replace( '#^www\.#', '', $host ) : $l, $l );
		}
	}
	return $out;
}

function onna_clean( $s, $max = 320 ) {
	$s = wp_strip_all_tags( html_entity_decode( (string) $s, ENT_QUOTES, 'UTF-8' ) );
	$s = trim( preg_replace( '/\s+/u', ' ', $s ) );
	if ( mb_strlen( $s ) > $max ) {
		$s = rtrim( mb_substr( $s, 0, $max ), " ,.;:-" ) . '…';
	}
	return $s;
}

function onna_fetch() {
	include_once ABSPATH . WPINC . '/feed.php';
	$old    = (array) get_option( ONNA_OPT_ITEMS, array() );
	$items  = array();
	$status = array();
	foreach ( onna_get_feeds() as $f ) {
		$feed = fetch_feed( $f[1] );
		$got  = array();
		if ( is_wp_error( $feed ) ) {
			$status[ $f[0] ] = 'Fehler: ' . $feed->get_error_message();
		} else {
			foreach ( $feed->get_items( 0, 25 ) as $it ) {
				$link = esc_url_raw( $it->get_permalink() );
				if ( ! $link ) { continue; }
				$ts    = $it->get_date( 'U' );
				$got[] = array(
					'id'     => md5( $link ),
					'title'  => onna_clean( $it->get_title(), 200 ),
					'text'   => onna_clean( $it->get_description(), 320 ),
					'link'   => $link,
					'source' => $f[0],
					'ts'     => $ts ? (int) $ts : time(),
				);
			}
			$status[ $f[0] ] = count( $got ) ? 'OK (' . count( $got ) . ' Meldungen)' : 'Keine Meldungen im Feed';
		}
		if ( ! $got ) {
			// Bei Fehler die bisherigen Meldungen dieser Quelle behalten.
			foreach ( $old as $o ) { if ( $o['source'] === $f[0] ) { $got[] = $o; } }
		}
		$items = array_merge( $items, $got );
	}
	usort( $items, function ( $a, $b ) { return $b['ts'] <=> $a['ts']; } );
	$items = array_slice( $items, 0, 120 );
	if ( $items ) {
		update_option( ONNA_OPT_ITEMS, $items, false );
	}
	update_option( 'onna_status', $status, false );
	update_option( ONNA_OPT_TIME, time(), false );
	return count( $items );
}

add_filter( 'wp_feed_cache_transient_lifetime', function () { return 300; } );

add_action( 'onna_cron', 'onna_fetch' );
register_activation_hook( __FILE__, function () {
	if ( ! wp_next_scheduled( 'onna_cron' ) ) { wp_schedule_event( time() + 60, 'hourly', 'onna_cron' ); }
} );
register_deactivation_hook( __FILE__, function () { wp_clear_scheduled_hook( 'onna_cron' ); } );
add_action( 'init', function () {
	if ( ! wp_next_scheduled( 'onna_cron' ) ) { wp_schedule_event( time() + 60, 'hourly', 'onna_cron' ); }
} );

function onna_published_hashes() {
	global $wpdb;
	$rows = $wpdb->get_col( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE meta_key = %s", '_onna_hash' ) );
	return array_flip( $rows );
}

add_action( 'admin_menu', function () {
	add_menu_page( 'OneNews-Auswahl', 'OneNews-Auswahl', 'edit_posts', 'onenews-auswahl', 'onna_page', 'dashicons-megaphone', 4 );
} );

function onna_page() {
	if ( ! current_user_can( 'edit_posts' ) ) { return; }
	$msg = '';

	if ( isset( $_POST['onna_action'] ) && check_admin_referer( 'onna_do' ) ) {
		$a = sanitize_key( wp_unslash( $_POST['onna_action'] ) );
		if ( $a === 'refresh' ) {
			$n = onna_fetch();
			$msg = $n . ' Meldungen geladen.';
		} elseif ( $a === 'feeds' && current_user_can( 'manage_options' ) ) {
			update_option( ONNA_OPT_FEEDS, sanitize_textarea_field( wp_unslash( $_POST['onna_feeds'] ?? '' ) ), false );
			$n = onna_fetch();
			$msg = 'Quellen gespeichert, ' . $n . ' Meldungen geladen.';
		} elseif ( $a === 'publish' ) {
			$ids = isset( $_POST['onna_sel'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['onna_sel'] ) ) : array();
			$items = get_option( ONNA_OPT_ITEMS, array() );
			$map = array();
			foreach ( $items as $it ) { $map[ $it['id'] ] = $it; }
			$done = onna_published_hashes();
			$count = 0;
			foreach ( $ids as $id ) {
				if ( ! isset( $map[ $id ] ) || isset( $done[ $id ] ) ) { continue; }
				$it = $map[ $id ];
				$body = '';
				if ( $it['text'] !== '' ) {
					$body .= "<!-- wp:paragraph -->\n<p>" . esc_html( $it['text'] ) . "</p>\n<!-- /wp:paragraph -->\n\n";
				}
				$body .= "<!-- wp:paragraph -->\n<p>Quelle: <a href=\"" . esc_url( $it['link'] ) . '" target="_blank" rel="noopener nofollow">' . esc_html( $it['source'] ) . "</a></p>\n<!-- /wp:paragraph -->";
				$pid = wp_insert_post( array(
					'post_type'    => ONNA_CPT,
					'post_status'  => 'publish',
					'post_title'   => $it['title'],
					'post_content' => $body,
					'post_excerpt' => $it['text'],
				), true );
				if ( ! is_wp_error( $pid ) ) {
					update_post_meta( $pid, '_onna_hash', $id );
					$count++;
				}
			}
			$msg = $count . ' Meldung(en) in OneNews veröffentlicht.';
		}
	}

	$last = (int) get_option( ONNA_OPT_TIME, 0 );
	if ( $last === 0 || ( time() - $last ) > 900 ) { onna_fetch(); $last = time(); }
	$items = get_option( ONNA_OPT_ITEMS, array() );
	$done  = onna_published_hashes();

	echo '<div class="wrap"><h1>OneNews-Auswahl</h1>';
	if ( $msg ) { echo '<div class="notice notice-success is-dismissible"><p>' . esc_html( $msg ) . '</p></div>'; }
	echo '<p>Aktuelle Nachrichten aus den eingestellten Quellen (automatisch geladen, Stand: ' . esc_html( wp_date( 'd.m.Y H:i', $last ) ) . '). Meldungen anhaken und veröffentlichen – sie erscheinen sofort in OneNews.</p>';

	$st = (array) get_option( 'onna_status', array() );
	if ( $st ) {
		echo '<p><strong>Quellen:</strong> ';
		$parts = array();
		foreach ( $st as $n => $v ) { $parts[] = esc_html( $n ) . ': ' . esc_html( $v ); }
		echo implode( ' &nbsp;|&nbsp; ', $parts ) . '</p>';
	}
	echo '<form method="post">';
	wp_nonce_field( 'onna_do' );
	echo '<p><button class="button" name="onna_action" value="refresh">Jetzt aktualisieren</button> ';
	echo '<button class="button button-primary" name="onna_action" value="publish">Ausgewählte veröffentlichen</button></p>';
	echo '<table class="widefat striped"><thead><tr><td style="width:30px"><input type="checkbox" onclick="document.querySelectorAll(\'.onna-cb\').forEach(function(c){if(!c.disabled){c.checked=this.checked}}.bind(this))"></td><th>Meldung</th><th style="width:150px">Quelle</th><th style="width:130px">Zeit</th></tr></thead><tbody>';
	$shown = 0;
	foreach ( $items as $it ) {
		$is_done = isset( $done[ $it['id'] ] );
		echo '<tr><th><input class="onna-cb" type="checkbox" name="onna_sel[]" value="' . esc_attr( $it['id'] ) . '"' . ( $is_done ? ' disabled' : '' ) . '></th><td><strong>' . esc_html( $it['title'] ) . '</strong>';
		if ( $it['text'] !== '' ) { echo '<br><span style="color:#555">' . esc_html( $it['text'] ) . '</span>'; }
		echo '<br><a href="' . esc_url( $it['link'] ) . '" target="_blank" rel="noopener">Original ansehen</a>';
		if ( $is_done ) { echo ' &nbsp;<em style="color:#1a7f37">✔ bereits veröffentlicht</em>'; }
		echo '</td><td>' . esc_html( $it['source'] ) . '</td><td>' . esc_html( wp_date( 'd.m. H:i', $it['ts'] ) ) . '</td></tr>';
		$shown++;
	}
	if ( ! $shown ) { echo '<tr><td colspan="4">Noch keine Meldungen geladen. Auf „Jetzt aktualisieren“ klicken.</td></tr>'; }
	echo '</tbody></table>';
	echo '<p><button class="button button-primary" name="onna_action" value="publish">Ausgewählte veröffentlichen</button></p></form>';

	if ( current_user_can( 'manage_options' ) ) {
		$feeds = get_option( ONNA_OPT_FEEDS, '' );
		if ( $feeds === '' ) { $feeds = implode( "\n", onna_default_feeds() ); }
		echo '<h2>Quellen</h2><form method="post">';
		wp_nonce_field( 'onna_do' );
		echo '<p>Eine Quelle pro Zeile im Format <code>Name|Feed-Adresse</code>.</p><p><textarea name="onna_feeds" rows="5" style="width:100%;max-width:800px">' . esc_textarea( $feeds ) . '</textarea></p>';
		echo '<p><button class="button" name="onna_action" value="feeds">Quellen speichern</button></p></form>';
	}
	echo '<p style="color:#666">Hinweis: Es werden nur Überschrift und der kurze Anreißer der Quelle übernommen, mit Link zur Quelle. Den Text kannst du danach im Beitrag selbst umschreiben.</p></div>';
}

/* Automatische Ticker-Meldungen: neueste Schlagzeilen aus den Quellen werden dem Live-Ticker beigemischt. */
add_filter( 'rest_post_dispatch', function ( $result, $server, $request ) {
	if ( $request->get_route() !== '/onenews/v1/live' || ! ( $result instanceof WP_REST_Response ) ) { return $result; }
	$data = $result->get_data();
	if ( ! is_array( $data ) || ! isset( $data['ticker'] ) || ! is_array( $data['ticker'] ) ) { return $result; }
	$seen  = array();
	$merge = array();
	foreach ( $data['ticker'] as $t ) {
		if ( isset( $t['x'] ) ) { $seen[ mb_strtolower( $t['x'] ) ] = true; }
		$merge[] = $t;
	}
	$n = 0;
	foreach ( (array) get_option( ONNA_OPT_ITEMS, array() ) as $it ) {
		if ( $n >= 15 ) { break; }
		$k = mb_strtolower( $it['title'] );
		if ( isset( $seen[ $k ] ) || preg_match( '/^tagesschau( in .*)?$/iu', $it['title'] ) || mb_strlen( $it['title'] ) < 12 ) { continue; }
		$seen[ $k ] = true;
		$merge[] = array( 't' => (int) $it['ts'], 'x' => $it['title'] );
		$n++;
	}
	usort( $merge, function ( $a, $b ) { return $b['t'] <=> $a['t']; } );
	$data['ticker'] = array_slice( $merge, 0, 25 );
	$result->set_data( $data );
	return $result;
}, 10, 3 );

/* Automatisches Ausblenden: per Auswahl veröffentlichte Meldungen werden nach 12 Stunden in den Papierkorb gelegt (WordPress leert ihn nach 30 Tagen von selbst). */
define( 'ONNA_HIDE_HOURS', 12 );
function onna_hide_old() {
	$q = new WP_Query( array(
		'post_type'      => ONNA_CPT,
		'post_status'    => 'publish',
		'posts_per_page' => 50,
		'fields'         => 'ids',
		'no_found_rows'  => true,
		'meta_key'       => '_onna_hash',
		'date_query'     => array( array( 'before' => ONNA_HIDE_HOURS . ' hours ago' ) ),
	) );
	foreach ( $q->posts as $pid ) {
		wp_trash_post( $pid );
	}
}
add_action( 'onna_cron', 'onna_hide_old' );
