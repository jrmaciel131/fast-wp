<?php
/**
 * Fast WP automated tests (run without WordPress): php tests/run.php
 */

require __DIR__ . '/bootstrap.php';

use FastWP\Request;
use FastWP\Minify;
use FastWP\Css_Parser;
use FastWP\Used_Css;
use FastWP\Optimizer;
use FastWP\Settings;

// Clean folder for the test files.
$root = rtrim( ABSPATH, '/' );
if ( is_dir( $root ) ) {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $f ) {
		$f->isDir() ? rmdir( $f->getPathname() ) : unlink( $f->getPathname() );
	}
}
@mkdir( WP_CONTENT_DIR . '/themes/t/css', 0777, true );
fwp_set( array() );

echo "\n== Cache: per-request decision ==\n";
$cfg = array(
	'dir'           => '/c',
	'hosts'         => array( 'example.com', 'www.example.com' ),
	'ignore_params' => Settings::lines( 'cache_ignore_params' ),
	'exclude_urls'  => array( '/thank-you/' ),
);
$srv = array( 'REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'example.com', 'HTTPS' => 'on' );
$t   = Request::cache_target( $cfg, $srv + array( 'REQUEST_URI' => '/services/' ), array() );
check( $t && '/c/pages/example.com/services/index-https.html' === $t['file'], 'regular page is cached' );
$t = Request::cache_target( $cfg, $srv + array( 'REQUEST_URI' => '/' ), array() );
check( $t && '/c/pages/example.com/index-https.html' === $t['file'], 'home page' );
check( null !== Request::cache_target( $cfg, $srv + array( 'REQUEST_URI' => '/lp/?utm_source=meta&utm_campaign=x&fbclid=abc' ), array() ), 'ad traffic (utm, fbclid) uses the cache' );
check( null !== Request::cache_target( $cfg, $srv + array( 'REQUEST_URI' => '/lp/?gclid=123&gbraid=9' ), array() ), 'gclid/gbraid use the cache' );
check( null === Request::cache_target( $cfg, $srv + array( 'REQUEST_URI' => '/?s=botox' ), array() ), 'search is not cached' );
check( null === Request::cache_target( $cfg, $srv + array( 'REQUEST_URI' => '/thank-you/' ), array() ), 'excluded URL' );
check( null === Request::cache_target( $cfg, $srv + array( 'REQUEST_URI' => '/wp-admin/' ), array() ), 'wp-admin' );
check( null === Request::cache_target( $cfg, $srv + array( 'REQUEST_URI' => '/' ), array( 'wordpress_logged_in_abc' => 'x' ) ), 'logged-in user' );
check( null === Request::cache_target( $cfg, array( 'HTTP_HOST' => 'attacker.com', 'REQUEST_URI' => '/' ) + $srv, array() ), 'forged Host header' );
check( null === Request::cache_target( $cfg, array( 'REQUEST_METHOD' => 'POST' ) + $srv + array( 'REQUEST_URI' => '/' ), array() ), 'POST' );
check( null === Request::cache_target( $cfg, $srv + array( 'REQUEST_URI' => '/../etc/' ), array() ), 'path with ..' );
check( null === Request::cache_target( $cfg, $srv + array( 'REQUEST_URI' => '/?fwp_test=1' ), array() ), 'test mode (?fwp_test) is not cached' );
$t = Request::cache_target( $cfg, $srv + array( 'REQUEST_URI' => '/page' ), array() );
check( $t && '/c/pages/example.com/page/index-https-noslash.html' === $t['file'], 'URL without trailing slash has its own file' );

echo "\n== CSS minification ==\n";
$css = "/* comment */\n.a  >  .b { color : red ;  content: \"a  /* not */  b\"; }\n@media (max-width: 767px) { .c { width: calc(100% - 10px) !important; } }";
$min = Minify::css( $css );
check( false === strpos( $min, 'comment' ), 'removes comments' );
check( false !== strpos( $min, '"a  /* not */  b"' ), 'keeps strings' );
check( false !== strpos( $min, 'calc(100% - 10px)' ), 'keeps spaces inside calc()' );
check( false !== strpos( $min, '.a>.b{color:red;' ), 'joins selectors and properties' );
check( false !== strpos( $min, '@media (max-width:767px){' ), 'media query' );

echo "\n== CSS parser ==\n";
$nodes = Css_Parser::parse( Css_Parser::strip_comments( "@charset 'utf-8';.x{a:b}@media screen{.y{c:d}.z{e:f}}@font-face{font-family:Foo;src:url(a.woff2)}@keyframes spin{from{x:0}to{x:1}}.q{content:'}'}" ) );
check( 'stmt' === $nodes[0][0] && 'rule' === $nodes[1][0] && 'group' === $nodes[2][0] && 2 === count( $nodes[2][2] ), 'rules, @media and children' );
check( 'fontface' === $nodes[3][0] && 'keyframes' === $nodes[4][0], '@font-face and @keyframes' );
check( "content:'}'" === $nodes[5][2], 'brace inside a string' );
check( array( '.a', '.b:is(.c,.d)', 'a[x="1,2"]' ) === Css_Parser::split_selectors( '.a, .b:is(.c,.d), a[x="1,2"]' ), 'splits selectors' );

echo "\n== Unused CSS removal ==\n";
$html = '<html><body class="home e--ua-blink"><div class="hero elementor-element" data-settings="{&quot;_animation&quot;:&quot;fadeInUp&quot;}"><h1 id="title">Hi</h1><a class="btn">x</a></div><script>el.classList.add("menu-open-x")</script></body></html>';
$u    = new Used_Css( $html, array( 'my-*' ) );
check( $u->selector_used( '.hero .btn' ), 'used class' );
check( ! $u->selector_used( '.footer-widget' ), 'unused class' );
check( $u->selector_used( '#title' ), 'used id' );
check( ! $u->selector_used( '#footer' ), 'unused id' );
check( $u->selector_used( '.hero:not(.missing)' ), ':not() does not require the class' );
check( $u->selector_used( '.menu-open-x' ), 'class mentioned in a script' );
check( $u->selector_used( '.elementor-sticky--active' ), 'Elementor JS class (safelist)' );
check( $u->selector_used( '.my-popup' ), 'user safelist' );
check( $u->selector_used( '.md\\:flex' ), 'escaped class is kept' );
check( $u->selector_used( 'body' ) && $u->selector_used( '*' ) && $u->selector_used( ':root' ), 'tags and :root' );
$nodes = Css_Parser::parse( '.hero{a:1}.none{b:2}@media print{.hero{c:3}}@media (max-width:1px){.none{d:4}}@keyframes fadeInUp{to{x:1}}@keyframes zoom{to{x:1}}@font-face{font-family:"Used";src:url(a)}@font-face{font-family:Leftover;src:url(b)}.btn{font-family:Used}' );
$kept  = $u->filter_rules( $nodes );
$ref   = Used_Css::reference_text( $kept ) . 'fadeInUp';
$final = Css_Parser::render( Used_Css::filter_fonts_and_keyframes( $kept, $ref ) );
check( false !== strpos( $final, '.hero{a:1}' ) && false === strpos( $final, '.none' ), 'keeps used, removes unused' );
check( false === strpos( $final, '@media print' ) && false === strpos( $final, 'max-width:1px' ), 'removes print and empty @media' );
check( false !== strpos( $final, '@keyframes fadeInUp' ) && false === strpos( $final, 'zoom' ), 'keeps the used animation (data-settings)' );
check( false !== strpos( $final, 'Used' ) && false === strpos( $final, 'Leftover' ), 'keeps only used fonts' );
check( ! Used_Css::font_face_needed( 'font-family:X;unicode-range:U+0400-045F', null, true ), 'drops Cyrillic font faces' );
check( Used_Css::font_face_needed( 'font-family:X;unicode-range:U+0000-00FF', null, true ), 'keeps Latin font faces' );
check( ! Used_Css::font_face_needed( 'font-family:X;font-weight:100', array( 400, 700 ), true ), 'drops unused weights' );

echo "\n== JS minification ==\n";
$js = "// line\nvar a = 'x // y'; /* block */\nvar r = /ab+c\\/d/gi.test(a);\nvar t = `hi \${a} // nothing`;\nfunction f(){ return /x/.test(a) }\nvar d = 10 / 2 / 1;\n/*! license */\n";
$mj = Minify::js( $js );
check( false === strpos( $mj, '// line' ) && false === strpos( $mj, 'block' ), 'removes comments' );
check( false !== strpos( $mj, "'x // y'" ) && false !== strpos( $mj, '/ab+c\\/d/gi' ) && false !== strpos( $mj, '`hi ${a} // nothing`' ), 'keeps strings, regex and templates' );
check( false !== strpos( $mj, '10 / 2 / 1' ) && false !== strpos( $mj, '/*! license */' ), 'division and license' );
$tmp = sys_get_temp_dir() . '/fwp-js-test.js';
file_put_contents( $tmp, $mj );
exec( 'node --check ' . escapeshellarg( $tmp ) . ' 2>&1', $o, $code );
check( 0 === $code || 127 === $code, 'minified JS is still valid (node --check)' );

echo "\n== Full page optimization ==\n";
file_put_contents( WP_CONTENT_DIR . '/themes/t/css/style.css', ".hero{background:url(../img/bg.jpg)}.not-used{color:red}.btn{font-family:Inter}@font-face{font-family:Inter;src:url(../f/inter.woff2)}\n" . str_repeat( ".leftover-x{color:blue}\n", 50 ) );
$page = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>T</title>'
	. "<link rel='stylesheet' id='theme-css' href='" . FWP_TEST_HOME . "/wp-content/themes/t/css/style.css?ver=1' media='all' />"
	. '<script src="' . FWP_TEST_HOME . '/wp-includes/js/jquery/jquery.min.js"></script>'
	. '<script type="application/ld+json">{"@type":"Thing"}</script>'
	. '</head><body><header><img src="' . FWP_TEST_HOME . '/logo.png" width="120" height="40" alt="logo"></header>'
	. '<main><div class="hero"><img src="' . FWP_TEST_HOME . '/banner.jpg" width="1200" height="600" loading="lazy" alt="b"><a class="btn">Book now</a></div>'
	. '<img src="' . FWP_TEST_HOME . '/a.jpg" alt="a"><img src="' . FWP_TEST_HOME . '/b.jpg" alt="b"><img src="' . FWP_TEST_HOME . '/c.jpg" alt="c">'
	. '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" width="560" height="315" title="Video"></iframe>'
	. '<iframe src="https://www.google.com/maps/embed?pb=1"></iframe>'
	. '<!-- a comment --><pre>  keep   spaces  </pre></main>'
	. '<script>jQuery(function($){ $(".btn").show(); });</script>'
	. '<script src="https://connect.facebook.net/en_US/fbevents.js"></script>'
	. '<script>!function(f){f.fbq=1}(window);fbq("init","1");</script>'
	. '</body></html>';
$out = ( new Optimizer() )->process( $page );
@mkdir( __DIR__ . '/output', 0777, true );
file_put_contents( __DIR__ . '/output/synthetic.html', $out );
check( false !== strpos( $out, 'fwp: optimized' ), 'page optimized' );
check( false !== strpos( $out, 'data-fwp-used' ) && false !== strpos( $out, '.hero{' ) && false === strpos( $out, 'leftover-x' ), 'used CSS inline, unused CSS left out' );
check( (bool) preg_match( '#<link[^>]*data-fwp-href=#', $out ), 'full CSS loads later (safety net)' );
check( false !== strpos( $out, FWP_TEST_HOME . '/wp-content/themes/t/img/bg.jpg' ), 'relative CSS URL became absolute' );
check( false !== strpos( $out, 'font-display:swap' ), 'font-display: swap' );
check( (bool) preg_match( '#<script(?=[^>]*type="fwp/delay")[^>]*data-fwp-src="[^"]*jquery\.min\.js#', $out ), 'jQuery delayed until interaction' );
check( (bool) preg_match( '#<script type="fwp/delay">jQuery#', $out ), 'inline jQuery script delayed too' );
check( false !== strpos( $out, '<script src="https://connect.facebook.net/en_US/fbevents.js"' ) && ! preg_match( '#type="fwp/delay"[^>]*>[^<]*fbq#', $out ), 'Meta pixel is NOT delayed (default)' );
check( 1 === substr_count( $out, 'id="theme-css-used"' ), 'used CSS appears only once' );
check( false !== strpos( $out, 'application/ld+json' ), 'structured data untouched' );
check( (bool) preg_match( '#<img[^>]*banner\.jpg[^>]*fetchpriority="high"#', $out ) && ! preg_match( '#<img[^>]*banner\.jpg[^>]*loading=#', $out ), 'banner: high priority, no lazy load' );
check( false !== strpos( $out, '<link rel="preload" as="image" href="' . FWP_TEST_HOME . '/banner.jpg"' ), 'banner preloaded' );
check( ! preg_match( '#<img[^>]*logo\.png[^>]*loading="lazy"#', $out ), 'logo not lazy loaded' );
check( (bool) preg_match( '#<img[^>]*c\.jpg[^>]*loading="lazy"#', $out ), 'lower images lazy loaded' );
check( false !== strpos( $out, 'data-fwp-yt=' ) && false === strpos( $out, '<iframe src="https://www.youtube.com' ), 'YouTube becomes a thumbnail' );
check( (bool) preg_match( '#<iframe[^>]*maps[^>]*loading="lazy"#', $out ), 'map lazy loaded' );
check( false === strpos( $out, 'a comment' ) && false !== strpos( $out, '<pre>  keep   spaces  </pre>' ), 'HTML minified without touching <pre>' );
check( false !== strpos( $out, 'id="fwp-loader"' ), 'loader included' );
check( false !== strpos( $out, '.elementor-invisible{visibility:visible!important}' ), 'Elementor animations visible' );

// Without JS delay: defer + inline scripts converted in the same order.
fwp_set( array( 'delay_js' => 0 ) );
$out2 = ( new Optimizer() )->process( $page );
check( (bool) preg_match( '#<script src="[^"]*jquery\.min\.js" defer>#', $out2 ), 'defer on jQuery' );
check( (bool) preg_match( '#<script src="data:text/javascript;base64,[^"]+" defer></script>#', $out2 ), 'inline script deferred in the right order' );

// Fail-safe: content that is not a page is returned untouched.
fwp_set( array() );
check( 'not html' === ( new Optimizer() )->process( 'not html' ), 'non-page content untouched' );

// Loader: valid JavaScript.
$loader = FastWP\Js::loader( array( 'delay' => true, 'css' => 'interaction', 'timeout' => 0 ) );
file_put_contents( $tmp, preg_replace( '#^<script[^>]*>|</script>$#', '', $loader ) );
$o = array();
exec( 'node --check ' . escapeshellarg( $tmp ) . ' 2>&1', $o, $code );
check( 0 === $code || 127 === $code, 'loader is valid JavaScript' . ( $code && 127 !== $code ? ': ' . implode( ' ', $o ) : '' ) );

echo "\n== Image dimensions, CDN CSS and duplicates ==\n";
// Minimal PNG header (getimagesize only reads the IHDR chunk): 1080 x 1350.
@mkdir( WP_CONTENT_DIR . '/uploads', 0777, true );
file_put_contents( WP_CONTENT_DIR . '/uploads/slide.png', "\x89PNG\r\n\x1a\n" . "\x00\x00\x00\x0dIHDR" . pack( 'NN', 1080, 1350 ) . "\x08\x02\x00\x00\x00" . "\x00\x00\x00\x00" );
$cdn_url = 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/css/all.min.css';
$GLOBALS['fwp_http_stub'][ $cdn_url ] = '@font-face{font-family:"Font Awesome 6 Brands";src:url(../webfonts/fa-brands-400.woff2)}.fab{font-family:"Font Awesome 6 Brands"}.fa-whatsapp:before{content:"\f232"}' . str_repeat( '.fa-unused-x:before{content:"x"}', 400 );
$page4 = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>T</title></head><body><main><p>text</p>'
	. '<div class="carousel"><img class="swiper-slide-image" src="' . FWP_TEST_HOME . '/wp-content/uploads/slide.png" alt="a" loading="lazy" /></div>'
	. '<img src="' . FWP_TEST_HOME . '/wp-content/uploads/slide.png" width="540" alt="b">'
	. '<link rel="stylesheet" href="' . $cdn_url . '"><a class="whatsapp"><i class="fab fa-whatsapp"></i></a>'
	. '<link rel="stylesheet" href="' . $cdn_url . '">'
	. '</main></body></html>';
$out4 = ( new Optimizer() )->process( $page4 );
check( (bool) preg_match( '#<img[^>]*class="swiper-slide-image"[^>]*width="1080"[^>]*height="1350"#', $out4 ), 'missing width/height filled from the file' );
check( (bool) preg_match( '#<img[^>]*width="540"[^>]*height="675"#', $out4 ), 'only width set: height keeps the proportion' );
check( false !== strpos( $out4, ':where(img[data-fwp-dim]){height:auto}' ), 'height:auto CSS with zero specificity' );
check( ! preg_match( '#<link[^>]*rel="stylesheet"[^>]*href="https://cdnjs#', $out4 ), 'CDN stylesheet no longer blocks rendering' );
check( false !== strpos( $out4, '.fa-whatsapp:before' ) && false === strpos( $out4, 'fa-unused-x' ), 'CDN CSS cleaned to what the page uses' );
check( false !== strpos( $out4, 'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0/webfonts/fa-brands-400.woff2' ), 'CDN font URL kept absolute' );
check( 1 === substr_count( $out4, '.fa-whatsapp:before' ), 'duplicate stylesheet removed' );
unset( $GLOBALS['fwp_http_stub'] );
// Elementor prints page/widget stylesheets at the end of <body>: their used CSS must be in <head>.
file_put_contents( WP_CONTENT_DIR . '/themes/t/css/late.css', '.hero{display:flex}.late-unused{color:red}' );
$page5 = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>T</title></head><body><header class="hero">x</header>' . str_repeat( '<p>text</p>', 50 )
	. "<link rel='stylesheet' id='late-css' href='" . FWP_TEST_HOME . "/wp-content/themes/t/css/late.css' media='all' /></body></html>";
$out5 = ( new Optimizer() )->process( $page5 );
$head_end = stripos( $out5, '</head>' );
$used_at  = strpos( $out5, 'id="late-css-used"' );
check( false !== $used_at && $used_at < $head_end, 'used CSS of a stylesheet in <body> moved to <head>' );
check( (bool) preg_match( '#<link[^>]*id="late-css"[^>]*data-fwp-href=#', substr( $out5, $head_end ) ), 'full CSS placeholder stays in its original place' );

echo "\n== wp-config.php (WP_CACHE) ==\n";
require_once FAST_WP_DIR . 'includes/class-cache.php';
$wpconfig = ABSPATH . 'wp-config.php';
file_put_contents( $wpconfig, "<?php\n// define( 'WP_CACHE', true );\ndefine( 'DB_NAME', 'x' );\nrequire_once ABSPATH . 'wp-settings.php';\ndefine( 'WP_CACHE', true );\n" );
check( FastWP\Cache::set_wp_cache( true ), 'WP_CACHE written' );
$cfgtxt = file_get_contents( $wpconfig );
check( 0 === strpos( $cfgtxt, "<?php\ndefine( 'WP_CACHE', true ); // Fast WP\n" ), 'WP_CACHE moved to the top of wp-config.php' );
check( 1 === preg_match_all( "/^define\( 'WP_CACHE'/m", $cfgtxt ), 'misplaced definition after wp-settings.php removed' );
check( false !== strpos( $cfgtxt, "// define( 'WP_CACHE', true );" ), 'commented lines left alone' );
check( FastWP\Cache::set_wp_cache( false ) && false === strpos( file_get_contents( $wpconfig ), '// Fast WP' ), 'deactivation removes only our line' );
file_put_contents( $wpconfig, "<?php\n// nothing here\n" );
check( ! FastWP\Cache::set_wp_cache( true ) && 'unexpected' === get_option( FastWP\Cache::WPCONFIG_STATUS ), 'unusual wp-config.php is not touched (reason stored)' );
unlink( $wpconfig );

echo "\n== Expired cache cleanup ==\n";
require_once FAST_WP_DIR . 'includes/class-htaccess.php';
fwp_set( array( 'cache_lifespan' => 10, 'cache_preload' => 0 ) );
$pages = FAST_WP_CACHE_DIR . '/pages';
@mkdir( $pages . '/example.com', 0777, true );
FastWP\Htaccess::write_pages_htaccess();
$old = time() - 11 * HOUR_IN_SECONDS;
foreach ( array( $pages . '/.htaccess', $pages . '/example.com/index-https.html', $pages . '/example.com/index-https.html.gz' ) as $f ) {
	file_exists( $f ) || file_put_contents( $f, 'x' );
	touch( $f, $old );
}
FastWP\Cache::cleanup_expired();
check( ! file_exists( $pages . '/example.com/index-https.html.gz' ), 'expired .gz page removed' );
check( is_file( $pages . '/.htaccess' ), 'cache folder .htaccess (gzip headers) is kept' );
unlink( $pages . '/.htaccess' );
FastWP\Cache::cleanup_expired();
check( is_file( $pages . '/.htaccess' ), 'missing cache folder .htaccess is recreated' );
fwp_set( array() );

echo "\n== Elementor desktop/mobile tops ==\n";
fwp_set( array() );
$bp_css = '<style>@media (max-width:767px){.elementor .elementor-hidden-mobile{display:none}}</style>';
$top    = function ( $desk, $mob ) use ( $bp_css ) {
	return '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>T</title>' . $bp_css . '</head><body>'
		. '<header><img src="' . FWP_TEST_HOME . '/logo.png" width="120" height="40" alt="l"></header>'
		. '<div data-elementor-type="wp-page">'
		. '<section class="elementor-element elementor-hidden-mobile e-con"><div class="e-con-inner"><div class="w">'
		. '<img fetchpriority="high" src="' . FWP_TEST_HOME . '/' . $desk . '" width="1080" height="1080" alt="d"></div></div></section>'
		. '<section class="elementor-element elementor-hidden-desktop elementor-hidden-tablet e-con"><div class="e-con-inner"><div class="w">'
		. '<img fetchpriority="high" src="' . FWP_TEST_HOME . '/' . $mob . '" width="800" height="800" alt="m"></div></div></section>'
		. '<p>t</p><img src="' . FWP_TEST_HOME . '/x1.jpg" alt="1"><img src="' . FWP_TEST_HOME . '/x2.jpg" alt="2"><img src="' . FWP_TEST_HOME . '/x3.jpg" alt="3">'
		. '</div></body></html>';
};
$o5 = ( new Optimizer() )->process( $top( 'hero.webp', 'hero.webp' ) );
check( ! preg_match( '#<img[^>]*alt="m"[^>]*loading="lazy"|<img[^>]*loading="lazy"[^>]*alt="m"#', $o5 ), 'mobile copy of the top image is not lazy loaded' );
check( 1 === preg_match_all( '#<link rel="preload" as="image"[^>]*hero\.webp#', $o5 ) && ! preg_match( '#<link rel="preload"[^>]*hero\.webp[^>]*media=#', $o5 ), 'same file on both: one preload, no media' );
check( (bool) preg_match( '#<img[^>]*x3\.jpg[^>]*loading="lazy"#', $o5 ), 'images below still lazy loaded' );
$o6 = ( new Optimizer() )->process( $top( 'desk.webp', 'mob.webp' ) );
check( (bool) preg_match( '#<link rel="preload"[^>]*desk\.webp[^>]*media="\(min-width: 768px\)"#', $o6 ), 'desktop image preloaded on desktop only' );
check( (bool) preg_match( '#<link rel="preload"[^>]*mob\.webp[^>]*media="\(max-width: 767px\)"#', $o6 ), 'mobile image preloaded on mobile only' );
check( ! preg_match( '#<img[^>]*(desk|mob)\.webp[^>]*(loading=|fetchpriority=)#', $o6 ), 'device copies: no lazy load, no competing high priority' );
$o7 = ( new Optimizer() )->process( str_replace( 'elementor-hidden-desktop elementor-hidden-tablet', 'other', $top( 'desk.webp', 'mob.webp' ) ) );
check( ! preg_match( '#<link rel="preload"[^>]*mob\.webp#', $o7 ) && (bool) preg_match( '#<link rel="preload"[^>]*desk\.webp[^>]*media="\(min-width: 768px\)"#', $o7 ), 'shared content image is not treated as the mobile top; desktop-only image preloaded on desktop only' );
check( ! preg_match( '#<img[^>]*mob\.webp[^>]*loading="lazy"#', $o7 ), 'image marked fetchpriority="high" never gets lazy load' );

echo "\n== Top section background (LCP) ==\n";
$bg_page = function ( $mobile_top, $css ) use ( $bp_css ) {
	return '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>T</title>' . $bp_css . '<style>' . $css . '</style></head><body>'
		. '<div data-elementor-type="wp-page">'
		. '<section class="elementor-element elementor-element-aaa111 elementor-hidden-mobile e-flex e-con e-parent" data-id="aaa111"><div class="e-con-inner">'
		. '<img fetchpriority="high" src="' . FWP_TEST_HOME . '/logo-top.webp" width="1080" height="1080" alt="d"></div></section>'
		. $mobile_top
		. '<section class="elementor-element elementor-element-ccc333 e-flex e-con e-parent" data-id="ccc333"><p>x</p></section>'
		. '<img src="' . FWP_TEST_HOME . '/x1.jpg" alt="1"><img src="' . FWP_TEST_HOME . '/x2.jpg" alt="2"><img src="' . FWP_TEST_HOME . '/x3.jpg" alt="3">'
		. '</div></body></html>';
};
$mob_top = '<section class="elementor-element elementor-element-bbb222 elementor-hidden-desktop elementor-hidden-tablet e-flex e-con e-parent" data-id="bbb222"><div class="e-con-inner"><h1>Title</h1></div></section>';
$bg_css  = '.elementor-9 .elementor-element.elementor-element-bbb222:not(.elementor-motion-effects-element-type-background), .elementor-9 .elementor-element.elementor-element-bbb222>.elementor-motion-effects-container>.elementor-motion-effects-layer{background-color:#111;background-image:url("' . FWP_TEST_HOME . '/retrato.webp");background-size:cover}'
	. '.elementor-element-ccc333{background-image:url(' . FWP_TEST_HOME . '/far-below.webp)}'
	. '.elementor-element-bbb222 .child{background-image:url(' . FWP_TEST_HOME . '/child.webp)}';
$o10 = ( new Optimizer() )->process( $bg_page( $mob_top, $bg_css ) );
check( (bool) preg_match( '#<link rel="preload" as="image" href="[^"]*retrato\.webp" media="\(max-width: 767px\)" fetchpriority="high">#', $o10 ), 'mobile top background preloaded, mobile only' );
check( (bool) preg_match( '#<link rel="preload"[^>]*logo-top\.webp[^>]*media="\(min-width: 768px\)"#', $o10 ), 'desktop-only top image preloaded on desktop only' );
check( false === strpos( $o10, 'far-below.webp" media' ) && ! preg_match( '#preload[^>]*(far-below|child)\.webp#', $o10 ), 'backgrounds of lower sections and child elements are not preloaded' );
$o11 = ( new Optimizer() )->process( $bg_page( $mob_top, $bg_css . '@media(max-width:767px){.elementor-9 .elementor-element.elementor-element-bbb222:not(.elementor-motion-effects-element-type-background){background-image:url("' . FWP_TEST_HOME . '/retrato-mobile.webp")}}' ) );
check( (bool) preg_match( '#preload[^>]*retrato-mobile\.webp[^>]*max-width: 767px#', $o11 ) && ! preg_match( '#preload[^>]*retrato\.webp#', $o11 ), 'mobile background from the mobile breakpoint rule wins' );
$o12 = ( new Optimizer() )->process( $bg_page( str_replace( 'data-id="bbb222"', 'data-id="bbb222" style="background-image:url(' . FWP_TEST_HOME . '/inline-bg.webp)"', $mob_top ), '' ) );
check( (bool) preg_match( '#preload[^>]*inline-bg\.webp[^>]*max-width: 767px#', $o12 ), 'background in the style attribute is found too' );
$o13 = ( new Optimizer() )->process( $bg_page( '', $bg_css ) );
check( (bool) preg_match( '#preload[^>]*far-below\.webp[^>]*max-width: 767px#', $o13 ) && ! preg_match( '#preload[^>]*retrato\.webp#', $o13 ), 'no mobile-only top: the first section shown on mobile is the mobile top' );
$o15 = ( new Optimizer() )->process( $bg_page( str_replace( '<h1>Title</h1>', '<img fetchpriority="high" src="' . FWP_TEST_HOME . '/logo-top.webp" width="1080" height="1080" alt="m"><h1>Title</h1>', $mob_top ), $bg_css ) );
check( (bool) preg_match( '#preload[^>]*retrato\.webp[^>]*max-width: 767px#', $o15 ) && 1 === preg_match_all( '#preload[^>]*logo-top\.webp#', $o15 ), 'top with a logo <img> and a background: both preloaded' );
$wrapped = str_replace(
	array( '<div data-elementor-type="wp-page">', '<section class="elementor-element elementor-element-ccc333' ),
	array( '<div data-elementor-type="wp-page"><div class="elementor-element elementor-element-wrap1 e-con-full e-con e-parent" data-id="wrap1"><div class="elementor-widget-template"><div data-elementor-type="page">', '</div></div></div><section class="elementor-element elementor-element-ccc333' ),
	$bg_page( $mob_top, $bg_css )
);
$o16 = ( new Optimizer() )->process( $wrapped );
check( (bool) preg_match( '#preload[^>]*retrato\.webp[^>]*max-width: 767px#', $o16 ), 'top inside a template wrapper container is still found' );
fwp_set( array( 'lcp_priority' => 0 ) );
$o14 = ( new Optimizer() )->process( $bg_page( $mob_top, $bg_css ) );
check( false === strpos( $o14, 'retrato.webp" media' ), 'off when "Prioritize the main image" is off' );
fwp_set( array() );

echo "\n== Never lazy load (user list) ==\n";
$ex_page = '<!DOCTYPE html><html><head><meta charset="UTF-8"><title>T</title></head><body><main><p>t</p>'
	. '<img src="' . FWP_TEST_HOME . '/a1.jpg" alt="1"><img src="' . FWP_TEST_HOME . '/a2.jpg" alt="2"><img src="' . FWP_TEST_HOME . '/a3.jpg" alt="3">'
	. '<div class="elementor-element elementor-element-533b62c7 e-con" data-id="533b62c7"><div class="w"><img src="' . FWP_TEST_HOME . '/by-elementor-id.jpg" alt="e"></div></div>'
	. '<section id="topo"><div><div><img src="' . FWP_TEST_HOME . '/by-css-id.jpg" alt="i"></div></div></section>'
	. '<div class="minha-faixa"><img src="' . FWP_TEST_HOME . '/by-class.jpg" alt="c"></div>'
	. '<img src="' . FWP_TEST_HOME . '/uploads/banner-topo-2.webp" loading="lazy" alt="f">'
	. '<img class="foto-chave" src="' . FWP_TEST_HOME . '/own-class.jpg" alt="o">'
	. '<img src="' . FWP_TEST_HOME . '/still-lazy.jpg" alt="s">'
	. '<iframe src="https://www.google.com/maps/embed?pb=2" id="mapa"></iframe><iframe src="https://www.google.com/maps/embed?pb=3"></iframe>'
	. '<div style="background-image:url(' . FWP_TEST_HOME . '/bg1.jpg)">1</div><div style="background-image:url(' . FWP_TEST_HOME . '/bg2.jpg)">2</div>'
	. '<div id="fundo" style="background-image:url(' . FWP_TEST_HOME . '/bg3.jpg)">3</div><div style="background-image:url(' . FWP_TEST_HOME . '/bg4.jpg)">4</div>'
	. '</main></body></html>';
fwp_set( array( 'lazy_exclude' => "533b62c7\n#topo\n.minha-faixa\nbanner-topo\n.foto-chave\n#mapa\n#fundo" ) );
$o8 = ( new Optimizer() )->process( $ex_page );
foreach ( array( 'by-elementor-id' => 'Elementor element ID', 'by-css-id' => 'CSS ID of a container', 'by-class' => 'class of a container', 'banner-topo-2' => 'part of the file name (removes lazy the theme added)', 'own-class' => 'class on the image itself' ) as $file => $label ) {
	check( (bool) preg_match( '#<img[^>]*' . preg_quote( $file, '#' ) . '[^>]*>#', $o8, $mm ) && false === strpos( $mm[0], 'loading=' ), 'excluded by ' . $label );
}
check( (bool) preg_match( '#<img[^>]*still-lazy\.jpg[^>]*loading="lazy"#', $o8 ), 'other images still lazy loaded' );
check( ! preg_match( '#<iframe[^>]*id="mapa"[^>]*loading=|<iframe[^>]*loading=[^>]*id="mapa"#', $o8 ) && (bool) preg_match( '#<iframe[^>]*pb=3[^>]*loading="lazy"#', $o8 ), 'iframe excluded by CSS ID, others still lazy' );
check( false !== strpos( $o8, 'bg3.jpg)' ) && false === strpos( $o8, 'data-fwp-bg="' . FWP_TEST_HOME . '/bg3.jpg' ) && false !== strpos( $o8, 'data-fwp-bg="' . FWP_TEST_HOME . '/bg4.jpg' ), 'background excluded by CSS ID, others still lazy' );
fwp_set( array() );
$o9 = ( new Optimizer() )->process( $ex_page );
check( (bool) preg_match( '#<img[^>]*by-elementor-id\.jpg[^>]*loading="lazy"#', $o9 ), 'empty list: nothing excluded' );

echo "\n== Translations ==\n";
fwp_set( array( 'language' => 'en_US' ) );
check( 'Play video' === FastWP\t( 'Play video' ), 'English is the source language' );
fwp_set( array( 'language' => 'pt_BR' ) );
check( 'Reproduzir vídeo' === FastWP\t( 'Play video' ), 'Portuguese translation' );
check( 'versão 1.2' === FastWP\t( 'version %s', '1.2' ), 'translation with placeholders' );
check( 'Unknown text' === FastWP\t( 'Unknown text' ), 'missing translation falls back to English' );
$out3 = ( new Optimizer() )->process( $page );
check( false !== strpos( $out3, 'aria-label="Reproduzir vídeo"' ), 'front-end label follows the language' );
fwp_set( array() );

echo "\nResult: {$GLOBALS['fwp_pass']} passed, {$GLOBALS['fwp_fail']} failed\n";
exit( $GLOBALS['fwp_fail'] ? 1 : 0 );
