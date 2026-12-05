<?php
/**
 * Plugin Name: OneRadio Inhaltstypen
 * Description: Playlists und Sendungen (Sendeplan) für OneRadio. Springt nur ein, wenn die Datei includes/post-types.php von OneRadio fehlt oder leer ist.
 * Version: 1.0.0
 * Author: OneBerlin
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action(
	'plugins_loaded',
	function () {
		// Original von OneRadio vorhanden? Dann nichts tun.
		if ( function_exists( 'oneradio_playlist_box' ) || ! function_exists( 'oneradio_playlist_track_ids' ) ) {
			return;
		}

		add_action(
			'init',
			function () {
				register_post_type(
					'oneradio_playlist',
					array(
						'labels'       => array(
							'name'          => 'Playlists',
							'singular_name' => 'Playlist',
							'add_new'       => 'Neue Playlist anlegen',
							'add_new_item'  => 'Neue Playlist anlegen',
							'edit_item'     => 'Playlist bearbeiten',
							'search_items'  => 'Playlists durchsuchen',
							'not_found'     => 'Keine Playlists gefunden.',
						),
						'public'       => false,
						'show_ui'      => true,
						'show_in_menu' => 'oneradio',
						'supports'     => array( 'title' ),
						'map_meta_cap' => true,
					)
				);
				register_post_type(
					'oneradio_show',
					array(
						'labels'       => array(
							'name'          => 'Sendungen',
							'singular_name' => 'Sendung',
							'add_new'       => 'Neue Sendung anlegen',
							'add_new_item'  => 'Neue Sendung anlegen',
							'edit_item'     => 'Sendung bearbeiten',
							'search_items'  => 'Sendungen durchsuchen',
							'not_found'     => 'Keine Sendungen gefunden.',
						),
						'public'       => false,
						'show_ui'      => true,
						'show_in_menu' => 'oneradio',
						'supports'     => array( 'title', 'excerpt', 'thumbnail' ),
						'map_meta_cap' => true,
					)
				);
			}
		);

		add_action(
			'add_meta_boxes',
			function () {
				add_meta_box( 'oneradio_tracks_box', 'Titel', 'oneradio_playlist_box', 'oneradio_playlist', 'normal', 'high' );
				add_meta_box( 'oneradio_show_box', 'Sendezeit und Programm', 'oneradio_show_box', 'oneradio_show', 'normal', 'high' );
			}
		);

		if ( ! function_exists( 'oneradio_fmt_len' ) ) {
			function oneradio_fmt_len( $sec ) {
				$sec = (int) round( $sec );
				return $sec >= 3600 ? sprintf( '%d:%02d:%02d', intdiv( $sec, 3600 ), intdiv( $sec % 3600, 60 ), $sec % 60 ) : sprintf( '%d:%02d', intdiv( $sec, 60 ), $sec % 60 );
			}
		}

		function oneradio_playlist_box( $post ) {
			wp_nonce_field( 'oneradio_playlist', 'oneradio_playlist_nonce' );
			$ids   = oneradio_playlist_track_ids( $post->ID );
			$total = 0;
			echo '<p class="description">MP3-Dateien aus der Mediathek hinzufügen und per Ziehen sortieren. Titel, Interpret und Länge liest WordPress beim Hochladen aus der Datei.</p>';
			echo '<ul class="oneradio-tracks" id="oneradio-track-list">';
			foreach ( $ids as $id ) {
				$d      = oneradio_duration( $id );
				$total += $d;
				printf(
					'<li data-id="%1$d" data-len="%4$d"><span class="dashicons dashicons-menu"></span><span class="t">%2$s</span><span class="len">%3$s</span><button type="button" class="button-link oneradio-remove" aria-label="Entfernen">✕</button></li>',
					(int) $id,
					esc_html( oneradio_item_label( $id ) ),
					esc_html( oneradio_fmt_len( $d ) ),
					(int) $d
				);
			}
			echo '</ul>';
			printf( '<input type="hidden" name="oneradio_tracks" id="oneradio_tracks" value="%s">', esc_attr( implode( ',', $ids ) ) );
			printf(
				'<p><button type="button" class="button button-primary" id="oneradio-add-tracks">Titel hinzufügen</button> <span class="oneradio-total">%1$d Titel · Gesamtlänge %2$s</span></p>',
				count( $ids ),
				esc_html( oneradio_fmt_len( $total ) )
			);
			printf(
				'<p><label><input type="checkbox" name="oneradio_shuffle" value="1" %s> Zufällige Reihenfolge (für alle Hörer gleich, in jeder Runde neu gemischt)</label></p>',
				checked( (bool) get_post_meta( $post->ID, '_oneradio_shuffle', true ), true, false )
			);
			if ( 0 === stripos( $post->post_title, 'Werbung' ) ) {
				echo '<p class="description"><strong>Werbe-Playlist:</strong> Alle Titel laufen in jeder Werbepause nacheinander. Spots aus Werbe-Abos (OneStream) werden automatisch ergänzt.</p>';
			}
		}

		add_action(
			'save_post_oneradio_playlist',
			function ( $post_id ) {
				if ( ! isset( $_POST['oneradio_playlist_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['oneradio_playlist_nonce'] ) ), 'oneradio_playlist' ) ) {
					return;
				}
				if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
					return;
				}
				$raw = isset( $_POST['oneradio_tracks'] ) ? sanitize_text_field( wp_unslash( $_POST['oneradio_tracks'] ) ) : '';
				$ids = array_values( array_filter( array_map( 'intval', explode( ',', $raw ) ) ) );
				update_post_meta( $post_id, '_oneradio_tracks', $ids );
				update_post_meta( $post_id, '_oneradio_shuffle', empty( $_POST['oneradio_shuffle'] ) ? '' : '1' );
				if ( function_exists( 'oneradio_bump' ) ) {
					oneradio_bump();
				}
			}
		);

		function oneradio_show_box( $post ) {
			wp_nonce_field( 'oneradio_show', 'oneradio_show_nonce' );
			$days  = array_map( 'intval', (array) get_post_meta( $post->ID, '_oneradio_days', true ) );
			$names = array( 1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So' );
			$pl    = (int) get_post_meta( $post->ID, '_oneradio_playlist', true );
			echo '<table class="form-table oneradio-show"><tr><th>Tage</th><td>';
			foreach ( $names as $n => $label ) {
				printf( '<label style="margin-right:12px"><input type="checkbox" name="oneradio_days[]" value="%1$d" %2$s> %3$s</label>', $n, checked( in_array( $n, $days, true ), true, false ), esc_html( $label ) );
			}
			echo ' <button type="button" class="button-link" id="oneradio-all-days">alle</button></td></tr>';
			printf(
				'<tr><th>Uhrzeit</th><td><input type="time" name="oneradio_start" value="%1$s"> bis <input type="time" name="oneradio_end" value="%2$s"><p class="description">Über Mitternacht ist möglich (z. B. 23:00 bis 01:00). Überschneiden sich zwei Sendungen, läuft die kürzere.</p></td></tr>',
				esc_attr( oneradio_hm( get_post_meta( $post->ID, '_oneradio_start', true ) ) ),
				esc_attr( oneradio_hm( get_post_meta( $post->ID, '_oneradio_end', true ) ) )
			);
			printf( '<tr><th>Moderation</th><td><input type="text" class="regular-text" name="oneradio_host" value="%s" placeholder="z. B. DJ Anna"></td></tr>', esc_attr( get_post_meta( $post->ID, '_oneradio_host', true ) ) );
			echo '<tr><th>Programm</th><td><select name="oneradio_playlist"><option value="0">Standard-Playlist</option>';
			foreach ( oneradio_playlists() as $id => $title ) {
				printf( '<option value="%1$d" %2$s>%3$s</option>', (int) $id, selected( $pl, $id, false ), esc_html( $title ) );
			}
			echo '</select></td></tr></table>';
		}

		add_action(
			'save_post_oneradio_show',
			function ( $post_id ) {
				if ( ! isset( $_POST['oneradio_show_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['oneradio_show_nonce'] ) ), 'oneradio_show' ) ) {
					return;
				}
				if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'edit_post', $post_id ) ) {
					return;
				}
				$days = isset( $_POST['oneradio_days'] ) ? array_map( 'intval', (array) wp_unslash( $_POST['oneradio_days'] ) ) : array();
				$days = array_values( array_unique( array_filter( $days, function ( $d ) {
					return $d >= 1 && $d <= 7;
				} ) ) );
				sort( $days );
				update_post_meta( $post_id, '_oneradio_days', $days );
				update_post_meta( $post_id, '_oneradio_start', oneradio_hm( isset( $_POST['oneradio_start'] ) ? sanitize_text_field( wp_unslash( $_POST['oneradio_start'] ) ) : '' ) );
				update_post_meta( $post_id, '_oneradio_end', oneradio_hm( isset( $_POST['oneradio_end'] ) ? sanitize_text_field( wp_unslash( $_POST['oneradio_end'] ) ) : '' ) );
				update_post_meta( $post_id, '_oneradio_host', isset( $_POST['oneradio_host'] ) ? sanitize_text_field( wp_unslash( $_POST['oneradio_host'] ) ) : '' );
				update_post_meta( $post_id, '_oneradio_playlist', isset( $_POST['oneradio_playlist'] ) ? (int) $_POST['oneradio_playlist'] : 0 );
				if ( function_exists( 'oneradio_bump' ) ) {
					oneradio_bump();
				}
			}
		);

		add_filter(
			'manage_oneradio_playlist_posts_columns',
			function ( $cols ) {
				return array(
					'cb'     => $cols['cb'] ?? '',
					'title'  => 'Playlist',
					'tracks' => 'Titel',
					'len'    => 'Länge',
					'date'   => 'Datum',
				);
			}
		);
		add_action(
			'manage_oneradio_playlist_posts_custom_column',
			function ( $col, $id ) {
				$ids = oneradio_playlist_track_ids( $id );
				if ( 'tracks' === $col ) {
					echo (int) count( $ids );
				} elseif ( 'len' === $col ) {
					echo esc_html( oneradio_fmt_len( array_sum( array_map( 'oneradio_duration', $ids ) ) ) );
				}
			},
			10,
			2
		);

		add_filter(
			'manage_oneradio_show_posts_columns',
			function ( $cols ) {
				return array(
					'cb'    => $cols['cb'] ?? '',
					'title' => 'Sendung',
					'when'  => 'Sendezeit',
					'host'  => 'Moderation',
					'date'  => 'Datum',
				);
			}
		);
		add_action(
			'manage_oneradio_show_posts_custom_column',
			function ( $col, $id ) {
				if ( 'when' === $col ) {
					$names = array( 1 => 'Mo', 2 => 'Di', 3 => 'Mi', 4 => 'Do', 5 => 'Fr', 6 => 'Sa', 7 => 'So' );
					$days  = array_map( 'intval', (array) get_post_meta( $id, '_oneradio_days', true ) );
					sort( $days );
					$d = array();
					foreach ( $days as $n ) {
						if ( isset( $names[ $n ] ) ) {
							$d[] = $names[ $n ];
						}
					}
					echo esc_html( implode( ', ', $d ) . ' ' . oneradio_hm( get_post_meta( $id, '_oneradio_start', true ) ) . '–' . oneradio_hm( get_post_meta( $id, '_oneradio_end', true ) ) );
				} elseif ( 'host' === $col ) {
					echo esc_html( (string) get_post_meta( $id, '_oneradio_host', true ) );
				}
			},
			10,
			2
		);
	},
	30
);
