<?php
/**
 * @package   GDPRess
 * @author    Daan van den Bergh
 *            https://daan.dev
 */

namespace GDPRess\Admin;

use GDPRess\Compatibility\CachingPlugins;
use GDPRess\Helper;

class Migrate {
	
	const DELETE_OLD_FILES_HOOK = 'gdpress_delete_old_files';
	
	const CLEANUP_HOOK = 'gdpress_cleanup_cache_dir';
	
	/**
	 * @var string[] Old copies whose move or copy to their new path failed in this request. The cleanup keeps them, so
	 *               a retry can transfer them later.
	 */
	private $failed = [];
	
	/**
	 * Build class.
	 *
	 * @return void
	 */
	public function __construct() {
		add_action( 'init', [ $this, 'maybe_migrate' ], 1 );
		add_action( self::DELETE_OLD_FILES_HOOK, [ $this, 'delete_old_files' ] );
		add_action( self::CLEANUP_HOOK, [ $this, 'retry_clean_up' ] );
	}
	
	/**
	 * Run the migrations this install hasn't had yet. This isn't limited to the admin, because after an automatic update
	 * it can take a while before someone logs in.
	 *
	 * @action init
	 *
	 * @return void
	 */
	public function maybe_migrate() {
		$db_version = get_option( Settings::GDPRESS_OPTION_DB_VERSION, '0' );
		
		if ( version_compare( $db_version, GDPRESS_DB_VERSION, '>=' ) ) {
			return;
		}
		
		$this->failed = [];
		
		if ( version_compare( $db_version, '1.3.2', '<' ) ) {
			$this->merge_requests();
			$this->copy_local_files();
			$this->remove_local_requests();
			delete_option( 'gdpress_local_urls' ); // Not used anymore.
			$this->schedule_delete_old_files();
		}

		if ( version_compare( $db_version, '1.3.4', '<' ) ) {
			// Cached pages could refer to a copy that was moved or removed.
			if ( $this->move_local_copies() + $this->clean_up_cache_dir() ) {
				CachingPlugins::flush();
			}
		}

		update_option( Settings::GDPRESS_OPTION_DB_VERSION, GDPRESS_DB_VERSION );
	}

	/**
	 * Local copies are now stored with the extension of their type (e.g. sdk/js became sdk/js.js). Move existing
	 * copies to their new path, so they're still used: the cleanup would remove them, and the external URL would be
	 * loaded again until an administrator visits the page that uses it.
	 *
	 * Copies with an executable extension in their name (e.g. script.php) aren't moved. The cleanup removes them,
	 * and they're downloaded again on the next scan.
	 *
	 * @since v1.3.4
	 *
	 * @return int The number of moved copies.
	 */
	private function move_local_copies() {
		$requests = maybe_unserialize( Helper::requests( true ) );
		$moved    = 0;
		
		if ( ! is_array( $requests ) ) {
			return $moved;
		}
		
		foreach ( $requests as $type => $type_requests ) {
			foreach ( (array) $type_requests as $request ) {
				if ( empty( $request['href'] ) || Helper::is_google_fonts_request( $request['href'] ) ) {
					continue;
				}
				
				$old = Helper::get_local_path( $request['href'], $type, false );
				$new = Helper::get_local_path( $request['href'], $type );
				
				if ( ! $old || ! $new || $old === $new || ! is_file( $old ) || is_link( $old ) || file_exists( $new ) ) {
					continue;
				}
				
				if ( preg_match( '/\.(?:' . Helper::EXECUTABLE_EXTENSIONS . ')(?:\.|$)/i', basename( $old ) ) ) {
					continue;
				}
				
				wp_mkdir_p( dirname( $new ) );
				
				if ( @rename( $old, $new ) ) {
					$moved ++;
				} else {
					$this->failed[] = $old;
				}
			}
		}
		
		return $moved;
	}
	
	/**
	 * Remove every file in the cache directory whose extension isn't allowlisted, and (re)write its protection
	 * files. Earlier versions could keep an external file's own extension, so a copy under an unexpected extension
	 * may be left over on existing installs.
	 *
	 * If part of the directory couldn't be cleaned up (e.g. it isn't readable), the rest still is, and it's retried
	 * daily until it succeeds.
	 *
	 * @since v1.3.4
	 *
	 * @return int The number of removed files.
	 */
	public function clean_up_cache_dir() {
		$root     = wp_normalize_path( GDPRESS_CACHE_ABSPATH );
		$removed  = 0;
		$complete = ! is_dir( $root ) || $this->clean_up_dir( $root, $removed, [ "$root/.htaccess", "$root/index.php" ] );
		
		// A failed transfer is retried, also when its old copy has an allowlisted name the cleanup leaves alone anyway.
		$complete = $complete && ! $this->failed;
		
		Helper::protect_cache_dir();
		
		if ( ! $complete && ! wp_next_scheduled( self::CLEANUP_HOOK ) ) {
			wp_schedule_single_event( time() + DAY_IN_SECONDS, self::CLEANUP_HOOK );
		}
		
		return $removed;
	}
	
	/**
	 * Retry a cleanup that couldn't finish. Copies are moved and copied to their new path first, because a directory
	 * that couldn't be read during the update was skipped by move_local_copies() and copy_local_files() (for installs
	 * from before 1.3.2) too, and the cleanup would otherwise remove those copies instead. Both only act on copies
	 * whose new path doesn't exist yet, so running them again is safe.
	 *
	 * Copies stored by host are moved first, because they're newer than copies from before 1.3.2: those only fill in
	 * where no copy stored by host exists.
	 *
	 * @since v1.3.4
	 *
	 * @action gdpress_cleanup_cache_dir
	 *
	 * @return void
	 */
	public function retry_clean_up() {
		$this->failed = [];
		$moved        = $this->move_local_copies();
		
		$this->copy_local_files();
		
		if ( $moved + $this->clean_up_cache_dir() ) {
			CachingPlugins::flush();
		}
	}
	
	/**
	 * Remove the non-allowlisted files in $dir and its subdirectories, and the directories this leaves empty.
	 * Symlinks are skipped, not followed. Old copies whose transfer failed in this request are kept for the retry.
	 *
	 * @param string   $dir
	 * @param int      $removed Incremented for each removed file.
	 * @param string[] $keep    Paths to leave in place.
	 *
	 * @return bool False if something couldn't be read or deleted, or was kept for the retry.
	 */
	private function clean_up_dir( $dir, &$removed, $keep = [] ) {
		$entries = @scandir( $dir );
		
		if ( $entries === false ) {
			return false;
		}
		
		$complete = true;
		
		foreach ( array_diff( $entries, [ '.', '..' ] ) as $entry ) {
			$path = "$dir/$entry";
			
			if ( is_link( $path ) || in_array( $path, $keep, true ) ) {
				continue;
			}
			
			if ( is_dir( $path ) ) {
				$complete = $this->clean_up_dir( $path, $removed ) && $complete;
				
				if ( [ '.', '..' ] === array_values( (array) @scandir( $path ) ) ) {
					@rmdir( $path );
				}
				
				continue;
			}
			
			if ( Helper::is_allowed_extension( $entry ) ) {
				continue;
			}
			
			// Its move or copy to the new path failed, so keep it for the retry.
			if ( in_array( wp_normalize_path( $path ), array_map( 'wp_normalize_path', $this->failed ), true ) ) {
				$complete = false;
				
				continue;
			}
			
			if ( @unlink( $path ) ) {
				$removed ++;
			} else {
				$complete = false;
			}
		}
		
		return $complete;
	}
	
	/**
	 * Previous versions would store this site's own files if the URL's scheme differed.
	 *
	 * @since v1.3.2
	 *
	 * @return void
	 */
	private function remove_local_requests() {
		$requests = maybe_unserialize( Helper::requests( true ) );
		
		if ( ! is_array( $requests ) ) {
			return;
		}
		
		foreach ( $requests as $type => $type_requests ) {
			$requests[ $type ] = array_values( array_filter( $type_requests, fn( $request ) => ! Helper::is_local_request( $request['href'] ) ) );
		}
		
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, array_filter( $requests ) );
	}
	
	/**
	 * Previous versions would store a request again for each variant of its query string.
	 *
	 * @since v1.3.2
	 *
	 * @return void
	 */
	private function merge_requests() {
		$requests = maybe_unserialize( Helper::requests( true ) );
		
		if ( ! is_array( $requests ) ) {
			return;
		}
		
		update_option( Settings::GDPRESS_MANAGE_SETTING_REQUESTS, array_map( [ Helper::class, 'unique_requests' ], $requests ) );
	}
	
	/**
	 * Previous versions didn't store local copies by host. These are copied instead of moved, because cached pages might
	 * still refer to them.
	 *
	 * @see    Migrate::schedule_delete_old_files()
	 *
	 * @since v1.3.2
	 *
	 * @return void
	 */
	private function copy_local_files() {
		$requests = maybe_unserialize( Helper::requests( true ) );
		
		if ( ! is_array( $requests ) ) {
			return;
		}
		
		foreach ( $requests as $type => $type_requests ) {
			$files   = [];
			$skipped = [];
			$owned   = $this->get_paths_by_request( $type, $type_requests );
			
			foreach ( $type_requests as $request ) {
				$is_google_fonts = Helper::is_google_fonts_request( $request['href'] );
				$new             = $is_google_fonts ? Helper::get_local_path_google_font( $request['name'] ) : Helper::get_local_path( $request['href'], $type );
				$id              = Helper::get_request_id( $request['href'] );
				
				// The old copy kept the external file's name, while the new path may have a forced extension (since v1.3.4).
				$old = $this->get_old_path( $is_google_fonts ? $new : Helper::get_local_path( $request['href'], $type, false ), $type );
				
				// A copy with an executable extension in its name isn't kept; the cleanup removes it.
				if ( ! $old || preg_match( '/\.(?:' . Helper::EXECUTABLE_EXTENSIONS . ')(?:\.|$)/i', basename( $old ) ) ) {
					continue;
				}
				
				/**
				 * The path without the host can be the path of another request's copy, e.g. for a proxy URL like
				 * https://proxy.example/cdn.example/lib.js next to https://cdn.example/lib.js. Then it isn't an old copy,
				 * and copying it would serve the other resource's contents under this URL.
				 */
				if ( array_diff( $owned[ $old ] ?? [], [ $id ] ) || array_diff( $owned[ $new ] ?? [], [ $id ] ) ) {
					$skipped[ $old ] = true;
				}
				
				// Collected also when skipped, so it still counts for the check below.
				$files[ $old ][ $new ] = $request['href'];
			}
			
			foreach ( $files as $old => $new_files ) {
				// If the copy was shared by multiple hosts, we don't know which one it belongs to.
				if ( count( $new_files ) > 1 || isset( $skipped[ $old ] ) || ! is_file( $old ) ) {
					continue;
				}
				
				$new = key( $new_files );
				$url = current( $new_files );
				
				if ( is_file( $new ) || Helper::is_local_request( $url ) || Helper::is_excluded( $type, $url ) ) {
					continue;
				}
				
				$copied = 'css' === $type ? $this->copy_stylesheet( $old, $new, Helper::is_google_fonts_request( $url ) ) : $this->copy_file( $old, $new );
				
				if ( $copied === false ) {
					$this->failed[] = $old;
				}
			}
		}
	}
	
	/**
	 * Get the paths of the copies of $requests, with and without a forced extension, and the requests they belong to.
	 *
	 * @param string $type
	 * @param array  $requests
	 *
	 * @return array[] Request IDs, keyed by path.
	 */
	private function get_paths_by_request( $type, $requests ) {
		$paths = [];
		
		foreach ( $requests as $request ) {
			$id = Helper::get_request_id( $request['href'] );
			
			if ( Helper::is_google_fonts_request( $request['href'] ) ) {
				$candidates = [ Helper::get_local_path_google_font( $request['name'] ) ];
			} else {
				$candidates = [ Helper::get_local_path( $request['href'], $type ), Helper::get_local_path( $request['href'], $type, false ) ];
			}
			
			foreach ( array_filter( array_unique( $candidates ) ) as $path ) {
				$paths[ $path ][] = $id;
			}
		}
		
		return $paths;
	}
	
	/**
	 * Get the path, without the host, which was used by previous versions.
	 *
	 * @param string $path
	 * @param string $type
	 *
	 * @return string
	 */
	private function get_old_path( $path, $type ) {
		$dir = wp_normalize_path( GDPRESS_CACHE_ABSPATH . "/$type/" );
		
		if ( ! $path || ! str_starts_with( $path, $dir ) ) {
			return '';
		}
		
		$rel_path = explode( '/', substr( $path, strlen( $dir ) ), 2 )[1] ?? '';
		
		return $rel_path ? $dir . $rel_path : '';
	}
	
	/**
	 * Copy a stylesheet, along with its font files.
	 *
	 * @param string $old
	 * @param string $new
	 * @param bool   $is_google_fonts
	 *
	 * @return bool|null True if copied, false if copying failed, null if it's skipped on purpose (it's downloaded again).
	 */
	private function copy_stylesheet( $old, $new, $is_google_fonts ) {
		$contents = @file_get_contents( $old );
		
		if ( $contents === false ) {
			return false;
		}
		$css_url  = content_url( GDPRESS_CACHE_DIR . '/css/' );
		
		// Ignore the host, because the stylesheet isn't updated when the site moves to another domain.
		$pattern = '#(?:https?:)?//[^/\s\'"()]+' . preg_quote( wp_parse_url( $css_url, PHP_URL_PATH ), '#' ) . '#';
		
		// The host of fonts with an absolute URL is unknown, unless it's a Google Fonts stylesheet.
		if ( ! $is_google_fonts && preg_match( $pattern, $contents ) ) {
			return null;
		}
		
		$css_dir = wp_normalize_path( (string) realpath( GDPRESS_CACHE_ABSPATH . '/css' ) ) . '/';
		$host    = $is_google_fonts ? 'fonts.gstatic.com' : $this->get_host_dir( $new );
		$fonts   = [];
		
		preg_match_all( '/url\(\s*[\'"]?(?P<urls>.+?)[\'"]?\s*\)/', $contents, $matches );
		
		foreach ( array_unique( $matches['urls'] ) as $url ) {
			$font     = preg_replace( '/[?#].*$/', '', $url );
			$is_local = preg_match( $pattern, $font );
			
			if ( $is_local ) {
				$file = $css_dir . preg_replace( $pattern, '', $font );
			} elseif ( str_starts_with( $font, '/' ) || str_contains( $font, ':' ) ) {
				continue;
			} else {
				$file = dirname( $old ) . '/' . $font;
			}
			
			$file = wp_normalize_path( (string) realpath( $file ) );
			
			if ( is_file( $file ) && str_starts_with( $file, $css_dir ) ) {
				$fonts[] = substr( $file, strlen( $css_dir ) );
			} elseif ( $is_local ) {
				// Incomplete, so let it be downloaded again.
				return null;
			}
		}
		
		foreach ( $fonts as $font ) {
			// Only fill in what's missing: a font that's there already (e.g. downloaded since) is newer.
			if ( ! is_file( "$css_dir$host/$font" ) && ! $this->copy_file( $css_dir . $font, "$css_dir$host/$font" ) ) {
				return false;
			}
		}
		
		wp_mkdir_p( dirname( $new ) );
		
		if ( false !== @file_put_contents( $new, preg_replace( $pattern, "$css_url$host/", $contents ) ) ) {
			return true;
		}
		
		// Don't leave a partial file, which the retry would take for a finished copy. $new didn't exist before.
		@unlink( $new );
		
		return false;
	}
	
	/**
	 * Get the name of the host's directory in the path of a stylesheet.
	 *
	 * @param string $path
	 *
	 * @return string
	 */
	private function get_host_dir( $path ) {
		return explode( '/', substr( $path, strlen( wp_normalize_path( GDPRESS_CACHE_ABSPATH . '/css/' ) ) ) )[0];
	}
	
	/**
	 * @param string $old
	 * @param string $new
	 *
	 * @return bool Whether it was copied.
	 */
	private function copy_file( $old, $new ) {
		wp_mkdir_p( dirname( $new ) );
		
		if ( @copy( $old, $new ) ) {
			return true;
		}
		
		// Don't leave a partial file, which the retry would take for a finished copy. $new didn't exist before.
		@unlink( $new );
		
		return false;
	}
	
	/**
	 * The copies stored by previous versions aren't used anymore, but cached pages might still refer to them. So, give
	 * these some time to expire.
	 *
	 * The change time is used, because the modification time isn't updated by all deployment methods.
	 *
	 * @since v1.3.2
	 *
	 * @return void
	 */
	private function schedule_delete_old_files() {
		if ( ! is_dir( GDPRESS_CACHE_ABSPATH . '/css' ) && ! is_dir( GDPRESS_CACHE_ABSPATH . '/js' ) ) {
			return;
		}
		
		wp_schedule_single_event( time() + 30 * DAY_IN_SECONDS, self::DELETE_OLD_FILES_HOOK, [ (int) filectime( GDPRESS_PLUGIN_FILE ) ] );
	}
	
	/**
	 * Delete all local copies stored before $timestamp, and the directories this leaves empty.
	 *
	 * @since  v1.3.2
	 *
	 * @action gdpress_delete_old_files
	 *
	 * @param int $timestamp The moment this version was installed.
	 *
	 * @return void
	 */
	public function delete_old_files( $timestamp ) {
		foreach ( [ 'css', 'js' ] as $type ) {
			$dir = GDPRESS_CACHE_ABSPATH . "/$type";
			$len = strlen( "$dir/" );
			
			if ( ! is_dir( $dir ) ) {
				continue;
			}
			
			$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
			
			foreach ( $files as $file ) {
				$path = $file->getPathname();
				
				// Stored by host, so it's not an old file.
				if ( preg_match( '#^([a-z0-9_-]+\.)+[a-z][a-z0-9-]*/#', wp_normalize_path( substr( $path, $len ) ) ) ) {
					continue;
				}
				
				
				if ( $file->isDir() && ! $file->isLink() ) {
					if ( ! array_diff( (array) scandir( $path ), [ '.', '..' ] ) ) {
						@rmdir( $path );
					}
				} elseif ( $file->isFile() && $file->getMTime() < $timestamp ) {
					wp_delete_file( $path );
				}
			}
		}
	}
}
