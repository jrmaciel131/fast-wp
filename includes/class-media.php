<?php
/**
 * Images and videos: lazy load, main image (LCP), YouTube thumbnail, backgrounds and WebP.
 *
 * @package FastWP
 */

namespace FastWP;

defined( 'ABSPATH' ) || exit;

class Media {

	/** @var string[] Tags for the <head>. */
	public $preloads = array();

	/** @var bool */
	public $uses_youtube = false;

	/** @var bool */
	public $uses_lazy_bg = false;

	/** Markers of where the main content starts (after the header). */
	const CONTENT_MARKERS = '#data-elementor-type=["\'](?:wp-page|wp-post|single-page|single-post|single|archive|product|search-results|error-404|landing-page)["\']|<main\b|elementor-location-single|elementor-location-archive|id=["\'](?:content|primary|main)["\']#i';

	public function process( $html ) {
		$lazy      = (bool) Settings::get( 'lazy_images' );
		$skip      = (int) Settings::get( 'lazy_skip' );
		$lcp       = (bool) Settings::get( 'lcp_priority' );
		$webp      = (bool) Settings::get( 'webp_serve' );
		$dims      = (bool) Settings::get( 'image_dimensions' );
		$lcp_map   = $lcp ? $this->find_lcp( $html ) : array();
		if ( $lcp ) {
			$this->hero_backgrounds( $html );
		}
		$this->prepare_exclusions( $html );

		$index = -1;
		$html  = preg_replace_callback(
			'#<img\b[^>]*>#i',
			function ( $m ) use ( &$index, $lazy, $skip, $lcp_map, $webp, $dims ) {
				$index++;
				$tag      = $m[0][0];
				$attrs    = Html::attrs( $tag );
				$excluded = $this->is_excluded( $attrs, $m[0][1] );
				if ( isset( $attrs['data-fwp-skip'] ) ) {
					return $tag;
				}
				$class   = isset( $attrs['class'] ) ? (string) $attrs['class'] : '';
				$no_lazy = isset( $attrs['data-no-lazy'] ) || isset( $attrs['data-skip-lazy'] ) || preg_match( '/\b(skip-lazy|no-lazy)\b/', $class );
				$changed = false;

				// Missing width/height: the browser cannot reserve space and the page jumps (CLS).
				if ( $dims && ( empty( $attrs['width'] ) || empty( $attrs['height'] ) ) && $this->add_dimensions( $attrs ) ) {
					$changed = true;
				}

				if ( $webp ) {
					if ( ! empty( $attrs['src'] ) ) {
						$new = Assets::webp( Html::decoded( $attrs, 'src' ) );
						if ( $new !== Html::decoded( $attrs, 'src' ) ) {
							$attrs['src'] = esc_url( $new );
							$changed      = true;
						}
					}
					if ( ! empty( $attrs['srcset'] ) ) {
						$new = Assets::webp_srcset( Html::decoded( $attrs, 'srcset' ) );
						if ( $new !== Html::decoded( $attrs, 'srcset' ) ) {
							$attrs['srcset'] = esc_attr( $new );
							$changed         = true;
						}
					}
				}

				// The page marked it as the main image: never lazy load it.
				$high = isset( $attrs['fetchpriority'] ) && 'high' === strtolower( (string) $attrs['fetchpriority'] );

				if ( isset( $lcp_map[ $index ] ) ) {
					$lcp_item = $lcp_map[ $index ];
					unset( $attrs['loading'] );
					if ( $lcp_item['high'] ) {
						$attrs['fetchpriority'] = 'high';
					} else {
						// Desktop and mobile copies with different files: the preloads (with
						// media) pick the right one; high priority on both would compete.
						unset( $attrs['fetchpriority'] );
					}
					$attrs['decoding'] = 'async';
					$this->add_lcp_preload( $attrs, $lcp_item['media'] );
					$changed = true;
				} elseif ( $index < $skip || $excluded ) {
					// Excluded by the user: loads right away, even if the theme asked for lazy load.
					if ( isset( $attrs['loading'] ) && 'lazy' === strtolower( (string) $attrs['loading'] ) ) {
						unset( $attrs['loading'] );
						$changed = true;
					}
				} elseif ( $lazy && ! $no_lazy && ! $high && ! isset( $attrs['loading'] ) && ! isset( $attrs['data-src'] ) ) {
					$attrs['loading'] = 'lazy';
					if ( ! isset( $attrs['decoding'] ) ) {
						$attrs['decoding'] = 'async';
					}
					$changed = true;
				}
				return $changed ? Html::tag( 'img', $attrs, '/>' === substr( $tag, -2 ) ) : $tag;
			},
			$html,
			-1,
			$count,
			PREG_OFFSET_CAPTURE
		);

		if ( Settings::get( 'youtube_facade' ) ) {
			$html = $this->youtube( $html );
		}
		if ( Settings::get( 'lazy_iframes' ) ) {
			$this->prepare_exclusions( $html );
			$html = preg_replace_callback(
				'#<iframe\b[^>]*>#i',
				function ( $m ) {
					$attrs = Html::attrs( $m[0][0] );
					if ( isset( $attrs['loading'] ) || isset( $attrs['data-no-lazy'] ) || empty( $attrs['src'] ) || $this->is_excluded( $attrs, $m[0][1] ) ) {
						return $m[0][0];
					}
					$attrs['loading'] = 'lazy';
					return Html::tag( 'iframe', $attrs );
				},
				$html,
				-1,
				$count,
				PREG_OFFSET_CAPTURE
			);
		}
		if ( Settings::get( 'lazy_bg' ) ) {
			$this->prepare_exclusions( $html );
			$html = $this->lazy_backgrounds( $html );
		}
		foreach ( Settings::lines( 'lcp_preload_urls' ) as $url ) {
			$url                    = Assets::webp( $url );
			$this->preloads[ $url ] = '<link rel="preload" as="image" href="' . esc_url( $url ) . '" fetchpriority="high">';
		}
		return $html;
	}

	/**
	 * Main image(s) by <img> index: index => array( media, high ).
	 *
	 * Elementor pages often have two tops: one for desktop (hidden on mobile) and a
	 * copy for mobile (hidden on desktop). The main image of each device is kept
	 * out of lazy load; when the files differ, each preload only runs on its device.
	 */
	private function find_lcp( $html ) {
		$main = $this->find_lcp_index( $html );
		if ( $main < 0 ) {
			return array();
		}
		$map = array(
			$main => array(
				'media' => '',
				'high'  => true,
			),
		);
		preg_match_all( '#<img\b[^>]*>#i', $html, $imgs, PREG_OFFSET_CAPTURE );
		$hidden_mobile  = self::class_ranges( $html, 'elementor-hidden-mobile' );
		$hidden_desktop = self::class_ranges( $html, 'elementor-hidden-desktop' );
		$pos            = $imgs[0][ $main ][1];
		if ( self::in_ranges( $pos, $hidden_mobile ) ) {
			$own   = $hidden_mobile;  // Main image is desktop only.
			$other = $hidden_desktop; // Look for the mobile-only copy.
			$main_is_desktop = true;
		} elseif ( self::in_ranges( $pos, $hidden_desktop ) ) {
			$own   = $hidden_desktop;
			$other = $hidden_mobile;
			$main_is_desktop = false;
		} else {
			return $map;
		}

		$start = 0;
		if ( preg_match( self::CONTENT_MARKERS, $html, $mk, PREG_OFFSET_CAPTURE ) ) {
			$start = $mk[0][1];
		}
		$copy = -1;
		foreach ( $imgs[0] as $i => $img ) {
			if ( $i === $main || $img[1] < $start || self::in_ranges( $img[1], $own ) || ! self::is_candidate( Html::attrs( $img[0] ) ) ) {
				continue;
			}
			// First image the other device shows. Only a device-only copy counts:
			// an image both devices share is ordinary content.
			if ( self::in_ranges( $img[1], $other ) ) {
				$copy = $i;
			}
			break;
		}
		$bp      = self::mobile_breakpoint( $html );
		$mobile  = '(max-width: ' . $bp . 'px)';
		$desktop = '(min-width: ' . ( $bp + 1 ) . 'px)';
		if ( $copy < 0 ) {
			// No copy on the other device (it may use a background image there):
			// the image is only preloaded where it is shown.
			$map[ $main ] = array(
				'media' => $main_is_desktop ? $desktop : $mobile,
				'high'  => false,
			);
			return $map;
		}

		$src_main = Html::decoded( Html::attrs( $imgs[0][ $main ][0] ), 'src' );
		$src_copy = Html::decoded( Html::attrs( $imgs[0][ $copy ][0] ), 'src' );
		if ( $src_main === $src_copy ) {
			$map[ $copy ] = $map[ $main ]; // Same file: one preload serves both.
			return $map;
		}
		$map[ $main ] = array(
			'media' => $main_is_desktop ? $desktop : $mobile,
			'high'  => false,
		);
		$map[ $copy ] = array(
			'media' => $main_is_desktop ? $mobile : $desktop,
			'high'  => false,
		);
		return $map;
	}

	/** @var string CSS of the page (inline styles and Elementor post files), set by the optimizer. */
	public $css = '';

	/** @var array|null Parsed $css. */
	private $css_nodes = null;

	/**
	 * CSS that can paint the top of the page: inline <style> blocks and the
	 * local Elementor post stylesheets (where section backgrounds live).
	 */
	public static function page_css( $html ) {
		$css = '';
		if ( preg_match_all( '#<style\b[^>]*>(.*?)</style\s*>#is', $html, $m ) ) {
			$css .= implode( "\n", $m[1] );
		}
		if ( preg_match_all( '#<link\b[^>]*\sid\s*=\s*["\']elementor-post-\d+-css["\'][^>]*>#i', $html, $links ) ) {
			foreach ( $links[0] as $link ) {
				$attrs = Html::attrs( $link );
				$href  = Html::decoded( $attrs, '' !== Html::decoded( $attrs, 'href' ) ? 'href' : 'data-fwp-href' );
				$path  = '' !== $href ? Assets::url_to_path( preg_replace( '/[?#].*$/', '', $href ) ) : null;
				if ( $path && is_file( $path ) && filesize( $path ) < 2 * 1024 * 1024 ) {
					$css .= "\n" . (string) file_get_contents( $path ); // phpcs:ignore
				}
			}
		}
		return $css;
	}

	/**
	 * When the top of the page shows a background image instead of an <img>
	 * (common in Elementor heroes, often only on mobile), preloads it with high
	 * priority, only on the device that shows that top.
	 */
	private function hero_backgrounds( $html ) {
		$start = 0;
		if ( preg_match( self::CONTENT_MARKERS, $html, $mk, PREG_OFFSET_CAPTURE ) ) {
			$start = $mk[0][1];
		}
		$re = '#<(section|div)\b[^>]*\sclass\s*=\s*["\'](?:[^"\']*\s)?(?:e-parent|elementor-top-section)(?=[\s"\'])[^>]*>#i';
		if ( ! preg_match_all( $re, $html, $tops, PREG_OFFSET_CAPTURE | PREG_SET_ORDER, $start ) ) {
			return;
		}
		$bp    = self::mobile_breakpoint( $html );
		$media = array(
			'desktop' => '(min-width: ' . ( $bp + 1 ) . 'px)',
			'mobile'  => '(max-width: ' . $bp . 'px)',
		);
		$want  = array(
			'desktop' => true,
			'mobile'  => true,
		);
		$hidden = array(
			'desktop' => self::class_ranges( $html, 'elementor-hidden-desktop' ),
			'mobile'  => self::class_ranges( $html, 'elementor-hidden-mobile' ),
		);
		$found  = array();
		foreach ( $tops as $k => $top ) {
			if ( ! $want['desktop'] && ! $want['mobile'] ) {
				break;
			}
			$pos     = $top[0][1];
			$attrs   = Html::attrs( $top[0][0] );
			$class   = ' ' . preg_replace( '/\s+/', ' ', isset( $attrs['class'] ) ? (string) $attrs['class'] : '' ) . ' ';
			$devices = array();
			foreach ( array( 'desktop', 'mobile' ) as $d ) {
				// Hidden by its own class or by a container around it.
				if ( $want[ $d ] && false === strpos( $class, ' elementor-hidden-' . $d . ' ' ) && ! self::in_ranges( $pos, $hidden[ $d ] ) ) {
					$devices[] = $d;
				}
			}
			if ( ! $devices ) {
				continue;
			}
			// Its background is in the first screen even when the section also has an
			// <img> (a logo, a photo): usually it is the largest paint.
			$urls = $this->background_urls( $attrs, $bp );
			foreach ( $devices as $d ) {
				if ( '' !== $urls[ $d ] && ! isset( $found[ $d ] ) ) {
					$found[ $d ] = $urls[ $d ];
				}
			}
			// A container that only wraps other sections (e.g. an Elementor template
			// inside the page): the real top is the first section inside it.
			$end = self::element_end( $html, strtolower( $top[1][0] ), $pos + strlen( $top[0][0] ) );
			if ( isset( $tops[ $k + 1 ] ) && $tops[ $k + 1 ][0][1] < $end ) {
				continue;
			}
			foreach ( $devices as $d ) {
				$want[ $d ] = false; // This is the top of the page on that device.
			}
		}
		if ( isset( $found['desktop'], $found['mobile'] ) && $found['desktop'] === $found['mobile'] ) {
			$found = array( '' => $found['desktop'] );
		}
		foreach ( $found as $device => $url ) {
			$url = Assets::webp( $url );
			if ( ! isset( $this->preloads[ $url ] ) ) {
				$this->preloads[ $url ] = '<link rel="preload" as="image" href="' . esc_url( $url ) . '"'
					. ( '' !== $device ? ' media="' . esc_attr( $media[ $device ] ) . '"' : '' ) . ' fetchpriority="high">';
			}
		}
	}

	/**
	 * Background image of a section on desktop and on mobile: from its style
	 * attribute or from the CSS rules Elementor writes for its element ID.
	 */
	private function background_urls( array $attrs, $bp ) {
		$out = array(
			'desktop' => '',
			'mobile'  => '',
		);
		$inline = self::css_background( Html::decoded( $attrs, 'style' ) );
		if ( '' !== $inline ) {
			$out['desktop'] = $inline;
			$out['mobile']  = $inline;
		}
		$id = isset( $attrs['data-id'] ) ? (string) $attrs['data-id'] : '';
		if ( '' === $id || ! preg_match( '/^[\w-]+$/', $id ) || false === strpos( $this->css, 'elementor-element-' . $id ) ) {
			return $out;
		}
		if ( null === $this->css_nodes ) {
			$this->css_nodes = Css_Parser::parse( Css_Parser::strip_comments( $this->css ) );
		}
		$self    = '/\.elementor-element-' . preg_quote( $id, '/' ) . '(?::not\([^)]*\))?(?:\s*>\s*\.elementor-motion-effects-container\s*>\s*\.elementor-motion-effects-layer)?$/';
		$base    = '';
		$tablet  = '';
		$mobile  = '';
		$visit   = function ( array $nodes, $prelude ) use ( &$visit, $self, $bp, &$base, &$tablet, &$mobile ) {
			foreach ( $nodes as $n ) {
				if ( 'group' === $n[0] ) {
					if ( 0 === stripos( $n[1], '@media' ) ) {
						$visit( $n[2], $n[1] );
					}
					continue;
				}
				if ( 'rule' !== $n[0] || false === stripos( $n[2], 'url(' ) ) {
					continue;
				}
				$url = self::css_background( $n[2] );
				if ( '' === $url ) {
					continue;
				}
				$matches = false;
				foreach ( Css_Parser::split_selectors( $n[1] ) as $sel ) {
					if ( preg_match( $self, trim( $sel ) ) ) {
						$matches = true;
						break;
					}
				}
				if ( ! $matches ) {
					continue;
				}
				if ( '' === $prelude ) {
					$base = $url;
				} elseif ( preg_match( '/max-width\s*:\s*(\d+)px/i', $prelude, $mw ) && ! preg_match( '/min-width/i', $prelude ) ) {
					if ( (int) $mw[1] <= $bp ) {
						$mobile = $url;
					} else {
						$tablet = $url;
					}
				}
			}
		};
		$visit( $this->css_nodes, '' );
		if ( '' !== $base ) {
			$out['desktop'] = $base;
		}
		$mob = '' !== $mobile ? $mobile : ( '' !== $tablet ? $tablet : $base );
		if ( '' !== $mob ) {
			$out['mobile'] = $mob;
		}
		return $out;
	}

	/** URL of background-image (or the background shorthand) in a declaration list. */
	private static function css_background( $decls ) {
		if ( '' === $decls || ! preg_match( '/background(?:-image)?\s*:[^;{}]*?url\(\s*[\'"]?([^\'")]+)[\'"]?\s*\)/i', $decls, $m ) ) {
			return '';
		}
		$url = html_entity_decode( trim( $m[1] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		// Only full URLs of real images (no inline data, no relative paths).
		if ( ! preg_match( '#^(https?:)?//#i', $url ) || preg_match( '#\.svg(\?|$)#i', $url ) ) {
			return '';
		}
		return $url;
	}

	/** Offset right after the closing tag of the element whose opening tag ends at $pos. */
	private static function element_end( $html, $tag, $pos ) {
		$depth = 1;
		while ( $depth > 0 && preg_match( '#<(/?)' . $tag . '\b[^>]*>#i', $html, $t, PREG_OFFSET_CAPTURE, $pos ) ) {
			$depth += '/' === $t[1][0] ? -1 : 1;
			$pos    = $t[0][1] + strlen( $t[0][0] );
		}
		return $depth > 0 ? strlen( $html ) : $pos;
	}

	/** Not an icon, an SVG or an inline image. */
	private static function is_candidate( array $attrs ) {
		$src = Html::decoded( $attrs, 'src' );
		if ( '' === $src || 0 === stripos( $src, 'data:' ) || preg_match( '#\.svg(\?|$)#i', $src ) ) {
			return false;
		}
		return ! ( isset( $attrs['width'] ) && (int) $attrs['width'] > 0 && (int) $attrs['width'] < 150 );
	}

	/** Start and end offsets of every element that carries the class. */
	private static function class_ranges( $html, $class ) {
		return self::element_ranges( $html, self::class_re( $class ) );
	}

	/** Regex piece: the opening tag has this class among its classes. */
	private static function class_re( $class ) {
		return '\sclass\s*=\s*["\'](?:[^"\']*\s)?' . preg_quote( $class, '#' ) . '(?=[\s"\'])';
	}

	/** Regex piece: the opening tag has this attribute with exactly this value. */
	private static function attr_re( $name, $value ) {
		return '\s' . $name . '\s*=\s*["\']' . preg_quote( $value, '#' ) . '["\']';
	}

	/** @var string[] Lines of the "Never lazy load" setting. */
	private $exclude_rules = array();

	/** @var array Ranges of the containers those lines point to. */
	private $exclude_ranges = array();

	/**
	 * Reads the "Never lazy load" lines and finds the containers they name:
	 * #id (CSS ID), .class, or a bare word (CSS ID, class or Elementor element ID).
	 * File names only match the image itself.
	 */
	private function prepare_exclusions( $html ) {
		$this->exclude_rules  = Settings::lines( 'lazy_exclude' );
		$this->exclude_ranges = array();
		foreach ( $this->exclude_rules as $rule ) {
			$re = self::container_re( $rule );
			if ( '' !== $re ) {
				$this->exclude_ranges = array_merge( $this->exclude_ranges, self::element_ranges( $html, $re ) );
			}
		}
	}

	private static function container_re( $rule ) {
		if ( preg_match( '/^#([\w-]+)$/', $rule, $m ) ) {
			return self::attr_re( 'id', $m[1] );
		}
		if ( preg_match( '/^\.([\w-]+)$/', $rule, $m ) ) {
			return self::class_re( $m[1] );
		}
		if ( preg_match( '/^[\w-]+$/', $rule ) ) {
			return '(?:' . self::attr_re( 'id', $rule ) . '|' . self::attr_re( 'data-id', $rule ) . '|' . self::class_re( $rule ) . '|' . self::class_re( 'elementor-element-' . $rule ) . ')';
		}
		return ''; // Has a dot or slash: a file name or URL.
	}

	/** Whether the user excluded this element (by its own attributes or a container around it). */
	private function is_excluded( array $attrs, $pos ) {
		if ( ! $this->exclude_rules ) {
			return false;
		}
		if ( self::in_ranges( $pos, $this->exclude_ranges ) ) {
			return true;
		}
		$id      = isset( $attrs['id'] ) ? (string) $attrs['id'] : '';
		$classes = isset( $attrs['class'] ) ? preg_split( '/\s+/', trim( (string) $attrs['class'] ) ) : array();
		$files   = '';
		foreach ( array( 'src', 'srcset', 'data-src', 'data-srcset', 'style' ) as $name ) {
			$files .= ' ' . Html::decoded( $attrs, $name );
		}
		foreach ( $this->exclude_rules as $rule ) {
			$first = $rule[0];
			$name  = ( '#' === $first || '.' === $first ) ? substr( $rule, 1 ) : $rule;
			if ( '.' !== $first && '' !== $id && $id === $name ) {
				return true;
			}
			if ( '#' !== $first && ( in_array( $name, $classes, true ) || in_array( 'elementor-element-' . $name, $classes, true ) ) ) {
				return true;
			}
			if ( '#' !== $first && '.' !== $first && false !== stripos( $files, $rule ) ) {
				return true;
			}
		}
		return false;
	}

	/** Start and end offsets of every container whose opening tag matches the regex piece. */
	private static function element_ranges( $html, $attr_re ) {
		$out = array();
		$re  = '#<(div|section|header|footer|aside|article|main|nav|figure|picture|ul|ol|li|p|span|a)\b(?=[^>]*' . $attr_re . ')[^>]*>#i';
		if ( ! preg_match_all( $re, $html, $m, PREG_OFFSET_CAPTURE | PREG_SET_ORDER ) ) {
			return $out;
		}
		foreach ( $m as $open ) {
			$from  = $open[0][1];
			$out[] = array( $from, self::element_end( $html, strtolower( $open[1][0] ), $from + strlen( $open[0][0] ) ) );
		}
		return $out;
	}

	private static function in_ranges( $pos, array $ranges ) {
		foreach ( $ranges as $r ) {
			if ( $pos > $r[0] && $pos < $r[1] ) {
				return true;
			}
		}
		return false;
	}

	/** Elementor's mobile breakpoint, read from its own CSS (default 767px). */
	private static function mobile_breakpoint( $html ) {
		if ( preg_match( '#@media\s*\(\s*max-width\s*:\s*(\d{3,4})px\s*\)\s*\{\s*\.elementor\s+\.elementor-hidden-mobile\s*\{#i', $html, $m ) ) {
			return (int) $m[1];
		}
		return 767;
	}

	/**
	 * Picks the main image: the first content image (after the header)
	 * that is not a small icon or an SVG.
	 */
	private function find_lcp_index( $html ) {
		$start = 0;
		if ( preg_match( self::CONTENT_MARKERS, $html, $mk, PREG_OFFSET_CAPTURE ) ) {
			$start = $mk[0][1];
		}
		if ( ! preg_match_all( '#<img\b[^>]*>#i', $html, $imgs, PREG_OFFSET_CAPTURE ) ) {
			return -1;
		}
		// WordPress already marks the main image with fetchpriority="high": respect its choice.
		foreach ( $imgs[0] as $i => $img ) {
			if ( preg_match( '/\sfetchpriority\s*=\s*["\']?high/i', $img[0] ) ) {
				return $i;
			}
		}
		foreach ( $imgs[0] as $i => $img ) {
			if ( $img[1] < $start ) {
				continue;
			}
			if ( self::is_candidate( Html::attrs( $img[0] ) ) ) {
				return $i;
			}
		}
		return -1;
	}

	/** @var bool Whether any image got width/height added (needs the small height:auto CSS). */
	public $added_dimensions = false;

	/** @var array Cached image sizes by file path. */
	private static $size_memo = array();

	/**
	 * Fills in width/height from the image file on the server (local images only).
	 * Keeps the proportion when only one of the two is set.
	 */
	private function add_dimensions( array &$attrs ) {
		$src = Html::decoded( $attrs, 'src' );
		if ( '' === $src || 0 === stripos( $src, 'data:' ) ) {
			return false;
		}
		$path = Assets::url_to_path( preg_replace( '/[?#].*$/', '', $src ) );
		if ( ! $path ) {
			return false;
		}
		if ( ! isset( self::$size_memo[ $path ] ) ) {
			$size = false;
			if ( preg_match( '/\.svg$/i', $path ) ) {
				$svg = (string) @file_get_contents( $path, false, null, 0, 2048 ); // phpcs:ignore
				if ( preg_match( '/viewBox\s*=\s*["\'][\d.\-]+[\s,]+[\d.\-]+[\s,]+([\d.]+)[\s,]+([\d.]+)/i', $svg, $vb ) ) {
					$size = array( (int) round( $vb[1] ), (int) round( $vb[2] ) );
				}
			} else {
				$info = @getimagesize( $path ); // phpcs:ignore
				if ( $info && $info[0] > 0 && $info[1] > 0 ) {
					$size = array( (int) $info[0], (int) $info[1] );
				}
			}
			self::$size_memo[ $path ] = $size;
		}
		$size = self::$size_memo[ $path ];
		if ( ! $size || $size[0] < 1 || $size[1] < 1 ) {
			return false;
		}
		$w = isset( $attrs['width'] ) ? (int) $attrs['width'] : 0;
		$h = isset( $attrs['height'] ) ? (int) $attrs['height'] : 0;
		if ( $w > 0 && $h < 1 ) {
			$h = (int) round( $w * $size[1] / $size[0] );
		} elseif ( $h > 0 && $w < 1 ) {
			$w = (int) round( $h * $size[0] / $size[1] );
		} else {
			$w = $size[0];
			$h = $size[1];
		}
		$attrs['width']        = (string) $w;
		$attrs['height']       = (string) $h;
		$attrs['data-fwp-dim'] = true;
		$this->added_dimensions = true;
		return true;
	}

	private function add_lcp_preload( array $attrs, $media = '' ) {
		$src = Html::decoded( $attrs, 'src' );
		if ( '' === $src ) {
			return;
		}
		$tag = '<link rel="preload" as="image" href="' . esc_url( $src ) . '"';
		if ( ! empty( $attrs['srcset'] ) ) {
			$tag .= ' imagesrcset="' . esc_attr( Html::decoded( $attrs, 'srcset' ) ) . '"';
			if ( ! empty( $attrs['sizes'] ) ) {
				$tag .= ' imagesizes="' . esc_attr( Html::decoded( $attrs, 'sizes' ) ) . '"';
			}
		}
		if ( '' !== $media ) {
			$tag .= ' media="' . esc_attr( $media ) . '"';
		}
		$this->preloads[ $src ] = $tag . ' fetchpriority="high">';
	}

	/** Replaces YouTube iframes with a thumbnail + button. The player only loads on click. */
	private function youtube( $html ) {
		return preg_replace_callback(
			'#<iframe\b[^>]*src=["\']([^"\']*youtube(?:-nocookie)?\.com/embed/([A-Za-z0-9_-]{6,20})[^"\']*)["\'][^>]*>\s*</iframe>#i',
			function ( $m ) {
				$attrs = Html::attrs( $m[0] );
				if ( isset( $attrs['data-no-lazy'] ) ) {
					return $m[0];
				}
				$this->uses_youtube = true;
				$src                = html_entity_decode( $m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$src               .= ( false === strpos( $src, '?' ) ? '?' : '&' ) . 'autoplay=1';
				$id                 = $m[2];
				$title              = isset( $attrs['title'] ) ? $attrs['title'] : t( 'YouTube video' );
				$style              = '';
				if ( ! empty( $attrs['width'] ) && ! empty( $attrs['height'] ) && (int) $attrs['height'] > 0 && ctype_digit( (string) $attrs['width'] ) ) {
					$style = ' style="aspect-ratio:' . (int) $attrs['width'] . '/' . (int) $attrs['height'] . '"';
				}
				$class = 'fwp-yt' . ( ! empty( $attrs['class'] ) ? ' ' . esc_attr( $attrs['class'] ) : '' );
				return '<div class="' . $class . '" data-fwp-yt="' . esc_url( $src ) . '" data-title="' . esc_attr( $title ) . '"' . $style . '>'
					. '<img src="https://i.ytimg.com/vi/' . esc_attr( $id ) . '/hqdefault.jpg" alt="' . esc_attr( $title ) . '" loading="lazy" decoding="async" data-fwp-skip>'
					. '<button type="button" class="fwp-yt-play" aria-label="' . esc_attr( t( 'Play video' ) ) . '"></button></div>';
			},
			$html
		);
	}

	/** Backgrounds in the style attribute: only load when the element comes into view. */
	private function lazy_backgrounds( $html ) {
		$count = 0;
		return preg_replace_callback(
			'#<(div|section|span|a|li|figure|article|header|footer|aside)\b([^>]*\bstyle\s*=\s*(["\'])[^>]*?url\([^>]*)>#i',
			function ( $m ) use ( &$count ) {
				$count++;
				if ( $count <= 2 ) {
					return $m[0][0]; // The first backgrounds may be at the top of the page.
				}
				$attrs = Html::attrs( $m[0][0] );
				if ( empty( $attrs['style'] ) || isset( $attrs['data-no-lazy'] ) || $this->is_excluded( $attrs, $m[0][1] ) ) {
					return $m[0][0];
				}
				$style = Html::decoded( $attrs, 'style' );
				// Only the background-image property (the "background:" shorthand also carries color and position).
				if ( ! preg_match( '/background-image\s*:\s*url\(\s*[\'"]?([^\'")]+)[\'"]?\s*\)\s*;?/i', $style, $bg ) ) {
					return $m[0][0];
				}
				$this->uses_lazy_bg      = true;
				$url                     = Assets::webp( $bg[1] );
				$attrs['style']          = esc_attr( trim( str_replace( $bg[0], '', $style ) ) );
				$attrs['data-fwp-bg']    = esc_url( $url );
				$attrs['class']          = trim( ( isset( $attrs['class'] ) ? $attrs['class'] : '' ) . ' fwp-lazy-bg' );
				if ( '' === $attrs['style'] ) {
					unset( $attrs['style'] );
				}
				return Html::tag( $m[1][0], $attrs );
			},
			$html,
			-1,
			$total,
			PREG_OFFSET_CAPTURE
		);
	}
}
