<?php
/**
 * @package   GDPRess
 * @author    Daan van den Bergh
 *            https://daan.dev
 *
 * This class uses template_redirect's output to rewrite URLs in the page source.
 */

namespace GDPRess;

use GDPRess\Admin\Settings;

class OutputProcessor {

	/**
	 * Prefix of the option that marks a one-time token of an admin-initiated scan as valid, and the query
	 * arg that carries the token on the loopback request.
	 *
	 * @see OutputProcessor::get_scan_token_option()
	 */
	const SCAN_TOKEN_OPTION = 'gdpress_scan_token';
	const SCAN_TOKEN_ARG    = 'gdpress_scan_token';
	
	/**
	 * HTML elements whose contents the browser reads as text, not markup.
	 */
	const RAW_TEXT_ELEMENTS = [ 'script', 'style', 'textarea', 'title', 'xmp', 'iframe', 'noembed', 'noframes' ];

	/**
	 * @var bool|null Whether this request may download new files. Resolved once, lazily.
	 */
	private $downloads_allowed = null;

	/**
	 * @var array $page_builders Array of keys set by page builders when they're displaying their previews.
	 */
	private $page_builders = [
		'bt-beaverbuildertheme',
		'ct_builder',
		'elementor-preview',
		'et_fb',
		'fb-edit',
		'fl_builder',
		'siteorigin_panels_live_editor',
		'tve',
		'vc_action',
	];
	
	/**
	 * Set fields.
	 *
	 * @return void
	 */
	public function __construct() {
		$this->init();
	}
	
	/**
	 * Filters & Actions
	 *
	 * @return void
	 */
	private function init() {
		/**
		 * Halt execution if:
		 * * Test Mode is enabled and,
		 * * Current user is not an admin and,
		 * * gdpress parameter is not set.
		 */
		if ( GDPRESS_TEST_MODE === 'on' && ! current_user_can( 'manage_options' ) && ! isset( $_GET['gdpress'] ) ) {
			return;
		}
		
		/**
		 * Make sure GDPRess runs first; this allows:
		 * - Plugins like Autoptimize to capture the locally hosted stylesheets for compression.
		 * - OMGF Pro to optimize previously externally hosted stylesheets, containing Google Fonts.
		 * - Etc.
		 */
		add_action( 'template_redirect', [ $this, 'maybe_buffer_output' ], 1 );
		
		add_filter( 'gdpress_buffer_output', [ $this, 'process_output' ] );
	}
	
	/**
	 * Start the output buffer.
	 *
	 * @action template_redirect
	 *
	 * @return void|bool
	 */
	public function maybe_buffer_output() {
		/**
		 * Make sure Page Builder previews don't get optimized content.
		 */
		foreach ( $this->page_builders as $page_builder ) {
			if ( array_key_exists( $page_builder, $_GET ) ) {
				return false;
			}
		}
		
		/**
		 * Honor PageSpeed=off parameter as used by mod_pagespeed, in use by some pagebuilders,
		 *
		 * @see https://www.modpagespeed.com/doc/experiment#ModPagespeed
		 */
		if ( array_key_exists( 'PageSpeed', $_GET ) && 'off' === $_GET['PageSpeed'] ) {
			return false;
		}
		
		/**
		 * WP Customizer previews shouldn't get optimized content.
		 */
		if ( function_exists( 'is_customize_preview' ) && is_customize_preview() ) {
			return false;
		}
		
		/**
		 * Let's GO!
		 */
		ob_start( [ $this, 'return_buffer' ] );
	}
	
	/**
	 * Rewrite all external URLs in $html.
	 *
	 * @filter gdpress_buffer_output
	 *
	 * @param string $html
	 *
	 * @return string
	 *
	 * @throws \SodiumException
	 */
	public function process_output( $html ) {
		$external_reqs = $this->get_external_requests( $html );
		
		$this->update_managed_requests( $external_reqs );
		
		return $this->process_requests( $external_reqs, $html );
	}
	
	/**
	 * Extract external requests from $html.
	 *
	 * @param string $html
	 *
	 * @return array
	 */
	private function get_external_requests( $html ) {
		$stylesheets = [];
		$scripts     = [];
		
		foreach ( $this->get_tags( $html ) as [ $name, $tag ] ) {
			if ( $name === 'link' && $this->is_stylesheet( $tag ) ) {
				$stylesheets[] = $tag;
			} elseif ( $name === 'script' ) {
				$scripts[] = $tag;
			}
		}
		
		$stylesheets = $this->parse_stylesheets( $stylesheets );
		$scripts     = $this->parse_scripts( $scripts );
		
		$external_reqs = [];
		
		if ( ! empty( $stylesheets ) ) {
			$external_reqs['css'] = $stylesheets;
		}
		
		if ( ! empty( $scripts ) ) {
			$external_reqs['js'] = $scripts;
		}
		
		return $external_reqs;
	}
	
	/**
	 * Get the opening tags a browser parses as elements, in document order, as [ lowercase name, tag ].
	 *
	 * Comments and the contents of raw text elements (e.g. an inline script) are skipped, and quoted attribute values
	 * are read as part of their tag, so text in there is never mistaken for markup. Inside <svg> and <math> only a
	 * script or style that isn't self-closing is raw text, like in the browser. The tags are returned verbatim, so
	 * attribute values found in them can still be replaced in the original HTML.
	 *
	 * @since v1.3.4
	 *
	 * @param string $html
	 *
	 * @return array[]
	 */
	private function get_tags( $html ) {
		$tags    = [];
		$offset  = 0;
		$foreign = 0; // Depth of <svg> and <math>, whose children aren't HTML elements.
		
		while ( preg_match( '/<!--|<(\/?)([a-zA-Z][^\s\/>]*)((?:[^>"\']|"[^"]*"|\'[^\']*\')*)>/', $html, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			$offset = $match[0][1] + strlen( $match[0][0] );
			
			if ( $match[0][0] === '<!--' ) {
				$end = strpos( $html, '-->', $offset );
				
				if ( $end === false ) {
					break;
				}
				
				$offset = $end + 3;
				
				continue;
			}
			
			$name          = strtolower( $match[2][0] );
			$is_closing    = $match[1][0] === '/';
			$is_self_close = str_ends_with( rtrim( $match[3][0] ), '/' );
			
			if ( $name === 'svg' || $name === 'math' ) {
				if ( $is_closing ) {
					$foreign = max( 0, $foreign - 1 );
				} elseif ( ! $is_self_close ) {
					$foreign ++;
				}
			}
			
			if ( $is_closing ) {
				continue;
			}
			
			$tags[] = [ $name, $match[0][0] ];
			
			// In HTML, a self-closing slash is ignored, so e.g. <title/> still starts raw text.
			$is_raw_text = $foreign ? ! $is_self_close && in_array( $name, [ 'script', 'style' ], true ) : in_array( $name, self::RAW_TEXT_ELEMENTS, true );
			
			if ( ! $is_raw_text ) {
				continue;
			}
			
			// An unclosed raw text element runs to the end of the document, in the browser too.
			if ( ! preg_match( '/<\/' . preg_quote( $name, '/' ) . '[\s\/>]/i', $html, $close, PREG_OFFSET_CAPTURE, $offset ) ) {
				break;
			}
			
			$offset = $close[0][1];
		}
		
		return $tags;
	}
	
	/**
	 * Whether a <link> tag loads a stylesheet: rel="stylesheet", or a stylesheet that's loaded asynchronously with
	 * rel="preload" as="style" (e.g. onload="this.rel='stylesheet'").
	 *
	 * @param string $tag
	 *
	 * @return bool
	 */
	private function is_stylesheet( $tag ) {
		$rel = preg_split( '/\s+/', strtolower( (string) $this->get_attribute( $tag, 'rel' ) ) );
		
		if ( in_array( 'stylesheet', $rel, true ) ) {
			return true;
		}
		
		return in_array( 'preload', $rel, true ) && strtolower( (string) $this->get_attribute( $tag, 'as' ) ) === 'style';
	}
	
	/**
	 * Get the attributes of $tag as [ lowercase name, raw value ] pairs, in order. They're read as name="value" pairs,
	 * so a value that merely contains e.g. src= isn't mistaken for an attribute. Like in the browser, an unquoted value
	 * ends at whitespace or >, so e.g. a query string in it is kept, and so is a slash at its end: only after a quoted
	 * value or whitespace is it a self-closing slash, which the attribute pattern skips.
	 *
	 * @param string $tag
	 *
	 * @return array[]
	 */
	private function get_attributes( $tag ) {
		$attributes = preg_replace( '/^<[^\s\/>]+|>$/', '', $tag );
		
		preg_match_all( '/([^\s"\'>\/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?/', $attributes, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL );
		
		return array_map( fn( $match ) => [ strtolower( $match[1] ), $match[2] ?? $match[3] ?? $match[4] ?? '' ], $matches );
	}
	
	/**
	 * Get the raw value of attribute $name in $tag, or null if it isn't set. Like in the browser, the first one wins.
	 *
	 * @param string $tag
	 * @param string $name
	 *
	 * @return string|null
	 */
	private function get_attribute( $tag, $name ) {
		foreach ( $this->get_attributes( $tag ) as [ $attribute, $value ] ) {
			if ( $attribute === $name ) {
				return $value;
			}
		}
		
		return null;
	}
	
	/**
	 * Get the URL in attribute $name (src or href) of $tag. Falls back to an attribute ending in "-$name" (e.g. data-src
	 * or data-rocket-src), as used by plugins that delay loading scripts, so their local copy is used too.
	 *
	 * @param string $tag
	 * @param string $name
	 *
	 * @return string
	 */
	private function get_url_attribute( $tag, $name ) {
		$attributes = $this->get_attributes( $tag );
		
		foreach ( $attributes as [ $attribute, $value ] ) {
			if ( $attribute === $name ) {
				return $value;
			}
		}
		
		foreach ( $attributes as [ $attribute, $value ] ) {
			if ( str_ends_with( $attribute, "-$name" ) ) {
				return $value;
			}
		}
		
		return '';
	}
	
	/**
	 * Build a processable array from $stylesheets.
	 *
	 * @since v1.2.0
	 *
	 * @param array $stylesheets
	 *
	 * @return array { int => { 'name' => string, 'href' => string } }
	 */
	private function parse_stylesheets( $stylesheets ) {
		$external_css = [];
		$i            = 0;
		
		foreach ( $stylesheets as $stylesheet ) {
			$href = $this->get_url_attribute( $stylesheet, 'href' );
			
			// If the resource is already locally loaded, it's an inline style block, or it's a non-external URI scheme, move along.
			if ( ! $href || Helper::is_local_request( $href ) || preg_match( '/^(data:|blob:|javascript:|about:|#)/', $href ) ) {
				continue;
			}
			
			// If OMGF is active, let's ignore any stylesheets generated by the Google Fonts API or Bunny Fonts.
			if ( defined( 'OMGF_PLUGIN_FILE' ) && ( Helper::is_google_fonts_request( $href ) || Helper::is_bunny_fonts_request( $href ) ) ) {
				continue;
			}
			
			$external_css[ $i ]['href'] = $href;
			
			if ( str_contains( $href, '?' ) && ! Helper::is_google_fonts_request( $href ) ) {
				$parsed_url = wp_parse_url( $href );
				$href       = $parsed_url['path'];
			}
			
			$external_css[ $i ]['name'] = $this->generate_file_name( $href );
			$i ++;
		}
		
		return $external_css;
	}
	
	/**
	 * Return the basename, unless it's a Google Fonts URL.
	 *
	 * @param string $url
	 *
	 * @return string
	 */
	private function generate_file_name( $url ) {
		if ( ! Helper::is_google_fonts_request( $url ) ) {
			return basename( $url );
		}
		
		$parts = wp_parse_url( $url );
		
		if ( $parts['path'] === '/css2' ) {
			return $this->google_fonts_css2_filename( $parts['query'] );
		} else {
			return $this->google_fonts_filename( $parts['query'] );
		}
	}
	
	/**
	 * Generate a readable filename from a Google Fonts API v2 request.
	 *
	 * @param string $query
	 *
	 * @return string limited to 30 chars
	 */
	private function google_fonts_css2_filename( $query ) {
		preg_match_all( '/family=(?P<font_family>.*?)[&:]/', $query, $families );
		
		if ( ! isset( $families['font_family'] ) ) {
			return 'google-fonts-css';
		}
		
		$font_families = [];
		
		foreach ( $families['font_family'] as $font_family ) {
			$font_families[] = str_replace( [ '+', ' ' ], '-', $font_family );
		}
		
		$filename = strtolower( implode( '-', $font_families ) );
		
		return substr( $filename, 0, 30 );
	}
	
	/**
	 * Generate a readable filename from a Google Fonts API request.
	 *
	 * @param string $query
	 *
	 * @return string limited to 30 chars long.
	 */
	private function google_fonts_filename( $query ) {
		parse_str( $query, $parts );
		
		if ( ! isset( $parts['family'] ) ) {
			// Let's just do a default name, assuming this won't be in use at all.
			return 'google-fonts-css';
		}
		
		$families = explode( '|', $parts['family'] );
		$filename = '';
		$max      = count( $families );
		
		foreach ( $families as $i => $family ) {
			[ $family_name ] = explode( ':', $family );
			
			$filename .= strtolower( $family_name );
			
			if ( ++ $i < $max ) {
				$filename .= '-';
			}
		}
		
		return substr( $filename, 0, 30 );
	}
	
	/**
	 * Build processable array from scripts.
	 *
	 * @since v1.2.0
	 *
	 * @param array $scripts
	 *
	 * @return array { int => { 'name' => string, 'href' => string } }
	 */
	private function parse_scripts( $scripts ) {
		$external_js = [];
		$i           = 0;
		
		foreach ( $scripts as $script ) {
			$src = $this->get_url_attribute( $script, 'src' );
			
			// If the resource is already locally loaded, it's an inline style block, or it's a non-external URI scheme, move along.
			if ( ! $src || Helper::is_local_request( $src ) || preg_match( '/^(data:|blob:|javascript:|about:|#)/', $src ) ) {
				continue;
			}
			
			// If CAOS is active, let's ignore any files related to Google Analytics.
			if ( function_exists( 'caos_init' ) &&
			     ( str_contains( $src, 'google-analytics.com' ) || str_contains( $src, 'googletagmanager.com' ) )
			) {
				continue;
			}
			
			$external_js[ $i ]['href'] = $src;
			
			if ( str_contains( $src, '?' ) ) {
				$parsed_url = wp_parse_url( $src );
				$src        = $parsed_url['path'];
			}
			
			$external_js[ $i ]['name'] = basename( $src );
			$i ++;
		}
		
		return $external_js;
	}
	
	/**
	 * Update the managed requests option if new items are found.
	 *
	 * @param array $external_reqs
	 *
	 * @return void
	 */
	private function update_managed_requests( $external_reqs ) {
		$existing_requests = Helper::requests();
		$merged            = $existing_requests;
		$has_new_items     = false;
		
		foreach ( [ 'css', 'js' ] as $type ) {
			if ( empty( $external_reqs[ $type ] ) ) {
				continue;
			}
			
			$existing_ids = array_map( [ Helper::class, 'get_request_id' ], array_column( $existing_requests[ $type ] ?? [], 'href' ) );
			$new_items    = array_filter( $external_reqs[ $type ], fn( $item ) => ! in_array( Helper::get_request_id( $item['href'] ), $existing_ids, true ) );
			
			if ( ! $new_items ) {
				continue;
			}
			
			$has_new_items   = true;
			$merged[ $type ] = array_merge( $merged[ $type ] ?? [], Helper::unique_requests( $new_items ) );
		}
		
		if ( $has_new_items ) {
			update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, $merged );
		}
	}
	
	/**
	 * Processes the found external requests in $html. Download files and update DB when needed.
	 *
	 * @since v1.2.0
	 *
	 * @param array  $requests { 'css' => int { 'name' => string, 'href' => string }, 'js' => int { 'name' => string, 'href' => string } }
	 * @param string $html     Valid HTML
	 *
	 * @return string Valid HTML
	 *
	 * @throws \SodiumException
	 */
	private function process_requests( $requests, $html ) {
		$download = new Download();
		
		foreach ( $requests as $type => $type_requests ) {
			foreach ( $type_requests as $request ) {
				if ( Helper::is_excluded( $type, $request['href'] ) ) {
					continue;
				}
				
				if ( Helper::is_google_fonts_request( $request['href'] ) ) {
					$local_url = Helper::get_local_url_google_font( $request['name'] );
					$local_dir = Helper::get_local_path_google_font( $request['name'] );
				} else {
					$local_url = Helper::get_local_url( $request['href'], $type );
					$local_dir = Helper::get_local_path( $request['href'], $type );
				}
				
				/**
				 * If it doesn't exist, download it. Only an administrator, or the admin-initiated
				 * scan carrying a one-time token, may trigger a download: an anonymous page view
				 * (even with `?gdpress`) only rewrites to copies that already exist locally.
				 */
				if ( ! is_file( $local_dir ) ) {
					if ( ! $this->downloads_allowed() ) {
						continue;
					}

					$local_url = $download->download_file( $request['name'], $type, $request['href'] );

					// Download failed, so leave the external URL in place.
					if ( ! $local_url ) {
						continue;
					}
				}
				
				$html = str_replace( $request['href'], esc_attr( $local_url ) . $this->get_query( $request['href'] ), $html );
			}
		}
		
		return $html;
	}
	
	/**
	 * Get the query string (including the question mark) as it's used in the HTML, because some scripts read the
	 * parameters from their own URL.
	 *
	 * @since v1.3.2
	 *
	 * @param string $url
	 *
	 * @return string
	 */
	private function get_query( $url ) {
		if ( Helper::is_google_fonts_request( $url ) ) {
			return '';
		}

		return strstr( $url, '?' ) ?: '';
	}

	/**
	 * Whether this request may download new local copies. True for a logged-in administrator, or for
	 * the loopback request of an admin-initiated scan, which carries a one-time token. Resolved once.
	 *
	 * @return bool
	 */
	private function downloads_allowed() {
		if ( $this->downloads_allowed === null ) {
			$this->downloads_allowed = current_user_can( 'manage_options' ) || $this->has_valid_scan_token();
		}

		return $this->downloads_allowed;
	}

	/**
	 * The option that marks $token as a valid scan token, with its expiry time as value. Each scan gets its own, so
	 * scans started at the same time don't invalidate each other. Only a hash of the token is stored.
	 *
	 * An option is used instead of a transient, because options are always stored in the database, also with a
	 * persistent object cache. That makes delete_option() an atomic check: only one request can delete the row.
	 *
	 * @param string $token
	 *
	 * @return string
	 */
	public static function get_scan_token_option( $token ) {
		return self::SCAN_TOKEN_OPTION . '_' . hash( 'sha256', (string) $token );
	}
	
	/**
	 * Validate the one-time scan token set by Admin\Ajax::fetch(). The token is consumed by the first request that
	 * checks it, also when requests arrive at the same time, so a leaked URL can't keep triggering downloads.
	 *
	 * @return bool
	 */
	private function has_valid_scan_token() {
		$provided = isset( $_GET[ self::SCAN_TOKEN_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::SCAN_TOKEN_ARG ] ) ) : '';
		
		if ( $provided === '' ) {
			return false;
		}
		
		$option  = self::get_scan_token_option( $provided );
		$expires = (int) get_option( $option, 0 );
		
		// delete_option() only returns true for the request that actually deleted the row.
		if ( ! $expires || ! delete_option( $option ) ) {
			return false;
		}
		
		return $expires >= time();
	}
	
	/**
	 * Wraps the buffer output into a filter after performing several checks.
	 *
	 * @since v4.3.1 Tested with:
	 *               - Autoptimize v2.9.5.1:
	 *                 - CSS/JS/Page Optimization: On
	 *               - Cache Enabler v1.8.7:
	 *                 - Default Settings
	 *               - W3 Total Cache v2.2.1:
	 *                 - Page Cache: Disk (basic)
	 *                 - Database/Object Cache: Off
	 *                 - JS/CSS minify/combine: On
	 *               - WP Fastest Cache v0.9.9:
	 *                 - JS/CSS minify/combine: On
	 *                 - Page Cache: On
	 *               - WP Rocket v3.8.8:
	 *                 - Page Cache: Enabled
	 *                 - JS/CSS minify/combine: Enabled
	 *               - WP Super Cache v1.7.7
	 *                 - Page Cache: Enabled
	 *
	 * @return string $html
	 */
	public function return_buffer( $html ) {
		if ( ! $this->should_process( $html ) ) {
			return $html;
		}
		
		return apply_filters( 'gdpress_buffer_output', $html );
	}
	
	/**
	 * Check if given markup can be processed.
	 *
	 * @param string $content Markup.
	 *
	 * @return bool
	 */
	public function should_process( $content ) {
		$process = true;
		
		if (
			// Has no HTML tag
			stripos( $content, '<html' ) === false
			// Is XSL stylesheet
			|| ( stripos( $content, '<xsl:stylesheet' ) !== false || stripos( $content, '<?xml-stylesheet' ) !== false )
			// Is not a HTML5 Document
			|| preg_match( '/^<!DOCTYPE.+html>/i', ltrim( $content ) ) === 0
		) {
			$process = false;
		}
		
		return $process;
	}
}
