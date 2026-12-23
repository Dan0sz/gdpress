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
	 * Prefix of the transient that marks a one-time token of an admin-initiated scan as valid, and the
	 * query arg that carries the token on the loopback request.
	 *
	 * @see OutputProcessor::get_scan_token_transient()
	 */
	const SCAN_TOKEN_TRANSIENT = 'gdpress_scan_token';
	const SCAN_TOKEN_ARG       = 'gdpress_scan_token';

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
		// Only look at markup the browser parses as tags: not comments, nor the contents of a script, style, etc.
		$html = $this->strip_raw_text( $html );

		// Match <link> opening tags that declare rel="stylesheet". A <link> has no element body,
		// so the href is always an attribute of the tag itself.
		preg_match_all( '/<link\b[^>]*?\bstylesheet\b[^>]*>/i', $html, $stylesheets );

		$stylesheets = $this->parse_stylesheets( $stylesheets[0] ?? [] );

		// Match <script> opening tags that carry a src attribute. Inline scripts (e.g. JSON-LD) have
		// no src in their opening tag, so their body is never mistaken for an external script URL.
		preg_match_all( '/<script\b[^>]*?\bsrc\s*=\s*[\'"][^\'"]+[\'"][^>]*>/i', $html, $scripts );

		$scripts = $this->parse_scripts( $scripts[0] ?? [] );
		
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
	 * Remove HTML comments and the contents of raw text elements (script, style, textarea, title, template),
	 * keeping their opening tags. Text in there, e.g. reflected request data in an inline JSON-LD script, is
	 * never parsed as markup by a browser, so it mustn't be detected as an external resource either.
	 *
	 * The opening tags are kept verbatim, so the attribute values found in the result can still be replaced
	 * in the original HTML. If a comment or element isn't closed, everything after it is dropped.
	 *
	 * @param string $html
	 *
	 * @return string
	 */
	private function strip_raw_text( $html ) {
		$result = '';
		$offset = 0;

		while ( preg_match( '/<!--|<(script|style|textarea|title|template)\b[^>]*>/i', $html, $match, PREG_OFFSET_CAPTURE, $offset ) ) {
			$start = $match[0][1];

			if ( $match[0][0] === '<!--' ) {
				$result .= substr( $html, $offset, $start - $offset );
				$end     = strpos( $html, '-->', $start + 4 );

				if ( $end === false ) {
					return $result;
				}

				$offset = $end + 3;

				continue;
			}

			$tag_end = $start + strlen( $match[0][0] );
			$result .= substr( $html, $offset, $tag_end - $offset );
			$close   = stripos( $html, '</' . $match[1][0], $tag_end );

			if ( $close === false ) {
				return $result;
			}

			$offset = $close;
		}

		return $result . substr( $html, $offset );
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
			preg_match( '/href=[\'"](?P<href>.*?)[\'"]/', $stylesheet, $href );
			
			$href = $href['href'] ?? '';
			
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
			preg_match( '/src=[\'"](?P<src>.*?)[\'"]/', $script, $src );
			
			$src = $src['src'] ?? '';
			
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
	 * The transient that marks $token as a valid scan token. Each scan gets its own, so scans started at
	 * the same time don't invalidate each other. The token itself isn't stored, only a hash of it.
	 *
	 * @param string $token
	 *
	 * @return string
	 */
	public static function get_scan_token_transient( $token ) {
		return self::SCAN_TOKEN_TRANSIENT . '_' . hash( 'sha256', (string) $token );
	}

	/**
	 * Validate the one-time scan token set by Admin\Ajax::fetch(). The token is consumed on the first
	 * valid check, so a leaked URL can't keep triggering downloads.
	 *
	 * @return bool
	 */
	private function has_valid_scan_token() {
		$provided = isset( $_GET[ self::SCAN_TOKEN_ARG ] ) ? sanitize_text_field( wp_unslash( $_GET[ self::SCAN_TOKEN_ARG ] ) ) : '';

		if ( $provided === '' ) {
			return false;
		}

		$transient = self::get_scan_token_transient( $provided );

		if ( ! get_transient( $transient ) ) {
			return false;
		}

		delete_transient( $transient );

		return true;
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
