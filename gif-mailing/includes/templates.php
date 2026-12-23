<?php

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Modelli fissi e ultimi articoli del sito principale. */
class GIFM_Templates {

	const TEMPLATES = array(
		'newsletter' => 'Newsletter con ultimi articoli',
		'semplice'   => 'Solo testo',
		''           => 'HTML personalizzato',
	);

	const STYLES = array( 'immagini', 'miniature', 'griglia', 'lista' );

	const SHORTCODE = '#(?:<p>\s*)?\[ultimi_articoli(\s[^\]]*)?\](?:\s*</p>)?#i';

	const BOOKS = '#(?:<p>\s*)?\[libri(\s[^\]]*)?\](?:\s*</p>)?#i';

	const HELP = 'Articoli: [ultimi_articoli numero="3"]. Libri: [libri id="12,34"] oppure [libri numero="4"] (a caso tra i tuoi). Per entrambi: stile="immagini|miniature|griglia|lista", riassunto="si|no", categoria="slug". Solo libri: prezzo="no", esterni="si".';

	/** @return array<int,array{title:string,url:string,excerpt:string,image:string,thumb:string,date:string}> */
	public static function latest_posts( int $count, string $category = '' ): array {
		$count    = max( 1, min( 10, $count ) );
		$category = sanitize_title( $category );
		$suffix   = $count . ( '' === $category ? '' : '_' . md5( $category ) );
		$cached   = get_transient( "gifm_posts2_$suffix" );
		if ( is_array( $cached ) ) {
			return $cached;
		}
		$api   = GIFM_Config::site_url() . '/wp-json/wp/v2';
		$fetch = static function ( string $path ) use ( $api ) {
			$response = wp_remote_get( $api . $path, array( 'timeout' => 10 ) );
			return 200 === (int) wp_remote_retrieve_response_code( $response ) ? json_decode( wp_remote_retrieve_body( $response ), true ) : null;
		};
		$query = "/posts?per_page=$count&_embed=1";
		if ( '' !== $category ) {
			$terms = $fetch( '/categories?slug=' . rawurlencode( $category ) );
			// Categoria inesistente: nessun articolo, non «tutti gli articoli».
			$query = empty( $terms[0]['id'] ) ? '' : $query . '&categories=' . (int) $terms[0]['id'];
		}
		$items = '' === $query ? null : $fetch( $query );
		$plain = static fn( $v ) => trim( html_entity_decode( wp_strip_all_tags( (string) $v ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$posts = array();
		foreach ( is_array( $items ) ? $items : array() as $item ) {
			if ( empty( $item['link'] ) || empty( $item['title']['rendered'] ) ) {
				continue;
			}
			$media   = $item['_embedded']['wp:featuredmedia'][0] ?? array();
			$sizes   = $media['media_details']['sizes'] ?? array();
			$full    = $media['source_url'] ?? '';
			$posts[] = array(
				'title'   => $plain( $item['title']['rendered'] ),
				'url'     => esc_url_raw( $item['link'] ),
				'excerpt' => wp_trim_words( $plain( $item['excerpt']['rendered'] ?? '' ), 35 ),
				'image'   => esc_url_raw( $sizes['medium_large']['source_url'] ?? $full ),
				'thumb'   => esc_url_raw( $sizes['thumbnail']['source_url'] ?? $sizes['medium']['source_url'] ?? $full ),
				'date'    => (string) ( $item['date_gmt'] ?? '' ),
			);
		}
		if ( $posts ) {
			set_transient( "gifm_posts2_$suffix", $posts, HOUR_IN_SECONDS );
			update_option( "gifm_posts_last_$suffix", $posts, false );
			return $posts;
		}
		// Il sito principale non risponde: si usa l'ultima lettura riuscita.
		return (array) get_option( "gifm_posts_last_$suffix", array() );
	}

	/** Elenco di articoli in HTML adatto alle email. */
	public static function posts_html( array $posts, string $style = 'immagini', bool $excerpt = true ): string {
		if ( 'lista' === $style ) {
			$items = '';
			foreach ( $posts as $post ) {
				$items .= '<li style="margin:0 0 10px"><a href="' . esc_url( $post['url'] ) . '">' . esc_html( $post['title'] ) . '</a>'
					. ( empty( $post['price'] ) ? '' : ' · ' . esc_html( $post['price'] ) )
					. ( $excerpt ? '<br>' . esc_html( $post['excerpt'] ) : '' ) . '</li>';
			}
			return '<ul style="padding-left:20px">' . $items . '</ul>';
		}
		if ( 'griglia' === $style ) {
			return self::grid_html( $posts, $excerpt );
		}
		$html = '';
		foreach ( $posts as $post ) {
			$link  = '<a href="' . esc_url( $post['url'] ) . '" style="color:#111;text-decoration:none">';
			$text  = '<h2 style="font-size:' . ( 'miniature' === $style ? '17' : '20' ) . 'px;margin:0 0 6px">' . $link . esc_html( $post['title'] ) . '</a></h2>'
				. ( $excerpt ? '<p style="margin:0 0 8px">' . esc_html( $post['excerpt'] ) . '</p>' : '' )
				. self::price_html( $post );
			$cover = ! empty( $post['cover'] );
			$more  = '<p style="margin:0"><a href="' . esc_url( $post['url'] ) . '">' . ( $cover ? 'Scopri il libro' : 'Leggi l\'articolo' ) . '</a></p>';
			$html .= '<div style="margin:24px 0;border-top:1px solid #ddd;padding-top:18px">';
			if ( 'miniature' === $style ) {
				$image = $post['thumb'] ?? $post['image'];
				$html .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr>'
					. ( $image ? '<td width="120" valign="top" style="padding-right:16px">' . $link . '<img src="' . esc_url( $image ) . '" alt="" width="120" style="display:block;border:0;height:auto"></a></td>' : '' )
					. '<td valign="top">' . $text . $more . '</td></tr></table>';
			} else {
				if ( $post['image'] ) {
					$html .= $link . '<img src="' . esc_url( $post['image'] ) . '" alt="" width="' . ( $cover ? '240' : '536' ) . '" style="max-width:100%;height:auto;border:0;margin-bottom:12px"></a>';
				}
				$html .= $text . $more;
			}
			$html .= '</div>';
		}
		return $html;
	}

	/**
	 * Due colonne che su telefono diventano una, senza media query (Gmail le ignora spesso).
	 * I commenti «mso» servono a Outlook, che non capisce inline-block.
	 */
	private static function grid_html( array $posts, bool $excerpt ): string {
		$html = '';
		foreach ( array_chunk( $posts, 2 ) as $row ) {
			$html .= '<div style="text-align:center;font-size:0"><!--[if mso]><table role="presentation" width="536" cellpadding="0" cellspacing="0"><tr><![endif]-->';
			foreach ( $row as $post ) {
				$url   = esc_url( $post['url'] );
				$cover = ! empty( $post['cover'] );
				// Le copertine non si ritagliano.
				$image = $cover ? $post['image'] : self::card_image( $post['image'] );
				$html .= '<!--[if mso]><td width="268" valign="top"><![endif]--><div style="display:inline-block;width:100%;max-width:268px;vertical-align:top;text-align:left;font-size:15px;line-height:1.5"><div style="padding:0 8px 28px">'
					. ( $image ? '<a href="' . $url . '"><img src="' . esc_url( $image ) . '" alt="" width="' . ( $cover ? '170' : '252' ) . '" style="display:block;' . ( $cover ? 'width:170px;margin:0 auto;' : 'width:100%;border-radius:4px;' ) . 'height:auto;border:0"></a>' : '' )
					. '<h2 style="font-size:18px;line-height:1.3;margin:12px 0 6px"><a href="' . $url . '" style="color:#111;text-decoration:none">' . esc_html( $post['title'] ) . '</a></h2>'
					. ( $excerpt ? '<p style="margin:0 0 10px;font-size:14px;color:#555">' . esc_html( wp_trim_words( $post['excerpt'], 18 ) ) . '</p>' : '' )
					. self::price_html( $post )
					. '<p style="margin:0;font-size:12px;letter-spacing:1px;text-transform:uppercase"><a href="' . $url . '" style="color:#111;text-decoration:none;border-bottom:2px solid #111;padding-bottom:2px">' . ( $cover ? 'Scopri' : 'Leggi' ) . ' &rarr;</a></p>'
					. '</div></div><!--[if mso]></td><![endif]-->';
			}
			$html .= '<!--[if mso]></tr></table><![endif]--></div>';
		}
		return '<div style="margin:24px 0">' . $html . '</div>';
	}

	/**
	 * Ritaglio 3:2 salvato in JPEG nel negozio, così le schede sono allineate
	 * (nelle email non si può ritagliare con il CSS). Se qualcosa va storto resta l'originale.
	 */
	public static function card_image( string $url ): string {
		$site = GIFM_Config::site_url();
		// Si scaricano solo immagini del sito principale.
		$host = static fn( $u ) => preg_replace( '/^www\./', '', strtolower( (string) wp_parse_url( $u, PHP_URL_HOST ) ) );
		if ( '' === $url || $host( $url ) !== $host( $site ) ) {
			return $url;
		}
		$upload = wp_upload_dir();
		$name   = 'gif-mailing/' . md5( $url ) . '.jpg';
		$file   = $upload['basedir'] . '/' . $name;
		if ( is_file( $file ) ) {
			return $upload['baseurl'] . '/' . $name;
		}
		require_once ABSPATH . 'wp-admin/includes/file.php';
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'             => 10,
				'limit_response_size' => 8 * MB_IN_BYTES,
			)
		);
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) || ! wp_mkdir_p( dirname( $file ) ) ) {
			return $url;
		}
		$temp = wp_tempnam( 'gifm' );
		file_put_contents( $temp, wp_remote_retrieve_body( $response ) );
		$editor = wp_get_image_editor( $temp );
		$result = $url;
		if ( ! is_wp_error( $editor ) ) {
			$size   = $editor->get_size();
			$width  = (int) min( $size['width'], round( $size['height'] * 1.5 ) );
			$height = (int) round( $width / 1.5 );
			$out    = min( 504, $width );
			// Ritaglio spostato verso l'alto: nei ritratti si salva la testa.
			$cropped = $editor->crop( (int) ( ( $size['width'] - $width ) / 2 ), (int) ( ( $size['height'] - $height ) / 4 ), $width, $height, $out, (int) round( $out / 1.5 ) );
			if ( true === $cropped && ! is_wp_error( $editor->save( $file, 'image/jpeg' ) ) && is_file( $file ) ) {
				$result = $upload['baseurl'] . '/' . $name;
			}
		}
		wp_delete_file( $temp );
		return $result;
	}

	private static function price_html( array $post ): string {
		return empty( $post['price'] ) ? '' : '<p style="margin:0 0 10px;font-weight:bold">' . esc_html( $post['price'] ) . '</p>';
	}

	/** L'editor visuale può mettere spazi non separabili dentro gli shortcode, anche subito dopo il nome. */
	public static function clean( string $html ): string {
		return preg_replace_callback(
			'#\[(?:libri|ultimi_articoli)[^\]]*\]#i',
			static fn( $m ) => str_replace( array( '&nbsp;', "\xC2\xA0" ), ' ', $m[0] ),
			$html
		);
	}

	private static function atts( string $raw ): array {
		// L'editor visuale può inserire virgolette tipografiche e spazi non separabili.
		return (array) shortcode_parse_atts( str_replace( array( '“', '”', '″', '&quot;', '&nbsp;', "\xC2\xA0" ), array( '"', '"', '"', '"', ' ', ' ' ), $raw ) );
	}

	/**
	 * Libri del negozio: quelli indicati con id (in quell'ordine), altrimenti a caso.
	 * A caso si escludono i prodotti esterni (affiliazione), salvo esterni="si".
	 *
	 * @return WC_Product[]
	 */
	private static function pick_books( array $atts ): array {
		if ( ! function_exists( 'wc_get_products' ) ) {
			throw new RuntimeException( 'WooCommerce non è attivo.' );
		}
		$ids = array_filter( array_map( 'absint', explode( ',', (string) ( $atts['id'] ?? '' ) ) ) );
		if ( $ids ) {
			return array_map(
				static function ( $id ) {
					$product = wc_get_product( $id );
					if ( ! $product || 'publish' !== $product->get_status() ) {
						throw new RuntimeException( "Libro $id inesistente o non pubblicato." );
					}
					return $product;
				},
				$ids
			);
		}
		$category = sanitize_title( (string) ( $atts['categoria'] ?? GIFM_Config::get( 'GIFM_BOOK_CATEGORY', 'libri-di-fotografia' ) ) );
		$all      = wc_get_products(
			array(
				'status'   => 'publish',
				'category' => array( $category ),
				'limit'    => -1,
			)
		);
		$external = 'si' === strtolower( (string) ( $atts['esterni'] ?? 'no' ) );
		$all      = array_values(
			array_filter(
				$all,
				static fn( $p ) => $p->is_visible() && ( $external || ! $p->is_type( 'external' ) )
			)
		);
		if ( ! $all ) {
			throw new RuntimeException( "Nessun libro nella categoria «{$category}»." );
		}
		shuffle( $all );
		return array_slice( $all, 0, max( 1, min( 10, (int) ( $atts['numero'] ?? 4 ) ) ) );
	}

	private static function book_item( $product, bool $price ): array {
		$image = (int) $product->get_image_id();
		$text  = $product->get_short_description() ?: $product->get_description();
		$item  = array(
			'title'   => $product->get_name(),
			'url'     => (string) $product->get_permalink(),
			'excerpt' => wp_trim_words( wp_strip_all_tags( strip_shortcodes( $text ) ), 25 ),
			'image'   => $image ? (string) wp_get_attachment_image_url( $image, 'medium_large' ) : '',
			'thumb'   => $image ? (string) wp_get_attachment_image_url( $image, 'medium' ) : '',
			'cover'   => true,
			'price'   => '',
		);
		// Il prezzo dei prodotti esterni (Amazon) non va scritto nelle email.
		if ( $price && ! $product->is_type( 'external' ) && '' !== (string) $product->get_price() ) {
			$item['price'] = html_entity_decode( wp_strip_all_tags( wc_price( wc_get_price_to_display( $product ) ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		}
		return $item;
	}

	/** Scrive gli id scelti a caso nel testo: anteprima e invio mostrano gli stessi libri. */
	public static function freeze_books( string $body ): string {
		$body = self::clean( $body );
		return preg_replace_callback(
			'#\[libri(\s[^\]]*)?\]#i',
			static function ( $m ) {
				$raw  = $m[1] ?? '';
				$atts = self::atts( $raw );
				if ( ! empty( $atts['id'] ) ) {
					return $m[0];
				}
				$ids = array_map( static fn( $p ) => $p->get_id(), self::pick_books( $atts ) );
				return '[libri id="' . implode( ',', $ids ) . '"' . $raw . ']';
			},
			$body
		);
	}

	/** Sostituisce gli shortcode. Senza articoli si ferma: meglio non inviare che inviare un buco. */
	public static function expand( string $html ): string {
		$html = self::clean( $html );
		$html = preg_replace_callback(
			self::BOOKS,
			static function ( $m ) {
				$atts    = self::atts( $m[1] ?? '' );
				$style   = strtolower( (string) ( $atts['stile'] ?? 'griglia' ) );
				$style   = in_array( $style, self::STYLES, true ) ? $style : 'griglia';
				$price   = 'no' !== strtolower( (string) ( $atts['prezzo'] ?? 'si' ) );
				$books   = array_map( static fn( $p ) => self::book_item( $p, $price ), self::pick_books( $atts ) );
				$excerpt = strtolower( (string) ( $atts['riassunto'] ?? ( 'lista' === $style ? 'no' : 'si' ) ) );
				return self::posts_html( $books, $style, 'no' !== $excerpt );
			},
			$html
		);
		return preg_replace_callback(
			self::SHORTCODE,
			static function ( $m ) {
				$atts  = self::atts( $m[1] ?? '' );
				$style = strtolower( (string) ( $atts['stile'] ?? 'immagini' ) );
				$style = in_array( $style, self::STYLES, true ) ? $style : 'immagini';
				$posts = self::latest_posts( (int) ( $atts['numero'] ?? 3 ), (string) ( $atts['categoria'] ?? '' ) );
				if ( ! $posts ) {
					throw new RuntimeException( 'Articoli non disponibili (sito principale irraggiungibile o categoria errata).' );
				}
				$excerpt = strtolower( (string) ( $atts['riassunto'] ?? ( 'lista' === $style ? 'no' : 'si' ) ) );
				return self::posts_html( $posts, $style, 'no' !== $excerpt );
			},
			$html
		);
	}

	/** Grafica attorno al testo: quella salvata nella scheda «Modelli», altrimenti l'originale. */
	public static function shell( string $template ): string {
		$saved = (string) get_option( "gifm_shell_$template", '' );
		return '' !== $saved ? $saved : self::default_shell();
	}

	public static function default_shell(): string {
		return implode(
			"\n",
			array(
				'<!DOCTYPE html>',
				'<html lang="it">',
				'<head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>',
				'<body style="margin:0;background:#f4f4f2">',
				'<div style="max-width:600px;margin:0 auto;background:#fff;padding:32px;font-family:Georgia,serif;font-size:16px;line-height:1.6;color:#222">',
				'<p style="text-align:center;font-size:22px;margin:0 0 24px;border-bottom:2px solid #111;padding-bottom:16px">' . esc_html( GIFM_Config::brand() ) . '</p>',
				'{{contenuto}}',
				'<p style="font-size:12px;color:#777;border-top:1px solid #ddd;margin-top:32px;padding-top:12px">Ricevi questa email perché sei iscritto a ' . esc_html( GIFM_Config::domain() ) . '. <a href="{{unsubscribe_url}}">Disiscriviti</a></p>',
				'</div>',
				'</body>',
				'</html>',
			)
		);
	}

	/** Le classi di allineamento di WordPress nelle email non hanno effetto: si traducono in stile. */
	private static function style_images( string $html ): string {
		return preg_replace_callback(
			'#<img\b(?![^>]*\sstyle=)[^>]*>#i',
			static function ( $m ) {
				$style = 'max-width:100%;height:auto';
				foreach ( array(
					'aligncenter' => ';display:block;margin:0 auto',
					'alignleft'   => ';float:left;margin:0 16px 8px 0',
					'alignright'  => ';float:right;margin:0 0 8px 16px',
				) as $class => $css ) {
					if ( false !== strpos( $m[0], $class ) ) {
						$style .= $css;
					}
				}
				return '<img style="' . $style . '"' . substr( $m[0], 4 );
			},
			$html
		);
	}

	public static function render( string $template, string $body, array $posts = array() ): string {
		$body = self::clean( $body );
		if ( '' === $template ) {
			return self::expand( $body );
		}
		// Con lo shortcode decide lui dove e come: niente elenco automatico in coda.
		if ( preg_match( self::SHORTCODE, $body ) ) {
			$posts = array();
		}
		$content = self::style_images( wpautop( $body ) );
		if ( $posts ) {
			$content .= self::posts_html( $posts );
		}
		return self::expand( str_replace( '{{contenuto}}', $content, self::shell( $template ) ) );
	}
}
