<?php
/**
 * Maintenance page ("we'll be back soon") shown to visitors during an import, or any time
 * maintenance mode is switched on.
 *
 * The page is built ahead of time as a static HTML snapshot (images copied next to it) and
 * served through WordPress's own maintenance mode (.maintenance + wp-content/maintenance.php),
 * which runs before the database and plugins load. So it keeps working while the database is
 * being swapped or another plugin is broken. Logged-in users still see the site.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Maintenance {

	const OPTION = 'wppm_maint';
	const MARK   = 'WP Pro Migration maintenance';
	const PUBLIC = 'wppm-maintenance'; // public folder in wp-content for the snapshot and its images

	public static function init() {
		add_action( 'template_redirect', array( __CLASS__, 'template_redirect' ), 0 );
		add_action( 'admin_bar_menu', array( __CLASS__, 'admin_bar' ), 100 );
		add_action( 'admin_notices', array( __CLASS__, 'admin_notice' ) );
	}

	/* ------------------------------------------------------------------ */
	/* Settings                                                            */
	/* ------------------------------------------------------------------ */

	public static function defaults() {
		return array(
			'manual'        => false,
			'home'          => 'off', // coming soon on the front page: off | auto (while Home is still empty) | always
			'cs_heading'    => 'Coming Soon',
			'cs_message'    => 'Our new website is on its way. Stay tuned — something beautiful is coming.',
			'source'        => 'auto', // auto = Site Info, then what is typed below
			'heading'       => "We'll be back soon",
			'message'       => 'Our website is getting a fresh update. Thank you for your patience — we will be back online shortly.',
			'until'         => '', // site-local "Y-m-d\TH:i" for the countdown; empty = no countdown
			'count_label'   => 'Back online in',
			'cs_count'      => 'Launching in',
			'follow_label'  => 'Follow us',
			'contact_label' => 'For reservations, please contact us',
			'name'          => '',
			'logo'          => '',
			'bg'            => '',
			'phone'         => '',
			'email'         => '',
			'line'          => '',
			'booking'       => '',
			'socials'       => '',
			'accent'        => '#c9a45c',
			'show_contact'  => true,
		);
	}

	public static function get() {
		$s = get_option( self::OPTION, array() );
		return array_merge( self::defaults(), is_array( $s ) ? $s : array() );
	}

	public static function save( array $s ) {
		update_option( self::OPTION, array_merge( self::defaults(), $s ), false );
	}

	/* ------------------------------------------------------------------ */
	/* Site Info                                                           */
	/* ------------------------------------------------------------------ */

	/** Image value (ID, URL or ACF array) → array( url, id ). */
	private static function image( $v ) {
		if ( is_array( $v ) ) {
			$id = isset( $v['ID'] ) ? (int) $v['ID'] : ( isset( $v['id'] ) ? (int) $v['id'] : 0 );
			$v  = $id ? $id : ( isset( $v['url'] ) ? $v['url'] : '' );
		}
		if ( is_numeric( $v ) && (int) $v > 0 ) {
			$url = wp_get_attachment_url( (int) $v );
			return array( $url ? $url : '', (int) $v );
		}
		$v = is_string( $v ) ? trim( $v ) : '';
		if ( '' === $v ) {
			return array( '', 0 );
		}
		return array( $v, (int) attachment_url_to_postid( $v ) );
	}

	/**
	 * Facts from the site's own "Site Info": WP Pro Hotel Schema, else ACF Site Info fields,
	 * else WordPress itself (site name, custom logo). Never the admin email.
	 */
	public static function site_info() {
		$out = array(
			'name'    => '',
			'logo'    => '',
			'bg'      => '',
			'phone'   => '',
			'email'   => '',
			'line'    => '',
			'booking' => '',
			'socials' => array(),
			'from'    => '',
		);
		try {
			if ( class_exists( 'WPPHI_Source' ) ) {
				$map = array(
					'name'        => 'name',
					'logo'        => 'logo',
					'image'       => 'bg',
					'phone'       => 'phone',
					'email'       => 'email',
					'line_id'     => 'line',
					'booking_url' => 'booking',
				);
				foreach ( $map as $k => $to ) {
					$v = WPPHI_Source::hotel( $k );
					if ( is_string( $v ) && '' !== trim( $v ) ) {
						$out[ $to ] = trim( $v );
					}
				}
				$same = WPPHI_Source::hotel( 'same_as' );
				if ( is_string( $same ) && '' !== $same ) {
					$out['socials'] = array_values( array_filter( array_map( 'trim', explode( "\n", $same ) ) ) );
				}
				$out['from'] = 'WP Pro Hotel Schema (Site Info)';
			} elseif ( function_exists( 'get_field' ) ) {
				$acf = array(
					'name'    => 'site_name',
					'logo'    => 'site_logo',
					'bg'      => 'site_default_image',
					'phone'   => 'site_phone_number',
					'email'   => 'site_email_1',
					'line'    => 'site_line_chat_url',
					'booking' => 'default_booking_url',
				);
				$found = false;
				foreach ( $acf as $to => $field ) {
					$v = get_field( $field, 'option' );
					if ( in_array( $to, array( 'logo', 'bg' ), true ) ) {
						list( $v ) = self::image( $v );
					}
					if ( is_string( $v ) && '' !== trim( $v ) ) {
						$out[ $to ] = trim( $v );
						$found      = true;
					}
				}
				foreach ( array( 'site_facebook_url', 'site_instagram_url', 'site_tiktok_url', 'site_youtube_url', 'site_tripadvisor_url' ) as $field ) {
					$v = get_field( $field, 'option' );
					if ( is_string( $v ) && preg_match( '#^https?://#i', $v ) ) {
						$out['socials'][] = $v;
						$found            = true;
					}
				}
				if ( $found ) {
					$out['from'] = 'ACF Site Info';
				}
			}
		} catch ( Throwable $e ) {
			$out['from'] = '';
		}
		if ( '' === $out['name'] ) {
			$out['name'] = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
		}
		if ( '' === $out['logo'] ) {
			$logo_id = (int) get_theme_mod( 'custom_logo' );
			if ( $logo_id ) {
				$out['logo'] = (string) wp_get_attachment_image_url( $logo_id, 'full' );
			}
		}
		return $out;
	}

	/** What the page will show: typed values first (when filled in), then Site Info. */
	public static function info() {
		$s    = self::get();
		$site = self::site_info();
		$pick = function ( $key ) use ( $s, $site ) {
			return '' !== trim( (string) $s[ $key ] ) ? trim( (string) $s[ $key ] ) : ( is_string( $site[ $key ] ) ? $site[ $key ] : '' );
		};
		$socials = array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n]+/', (string) $s['socials'] ) ) ) );
		return array(
			'name'    => $pick( 'name' ),
			'logo'    => $pick( 'logo' ),
			'bg'      => $pick( 'bg' ),
			'phone'   => $pick( 'phone' ),
			'email'   => $pick( 'email' ),
			'line'    => $pick( 'line' ),
			'booking' => $pick( 'booking' ),
			'socials' => $socials ? $socials : $site['socials'],
		);
	}

	/* ------------------------------------------------------------------ */
	/* Page                                                                */
	/* ------------------------------------------------------------------ */

	private static function social_kind( $url ) {
		$host = strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) );
		foreach ( array( 'facebook', 'instagram', 'tiktok', 'youtube', 'tripadvisor', 'linkedin', 'line', 'pinterest', 'weibo' ) as $k ) {
			if ( false !== strpos( $host, $k ) || ( 'line' === $k && false !== strpos( $host, 'lin.ee' ) ) ) {
				return $k;
			}
		}
		if ( false !== strpos( $host, 'youtu.be' ) ) {
			return 'youtube';
		}
		if ( false !== strpos( $host, 'twitter' ) || 'x.com' === preg_replace( '/^www\./', '', $host ) ) {
			return 'x';
		}
		return 'link';
	}

	/** Small, simple line icons (24×24, currentColor). */
	private static function icon( $kind ) {
		$p = array(
			'facebook'    => '<path d="M14 8h3V4h-3a4 4 0 0 0-4 4v3H7v4h3v6h4v-6h3l1-4h-4V8.5a.5.5 0 0 1 .5-.5z" fill="currentColor" stroke="none"/>',
			'instagram'   => '<rect x="3.5" y="3.5" width="17" height="17" rx="5"/><circle cx="12" cy="12" r="4"/><circle cx="17.3" cy="6.7" r="1" fill="currentColor" stroke="none"/>',
			'tiktok'      => '<path d="M14 4v10.5a3.5 3.5 0 1 1-3.5-3.5"/><path d="M14 4c.4 2.6 2.2 4.4 5 4.6"/>',
			'youtube'     => '<rect x="2.5" y="5.5" width="19" height="13" rx="4"/><path d="M10 9.2v5.6l4.8-2.8z" fill="currentColor" stroke="none"/>',
			'tripadvisor' => '<circle cx="7" cy="13" r="3.5"/><circle cx="17" cy="13" r="3.5"/><circle cx="7" cy="13" r="1" fill="currentColor" stroke="none"/><circle cx="17" cy="13" r="1" fill="currentColor" stroke="none"/><path d="M3.5 9.5C6 7 9 6.2 12 6.2s6 .8 8.5 3.3M12 6.2 12 9"/>',
			'linkedin'    => '<rect x="3.5" y="3.5" width="17" height="17" rx="3"/><path d="M8 10.5V16M8 7.8v.1M11.5 16v-5.5M11.5 13c0-1.7 1-2.6 2.3-2.6S16 11.2 16 13v3"/>',
			'line'        => '<path d="M12 4C7.3 4 3.5 7 3.5 10.8c0 3.4 3 6.2 7 6.7.3.1.6.3.6.8l-.2 1.7c0 .4.3.6.7.4 2.9-1.6 8.9-5.2 8.9-9.6C20.5 7 16.7 4 12 4z"/>',
			'pinterest'   => '<circle cx="12" cy="12" r="8.5"/><path d="M11 20l1.6-7M10 12.5c-.6-2.6 1-4.8 3.2-4.8 2 0 3 1.4 2.6 3.4-.4 2-1.6 3.2-2.9 3.2-.9 0-1.5-.6-1.4-1.4"/>',
			'weibo'       => '<ellipse cx="10.5" cy="14" rx="7" ry="5"/><path d="M15.5 5.5a4.5 4.5 0 0 1 4.5 5M15.8 8.3a1.8 1.8 0 0 1 1.7 2"/>',
			'x'           => '<path d="M4.5 4.5l15 15M19.5 4.5l-15 15"/>',
			'link'        => '<circle cx="12" cy="12" r="8.5"/><path d="M3.5 12h17M12 3.5c2.4 2.4 3.5 5.2 3.5 8.5S14.4 18.1 12 20.5M12 3.5C9.6 5.9 8.5 8.7 8.5 12s1.1 6.1 3.5 8.5"/>',
			'phone'       => '<path d="M6.6 3.5h2.6l1.4 4-2 1.3a11 11 0 0 0 6.6 6.6l1.3-2 4 1.4v2.6a1.6 1.6 0 0 1-1.7 1.6A16.5 16.5 0 0 1 5 5.2 1.6 1.6 0 0 1 6.6 3.5z"/>',
			'email'       => '<rect x="3" y="5.5" width="18" height="13" rx="2"/><path d="M3.5 7l8.5 6 8.5-6"/>',
			'booking'     => '<rect x="3.5" y="5" width="17" height="15" rx="2"/><path d="M3.5 9.5h17M8 3v4M16 3v4M8.5 14.5l2.3 2.2 4.7-4.7"/>',
		);
		return '<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ( isset( $p[ $kind ] ) ? $p[ $kind ] : $p['link'] ) . '</svg>';
	}

	private static function link_for( $kind, $value ) {
		$value = trim( (string) $value );
		if ( 'phone' === $kind ) {
			$first = preg_split( '/[,;\/]/', $value );
			return 'tel:' . preg_replace( '/[^0-9+]/', '', str_replace( '(0)', '', $first[0] ) );
		}
		if ( 'email' === $kind ) {
			return 'mailto:' . $value;
		}
		if ( 'line' === $kind && ! preg_match( '#^https?://#i', $value ) ) {
			return 'https://line.me/R/ti/p/@' . rawurlencode( ltrim( $value, '@' ) );
		}
		return preg_match( '#^https?://#i', $value ) ? $value : 'https://' . $value;
	}

	/** Countdown end as a UTC timestamp, or 0. */
	public static function until_ts( $s = null ) {
		$s = $s ? $s : self::get();
		if ( empty( $s['until'] ) ) {
			return 0;
		}
		try {
			$d = new DateTimeImmutable( $s['until'], wp_timezone() );
			return $d->getTimestamp() > time() ? $d->getTimestamp() : 0;
		} catch ( Exception $e ) {
			return 0;
		}
	}

	/**
	 * The page as one self-contained HTML document.
	 *
	 * @param array $img optional image URLs to use instead of the originals (the snapshot's copies).
	 */
	public static function render( array $img = array(), $context = 'maintenance' ) {
		$s     = self::get();
		if ( 'coming' === $context ) {
			$s['heading'] = $s['cs_heading'];
			$s['message']     = $s['cs_message'];
			$s['count_label'] = $s['cs_count'];
		}
		$i     = self::info();
		$logo  = isset( $img['logo'] ) ? $img['logo'] : $i['logo'];
		$bg    = isset( $img['bg'] ) ? $img['bg'] : $i['bg'];
		$until = self::until_ts( $s );
		$acc   = preg_match( '/^#[0-9a-f]{3,8}$/i', $s['accent'] ) ? $s['accent'] : '#c9a45c';
		$name  = $i['name'];
		$lang  = str_replace( '_', '-', get_locale() );

		$contacts = array();
		if ( $s['show_contact'] ) {
			foreach ( array( 'phone', 'email', 'line', 'booking' ) as $k ) {
				if ( '' !== $i[ $k ] ) {
					$label      = 'booking' === $k ? 'Book online' : ( 'line' === $k ? 'LINE' : $i[ $k ] );
					$contacts[] = array( $k, self::link_for( $k, $i[ $k ] ), $label );
				}
			}
		}

		ob_start();
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( $lang ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?php echo esc_html( $s['heading'] . ( $name ? ' — ' . $name : '' ) ); ?></title>
<!-- <?php echo esc_html( self::MARK ); ?> -->
<link rel="preconnect" href="https://fonts.googleapis.com"><link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Cormorant+Garamond:wght@500;600&family=Prompt:wght@300;400;500&display=swap" rel="stylesheet">
<style>
*{box-sizing:border-box;margin:0;padding:0}
:root{--acc:<?php echo esc_html( $acc ); ?>}
html,body{height:100%}
body{font-family:Prompt,system-ui,-apple-system,"Segoe UI",sans-serif;font-weight:300;color:#fff;background:#0f1a24;-webkit-font-smoothing:antialiased}
.wrap{position:relative;min-height:100%;display:flex;flex-direction:column;overflow:hidden}
.bg{position:fixed;inset:0;z-index:0;background:<?php echo $bg ? 'url(' . esc_url( $bg ) . ') center/cover no-repeat' : 'radial-gradient(1200px 700px at 80% 0%,#2d4a63 0%,transparent 60%),radial-gradient(900px 600px at 0% 100%,#3a2f22 0%,transparent 60%),#101b26'; ?>;transform:scale(1.06);animation:zoom 24s ease-out forwards}
.bg:after{content:"";position:absolute;inset:0;background:linear-gradient(180deg,rgba(8,14,22,.55) 0%,rgba(8,14,22,.45) 45%,rgba(8,14,22,.8) 100%)}
@keyframes zoom{to{transform:scale(1)}}
header,main,footer{position:relative;z-index:1}
header{padding:28px 6vw;display:flex;justify-content:center}
.logo img{max-height:84px;max-width:220px;display:block;filter:drop-shadow(0 2px 10px rgba(0,0,0,.35))}
.logo span{font-family:"Cormorant Garamond",Georgia,serif;font-size:30px;letter-spacing:.04em}
main{flex:1;display:flex;flex-direction:column;align-items:center;justify-content:center;text-align:center;padding:24px 6vw 40px}
.eyebrow{display:inline-flex;align-items:center;gap:10px;font-size:13px;letter-spacing:.28em;text-transform:uppercase;color:var(--acc);margin-bottom:18px}
.eyebrow:before,.eyebrow:after{content:"";width:34px;height:1px;background:var(--acc);opacity:.8}
h1{font-family:"Cormorant Garamond",Georgia,serif;font-weight:500;font-size:clamp(40px,7vw,86px);line-height:1.02;letter-spacing:.01em;max-width:14ch;text-shadow:0 2px 24px rgba(0,0,0,.35)}
.msg{margin-top:20px;max-width:560px;font-size:clamp(15px,1.6vw,18px);line-height:1.7;color:rgba(255,255,255,.86)}
.count-label{margin-top:42px;font-size:13px;letter-spacing:.24em;text-transform:uppercase;color:rgba(255,255,255,.75)}
.count{display:flex;gap:14px;margin-top:16px;justify-content:center;flex-wrap:wrap}
.count div{width:104px;padding:16px 0 12px;border:1px solid rgba(255,255,255,.22);background:rgba(255,255,255,.07);backdrop-filter:blur(6px);-webkit-backdrop-filter:blur(6px);border-radius:12px}
.count b{display:block;font-family:"Cormorant Garamond",Georgia,serif;font-weight:600;font-size:46px;line-height:1}
.count small{display:block;margin-top:8px;font-size:11px;letter-spacing:.2em;text-transform:uppercase;color:rgba(255,255,255,.7)}
.dots{margin-top:40px;display:flex;gap:10px}
.dots i{width:9px;height:9px;border-radius:50%;background:var(--acc);animation:pulse 1.4s infinite ease-in-out}
.dots i:nth-child(2){animation-delay:.2s}.dots i:nth-child(3){animation-delay:.4s}
@keyframes pulse{0%,80%,100%{opacity:.25;transform:scale(.8)}40%{opacity:1;transform:scale(1)}}
.contact{margin-top:42px}
.contact p{font-size:13px;letter-spacing:.08em;color:rgba(255,255,255,.75)}
.chips{display:flex;flex-wrap:wrap;gap:10px;justify-content:center;margin-top:14px}
.chips a{display:inline-flex;align-items:center;gap:8px;padding:10px 16px;border-radius:999px;border:1px solid rgba(255,255,255,.25);color:#fff;text-decoration:none;font-size:14px;background:rgba(0,0,0,.18);transition:.2s}
.chips a:hover{border-color:var(--acc);background:var(--acc);color:#111}
.follow{margin-top:34px;display:flex;align-items:center;gap:14px;flex-wrap:wrap;justify-content:center}
.follow span{font-size:13px;letter-spacing:.2em;text-transform:uppercase;color:rgba(255,255,255,.75)}
.follow a{width:42px;height:42px;display:inline-flex;align-items:center;justify-content:center;border-radius:50%;border:1px solid rgba(255,255,255,.3);color:#fff;transition:.2s}
.follow a:hover{background:var(--acc);border-color:var(--acc);color:#111;transform:translateY(-2px)}
footer{padding:22px 6vw 28px;text-align:center;font-size:12.5px;color:rgba(255,255,255,.6);letter-spacing:.04em}
.fade{opacity:0;transform:translateY(14px);animation:up .9s ease forwards}
.d1{animation-delay:.1s}.d2{animation-delay:.25s}.d3{animation-delay:.4s}.d4{animation-delay:.55s}.d5{animation-delay:.7s}
@keyframes up{to{opacity:1;transform:none}}
@media (max-width:560px){.count{gap:8px}.count div{width:74px;padding:12px 0 10px}.count b{font-size:34px}header{padding-top:22px}.logo img{max-height:64px}}
@media (prefers-reduced-motion:reduce){*{animation:none!important}.fade{opacity:1;transform:none}.bg{transform:none}}
</style>
</head>
<body>
<div class="wrap">
	<div class="bg"></div>
	<header class="fade">
		<div class="logo"><?php echo $logo ? '<img src="' . esc_url( $logo ) . '" alt="' . esc_attr( $name ) . '">' : '<span>' . esc_html( $name ) . '</span>'; ?></div>
	</header>
	<main>
		<div class="eyebrow fade d1"><?php echo esc_html( $name ? $name : 'Maintenance' ); ?></div>
		<h1 class="fade d2"><?php echo esc_html( $s['heading'] ); ?></h1>
		<?php if ( '' !== trim( $s['message'] ) ) : ?><p class="msg fade d3"><?php echo nl2br( esc_html( $s['message'] ) ); ?></p><?php endif; ?>
		<?php if ( $until ) : ?>
			<p class="count-label fade d4"><?php echo esc_html( $s['count_label'] ); ?></p>
			<div class="count fade d4" id="count" data-until="<?php echo (int) $until; ?>">
				<div><b data-u="d">00</b><small>Days</small></div>
				<div><b data-u="h">00</b><small>Hours</small></div>
				<div><b data-u="m">00</b><small>Minutes</small></div>
				<div><b data-u="s">00</b><small>Seconds</small></div>
			</div>
		<?php else : ?>
			<div class="dots fade d4" aria-hidden="true"><i></i><i></i><i></i></div>
		<?php endif; ?>
		<?php if ( $contacts ) : ?>
			<div class="contact fade d5">
				<?php if ( '' !== trim( $s['contact_label'] ) ) : ?><p><?php echo esc_html( $s['contact_label'] ); ?></p><?php endif; ?>
				<div class="chips">
					<?php foreach ( $contacts as $c ) : ?>
						<a href="<?php echo esc_url( $c[1], array( 'http', 'https', 'tel', 'mailto' ) ); ?>" <?php echo in_array( $c[0], array( 'line', 'booking' ), true ) ? 'target="_blank" rel="noopener"' : ''; ?>><?php echo self::icon( 'line' === $c[0] ? 'line' : $c[0] ); // phpcs:ignore ?><?php echo esc_html( $c[2] ); ?></a>
					<?php endforeach; ?>
				</div>
			</div>
		<?php endif; ?>
		<?php if ( $i['socials'] ) : ?>
			<div class="follow fade d5">
				<span><?php echo esc_html( $s['follow_label'] ); ?></span>
				<?php foreach ( array_slice( $i['socials'], 0, 8 ) as $url ) : ?>
					<?php $kind = self::social_kind( $url ); ?>
					<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener" aria-label="<?php echo esc_attr( ucfirst( $kind ) ); ?>"><?php echo self::icon( $kind ); // phpcs:ignore ?></a>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	</main>
	<footer>&copy; <?php echo esc_html( gmdate( 'Y' ) . ( $name ? ' ' . $name : '' ) ); ?>. All rights reserved.</footer>
</div>
<?php if ( $until ) : ?>
<script>
(function(){var el=document.getElementById('count');if(!el)return;var end=parseInt(el.getAttribute('data-until'),10)*1000;
function pad(n){return(n<10?'0':'')+n}
function tick(){var t=Math.max(0,end-Date.now()),s=Math.floor(t/1000);
var v={d:Math.floor(s/86400),h:Math.floor(s%86400/3600),m:Math.floor(s%3600/60),s:s%60};
for(var k in v){var b=el.querySelector('[data-u="'+k+'"]');if(b)b.textContent=pad(v[k]);}
if(t<=0){clearInterval(timer);setTimeout(function(){location.reload()},15000);}}
var timer=setInterval(tick,1000);tick();})();
</script>
<?php else : ?>
<script>setTimeout(function(){location.reload()},120000);</script>
<?php endif; ?>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}

	/* ------------------------------------------------------------------ */
	/* Snapshot + WordPress maintenance mode                               */
	/* ------------------------------------------------------------------ */

	public static function public_dir() {
		return trailingslashit( WP_CONTENT_DIR ) . self::PUBLIC;
	}

	public static function public_url() {
		return trailingslashit( content_url() ) . self::PUBLIC;
	}

	public static function flag() {
		return WPPM_Storage::backups_dir() . '/maintenance.flag';
	}

	/** Local file of an image URL (a smaller size when WordPress has one), or ''. */
	private static function local_file( $url, $size ) {
		if ( '' === $url ) {
			return '';
		}
		$id = (int) attachment_url_to_postid( $url );
		if ( $id ) {
			$src = wp_get_attachment_image_src( $id, $size );
			if ( $src && ! empty( $src[0] ) ) {
				$url = $src[0];
			}
		}
		$up = wp_get_upload_dir();
		if ( 0 === strpos( $url, $up['baseurl'] ) ) {
			$file = $up['basedir'] . substr( rawurldecode( $url ), strlen( $up['baseurl'] ) );
			return is_file( $file ) ? $file : '';
		}
		if ( 0 === strpos( $url, content_url() ) ) {
			$file = WP_CONTENT_DIR . substr( rawurldecode( $url ), strlen( content_url() ) );
			return is_file( $file ) ? $file : '';
		}
		return '';
	}

	/**
	 * Builds the static page with copies of its images, so it does not depend on the
	 * database or on files an import may replace.
	 */
	public static function build_snapshot() {
		$dir = self::public_dir();
		if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
			return false;
		}
		$i   = self::info();
		$img = array();
		foreach ( array( 'logo' => 'medium_large', 'bg' => '2048x2048' ) as $k => $size ) {
			$file = self::local_file( $i[ $k ], $size );
			if ( $file ) {
				$ext  = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
				$dest = $dir . '/' . $k . '.' . preg_replace( '/[^a-z0-9]/', '', $ext );
				foreach ( (array) glob( $dir . '/' . $k . '.*' ) as $old ) {
					@unlink( $old ); // phpcs:ignore
				}
				if ( @copy( $file, $dest ) ) { // phpcs:ignore
					$img[ $k ] = self::public_url() . '/' . basename( $dest ) . '?v=' . time();
				}
			}
		}
		$html = self::render( $img );
		@file_put_contents( $dir . '/index.html', $html ); // phpcs:ignore
		@file_put_contents( $dir . '/index.php', "<?php\n// Silence is golden.\n" ); // phpcs:ignore
		return is_file( $dir . '/index.html' );
	}

	private static function dropin() {
		return trailingslashit( WP_CONTENT_DIR ) . 'maintenance.php';
	}

	private static function dotfile() {
		return ABSPATH . '.maintenance';
	}

	private static function is_ours( $file ) {
		return is_file( $file ) && false !== strpos( (string) @file_get_contents( $file, false, null, 0, 600 ), self::MARK ); // phpcs:ignore
	}

	/** Writes .maintenance and the maintenance.php drop-in. Returns false when WordPress's files can't be used. */
	private static function install_wp_mode() {
		$dot  = self::dotfile();
		$drop = self::dropin();
		if ( is_file( $dot ) && ! self::is_ours( $dot ) ) {
			return false; // WordPress itself is updating; don't interfere.
		}
		if ( is_file( $drop ) && ! self::is_ours( $drop ) ) {
			@rename( $drop, $drop . '.wppm-bak' ); // phpcs:ignore -- restored when maintenance ends.
		}
		$html = var_export( self::public_dir() . '/index.html', true ); // phpcs:ignore
		$flag = var_export( self::flag(), true ); // phpcs:ignore
		$drop_php = "<?php\n// " . self::MARK . " page. Removed automatically when maintenance ends.\n"
			. "if ( ! headers_sent() ) {\n\theader( 'HTTP/1.1 503 Service Unavailable' );\n\theader( 'Retry-After: 600' );\n\theader( 'Content-Type: text/html; charset=utf-8' );\n\theader( 'Cache-Control: no-store' );\n}\n"
			. "if ( is_file( {$html} ) ) {\n\treadfile( {$html} );\n} else {\n\techo '<!DOCTYPE html><meta charset=\"utf-8\"><title>Maintenance</title><p style=\"font:18px sans-serif;text-align:center;margin-top:20vh\">We&rsquo;ll be back soon.</p>';\n}\n";
		$dot_php = "<?php\n// " . self::MARK . " mode. Removed automatically when the import or maintenance mode ends.\n"
			. "\$upgrading = 0;\n"
			. "\$wppm_flag = {$flag};\n"
			. "clearstatcache( true, \$wppm_flag );\n"
			. "if ( PHP_SAPI !== 'cli' && is_file( \$wppm_flag ) ) {\n"
			. "\t\$wppm_mode = trim( (string) @file_get_contents( \$wppm_flag ) );\n"
			. "\t\$wppm_uri  = isset( \$_SERVER['REQUEST_URI'] ) ? (string) \$_SERVER['REQUEST_URI'] : '';\n"
			. "\t\$wppm_skip = (bool) preg_match( '#/wp-(admin|login\\.php|cron\\.php|json)|rest_route=|wppm_maintenance_preview#', \$wppm_uri );\n"
			. "\tforeach ( array_keys( \$_COOKIE ) as \$wppm_c ) {\n\t\tif ( 0 === strpos( \$wppm_c, 'wordpress_logged_in_' ) ) {\n\t\t\t\$wppm_skip = true;\n\t\t}\n\t}\n"
			. "\t// An import that stopped making progress for an hour no longer keeps the site closed.\n"
			. "\tif ( ! \$wppm_skip && ( 0 === strpos( \$wppm_mode, 'manual' ) || time() - (int) @filemtime( \$wppm_flag ) < 3600 ) ) {\n\t\t\$upgrading = time();\n\t}\n"
			. "}\n";
		$ok = false !== @file_put_contents( $drop, $drop_php ); // phpcs:ignore
		$ok = $ok && false !== @file_put_contents( $dot, $dot_php ); // phpcs:ignore
		if ( ! $ok ) {
			self::remove_wp_mode();
		}
		return $ok;
	}

	private static function remove_wp_mode() {
		$dot  = self::dotfile();
		$drop = self::dropin();
		if ( self::is_ours( $dot ) ) {
			@unlink( $dot ); // phpcs:ignore
		}
		if ( self::is_ours( $drop ) ) {
			@unlink( $drop ); // phpcs:ignore
		}
		if ( ! is_file( $drop ) && is_file( $drop . '.wppm-bak' ) ) {
			@rename( $drop . '.wppm-bak', $drop ); // phpcs:ignore
		}
	}

	/**
	 * Closes the site to visitors.
	 *
	 * @param string $mode 'import' (ends by itself if the import stalls) or 'manual'.
	 */
	public static function activate( $mode ) {
		WPPM_Storage::ensure_dirs();
		self::build_snapshot();
		$current = is_file( self::flag() ) ? trim( (string) @file_get_contents( self::flag() ) ) : ''; // phpcs:ignore
		$s       = self::get();
		$manual  = 'manual' === $mode || 0 === strpos( $current, 'manual' ) || ! empty( $s['manual'] );
		$value   = $manual ? ( 'import' === $mode ? 'manual+import' : 'manual' ) : 'import';
		@file_put_contents( self::flag(), $value ); // phpcs:ignore
		return self::install_wp_mode();
	}

	/** Keeps an import's maintenance alive (called on every import step). */
	public static function touch() {
		if ( is_file( self::flag() ) ) {
			@touch( self::flag() ); // phpcs:ignore
		}
	}

	/** Opens the site again — unless manual maintenance mode is still switched on. */
	public static function deactivate( $mode ) {
		$s = self::get();
		if ( 'import' === $mode && $s['manual'] ) {
			@file_put_contents( self::flag(), 'manual' ); // phpcs:ignore
			self::install_wp_mode();
			return;
		}
		@unlink( self::flag() ); // phpcs:ignore
		self::remove_wp_mode();
	}

	/** Is the page currently shown to visitors? */
	public static function is_on() {
		$flag = self::flag();
		if ( ! is_file( $flag ) ) {
			return false;
		}
		$mode = trim( (string) @file_get_contents( $flag ) ); // phpcs:ignore
		return 0 === strpos( $mode, 'manual' ) || filemtime( $flag ) > time() - HOUR_IN_SECONDS;
	}

	/** Applies the "maintenance mode" switch after settings are saved. */
	public static function sync_manual() {
		$s = self::get();
		if ( $s['manual'] ) {
			self::activate( 'manual' );
			return;
		}
		$flag = self::flag();
		$mode = is_file( $flag ) ? trim( (string) @file_get_contents( $flag ) ) : ''; // phpcs:ignore
		if ( 'manual+import' === $mode ) {
			@file_put_contents( $flag, 'import' ); // phpcs:ignore
			self::build_snapshot();
		} elseif ( 'manual' === $mode ) {
			self::deactivate( 'manual' );
		} elseif ( is_file( self::public_dir() . '/index.html' ) ) {
			self::build_snapshot(); // keep the stored page up to date for the next import.
		}
	}

	/* ------------------------------------------------------------------ */
	/* Front end fallback, preview, admin hints                            */
	/* ------------------------------------------------------------------ */

	/**
	 * Preview for admins, and a fallback when WordPress's maintenance files could not be written
	 * (the page is then served by this plugin instead).
	 */
	public static function template_redirect() {
		if ( isset( $_GET['wppm_maintenance_preview'] ) && current_user_can( 'manage_options' ) ) { // phpcs:ignore
			nocache_headers();
			header( 'Content-Type: text/html; charset=utf-8' );
			echo self::render(); // phpcs:ignore -- full page, escaped inside.
			exit;
		}
		if ( isset( $_GET['wppm_coming_soon_preview'] ) && current_user_can( 'manage_options' ) ) { // phpcs:ignore
			nocache_headers();
			header( 'Content-Type: text/html; charset=utf-8' );
			echo self::render( array(), 'coming' ); // phpcs:ignore
			exit;
		}
		if ( is_user_logged_in() ) {
			return;
		}
		if ( ! self::is_on() ) {
			if ( self::coming_soon_now() ) {
				nocache_headers();
				header( 'Content-Type: text/html; charset=utf-8' );
				header( 'X-Robots-Tag: noindex, nofollow' );
				echo self::render( array(), 'coming' ); // phpcs:ignore
				exit;
			}
			return;
		}
		$file = self::public_dir() . '/index.html';
		status_header( 503 );
		header( 'Retry-After: 600' );
		nocache_headers();
		header( 'Content-Type: text/html; charset=utf-8' );
		if ( is_file( $file ) ) {
			readfile( $file ); // phpcs:ignore
		} else {
			echo self::render(); // phpcs:ignore
		}
		exit;
	}

	/** Should this request get the "Coming soon" page instead of the Home page? */
	public static function coming_soon_now() {
		$s = self::get();
		if ( 'always' === $s['home'] ) {
			return true; // whole site, until switched off
		}
		return 'auto' === $s['home'] && ( is_front_page() || is_home() ) && self::home_is_empty();
	}

	/**
	 * True when the Home page has nothing on it yet: an Elementor page without widgets, a page
	 * with no text or media, or a posts front page with nothing but the sample post.
	 */
	public static function home_is_empty() {
		if ( 'page' === get_option( 'show_on_front' ) && (int) get_option( 'page_on_front' ) ) {
			$id = (int) get_option( 'page_on_front' );
			if ( 'builder' === get_post_meta( $id, '_elementor_edit_mode', true ) ) {
				$data = json_decode( (string) get_post_meta( $id, '_elementor_data', true ), true );
				return ! self::has_widget( is_array( $data ) ? $data : array() );
			}
			$content = (string) get_post_field( 'post_content', $id );
			if ( preg_match( '/<(img|video|iframe|svg|picture)\b|\[[a-z_-]+/i', $content ) ) {
				return false;
			}
			$text = trim( html_entity_decode( wp_strip_all_tags( preg_replace( '/<!--.*?-->/s', '', $content ) ) ) );
			return '' === $text;
		}
		$posts = get_posts(
			array(
				'post_type'      => 'post',
				'post_status'    => 'publish',
				'posts_per_page' => 2,
				'fields'         => 'ids',
			)
		);
		if ( ! $posts ) {
			return true;
		}
		return 1 === count( $posts ) && 'hello-world' === get_post_field( 'post_name', $posts[0] );
	}

	private static function has_widget( array $elements ) {
		foreach ( $elements as $el ) {
			if ( isset( $el['elType'] ) && 'widget' === $el['elType'] ) {
				return true;
			}
			if ( ! empty( $el['elements'] ) && is_array( $el['elements'] ) && self::has_widget( $el['elements'] ) ) {
				return true;
			}
		}
		return false;
	}

	public static function admin_bar( $bar ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		if ( ! self::is_on() ) {
			$s = self::get();
			$cs = 'always' === $s['home'] || ( 'auto' === $s['home'] && self::home_is_empty() );
			if ( $cs ) {
				$bar->add_node(
					array(
						'id'    => 'wppm-coming-soon',
						'title' => '<span style="background:#dba617;color:#1d2327;padding:2px 8px;border-radius:3px">' . esc_html__( 'Coming soon ON', 'wp-pro-migration' ) . '</span>',
						'href'  => admin_url( 'admin.php?page=' . WPPM_Admin::SLUG . '#maintenance' ),
					)
				);
			}
			return;
		}
		$bar->add_node(
			array(
				'id'    => 'wppm-maintenance',
				'title' => '<span style="background:#d63638;color:#fff;padding:2px 8px;border-radius:3px">' . esc_html__( 'Maintenance ON', 'wp-pro-migration' ) . '</span>',
				'href'  => admin_url( 'admin.php?page=' . WPPM_Admin::SLUG . '#maintenance' ),
			)
		);
	}

	public static function admin_notice() {
		$s = self::get();
		if ( ! $s['manual'] || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Maintenance mode is on', 'wp-pro-migration' ) . '</strong> — ' . esc_html__( 'visitors see the maintenance page; logged-in users see the site.', 'wp-pro-migration' ) . ' <a href="' . esc_url( admin_url( 'admin.php?page=' . WPPM_Admin::SLUG . '#maintenance' ) ) . '">' . esc_html__( 'Settings', 'wp-pro-migration' ) . '</a></p></div>';
	}
}
