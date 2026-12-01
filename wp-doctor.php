<?php
/**
 * Plugin Name:       WP Doctor – Diagnóstico de Elementor
 * Description:       Revisa tu sitio y te dice qué puede estar causando fallas o lentitud (sobre todo en Elementor) y cómo corregirlo. Solo lectura: no cambia nada de tu sitio. Ve a Herramientas → WP Doctor.
 * Version:           1.2.5
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            WP Doctor
 * Update URI:        https://github.com/Hvrdscor3/wp-doctor
 * License:           GPLv2 or later
 * Text Domain:       wp-doctor
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class WPD_Doctor {

	const SLUG    = 'wp-doctor';
	const GH_REPO = 'Hvrdscor3/wp-doctor';

	/** @var array */
	private static $sections = array();

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), array( __CLASS__, 'action_link' ) );
		// Monitor ligero en el editor de Elementor (solo guarda datos en el navegador, nunca en la base de datos).
		add_action( 'elementor/editor/after_enqueue_scripts', array( __CLASS__, 'editor_monitor' ) );
		// Actualizaciones desde GitHub (mecanismo oficial de WordPress vía "Update URI").
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'gh_update' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'gh_info' ), 10, 3 );
		// Modo rastreo opcional: define('WPD_TRACE', true); en wp-config.php.
		if ( defined( 'WPD_TRACE' ) && WPD_TRACE ) {
			self::trace_start();
		}
	}

	/* ------------------------------------------------------------------ */
	/* Modo rastreo: qué consulta agota la memoria                         */
	/* ------------------------------------------------------------------ */

	/** @var string */
	private static $trace_last = '';
	/** @var string|null Memoria de reserva para poder escribir el registro tras el error. */
	private static $trace_reserve = null;

	private static function trace_start() {
		self::$trace_reserve = str_repeat( ' ', 2 * 1024 * 1024 );
		add_filter( 'query', array( __CLASS__, 'trace_query' ), PHP_INT_MAX );
		register_shutdown_function( array( __CLASS__, 'trace_shutdown' ) );
	}

	/** Recuerda la última consulta y qué plugins/temas la pidieron. No modifica la consulta. */
	public static function trace_query( $q ) {
		$who = array();
		foreach ( debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS ) as $f ) {
			if ( isset( $f['file'] ) && preg_match( '#[/\\\\](plugins|mu-plugins|themes)[/\\\\]([^/\\\\]+)#', $f['file'], $m ) && self::SLUG !== $m[2] ) {
				$who[ $m[1] . '/' . $m[2] ] = true;
			}
		}
		$sql              = preg_replace( '/\s+/', ' ', substr( (string) $q, 0, 400 ) );
		self::$trace_last = $sql . ' | pedida por: ' . ( $who ? implode( ', ', array_keys( $who ) ) : 'núcleo de WordPress' );
		return $q;
	}

	public static function trace_shutdown() {
		self::$trace_reserve = null; // libera la reserva
		$e = error_get_last();
		if ( ! $e || E_ERROR !== $e['type'] || false === strpos( $e['message'], 'Allowed memory size' ) ) {
			return;
		}
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? preg_replace( '/[^A-Z]/', '', (string) $_SERVER['REQUEST_METHOD'] ) : '';
		$uri    = isset( $_SERVER['REQUEST_URI'] ) ? preg_replace( '/[^\w\-\/.?=&%]/', '', strtok( (string) $_SERVER['REQUEST_URI'], '?' ) ) : '';
		$action = isset( $_REQUEST['action'] ) ? preg_replace( '/[^\w\-]/', '', (string) $_REQUEST['action'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		error_log( 'WPD_TRACE memoria agotada | ' . $method . ' ' . $uri . ( $action ? ' (action=' . $action . ')' : '' ) . ' | última consulta: ' . self::$trace_last ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions
	}

	/* ------------------------------------------------------------------ */
	/* Actualizaciones desde GitHub                                        */
	/* ------------------------------------------------------------------ */

	/** @var string Último error al consultar GitHub. */
	private static $gh_error = '';

	/** Último release público de GitHub con un archivo wp-doctor.zip, o false. */
	private static function gh_release() {
		static $rel = null;
		if ( null !== $rel ) {
			return $rel;
		}
		$rel = false;
		$r   = wp_remote_get(
			'https://api.github.com/repos/' . self::GH_REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array( 'Accept' => 'application/vnd.github+json', 'User-Agent' => 'WP-Doctor-Updater' ),
			)
		);
		if ( is_wp_error( $r ) ) {
			self::$gh_error = $r->get_error_message();
			return $rel;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $r ) ) {
			self::$gh_error = 'GitHub respondió ' . wp_remote_retrieve_response_code( $r );
			return $rel;
		}
		$j = json_decode( wp_remote_retrieve_body( $r ), true );
		if ( empty( $j['tag_name'] ) || empty( $j['assets'] ) || ! is_array( $j['assets'] ) ) {
			return $rel;
		}
		foreach ( $j['assets'] as $a ) {
			if ( isset( $a['name'], $a['browser_download_url'] ) && 'wp-doctor.zip' === $a['name'] ) {
				$rel = array(
					'version' => ltrim( (string) $j['tag_name'], 'vV' ),
					'package' => (string) $a['browser_download_url'],
					'notes'   => isset( $j['body'] ) ? (string) $j['body'] : '',
					'date'    => isset( $j['published_at'] ) ? (string) $j['published_at'] : '',
				);
				break;
			}
		}
		return $rel;
	}

	public static function gh_update( $update, $plugin_data, $plugin_file ) {
		if ( plugin_basename( __FILE__ ) !== $plugin_file ) {
			return $update;
		}
		$rel = self::gh_release();
		if ( ! $rel ) {
			return $update;
		}
		// WordPress compara 'version' con la versión instalada y muestra "Actualizar ahora" si es mayor.
		return array(
			'slug'    => self::SLUG,
			'version' => $rel['version'],
			'url'     => 'https://github.com/' . self::GH_REPO,
			'package' => $rel['package'],
		);
	}

	public static function gh_info( $res, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $res;
		}
		$rel = self::gh_release();
		if ( ! $rel ) {
			return $res;
		}
		return (object) array(
			'name'          => 'WP Doctor – Diagnóstico de Elementor',
			'slug'          => self::SLUG,
			'version'       => $rel['version'],
			'author'        => 'WP Doctor',
			'homepage'      => 'https://github.com/' . self::GH_REPO,
			'download_link' => $rel['package'],
			'last_updated'  => $rel['date'],
			'requires'      => '5.8',
			'requires_php'  => '7.4',
			'sections'      => array(
				'description' => 'Diagnóstico de solo lectura para WordPress y Elementor. Ve a Herramientas → WP Doctor.',
				'changelog'   => nl2br( esc_html( $rel['notes'] ? $rel['notes'] : 'Sin notas.' ) ),
			),
		);
	}

	public static function menu() {
		add_management_page( 'WP Doctor', 'WP Doctor', 'manage_options', self::SLUG, array( __CLASS__, 'render' ) );
	}

	public static function action_link( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'tools.php?page=' . self::SLUG ) ) . '">Abrir diagnóstico</a>' );
		return $links;
	}

	/* ------------------------------------------------------------------ */
	/* Utilidades                                                          */
	/* ------------------------------------------------------------------ */

	private static function version() {
		if ( ! function_exists( 'get_file_data' ) ) {
			return '';
		}
		$d = get_file_data( __FILE__, array( 'v' => 'Version' ) );
		return (string) $d['v'];
	}

	private static function add( $section, $sev, $title, $detail = '', $fix = '' ) {
		self::$sections[ $section ][] = compact( 'sev', 'title', 'detail', 'fix' );
	}

	private static function bytes( $val ) {
		if ( '' === $val || null === $val || false === $val ) {
			return 0;
		}
		if ( '-1' === (string) $val ) {
			return -1;
		}
		return function_exists( 'wp_convert_hr_to_bytes' ) ? wp_convert_hr_to_bytes( $val ) : (int) $val;
	}

	private static function hr( $bytes ) {
		if ( $bytes < 0 ) {
			return 'Ilimitado';
		}
		return size_format( $bytes, $bytes >= MB_IN_BYTES ? 1 : 0 );
	}

	private static function safe( $callback ) {
		try {
			call_user_func( $callback );
		} catch ( \Throwable $e ) {
			self::add( 'Diagnóstico', 'info', 'Una revisión no se pudo completar', $e->getMessage() );
		}
	}

	/* ------------------------------------------------------------------ */
	/* Revisiones                                                          */
	/* ------------------------------------------------------------------ */

	private static function check_server() {
		$s = 'Servidor (PHP)';

		$php = PHP_VERSION;
		if ( version_compare( $php, '7.4', '<' ) ) {
			self::add( $s, 'alta', "PHP $php es muy viejo", 'Elementor y muchos plugins ya no funcionan bien con esta versión.', 'En tu panel de hosting, cambia la versión de PHP a 8.2 o superior.' );
		} elseif ( version_compare( $php, '8.2', '<' ) ) {
			self::add( $s, 'media', "PHP $php ya no recibe actualizaciones de seguridad", '', 'Cambia a PHP 8.2 o 8.3 desde tu panel de hosting (haz respaldo antes).' );
		} else {
			self::add( $s, 'ok', "PHP $php" );
		}

		$mem = self::bytes( ini_get( 'memory_limit' ) );
		if ( $mem > 0 && $mem < 256 * MB_IN_BYTES ) {
			self::add( $s, 'alta', 'memory_limit de PHP bajo: ' . self::hr( $mem ), 'Elementor recomienda al menos 256 MB.', 'Súbelo a 512 MB en la configuración de PHP de tu hosting.' );
		} else {
			self::add( $s, 'ok', 'memory_limit de PHP: ' . self::hr( $mem ) );
		}

		$wpmem = self::bytes( defined( 'WP_MEMORY_LIMIT' ) ? WP_MEMORY_LIMIT : '40M' );
		if ( $wpmem > 0 && $wpmem < 256 * MB_IN_BYTES ) {
			self::add( $s, 'media', 'Memoria de WordPress (WP_MEMORY_LIMIT) baja: ' . self::hr( $wpmem ), '', "Agrega define('WP_MEMORY_LIMIT', '512M'); en wp-config.php, debajo de <?php." );
		} else {
			self::add( $s, 'ok', 'Memoria de WordPress: ' . self::hr( $wpmem ) );
		}

		$met = (int) ini_get( 'max_execution_time' );
		if ( $met > 0 && $met < 120 ) {
			self::add( $s, 'media', "max_execution_time bajo: {$met} s", 'Guardar páginas grandes o importar plantillas puede cortarse a la mitad.', 'Súbelo a 300 en la configuración de PHP del hosting.' );
		} else {
			self::add( $s, 'ok', 'max_execution_time: ' . ( $met ? $met . ' s' : 'sin límite' ) );
		}

		$miv = (int) ini_get( 'max_input_vars' );
		if ( $miv && $miv < 3000 ) {
			self::add( $s, 'media', "max_input_vars bajo: $miv", 'Puede impedir guardar menús grandes y algunas configuraciones.', 'Súbelo a 5000 en la configuración de PHP del hosting.' );
		} else {
			self::add( $s, 'ok', "max_input_vars: $miv" );
		}

		$up   = self::bytes( ini_get( 'upload_max_filesize' ) );
		$post = self::bytes( ini_get( 'post_max_size' ) );
		if ( $post > 0 && $up > $post ) {
			self::add( $s, 'media', 'post_max_size es menor que upload_max_filesize', 'upload: ' . self::hr( $up ) . ' / post: ' . self::hr( $post ), 'post_max_size debe ser igual o mayor que upload_max_filesize.' );
		} else {
			self::add( $s, 'ok', 'Subida máxima: ' . self::hr( wp_max_upload_size() ) );
		}

		// Espacio en disco del servidor (si el hosting permite consultarlo).
		$dir   = wp_get_upload_dir()['basedir'];
		$free  = function_exists( 'disk_free_space' ) ? @disk_free_space( $dir ) : false;
		$total = function_exists( 'disk_total_space' ) ? @disk_total_space( $dir ) : false;
		if ( $free && $total ) {
			$pct  = $free / $total * 100;
			$text = 'Disco: ' . self::hr( (int) $free ) . ' libres de ' . self::hr( (int) $total ) . ' (' . round( $pct, 1 ) . ' %)';
			if ( $free < 1024 * MB_IN_BYTES || $pct < 5 ) {
				self::add( $s, 'alta', $text, 'Con el disco casi lleno fallan las subidas, el guardado de Elementor y la base de datos, muchas veces con error 500 y sin dejar registro en WordPress.', 'Libera espacio: borra respaldos viejos guardados en el servidor, videos pesados que no se usen y revisiones. En RunCloud revisa también los registros (logs) y respaldos del servidor.' );
			} elseif ( $pct < 15 ) {
				self::add( $s, 'media', $text, '', 'Libera espacio pronto: respaldos viejos, videos pesados y revisiones.' );
			} else {
				self::add( $s, 'ok', $text );
			}
		}
		foreach ( array( 'Carpeta de subidas' => $dir, 'Carpeta temporal' => get_temp_dir() ) as $label => $path ) {
			if ( ! @is_writable( $path ) ) {
				self::add( $s, 'alta', "$label sin permiso de escritura", $path, 'Corrige los permisos (755 en carpetas, propietario el usuario de la aplicación) desde RunCloud o por SFTP.' );
			}
		}

		// Funciones desactivadas en php.ini (disable_functions). En PHP 8, llamar a una provoca un error fatal (500).
		$disabled = array_filter( array_map( 'trim', explode( ',', (string) ini_get( 'disable_functions' ) ) ) );
		if ( $disabled ) {
			$needed = array( 'set_time_limit', 'ignore_user_abort', 'ini_set', 'curl_exec', 'curl_multi_exec', 'fsockopen', 'parse_ini_file', 'gzinflate' );
			$bad    = array_values( array_intersect( $needed, $disabled ) );
			if ( $bad ) {
				self::add( $s, 'alta', 'Funciones PHP desactivadas que usan WordPress y los plugins: ' . implode( ', ', $bad ), 'Cuando un plugin llama a una función desactivada, PHP se detiene con "Call to undefined function" y la página o la subida da error 500.' . "\nLista completa desactivada: " . implode( ', ', $disabled ), 'En RunCloud: Web Application → Settings (o PHP Settings) → "disable_functions": quita ' . implode( ', ', $bad ) . ' y guarda. Si no tienes acceso, pídelo a quien administra el servidor.' );
			} else {
				self::add( $s, 'info', count( $disabled ) . ' funciones PHP desactivadas', implode( ', ', $disabled ), 'Ninguna de las que suelen necesitar WordPress y los plugins comunes.' );
			}
		}

		if ( ! extension_loaded( 'gd' ) && ! extension_loaded( 'imagick' ) ) {
			self::add( $s, 'alta', 'Falta la extensión de imágenes (GD o Imagick)', 'WordPress no puede recortar ni redimensionar imágenes.', 'Actívala en el selector de extensiones PHP de tu hosting.' );
		}
		$missing = array();
		foreach ( array( 'mbstring', 'curl', 'zip', 'xml', 'json', 'openssl' ) as $ext ) {
			if ( ! extension_loaded( $ext ) ) {
				$missing[] = $ext;
			}
		}
		if ( $missing ) {
			self::add( $s, 'media', 'Faltan extensiones PHP: ' . implode( ', ', $missing ), '', 'Actívalas en el selector de extensiones PHP de tu hosting.' );
		}
	}

	private static function check_wordpress() {
		$s = 'WordPress';
		global $wp_version;

		$core = get_site_transient( 'update_core' );
		$new  = null;
		if ( $core && ! empty( $core->updates ) ) {
			foreach ( $core->updates as $u ) {
				if ( isset( $u->response ) && 'upgrade' === $u->response ) {
					$new = $u->current;
					break;
				}
			}
		}
		if ( $new ) {
			self::add( $s, 'media', "WordPress $wp_version — hay versión nueva ($new)", '', 'Haz un respaldo y actualiza en Escritorio → Actualizaciones.' );
		} else {
			self::add( $s, 'ok', "WordPress $wp_version" );
		}

		$home = get_option( 'home' );
		$site = get_option( 'siteurl' );
		if ( wp_parse_url( $home, PHP_URL_SCHEME ) !== wp_parse_url( $site, PHP_URL_SCHEME ) || wp_parse_url( $home, PHP_URL_HOST ) !== wp_parse_url( $site, PHP_URL_HOST ) ) {
			self::add( $s, 'alta', 'La dirección del sitio y la de WordPress no coinciden', "Sitio: $home\nWordPress: $site", 'En Ajustes → Generales pon las dos direcciones iguales (ambas con https://). La diferencia rompe el editor de Elementor.' );
		}
		if ( 'https' !== wp_parse_url( $home, PHP_URL_SCHEME ) ) {
			self::add( $s, 'media', 'El sitio no usa https', '', 'Activa el SSL en tu hosting y cambia las direcciones en Ajustes → Generales a https://.' );
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG && ( ! defined( 'WP_DEBUG_DISPLAY' ) || WP_DEBUG_DISPLAY ) && ini_get( 'display_errors' ) ) {
			self::add( $s, 'alta', 'Los errores PHP se muestran en pantalla', 'Los avisos se mezclan con las respuestas del editor y pueden hacer que Elementor no cargue o no guarde.', "En wp-config.php deja define('WP_DEBUG_DISPLAY', false); (o WP_DEBUG en false)." );
		}

		$tz = get_option( 'timezone_string' );
		if ( ! $tz && 0 == get_option( 'gmt_offset' ) ) {
			self::add( $s, 'info', 'Zona horaria en UTC', '', 'Elige tu ciudad en Ajustes → Generales → Zona horaria para que las fechas y publicaciones programadas salgan bien.' );
		}

		// La prueba de la API REST se hace desde el navegador (ver render()): es la misma ruta que usa
		// el editor de Elementor y no bloquea la carga de esta página.

		if ( ! defined( 'DISABLE_WP_CRON' ) || ! DISABLE_WP_CRON ) {
			$crons   = _get_cron_array();
			$overdue = 0;
			if ( is_array( $crons ) ) {
				foreach ( $crons as $ts => $hooks ) {
					if ( $ts < time() - HOUR_IN_SECONDS ) {
						$overdue += count( $hooks );
					}
				}
			}
			if ( $overdue > 10 ) {
				self::add( $s, 'media', "$overdue tareas programadas atrasadas", 'Las tareas internas (copias, limpieza, publicaciones programadas) no se están ejecutando.', 'Pide a tu hosting activar un cron real que llame a wp-cron.php cada 5–15 minutos.' );
			}
		}
	}

	/** Plugin o tema dueño de un callback (por la ruta de su archivo), o '' si es del núcleo. */
	private static function callback_owner( $cb ) {
		try {
			if ( is_string( $cb ) && false !== strpos( $cb, '::' ) ) {
				$cb = explode( '::', $cb, 2 );
			}
			if ( is_array( $cb ) && 2 === count( $cb ) ) {
				$ref = new \ReflectionMethod( is_object( $cb[0] ) ? get_class( $cb[0] ) : $cb[0], $cb[1] );
			} elseif ( $cb instanceof \Closure || is_string( $cb ) ) {
				$ref = new \ReflectionFunction( $cb );
			} elseif ( is_object( $cb ) && method_exists( $cb, '__invoke' ) ) {
				$ref = new \ReflectionMethod( $cb, '__invoke' );
			} else {
				return '';
			}
			$file = (string) $ref->getFileName();
		} catch ( \Throwable $e ) {
			return '';
		}
		if ( preg_match( '#[/\\\\](plugins|mu-plugins|themes)[/\\\\]([^/\\\\]+)#', $file, $m ) ) {
			return $m[1] . '/' . $m[2];
		}
		return '';
	}

	private static function check_updates() {
		$s = 'Actualizaciones';

		foreach ( array( 'DISALLOW_FILE_MODS' => 'impide instalar y actualizar plugins desde el escritorio', 'WP_HTTP_BLOCK_EXTERNAL' => 'bloquea las conexiones del sitio a internet (wordpress.org, GitHub)' ) as $c => $why ) {
			if ( defined( $c ) && constant( $c ) ) {
				self::add( $s, 'alta', "$c está activo en wp-config.php", "Esta constante $why.", "Quita la línea define('$c', true); de wp-config.php o ponla en false." );
			}
		}

		$t = get_site_transient( 'update_plugins' );
		if ( ! $t || empty( $t->last_checked ) ) {
			self::add( $s, 'media', 'WordPress no tiene registro de haber buscado actualizaciones de plugins', '', 'Ve a Escritorio → Actualizaciones → Comprobar de nuevo.' );
		} else {
			$ago = time() - (int) $t->last_checked;
			$txt = 'Última búsqueda de actualizaciones de plugins: hace ' . human_time_diff( (int) $t->last_checked );
			$mine = plugin_basename( __FILE__ );
			$seen = isset( $t->response[ $mine ] ) ? 'WordPress ya ve la versión ' . $t->response[ $mine ]->new_version . ' de WP Doctor.' : ( isset( $t->no_update[ $mine ] ) ? 'WP Doctor está al día según WordPress.' : 'WP Doctor no aparece en la lista de actualizaciones: la búsqueda no llega a GitHub o algo la filtra.' );
			self::add( $s, $ago > 2 * DAY_IN_SECONDS ? 'media' : 'info', $txt, $seen . ( isset( $t->response ) ? "\nPlugins con actualización según WordPress: " . count( (array) $t->response ) : '' ) );
		}

		// ¿Puede el servidor consultar wordpress.org y GitHub?
		$org = wp_remote_get( 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=elementor&request[fields][sections]=0', array( 'timeout' => 10 ) );
		if ( is_wp_error( $org ) || 200 !== (int) wp_remote_retrieve_response_code( $org ) ) {
			self::add( $s, 'alta', 'El servidor no puede consultar wordpress.org', is_wp_error( $org ) ? $org->get_error_message() : 'Código ' . wp_remote_retrieve_response_code( $org ), 'Sin esa conexión WordPress no ve actualizaciones de ningún plugin. Revisa el firewall del servidor (RunCloud/ufw) o plugins que bloqueen peticiones externas.' );
		} else {
			$info = json_decode( wp_remote_retrieve_body( $org ), true );
			if ( ! empty( $info['version'] ) && defined( 'ELEMENTOR_VERSION' ) && version_compare( $info['version'], ELEMENTOR_VERSION, '>' ) ) {
				$known = ( $t && isset( $t->response['elementor/elementor.php'] ) );
				self::add( $s, $known ? 'info' : 'alta', 'wordpress.org tiene Elementor ' . $info['version'] . ( $known ? '' : ', pero WordPress no lo muestra como actualización' ), $known ? '' : 'La conexión funciona, así que algo está ocultando las actualizaciones (mira abajo qué plugins las filtran).', $known ? '' : 'Desactiva el plugin que filtra las actualizaciones, o actualiza Elementor subiendo el zip de wordpress.org.' );
			}
		}
		$rel = self::gh_release();
		if ( $rel ) {
			self::add( $s, 'ok', 'GitHub responde: última versión de WP Doctor ' . $rel['version'] . ' (instalada ' . self::version() . ')' );
		} else {
			self::add( $s, 'alta', 'El servidor no puede consultar GitHub', self::$gh_error, 'Revisa el firewall del servidor o plugins que bloqueen peticiones externas.' );
		}

		// Plugins que se meten en el proceso de actualizaciones o en las peticiones externas.
		global $wp_filter;
		$hooks  = array( 'pre_site_transient_update_plugins', 'site_transient_update_plugins', 'pre_set_site_transient_update_plugins', 'pre_http_request', 'http_request_args', 'auto_update_plugin' );
		$owners = array();
		foreach ( $hooks as $h ) {
			if ( empty( $wp_filter[ $h ] ) || ! is_object( $wp_filter[ $h ] ) ) {
				continue;
			}
			foreach ( $wp_filter[ $h ]->callbacks as $cbs ) {
				foreach ( $cbs as $cb ) {
					$o = self::callback_owner( $cb['function'] );
					if ( $o && 'plugins/' . self::SLUG !== $o ) {
						$owners[ $o ][ $h ] = true;
					}
				}
			}
		}
		if ( $owners ) {
			$list = array();
			foreach ( $owners as $o => $hs ) {
				$list[] = '• ' . $o . ': ' . implode( ', ', array_keys( $hs ) );
			}
			self::add( $s, 'info', count( $owners ) . ' plugins intervienen en las actualizaciones o en las conexiones externas', implode( "\n", $list ), 'Es normal en plugins de pago (revisan su licencia). Si las actualizaciones no aparecen, el culpable suele estar en esta lista, sobre todo los que usan pre_http_request o site_transient_update_plugins. Desactívalos uno por uno y pulsa "Comprobar de nuevo".' );
		}
	}

	private static function check_elementor() {
		$s = 'Elementor';
		if ( ! defined( 'ELEMENTOR_VERSION' ) ) {
			self::add( $s, 'info', 'Elementor no está activo' );
			return;
		}
		$updates = get_site_transient( 'update_plugins' );
		$resp    = ( $updates && isset( $updates->response ) ) ? $updates->response : array();

		$free_new = isset( $resp['elementor/elementor.php'] ) ? $resp['elementor/elementor.php']->new_version : null;
		if ( version_compare( ELEMENTOR_VERSION, '3.20', '<' ) ) {
			self::add( $s, 'alta', 'Elementor ' . ELEMENTOR_VERSION . ' es muy viejo' . ( $free_new ? " (hay $free_new)" : '' ), 'Las versiones viejas del editor usan mucha más memoria del navegador y no están hechas para las versiones actuales de WordPress, PHP y Chrome.', 'Haz un respaldo completo y actualiza Elementor y Elementor Pro a la última versión. Si en Plugins no aparece la actualización, descarga el zip desde elementor.com o wordpress.org y súbelo.' );
		} elseif ( $free_new ) {
			self::add( $s, 'media', 'Elementor ' . ELEMENTOR_VERSION . " — hay versión nueva ($free_new)", '', 'Haz respaldo y actualiza en Plugins. Muchas fallas del editor se corrigen en versiones nuevas.' );
		} else {
			self::add( $s, 'ok', 'Elementor ' . ELEMENTOR_VERSION );
		}

		if ( defined( 'ELEMENTOR_PRO_VERSION' ) ) {
			$a = implode( '.', array_slice( explode( '.', ELEMENTOR_VERSION ), 0, 2 ) );
			$b = implode( '.', array_slice( explode( '.', ELEMENTOR_PRO_VERSION ), 0, 2 ) );
			if ( $a !== $b ) {
				self::add( $s, 'media', 'Elementor y Elementor Pro tienen versiones distintas', 'Elementor ' . ELEMENTOR_VERSION . ' / Pro ' . ELEMENTOR_PRO_VERSION, 'Actualiza los dos a la última versión para que sean compatibles.' );
			} else {
				self::add( $s, 'ok', 'Elementor Pro ' . ELEMENTOR_PRO_VERSION );
			}
		}

		self::add( $s, 'info', 'Herramientas útiles de Elementor', "• Regenerar CSS: Elementor → Herramientas → Regenerar archivos y datos.\n• Modo seguro: Elementor → Herramientas → General → Modo seguro (desactiva plugins solo en el editor).", 'Si el editor no carga, prueba primero el Modo seguro: si así funciona, el problema es otro plugin o el tema.' );
	}

	private static function check_plugins() {
		$s = 'Plugins';
		if ( ! function_exists( 'get_plugins' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$all    = get_plugins();
		$active = (array) get_option( 'active_plugins', array() );
		$slugs  = array_map( function ( $p ) { return dirname( $p ); }, $active );

		$n = count( $active );
		if ( $n > 40 ) {
			self::add( $s, 'media', "$n plugins activos", 'Muchos plugins hacen el sitio y el editor más pesados.', 'Desactiva y borra los que no uses.' );
		} else {
			self::add( $s, 'ok', "$n plugins activos" );
		}

		$updates = get_site_transient( 'update_plugins' );
		$pending = array();
		if ( $updates && ! empty( $updates->response ) ) {
			foreach ( $updates->response as $file => $u ) {
				$pending[] = ( isset( $all[ $file ]['Name'] ) ? $all[ $file ]['Name'] : $file ) . ' → ' . $u->new_version;
			}
		}
		if ( $pending ) {
			self::add( $s, 'media', count( $pending ) . ' plugins con actualización pendiente', implode( "\n", $pending ), 'Haz respaldo y actualízalos en Plugins.' );
		}

		$cache_list = array(
			'litespeed-cache' => 'LiteSpeed Cache', 'wp-rocket' => 'WP Rocket', 'w3-total-cache' => 'W3 Total Cache',
			'wp-super-cache' => 'WP Super Cache', 'wp-fastest-cache' => 'WP Fastest Cache', 'autoptimize' => 'Autoptimize',
			'sg-cachepress' => 'SiteGround Optimizer', 'wp-optimize' => 'WP-Optimize', 'hummingbird-performance' => 'Hummingbird',
			'breeze' => 'Breeze', 'nitropack' => 'NitroPack', 'perfmatters' => 'Perfmatters', 'flying-press' => 'FlyingPress',
		);
		$cache = array_values( array_intersect_key( $cache_list, array_flip( $slugs ) ) );
		if ( count( $cache ) > 1 ) {
			self::add( $s, 'alta', 'Varios plugins de caché activos a la vez', implode( ', ', $cache ), 'Deja solo uno. Dos plugins de caché/optimización chocan entre sí y pueden romper el editor.' );
		} elseif ( $cache ) {
			self::add( $s, 'info', 'Plugin de caché: ' . $cache[0], '', 'Si el editor falla, desactiva temporalmente la minificación/combinación de JavaScript y limpia la caché.' );
		}

		$builders = array_values( array_intersect_key( array( 'js_composer' => 'WPBakery', 'beaver-builder-lite-version' => 'Beaver Builder', 'bb-plugin' => 'Beaver Builder', 'divi-builder' => 'Divi Builder', 'siteorigin-panels' => 'SiteOrigin', 'brizy' => 'Brizy', 'oxygen' => 'Oxygen' ), array_flip( $slugs ) ) );
		if ( $builders && defined( 'ELEMENTOR_VERSION' ) ) {
			self::add( $s, 'media', 'Otro constructor de páginas activo junto a Elementor', implode( ', ', $builders ), 'Usar dos constructores a la vez suele causar conflictos. Desactiva el que no uses.' );
		}

		$security = array_values( array_intersect_key( array( 'wordfence' => 'Wordfence', 'better-wp-security' => 'Solid Security', 'sucuri-scanner' => 'Sucuri', 'all-in-one-wp-security-and-firewall' => 'All In One WP Security', 'ninjafirewall' => 'NinjaFirewall' ), array_flip( $slugs ) ) );
		if ( $security ) {
			self::add( $s, 'info', 'Plugin de seguridad: ' . implode( ', ', $security ), '', 'Si Elementor no guarda o da error 403, revisa si este plugin está bloqueando peticiones del editor (registro de bloqueos).' );
		}

		$inactive = count( $all ) - $n;
		if ( $inactive > 5 ) {
			self::add( $s, 'info', "$inactive plugins desactivados", '', 'Los plugins desactivados no afectan la velocidad, pero si no los usas, bórralos por seguridad.' );
		}
	}

	private static function check_database() {
		$s = 'Base de datos';
		global $wpdb;

		$revs = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'revision'" );
		if ( $revs > 2000 ) {
			self::add( $s, 'media', number_format_i18n( $revs ) . ' revisiones guardadas', 'Cada vez que guardas se crea una copia completa, incluidos los datos de Elementor.', "Limpia revisiones con WP-Optimize y limita las futuras con define('WP_POST_REVISIONS', 10); en wp-config.php." );
		} else {
			self::add( $s, 'ok', number_format_i18n( $revs ) . ' revisiones guardadas' );
		}

		// Páginas cuyas revisiones guardan más datos de Elementor: al guardar, WordPress puede cargarlas
		// todas a la memoria y agotar memory_limit (error 500 "Allowed memory size ... exhausted").
		$top = (array) $wpdb->get_results(
			"SELECT r.post_parent AS pid, COUNT(*) AS n, COALESCE(SUM(LENGTH(m.meta_value)),0) AS sz
			 FROM {$wpdb->posts} r
			 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = r.ID AND m.meta_key = '_elementor_data'
			 WHERE r.post_type = 'revision'
			 GROUP BY r.post_parent
			 ORDER BY sz DESC, n DESC
			 LIMIT 8"
		);
		if ( $top && (int) $top[0]->n > 30 ) {
			$list = array();
			$max  = 0;
			foreach ( $top as $t ) {
				$max    = max( $max, (int) $t->sz );
				$title  = get_the_title( (int) $t->pid );
				$list[] = '• ' . ( $title ? $title : '#' . $t->pid ) . ' (ID ' . (int) $t->pid . '): ' . number_format_i18n( (int) $t->n ) . ' revisiones, ' . self::hr( (int) $t->sz ) . ' de datos de Elementor';
			}
			self::add(
				$s,
				$max > 100 * MB_IN_BYTES ? 'alta' : 'media',
				'Páginas con más revisiones',
				implode( "\n", $list ),
				$max > 100 * MB_IN_BYTES
					? 'Una página con más de 100 MB en revisiones puede agotar la memoria de PHP al guardar o al abrir el historial (error 500). Haz un respaldo y borra las revisiones viejas con WP-Optimize; luego limita las futuras con WP_POST_REVISIONS.'
					: 'Borra revisiones viejas con WP-Optimize y limita las futuras con WP_POST_REVISIONS.'
			);
		}

		$autoload = (int) $wpdb->get_var( "SELECT SUM(LENGTH(option_value)) FROM {$wpdb->options} WHERE autoload IN ('yes','on','auto-on','auto')" );
		if ( $autoload > 3 * MB_IN_BYTES ) {
			self::add( $s, 'alta', 'Opciones autocargadas muy pesadas: ' . self::hr( $autoload ), 'Se cargan en cada visita y en cada petición del editor.', 'Plugins viejos dejan datos. Revisa con "Advanced Database Cleaner" o pide ayuda a soporte.' );
		} elseif ( $autoload > MB_IN_BYTES ) {
			self::add( $s, 'media', 'Opciones autocargadas: ' . self::hr( $autoload ), 'Lo ideal es menos de 1 MB.', 'Limpia datos de plugins que ya no usas.' );
		} else {
			self::add( $s, 'ok', 'Opciones autocargadas: ' . self::hr( $autoload ) );
		}
	}

	private static function check_media() {
		$s = 'Imágenes y videos';
		global $wpdb;
		// Una sola consulta en lugar de una por adjunto.
		$rows    = (array) $wpdb->get_results(
			"SELECT p.ID, p.post_mime_type AS mime, m.meta_value AS file
			 FROM {$wpdb->posts} p
			 INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_wp_attached_file'
			 WHERE p.post_type = 'attachment'
			 ORDER BY p.post_date DESC LIMIT 800"
		);
		$ids     = $rows; // solo para contar
		$basedir = wp_get_upload_dir()['basedir'];
		$heavy   = array();
		$huge    = 0;
		foreach ( $rows as $row ) {
			$file = (string) $row->file;
			if ( '' === $file ) {
				continue;
			}
			if ( ! path_is_absolute( $file ) ) {
				$file = $basedir . '/' . $file;
			}
			if ( ! @is_file( $file ) ) {
				continue;
			}
			$size = (int) @filesize( $file );
			$mime = $row->mime;
			$mime = (string) $mime;
			if ( 0 === strpos( $mime, 'video' ) ) {
				$lim = 20 * MB_IN_BYTES;
			} elseif ( 0 === strpos( $mime, 'audio' ) ) {
				$lim = 10 * MB_IN_BYTES;
			} else {
				$lim = MB_IN_BYTES;
			}
			if ( $size > $lim ) {
				$heavy[] = array( $size, basename( $file ), $mime );
				if ( $size > 5 * MB_IN_BYTES ) {
					$huge++;
				}
			}
		}
		usort( $heavy, function ( $a, $b ) { return $b[0] - $a[0]; } );
		if ( $heavy ) {
			$list = array();
			foreach ( array_slice( $heavy, 0, 10 ) as $h ) {
				$list[] = '• ' . self::hr( $h[0] ) . ' — ' . $h[1];
			}
			self::add( $s, $huge ? 'alta' : 'media', count( $heavy ) . ' archivos pesados en la biblioteca (de los ' . count( $ids ) . ' más recientes)', implode( "\n", $list ), "Imágenes: WebP de menos de 300 KB y máximo 1920 px de ancho (Squoosh, TinyPNG o ShortPixel).\nVideos: súbelos a YouTube/Vimeo o comprímelos a 1080p (HandBrake) por debajo de 15 MB.\nAudio: MP3 a 128 kbps." );
		} else {
			self::add( $s, 'ok', 'Sin archivos pesados en los ' . count( $ids ) . ' más recientes' );
		}
	}

	private static function check_errors() {
		$s     = 'Errores recientes';
		$paths = array();
		if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) && WP_DEBUG_LOG ) {
			$paths[] = WP_DEBUG_LOG;
		}
		$paths[] = WP_CONTENT_DIR . '/debug.log';
		$ini     = ini_get( 'error_log' );
		if ( $ini && path_is_absolute( $ini ) ) {
			$paths[] = $ini;
		}
		$paths[] = ABSPATH . 'error_log';
		$paths[] = ABSPATH . 'wp-admin/error_log';

		$file = null;
		foreach ( array_unique( $paths ) as $p ) {
			if ( @is_file( $p ) && @is_readable( $p ) ) {
				$file = $p;
				break;
			}
		}
		if ( ! $file ) {
			self::add( $s, 'info', 'No hay registro de errores activo', '', "Para que WP Doctor muestre errores PHP, agrega en wp-config.php:\ndefine('WP_DEBUG', true);\ndefine('WP_DEBUG_LOG', true);\ndefine('WP_DEBUG_DISPLAY', false);\nQuítalo cuando termines." );
			return;
		}

		$size = (int) @filesize( $file );
		$fh   = @fopen( $file, 'r' );
		if ( ! $fh ) {
			return;
		}
		if ( $size > 200000 ) {
			fseek( $fh, -200000, SEEK_END );
		}
		$chunk = (string) fread( $fh, 200000 );
		fclose( $fh );

		$groups = array();
		$traces = array();
		$dberr  = array();
		$tail   = array();
		foreach ( preg_split( '/\r?\n/', $chunk ) as $line ) {
			if ( false !== strpos( $line, 'WPD_TRACE' ) ) {
				$traces[] = preg_replace( '#/\S*?/wp-content/#', 'wp-content/', $line );
				continue;
			}
			if ( preg_match( '/WordPress database error (.*?) for query (.*?) made by (.*)$/', $line, $db ) ) {
				$when  = preg_match( '/^\[([^\]]+)\]/', $line, $d ) ? $d[1] : '';
				$chain = array_slice( array_map( 'trim', explode( ',', $db[3] ) ), -3 );
				$key   = $db[1];
				if ( ! isset( $dberr[ $key ] ) ) {
					$dberr[ $key ] = array( 'n' => 0, 'q' => mb_substr( preg_replace( '/\s+/', ' ', $db[2] ), 0, 160 ), 'by' => implode( ' → ', $chain ), 'last' => '' );
				}
				$dberr[ $key ]['n']++;
				$dberr[ $key ]['last'] = $when;
				continue;
			}
			if ( '' !== trim( $line ) && false === strpos( $line, 'PHP Deprecated' ) && false === strpos( $line, 'PHP Notice' ) ) {
				$tail[] = mb_substr( preg_replace( '#/\S*?/wp-content/#', 'wp-content/', $line ), 0, 300 );
			}
			if ( ! preg_match( '/PHP (Fatal error|Parse error|Warning|Deprecated|Notice)[:\s]+(.*)/', $line, $m ) ) {
				continue;
			}
			$type = $m[1];
			if ( 'Deprecated' === $type || 'Notice' === $type ) {
				continue; // ruido
			}
			$is_fatal = ( 'Warning' !== $type );
			// En los fatales se conserva el archivo y la línea (acortados); en avisos se quitan para agrupar.
			$msg    = $is_fatal ? preg_replace( '#/\S*?/wp-content/#', 'wp-content/', $m[2] ) : preg_replace( '/ in \/.*$/', '', $m[2] );
			$origin = preg_match( '#/wp-content/(plugins|themes)/([^/]+)/#', $line, $o ) ? ( 'plugins' === $o[1] ? 'plugin ' : 'tema ' ) . $o[2] : '';
			$k      = $type . $msg . $origin;
			if ( ! isset( $groups[ $k ] ) ) {
				$groups[ $k ] = array( 'type' => $type, 'msg' => mb_substr( $msg, 0, $is_fatal ? 500 : 220 ), 'origin' => $origin, 'n' => 0, 'last' => '' );
			}
			$groups[ $k ]['n']++;
			if ( preg_match( '/^\[([^\]]+)\]/', $line, $d ) ) {
				$groups[ $k ]['last'] = $d[1];
			}
		}

		if ( $dberr ) {
			$list = array();
			foreach ( array_slice( $dberr, -6, null, true ) as $msg => $e ) {
				$list[] = '• ' . mb_substr( $msg, 0, 200 ) . " (×{$e['n']}, último: {$e['last']})\n   consulta: {$e['q']}\n   desde: {$e['by']}";
			}
			self::add( $s, 'alta', count( $dberr ) . ' errores de base de datos en ' . basename( $file ), implode( "\n", $list ), 'Un error de base de datos al guardar o subir devuelve error 500. Copia este bloque: el mensaje dice la causa (tabla dañada, permisos, límite de MySQL, etc.).' );
		}
		if ( $tail ) {
			self::add( $s, 'info', 'Últimas líneas del registro', implode( "\n", array_slice( $tail, -8 ) ) );
		}

		$tracing = defined( 'WPD_TRACE' ) && WPD_TRACE;
		if ( $traces ) {
			$traces = array_slice( array_reverse( $traces ), 0, 4 );
			self::add( $s, 'alta', 'Rastreo: consulta que agotó la memoria', '• ' . implode( "\n\n• ", $traces ), 'Lo que dice "pedida por:" es el plugin o tema que provoca el error 500. Desactívalo o actualízalo y vuelve a probar.' );
		}
		if ( $tracing ) {
			self::add( $s, 'info', 'Modo rastreo activo (WPD_TRACE)', $traces ? '' : 'Todavía no se ha registrado ningún error de memoria. Repite la acción que da error 500 y vuelve a abrir esta página.', "Cuando termines, quita define('WPD_TRACE', true); de wp-config.php." );
		}
		if ( ! $groups ) {
			if ( ! $dberr && ! $traces ) {
				self::add( $s, 'ok', 'Sin errores PHP graves recientes en ' . basename( $file ), 'Si aun así hay error 500, la causa está fuera de WordPress: revisa el registro de errores del servidor (en RunCloud: Web Application → Logs).' );
			}
			return;
		}
		// Primero los fatales (son los que causan el error 500), luego por número de repeticiones.
		uasort(
			$groups,
			function ( $a, $b ) {
				$fa = 'Warning' !== $a['type'];
				$fb = 'Warning' !== $b['type'];
				if ( $fa !== $fb ) {
					return $fa ? -1 : 1;
				}
				return $b['n'] - $a['n'];
			}
		);
		$fatal   = 0;
		$lines   = array();
		$origins = array();
		foreach ( $groups as $g ) {
			if ( 'Warning' !== $g['type'] ) {
				$fatal += $g['n'];
			}
			if ( $g['origin'] ) {
				$origins[ $g['origin'] ] = true;
			}
			if ( count( $lines ) < 8 ) {
				$lines[] = "• [{$g['type']}] {$g['msg']}" . ( $g['origin'] ? " — {$g['origin']}" : '' ) . " (×{$g['n']}" . ( $g['last'] ? ", último: {$g['last']}" : '' ) . ')';
			}
		}
		self::add(
			$s,
			$fatal ? 'alta' : 'media',
			( $fatal ? "$fatal errores fatales" : 'Advertencias PHP' ) . ' en ' . basename( $file ),
			implode( "\n", $lines ) . ( $origins ? "\nOrigen: " . implode( ', ', array_keys( $origins ) ) : '' ),
			$origins ? 'Actualiza o desactiva temporalmente ese plugin/tema y vuelve a probar.' : 'Revisa qué plugin genera estos errores con el Modo seguro de Elementor.'
		);
	}

	/* ------------------------------------------------------------------ */
	/* Páginas de Elementor                                                */
	/* ------------------------------------------------------------------ */

	private static function heaviest_pages() {
		global $wpdb;
		return $wpdb->get_results(
			"SELECT p.ID, p.post_title, p.post_type, LENGTH(m.meta_value) AS size
			 FROM {$wpdb->postmeta} m
			 INNER JOIN {$wpdb->posts} p ON p.ID = m.post_id
			 WHERE m.meta_key = '_elementor_data' AND p.post_type NOT IN ('revision') AND p.post_status IN ('publish','draft','private','pending','future')
			 ORDER BY size DESC LIMIT 10"
		);
	}

	private static function analyze_page( $post_id ) {
		$post = get_post( $post_id );
		if ( ! $post ) {
			$s = "Página #$post_id";
			self::add( $s, 'info', 'No existe ninguna entrada con ese ID' );
			return $s;
		}
		$s    = 'Página: ' . ( $post->post_title ? $post->post_title : "#$post_id" );
		$data = (string) get_post_meta( $post_id, '_elementor_data', true );
		if ( '' === $data ) {
			self::add( $s, 'info', 'Esta página no está hecha con Elementor' );
			return $s;
		}

		$size    = strlen( $data );
		$elems   = substr_count( $data, '"elType"' );
		$widgets = substr_count( $data, '"elType":"widget"' );
		$hidden  = substr_count( $data, '"hide_desktop":"hidden-desktop"' ) + substr_count( $data, '"hide_tablet":"hidden-tablet"' ) + substr_count( $data, '"hide_mobile":"hidden-mobile"' );
		$bgvid   = preg_match_all( '/"background_video_link":"[^"]+"/', $data );
		$videos  = substr_count( $data, '"widgetType":"video"' );
		$anims   = preg_match_all( '/"(_animation|animation)":"(?!none")[a-zA-Z]+/', $data );

		if ( $size > MB_IN_BYTES ) {
			self::add( $s, 'alta', 'Datos de Elementor muy pesados: ' . self::hr( $size ), 'El editor tiene que cargar y dibujar todo esto a la vez; es la causa típica de que Chrome muestre "¡Oh, no!".', 'Divide la página en varias o guarda bloques como plantillas.' );
		} elseif ( $size > 400 * KB_IN_BYTES ) {
			self::add( $s, 'media', 'Datos de Elementor pesados: ' . self::hr( $size ), '', 'Simplifica secciones y quita las que no uses.' );
		} else {
			self::add( $s, 'ok', 'Tamaño de datos: ' . self::hr( $size ) );
		}

		if ( $elems > 800 ) {
			self::add( $s, 'alta', "$elems elementos ($widgets widgets)", 'Demasiados elementos para el editor.', 'Reduce contenedores anidados y divide el contenido.' );
		} elseif ( $elems > 400 ) {
			self::add( $s, 'media', "$elems elementos ($widgets widgets)", '', 'Considera dividir la página o simplificar secciones.' );
		} else {
			self::add( $s, 'ok', "$elems elementos ($widgets widgets)" );
		}

		if ( $hidden > 20 ) {
			self::add( $s, 'media', "$hidden elementos ocultos por dispositivo", 'Ocultar en móvil o escritorio no los quita: se cargan igual.', 'En lugar de duplicar secciones para móvil y escritorio, usa una sola sección adaptable.' );
		}
		if ( $bgvid + $videos > 1 ) {
			self::add( $s, 'media', ( $bgvid + $videos ) . ' videos (' . $bgvid . ' de fondo)', 'Los videos, sobre todo de fondo, consumen mucha memoria en el editor.', 'Usa una imagen de portada o un video de YouTube/Vimeo.' );
		}
		if ( $anims > 40 ) {
			self::add( $s, 'media', "$anims animaciones de entrada", '', 'Quita animaciones que no sean necesarias; hacen el editor y la página más lentos.' );
		}

		// Imágenes usadas en la página.
		$up = wp_get_upload_dir();
		if ( preg_match_all( '#https?:\\\\?/\\\\?/[^"]+?\.(?:jpe?g|png|gif|webp|avif|mp4|webm|mov)#i', $data, $mm ) ) {
			$base  = preg_replace( '#^https?://#', '', $up['baseurl'] );
			$heavy = array();
			$seen  = array();
			$local = 0;
			$all   = 0;
			foreach ( $mm[0] as $raw ) {
				// El JSON guarda "\/" y "á"; json_decode lo deja como texto normal.
				$url = json_decode( '"' . $raw . '"' );
				if ( ! is_string( $url ) ) {
					$url = str_replace( '\\/', '/', $raw );
				}
				if ( isset( $seen[ $url ] ) ) {
					continue;
				}
				$seen[ $url ] = true;
				$noproto      = preg_replace( '#^https?://#', '', $url );
				if ( 0 !== strpos( $noproto, $base ) ) {
					continue;
				}
				$path = $up['basedir'] . rawurldecode( substr( $noproto, strlen( $base ) ) );
				if ( ! @is_file( $path ) ) {
					continue;
				}
				$fs = (int) @filesize( $path );
				$local++;
				$all += $fs;
				if ( $fs > 500 * KB_IN_BYTES ) {
					$heavy[] = array( $fs, basename( $path ) );
				}
			}
			if ( $local ) {
				self::add( $s, $all > 15 * MB_IN_BYTES ? 'media' : 'info', "$local imágenes/videos locales en la página (" . self::hr( $all ) . ' en total)', count( $seen ) - $local > 0 ? ( count( $seen ) - $local ) . ' más vienen de otro dominio o no se encontraron en el servidor.' : '' );
			}
			usort( $heavy, function ( $a, $b ) { return $b[0] - $a[0]; } );
			if ( $heavy ) {
				$total = array_sum( array_column( $heavy, 0 ) );
				$list  = array();
				foreach ( array_slice( $heavy, 0, 10 ) as $h ) {
					$list[] = '• ' . self::hr( $h[0] ) . ' — ' . $h[1];
				}
				self::add( $s, $total > 10 * MB_IN_BYTES ? 'alta' : 'media', count( $heavy ) . ' archivos pesados en esta página (' . self::hr( $total ) . ' en total)', implode( "\n", $list ), 'Reemplázalos por versiones comprimidas (WebP, menos de 300 KB, máx. 1920 px). Esto es lo que más memoria consume en el editor.' );
			} else {
				self::add( $s, 'ok', 'Ningún archivo de más de 500 KB' );
			}
		}

		$revs = count( wp_get_post_revisions( $post_id, array( 'fields' => 'ids' ) ) );
		if ( $revs > 50 ) {
			self::add( $s, 'media', "$revs revisiones de esta página", '', 'Bórralas con WP-Optimize para aligerar la base de datos.' );
		}

		return $s;
	}

	/* ------------------------------------------------------------------ */
	/* Monitor del editor (solo navegador)                                 */
	/* ------------------------------------------------------------------ */

	public static function editor_monitor() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$js = <<<'JS'
(function(){try{
var K='wpdMon',C='wpdCrashes',ls=window.localStorage;if(!ls)return;
var get=function(k,d){try{return JSON.parse(ls.getItem(k))||d}catch(e){return d}};
var prev=get(K,null);
if(prev&&prev.ended===false&&Date.now()-prev.t>8000&&Date.now()-prev.t<7*864e5){var c=get(C,[]);c.unshift(prev);ls.setItem(C,JSON.stringify(c.slice(0,10)));}
var st={post:(new URLSearchParams(location.search)).get('post'),title:document.title,start:Date.now(),t:Date.now(),ended:false,usedMB:null,limitMB:null,peakMB:0,errors:0,lastErrors:[]};
var save=function(){try{var m=performance.memory;if(m){st.usedMB=Math.round(m.usedJSHeapSize/1048576);st.limitMB=Math.round(m.jsHeapSizeLimit/1048576);st.peakMB=Math.max(st.peakMB,st.usedMB);}st.t=Date.now();ls.setItem(K,JSON.stringify(st));}catch(e){}};
window.addEventListener('error',function(e){st.errors++;if(e.message){st.lastErrors.unshift(String(e.message).slice(0,200)+(e.filename?' — '+String(e.filename).split('/').slice(-3).join('/'):''));st.lastErrors=st.lastErrors.slice(0,5);}});
window.addEventListener('pagehide',function(){st.ended=true;save();});
window.addEventListener('pageshow',function(e){if(e.persisted){st.ended=false;save();}});
save();setInterval(save,3000);
}catch(e){}})();
JS;
		wp_register_script( 'wpd-monitor', false, array(), '1.0.0', true );
		wp_enqueue_script( 'wpd-monitor' );
		wp_add_inline_script( 'wpd-monitor', $js );
	}

	/* ------------------------------------------------------------------ */
	/* Página del diagnóstico                                              */
	/* ------------------------------------------------------------------ */

	public static function render() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		self::$sections = array();
		$post_id        = isset( $_GET['wpd_post'] ) ? absint( $_GET['wpd_post'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification

		$page_section = null;
		if ( $post_id ) {
			self::safe( function () use ( $post_id, &$page_section ) { $page_section = self::analyze_page( $post_id ); } );
		}
		self::safe( array( __CLASS__, 'check_server' ) );
		self::safe( array( __CLASS__, 'check_wordpress' ) );
		self::safe( array( __CLASS__, 'check_elementor' ) );
		self::safe( array( __CLASS__, 'check_updates' ) );
		self::safe( array( __CLASS__, 'check_plugins' ) );
		self::safe( array( __CLASS__, 'check_database' ) );
		self::safe( array( __CLASS__, 'check_media' ) );
		self::safe( array( __CLASS__, 'check_errors' ) );

		$count = array( 'alta' => 0, 'media' => 0 );
		foreach ( self::$sections as $items ) {
			foreach ( $items as $i ) {
				if ( isset( $count[ $i['sev'] ] ) ) {
					$count[ $i['sev'] ]++;
				}
			}
		}
		$base = admin_url( 'tools.php?page=' . self::SLUG );
		$sev_label = array( 'alta' => 'Grave', 'media' => 'Revisar', 'ok' => 'Bien', 'info' => 'Info' );
		?>
		<div class="wrap wpd">
			<style>
				.wpd .wpd-sum{display:flex;gap:10px;margin:14px 0}
				.wpd .wpd-box{background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px 16px;min-width:120px}
				.wpd .wpd-box b{display:block;font-size:24px;line-height:1.2}
				.wpd .c-alta b{color:#d63638}.wpd .c-media b{color:#dba617}
				.wpd h2{margin-top:26px}
				.wpd .wpd-item{background:#fff;border:1px solid #dcdcde;border-left:4px solid #8c8f94;border-radius:6px;padding:10px 14px;margin:6px 0}
				.wpd .s-alta{border-left-color:#d63638}.wpd .s-media{border-left-color:#dba617}.wpd .s-ok{border-left-color:#00a32a}.wpd .s-info{border-left-color:#2271b1}
				.wpd .wpd-tag{font-size:11px;font-weight:700;text-transform:uppercase;margin-right:8px}
				.wpd .s-alta .wpd-tag{color:#d63638}.wpd .s-media .wpd-tag{color:#996800}.wpd .s-ok .wpd-tag{color:#00a32a}.wpd .s-info .wpd-tag{color:#2271b1}
				.wpd .wpd-detail{white-space:pre-wrap;color:#50575e;margin-top:4px}
				.wpd .wpd-fix{margin-top:6px;color:#00691b}.wpd .wpd-fix:before{content:"💡 "}
				.wpd .wpd-ok-list .wpd-item{padding:6px 14px}
				.wpd table.widefat td{vertical-align:middle}
			</style>

			<h1>🩺 WP Doctor</h1>
			<p>Diagnóstico de solo lectura: este plugin no cambia nada en tu sitio. Corrige lo marcado como <strong>Grave</strong> primero.</p>

			<div class="wpd-sum">
				<div class="wpd-box c-alta"><b><?php echo (int) $count['alta']; ?></b>Graves</div>
				<div class="wpd-box c-media"><b><?php echo (int) $count['media']; ?></b>Para revisar</div>
				<div class="wpd-box"><button type="button" class="button button-primary" id="wpd-copy">Copiar reporte</button></div>
			</div>

			<div id="wpd-report">
			<h2>Cierres del editor detectados en este navegador</h2>
			<div id="wpd-crashes"><div class="wpd-item s-info">Cargando…</div></div>

			<h2>Conexión del editor (API REST)</h2>
			<div id="wpd-rest"><div class="wpd-item s-info"><span class="wpd-tag">Info</span><strong>Probando…</strong></div></div>

			<h2>Páginas de Elementor más pesadas</h2>
			<?php $pages = self::heaviest_pages(); ?>
			<?php if ( $pages ) : ?>
				<table class="widefat striped">
					<thead><tr><th>Página</th><th>Tipo</th><th>Datos de Elementor</th><th></th></tr></thead>
					<tbody>
					<?php foreach ( $pages as $p ) : ?>
						<tr>
							<td><?php echo esc_html( $p->post_title ? $p->post_title : '#' . $p->ID ); ?></td>
							<td><?php echo esc_html( $p->post_type ); ?></td>
							<td><?php echo esc_html( self::hr( (int) $p->size ) ); ?><?php echo (int) $p->size > MB_IN_BYTES ? ' ⚠️' : ''; ?></td>
							<td><a class="button" href="<?php echo esc_url( add_query_arg( 'wpd_post', (int) $p->ID, $base ) ); ?>#wpd-page">Analizar</a></td>
						</tr>
					<?php endforeach; ?>
					</tbody>
				</table>
			<?php else : ?>
				<p>No se encontraron páginas hechas con Elementor.</p>
			<?php endif; ?>
			<form method="get" style="margin-top:8px">
				<input type="hidden" name="page" value="<?php echo esc_attr( self::SLUG ); ?>">
				<label>Analizar otra página por ID: <input type="number" name="wpd_post" min="1" value="<?php echo $post_id ? (int) $post_id : ''; ?>" style="width:110px"></label>
				<button class="button">Analizar</button>
				<span class="description">El ID es el número de <code>post=</code> en la dirección del editor.</span>
			</form>

			<?php
			$order = array( 'alta' => 0, 'media' => 1, 'info' => 2, 'ok' => 3 );
			$keys  = array_keys( self::$sections );
			if ( $page_section ) {
				$keys = array_merge( array( $page_section ), array_diff( $keys, array( $page_section ) ) );
			}
			foreach ( $keys as $title ) :
				$items = self::$sections[ $title ];
				usort( $items, function ( $a, $b ) use ( $order ) { return $order[ $a['sev'] ] - $order[ $b['sev'] ]; } );
				?>
				<h2 <?php echo $title === $page_section ? 'id="wpd-page"' : ''; ?>><?php echo esc_html( $title ); ?></h2>
				<?php foreach ( $items as $i ) : ?>
					<div class="wpd-item s-<?php echo esc_attr( $i['sev'] ); ?>">
						<span class="wpd-tag"><?php echo esc_html( $sev_label[ $i['sev'] ] ); ?></span><strong><?php echo esc_html( $i['title'] ); ?></strong>
						<?php if ( $i['detail'] ) : ?><div class="wpd-detail"><?php echo esc_html( $i['detail'] ); ?></div><?php endif; ?>
						<?php if ( $i['fix'] ) : ?><div class="wpd-fix"><?php echo esc_html( $i['fix'] ); ?></div><?php endif; ?>
					</div>
				<?php endforeach; ?>
			<?php endforeach; ?>
			</div>
		</div>

		<script>
		(function(){
			var box=document.getElementById('wpd-crashes'),html='',esc=function(s){var d=document.createElement('div');d.textContent=s==null?'':String(s);return d.innerHTML;};
			var base=<?php echo wp_json_encode( $base ); ?>;
			try{
				var c=JSON.parse(localStorage.getItem('wpdCrashes')||'[]');
				if(!c.length){
					html='<div class="wpd-item s-ok"><span class="wpd-tag">Bien</span><strong>Sin cierres inesperados registrados</strong><div class="wpd-detail">WP Doctor vigila el editor de Elementor desde ahora. Si Chrome vuelve a mostrar "¡Oh, no!", vuelve a abrir el editor y luego esta página para ver qué pasó.</div></div>';
				}else{
					c.forEach(function(x){
						var hi=x.limitMB&&x.peakMB/x.limitMB>0.6||x.peakMB>1000;
						html+='<div class="wpd-item s-alta"><span class="wpd-tag">Grave</span><strong>El editor se cerró de golpe: '+esc(x.title||('post '+x.post))+'</strong>'+
						'<div class="wpd-detail">'+esc(new Date(x.t).toLocaleString())+' — memoria: '+esc(x.usedMB)+' MB (máx. '+esc(x.peakMB)+' MB'+(x.limitMB?' de '+esc(x.limitMB)+' MB':'')+'), '+esc(x.errors)+' errores JS'+
						(x.lastErrors&&x.lastErrors.length?'\n• '+x.lastErrors.map(esc).join('\n• '):'')+'</div>'+
						'<div class="wpd-fix">'+(hi?'La memoria estaba alta: la página es demasiado pesada para el editor. Usa "Analizar" en esa página y corrige los archivos pesados.':'La memoria no estaba alta: prueba en incógnito (descarta extensiones de Chrome), desactiva la aceleración por hardware o prueba en Safari.')+
						(x.post?' <a href="'+esc(base+'&wpd_post='+encodeURIComponent(x.post))+'#wpd-page">Analizar esta página</a>':'')+'</div></div>';
					});
					html+='<p><button type="button" class="button" id="wpd-clear">Borrar este historial</button></p>';
				}
			}catch(e){html='<div class="wpd-item s-info">Este navegador no permite leer el historial.</div>';}
			box.innerHTML=html;
			var clr=document.getElementById('wpd-clear');if(clr)clr.onclick=function(){localStorage.removeItem('wpdCrashes');location.reload();};
			// Prueba de la API REST desde el navegador (solo lectura: GET).
			var rest=document.getElementById('wpd-rest'),item=function(sev,tag,title,detail,fix){return '<div class="wpd-item s-'+sev+'"><span class="wpd-tag">'+tag+'</span><strong>'+esc(title)+'</strong>'+(detail?'<div class="wpd-detail">'+esc(detail)+'</div>':'')+(fix?'<div class="wpd-fix">'+esc(fix)+'</div>':'')+'</div>';};
			var t0=Date.now(),ctl=window.AbortController?new AbortController():null,tm=setTimeout(function(){if(ctl)ctl.abort();},15000);
			fetch(<?php echo wp_json_encode( esc_url_raw( rest_url( 'wp/v2/types/post' ) ) ); ?>,{credentials:'same-origin',headers:{'X-WP-Nonce':<?php echo wp_json_encode( wp_create_nonce( 'wp_rest' ) ); ?>},signal:ctl?ctl.signal:undefined})
			.then(function(r){clearTimeout(tm);var ms=Date.now()-t0;return r.text().then(function(b){
				var json=true;try{JSON.parse(b);}catch(e){json=false;}
				if(r.ok&&json){rest.innerHTML=item(ms>3000?'media':'ok',ms>3000?'Revisar':'Bien','La API REST funciona ('+ms+' ms)',ms>3000?'Responde lento; el editor tardará en cargar y guardar.':'',ms>3000?'Revisa plugins pesados o pide a tu hosting más recursos.':'');}
				else if(r.ok){rest.innerHTML=item('alta','Grave','La API REST responde, pero no con datos válidos','Normalmente son avisos PHP o HTML mezclados en la respuesta:\n'+b.slice(0,300),'Desactiva WP_DEBUG_DISPLAY y revisa la sección "Errores recientes".');}
				else{rest.innerHTML=item('alta','Grave','La API REST responde con error ('+r.status+')','Elementor la usa para cargar y guardar.','Revisa plugins de seguridad que bloqueen /wp-json/ o pide a soporte que revise ModSecurity/firewall.');}
			});})
			.catch(function(e){clearTimeout(tm);rest.innerHTML=item('alta','Grave','No se pudo conectar con la API REST',String(e&&e.message||e),'Revisa el firewall del hosting, Cloudflare o plugins de seguridad que bloqueen /wp-json/.');});

			document.getElementById('wpd-copy').onclick=function(){
				var t='WP Doctor <?php echo esc_js( self::version() ); ?> — '+location.host+' — '+new Date().toLocaleString()+'\n\n'+document.getElementById('wpd-report').innerText,b=document.getElementById('wpd-copy');
				var done=function(){b.textContent='¡Copiado!';setTimeout(function(){b.textContent='Copiar reporte';},1500);};
				var fallback=function(){var ta=document.createElement('textarea');ta.value=t;ta.style.position='fixed';ta.style.opacity='0';document.body.appendChild(ta);ta.select();try{document.execCommand('copy');done();}catch(e){}document.body.removeChild(ta);};
				if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(t).then(done,fallback);}else{fallback();}
			};
		})();
		</script>
		<?php
	}
}

WPD_Doctor::init();
