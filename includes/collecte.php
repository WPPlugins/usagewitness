<?php
/**
 * Collecte : pendant la requête, on compte en mémoire ; à la toute fin, on écrit une fois.
 *
 * Signaux notés (colonne sig) :
 * - action    : une fonction du plugin est accrochée à une action déclenchée ;
 * - ecran     : la page d'administration du plugin a été affichée ;
 * - cron      : une tâche planifiée du plugin a tourné ;
 * - ajax      : une action AJAX du plugin a été servie ;
 * - rest      : une route REST du plugin a été servie ;
 * - shortcode : un shortcode du plugin a été rendu ;
 * - bloc      : un bloc du plugin a été rendu ;
 * - page      : chemin d'une page publique où un shortcode ou un bloc du plugin a été rendu ;
 * - fichier   : un script ou une feuille de style du plugin a été imprimé dans la page ;
 * - ecriture  : une fonction du plugin accrochée à wp_head ou wp_footer a écrit dans la page (0.4.0) ;
 * - connexion : une fonction du plugin a pris part à la vérification d'une connexion (0.4.0) ;
 * - requete   : (plugin vide) une requête observée, pour mesurer la couverture.
 *
 * Les actions de démarrage (init, plugins_loaded...) sont ignorées : presque tous les
 * plugins s'y accrochent, cela ne prouve rien. Un plugin qui écoute une action qu'il
 * déclenche lui-même se parle à lui-même : ce n'est pas un usage, on l'ignore aussi.
 * Pour savoir qui déclenche une action, le crochet « all » regarde d'où vient l'appel,
 * une seule fois par action et par requête. Les actions déjà déclenchées quand le témoin
 * se charge viennent de WordPress au démarrage ou d'un plugin chargé avant lui, pendant son
 * propre chargement : leur déclencheur est inconnu, elles sont ignorées pour la requête.
 *
 * @package UsageWitness
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TEMOIN_MAX_COMPTEURS', 300 );
define( 'TEMOIN_MAX_RAPPELS', 6000 );
define( 'TEMOIN_MAX_DECLENCHEURS', 3000 );
define( 'TEMOIN_PROFONDEUR_PILE', 8 );
define( 'TEMOIN_AVANT_LUI', '*' );
define( 'TEMOIN_MAX_ARGUMENTS', 20 );
define( 'TEMOIN_MAX_CROCHETS_CRON', 500 );

/**
 * Branche la collecte, sauf si la requête ne doit pas être observée.
 */
function temoin_collecte_brancher() {
	if ( ! temoin_observer_cette_requete() ) {
		return;
	}
	if ( wp_doing_cron() || temoin_est_cron_cli() ) {
		temoin_crochets_cron( true );
	}
	foreach ( array_keys( (array) $GLOBALS['wp_actions'] ) as $deja ) {
		temoin_declencheurs( (string) $deja, TEMOIN_AVANT_LUI );
	}
	add_action( 'all', 'temoin_sur_tout', 10, 1 );
	add_filter( 'pre_do_shortcode_tag', 'temoin_sur_shortcode', 10, 2 );
	add_filter( 'render_block', 'temoin_sur_bloc', 10, 2 );
	add_filter( 'rest_request_before_callbacks', 'temoin_sur_rest', 10, 3 );
	add_action( 'shutdown', 'temoin_collecte_terminer', PHP_INT_MAX );
	temoin_ecriture_brancher();
}

/**
 * @return bool
 */
function temoin_observer_cette_requete() {
	if ( defined( 'WP_CLI' ) && WP_CLI && ! temoin_est_cron_cli() ) {
		return false;
	}
	if ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) {
		return false;
	}
	if ( ! temoin_table_prete() || 1 === (int) get_option( TEMOIN_OPTION_PLEIN, 0 ) ) {
		return false;
	}
	$echantillon = max( 1, (int) get_option( TEMOIN_OPTION_ECHANTILLON, 1 ) );
	// wp_rand() n'existe pas encore à ce moment (fonctions remplaçables chargées après les plugins).
	return 1 === $echantillon || 1 === mt_rand( 1, $echantillon ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand
}

/**
 * Une commande « wp cron event run » : c'est ainsi que tournent les tâches planifiées quand
 * DISABLE_WP_CRON confie leur lancement à une tâche du serveur. WP-CLI ne définit DOING_CRON
 * qu'au moment d'exécuter, après le chargement du témoin : on lit donc la commande elle-même.
 *
 * @return bool
 */
function temoin_est_cron_cli() {
	if ( ! defined( 'WP_CLI' ) || ! WP_CLI || empty( $GLOBALS['argv'] ) || ! is_array( $GLOBALS['argv'] ) ) {
		return false;
	}
	$mots = array();
	foreach ( array_slice( $GLOBALS['argv'], 0, TEMOIN_MAX_ARGUMENTS ) as $argument ) {
		if ( is_string( $argument ) && '' !== $argument && '-' !== $argument[0] ) {
			$mots[] = $argument;
		}
	}
	$cron = array_search( 'cron', $mots, true );
	return false !== $cron && isset( $mots[ $cron + 2 ] ) && 'event' === $mots[ $cron + 1 ] && 'run' === $mots[ $cron + 2 ];
}

/**
 * Crochets des tâches planifiées, relevés au début de la requête : une tâche ponctuelle
 * disparaît de la liste avant de tourner, on ne la retrouverait plus en fin de requête.
 *
 * @param bool $relever Relever la liste maintenant (sinon, la renvoyer).
 * @return array Crochets en clés.
 */
function temoin_crochets_cron( $relever = false ) {
	static $crochets = array();
	if ( ! $relever || ! function_exists( '_get_cron_array' ) ) {
		return $crochets;
	}
	foreach ( array_slice( (array) _get_cron_array(), 0, TEMOIN_MAX_CROCHETS_CRON ) as $evenements ) {
		foreach ( array_keys( (array) $evenements ) as $crochet ) {
			if ( count( $crochets ) >= TEMOIN_MAX_CROCHETS_CRON ) {
				return $crochets;
			}
			$crochets[ (string) $crochet ] = true;
		}
	}
	return $crochets;
}

/**
 * Registre des compteurs de la requête. Sans argument, le renvoie.
 *
 * @param string|null $cle Clé "plugin\tsignal\tdétail" à incrémenter.
 * @return array
 */
function temoin_registre( $cle = null ) {
	static $compteurs = array();
	if ( null === $cle ) {
		return $compteurs;
	}
	if ( isset( $compteurs[ $cle ] ) ) {
		$compteurs[ $cle ]++;
	} elseif ( count( $compteurs ) < TEMOIN_MAX_COMPTEURS ) {
		$compteurs[ $cle ] = 1;
	}
	return $compteurs;
}

/**
 * @param string $plugin Plugin concerné ('' pour la requête elle-même).
 * @param string $signal Nom du signal.
 * @param string $detail Précision (nom du shortcode, de l'action, chemin...).
 */
function temoin_noter( $plugin, $signal, $detail = '' ) {
	if ( '' === $plugin && 'requete' !== $signal ) {
		return;
	}
	$plugin = '' === $plugin ? '' : temoin_nettoyer( $plugin, 100 );
	temoin_registre( $plugin . "\t" . $signal . "\t" . temoin_nettoyer( $detail, 191 ) );
}

/**
 * @return string Contexte de la requête : public, admin, connexion, ajax, rest ou cron.
 */
function temoin_contexte() {
	if ( wp_doing_cron() ) {
		return 'cron';
	}
	if ( wp_doing_ajax() ) {
		return 'ajax';
	}
	if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
		return 'rest';
	}
	if ( isset( $GLOBALS['pagenow'] ) && 'wp-login.php' === $GLOBALS['pagenow'] ) {
		return 'connexion';
	}
	return is_admin() ? 'admin' : 'public';
}

/**
 * @return string Chemin de la page demandée, sans paramètres.
 */
function temoin_chemin() {
	$uri    = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
	$chemin = wp_parse_url( (string) $uri, PHP_URL_PATH );
	return is_string( $chemin ) ? $chemin : '/';
}

/**
 * Registre des déclencheurs : action => plugin qui l'a déclenchée ('' pour WordPress ou un thème).
 *
 * @param string|null $action  Action à enregistrer, ou null pour lire le registre.
 * @param string      $plugin  Plugin déclencheur.
 * @return array
 */
function temoin_declencheurs( $action = null, $plugin = '' ) {
	static $declencheurs = array();
	if ( null !== $action && count( $declencheurs ) < TEMOIN_MAX_DECLENCHEURS ) {
		$declencheurs[ $action ] = (string) $plugin;
	}
	return $declencheurs;
}

/**
 * Crochet « all » : à la première apparition d'une action, on note le fichier qui l'a déclenchée.
 * Le crochet passe aussi pour chaque filtre : on s'en sort au plus vite.
 *
 * @param string $nom Nom de l'action ou du filtre.
 */
function temoin_sur_tout( $nom ) {
	global $wp_actions;
	if ( ! is_string( $nom ) || ! isset( $wp_actions[ $nom ] ) || 1 !== $wp_actions[ $nom ] ) {
		return;
	}
	$pile = debug_backtrace( DEBUG_BACKTRACE_IGNORE_ARGS, TEMOIN_PROFONDEUR_PILE ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_debug_backtrace
	foreach ( $pile as $etage ) {
		$fonction = isset( $etage['function'] ) ? $etage['function'] : '';
		if ( ! isset( $etage['class'] ) && ( 'do_action' === $fonction || 'do_action_ref_array' === $fonction ) ) {
			temoin_declencheurs( $nom, temoin_plugin_du_fichier( isset( $etage['file'] ) ? $etage['file'] : '' ) );
			return;
		}
	}
}

/**
 * Filtre pre_do_shortcode_tag : on note, on ne change rien.
 *
 * @param mixed  $retour Valeur à laisser passer.
 * @param string $tag    Nom du shortcode.
 * @return mixed
 */
function temoin_sur_shortcode( $retour, $tag ) {
	global $shortcode_tags;
	if ( is_string( $tag ) && isset( $shortcode_tags[ $tag ] ) ) {
		temoin_noter( temoin_plugin_du_rappel( $shortcode_tags[ $tag ] ), 'shortcode', $tag );
	}
	return $retour;
}

/**
 * Filtre render_block : seuls les blocs dynamiques ont une fonction à rattacher.
 *
 * @param string $contenu HTML du bloc, à laisser passer.
 * @param array  $bloc    Description du bloc.
 * @return string
 */
function temoin_sur_bloc( $contenu, $bloc ) {
	$nom = is_array( $bloc ) && isset( $bloc['blockName'] ) ? (string) $bloc['blockName'] : '';
	if ( '' === $nom || 0 === strpos( $nom, 'core/' ) ) {
		return $contenu;
	}
	$type = WP_Block_Type_Registry::get_instance()->get_registered( $nom );
	if ( $type && is_callable( $type->render_callback ) ) {
		temoin_noter( temoin_plugin_du_rappel( $type->render_callback ), 'bloc', $nom );
	}
	return $contenu;
}

/**
 * Filtre rest_request_before_callbacks : on note l'espace de la route servie.
 *
 * @param mixed           $reponse      Valeur à laisser passer.
 * @param array           $gestionnaire Gestionnaire de la route.
 * @param WP_REST_Request $requete      Requête REST.
 * @return mixed
 */
function temoin_sur_rest( $reponse, $gestionnaire, $requete ) {
	if ( ! is_array( $gestionnaire ) || ! isset( $gestionnaire['callback'] ) || ! ( $requete instanceof WP_REST_Request ) ) {
		return $reponse;
	}
	$morceaux = explode( '/', trim( $requete->get_route(), '/' ), 3 );
	$espace   = implode( '/', array_slice( $morceaux, 0, 2 ) );
	temoin_noter( temoin_plugin_du_rappel( $gestionnaire['callback'] ), 'rest', $espace );
	return $reponse;
}

/**
 * Fin de requête : relève les actions et les fichiers, puis écrit. Jamais d'exception qui sort.
 */
function temoin_collecte_terminer() {
	try {
		if ( defined( 'WP_CLI' ) && WP_CLI && ! wp_doing_cron() ) {
			return;
		}
		$ctx = temoin_contexte();
		temoin_relever_actions( $ctx );
		temoin_relever_fichiers();
		if ( 'public' === $ctx ) {
			temoin_relever_pages();
		}
		temoin_noter( '', 'requete' );
		temoin_enregistrer( temoin_registre(), $ctx );
	} catch ( Throwable $e ) {
		temoin_memoriser_erreur( 'collection: ' . $e->getMessage() );
	}
}

/**
 * @return array Actions de démarrage ignorées, en clés.
 */
function temoin_actions_ignorees() {
	return array_flip(
		array(
			'muplugins_loaded', 'plugins_loaded', 'sanitize_comment_cookies', 'setup_theme',
			'after_setup_theme', 'load_textdomain', 'unload_textdomain', 'auth_cookie_valid',
			'auth_cookie_malformed', 'set_current_user', 'init', 'widgets_init', 'register_sidebar',
			'wp_register_sidebar_widget', 'wp_default_scripts', 'wp_default_styles', 'wp_loaded',
			'admin_init', 'admin_menu', '_admin_menu', 'network_admin_menu', 'user_admin_menu',
			'admin_bar_init', 'add_admin_bar_menus', 'current_screen', 'wp_enqueue_scripts',
			'admin_enqueue_scripts', 'login_enqueue_scripts', 'enqueue_block_assets',
			'enqueue_block_editor_assets', 'wp_print_styles', 'wp_print_scripts',
			'admin_print_styles', 'admin_print_scripts', 'rest_api_init', 'shutdown',
			'registered_post_type', 'registered_taxonomy', 'wp_roles_init',
		)
	);
}

/**
 * @param string $action Nom de l'action déclenchée.
 * @param string $ctx    Contexte de la requête.
 * @return string Signal à noter pour cette action.
 */
function temoin_signal_de_action( $action, $ctx ) {
	if ( 0 === strpos( $action, 'wp_ajax_' ) ) {
		return 'ajax';
	}
	if ( 'cron' === $ctx ) {
		$crochets = temoin_crochets_cron();
		return isset( $crochets[ $action ] ) ? 'cron' : 'action';
	}
	if ( ! empty( $GLOBALS['page_hook'] ) && $action === $GLOBALS['page_hook'] ) {
		return 'ecran';
	}
	if ( 'connexion' === $ctx && isset( temoin_actions_connexion()[ $action ] ) ) {
		return 'connexion';
	}
	return 'action';
}

/**
 * Actions de la vérification d'une connexion (0.4.0) : un plugin qui s'y accroche surveille
 * les connexions, c'est son travail et non une simple participation (WPS Limit Login).
 *
 * @return array Actions en clés.
 */
function temoin_actions_connexion() {
	return array_flip( array( 'wp_authenticate', 'wp_login', 'wp_login_failed' ) );
}

/**
 * Parcourt les actions déclenchées pendant la requête et note les plugins accrochés.
 *
 * @param string $ctx Contexte de la requête.
 */
function temoin_relever_actions( $ctx ) {
	global $wp_actions, $wp_filter;
	if ( ! is_array( $wp_actions ) || ! is_array( $wp_filter ) ) {
		return;
	}
	$ignorees     = temoin_actions_ignorees();
	$declencheurs = temoin_declencheurs();
	$budget       = TEMOIN_MAX_RAPPELS;
	foreach ( array_keys( $wp_actions ) as $action ) {
		if ( $budget <= 0 ) {
			return;
		}
		$action = (string) $action;
		if ( isset( $ignorees[ $action ] ) || ! isset( $wp_filter[ $action ] ) ) {
			continue;
		}
		$declencheur = isset( $declencheurs[ $action ] ) ? $declencheurs[ $action ] : '';
		if ( TEMOIN_AVANT_LUI === $declencheur ) {
			continue;
		}
		$budget -=temoin_relever_action( $action, temoin_signal_de_action( $action, $ctx ), $declencheur, $budget );
	}
}

/**
 * @param string $action      Nom de l'action.
 * @param string $signal      Signal à noter.
 * @param string $declencheur Plugin qui a déclenché l'action ('' si inconnu ou WordPress).
 * @param int    $budget      Nombre maximal de fonctions à examiner.
 * @return int Nombre de fonctions examinées.
 */
function temoin_relever_action( $action, $signal, $declencheur, $budget ) {
	$crochet = $GLOBALS['wp_filter'][ $action ];
	if ( ! ( $crochet instanceof WP_Hook ) ) {
		return 0;
	}
	$vus     = array();
	$examine = 0;
	foreach ( $crochet->callbacks as $rappels ) {
		foreach ( $rappels as $rappel ) {
			if ( $examine >= $budget ) {
				return $examine;
			}
			$examine++;
			$plugin = temoin_plugin_du_rappel( isset( $rappel['function'] ) ? $rappel['function'] : null );
			if ( '' !== $plugin && $plugin !== $declencheur && ! isset( $vus[ $plugin ] ) ) {
				$vus[ $plugin ] = true;
				temoin_noter( $plugin, $signal, $action );
			}
		}
	}
	return $examine;
}

/**
 * Note les scripts et feuilles de style réellement imprimés, par plugin.
 */
function temoin_relever_fichiers() {
	foreach ( array( 'wp_scripts', 'wp_styles' ) as $globale ) {
		$deps = isset( $GLOBALS[ $globale ] ) ? $GLOBALS[ $globale ] : null;
		if ( ! ( $deps instanceof WP_Dependencies ) ) {
			continue;
		}
		foreach ( array_slice( (array) $deps->done, 0, 500 ) as $poignee ) {
			if ( ! isset( $deps->registered[ $poignee ] ) ) {
				continue;
			}
			$src = $deps->registered[ $poignee ]->src;
			temoin_noter( temoin_plugin_de_url( $src ), 'fichier', temoin_nom_fichier( $src, (string) $poignee ) );
		}
	}
}

/**
 * @param mixed  $src     Adresse du fichier.
 * @param string $poignee Nom d'enregistrement WordPress, si l'adresse ne donne pas de nom.
 * @return string Nom du fichier avec son extension (script.min.js), sans paramètres.
 */
function temoin_nom_fichier( $src, $poignee ) {
	$chemin = is_string( $src ) ? (string) wp_parse_url( $src, PHP_URL_PATH ) : '';
	$nom    = '' !== $chemin ? wp_basename( $chemin ) : '';
	return '' !== $nom ? $nom : $poignee;
}

/**
 * Sur une page publique, note le chemin pour chaque plugin dont un shortcode ou un bloc a été rendu.
 */
function temoin_relever_pages() {
	$chemin  = temoin_chemin();
	$plugins = array();
	foreach ( array_keys( temoin_registre() ) as $cle ) {
		$parties = explode( "\t", $cle, 3 );
		if ( 3 === count( $parties ) && ( 'shortcode' === $parties[1] || 'bloc' === $parties[1] ) ) {
			$plugins[ $parties[0] ] = true;
		}
	}
	foreach ( array_keys( $plugins ) as $plugin ) {
		temoin_noter( (string) $plugin, 'page', $chemin );
	}
}
