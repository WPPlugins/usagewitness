<?php
/**
 * Rapport : Outils > UsageWitness. Une ligne par plugin installé, son verdict, sa couverture,
 * et le détail de ses signaux à déplier. Export CSV des compteurs agrégés.
 *
 * Verdicts : Actif (un signal fort au moins un jour sur deux, dans un contexte, en comptant
 * seulement les jours où ce contexte a été observé), Discret (des signaux forts plus rares,
 * ou seulement des signaux faibles), Silencieux (aucun signal), Désactivé (non observé).
 * Signaux faibles : les accroches, et les fichiers chargés dans l'administration (0.5.0 :
 * WP Rollback chargeait un script sur chaque écran d'admin sans jamais servir). Ils prouvent
 * une participation, jamais un usage : ils ne suffisent pas à « Actif ».
 * Le rapport ne dit jamais « à supprimer » : il dit ce qu'il a vu et sur quelle durée.
 *
 * Textes : en anglais dans le code, traduits par le domaine usagewitness (français fourni).
 *
 * @package UsageWitness
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TEMOIN_PAGE', 'usagewitness' );
define( 'TEMOIN_MAX_DETAILS', 30 );
define( 'TEMOIN_MAX_LIGNES_LUES', 5000 );

add_action( 'admin_menu', 'temoin_rapport_menu' );
add_action( 'admin_post_temoin_export', 'temoin_rapport_export' );
add_action( 'admin_enqueue_scripts', 'temoin_rapport_styles' );

/**
 * Ajoute la page sous Outils.
 */
function temoin_rapport_menu() {
	$titre = __( 'UsageWitness', 'usagewitness' );
	add_management_page( $titre, $titre, 'manage_options', TEMOIN_PAGE, 'temoin_rapport_afficher' );
}

/**
 * @return array Libellés des signaux.
 */
function temoin_libelles_signaux() {
	return array(
		'action'    => __( 'Hooks', 'usagewitness' ),
		'ecran'     => __( 'Admin screen', 'usagewitness' ),
		'cron'      => __( 'Scheduled task', 'usagewitness' ),
		'ajax'      => __( 'AJAX', 'usagewitness' ),
		'rest'      => __( 'REST', 'usagewitness' ),
		'shortcode' => __( 'Shortcode', 'usagewitness' ),
		'bloc'      => __( 'Block', 'usagewitness' ),
		'page'      => __( 'Page', 'usagewitness' ),
		'fichier'   => __( 'Loaded file', 'usagewitness' ),
		'ecriture'  => __( 'Writes in the page', 'usagewitness' ),
		'connexion' => __( 'Watches logins', 'usagewitness' ),
	);
}

/**
 * @return array Explication de chaque signal, affichée au survol.
 */
function temoin_explications_signaux() {
	return array(
		'action'    => __( 'The plugin has a function hooked to an action that WordPress, the theme or another plugin fired. This proves it takes part, not that it is useful.', 'usagewitness' ),
		'ecran'     => __( 'An admin page of the plugin was opened.', 'usagewitness' ),
		'cron'      => __( 'A scheduled task of the plugin ran in the background.', 'usagewitness' ),
		'ajax'      => __( 'The plugin answered an AJAX call, a request made in the background by a page.', 'usagewitness' ),
		'rest'      => __( 'The plugin answered a call to the WordPress REST API.', 'usagewitness' ),
		'shortcode' => __( 'A shortcode of the plugin was displayed in some content.', 'usagewitness' ),
		'bloc'      => __( 'A block of the plugin was displayed in some content.', 'usagewitness' ),
		'page'      => __( 'Public page where a shortcode or a block of the plugin was displayed.', 'usagewitness' ),
		'fichier'   => __( 'A JavaScript or CSS file of the plugin was loaded in the page. In the admin, this only proves it takes part.', 'usagewitness' ),
		'ecriture'  => __( 'A function of the plugin wrote something in the page header or footer (a tracking script, a tag, a menu...).', 'usagewitness' ),
		'connexion' => __( 'The plugin took part in checking a login (credentials, attempts).', 'usagewitness' ),
	);
}

/**
 * @return array Contexte => libellé.
 */
function temoin_libelles_contextes() {
	return array(
		'public'    => __( 'public pages', 'usagewitness' ),
		'admin'     => __( 'admin', 'usagewitness' ),
		'connexion' => __( 'login', 'usagewitness' ),
		'ajax'      => __( 'AJAX calls', 'usagewitness' ),
		'rest'      => __( 'REST calls', 'usagewitness' ),
		'cron'      => __( 'scheduled tasks', 'usagewitness' ),
	);
}

/**
 * @param string $ctx Nom interne du contexte.
 * @return string Son libellé, ou le nom lui-même s'il est inconnu.
 */
function temoin_libelle_contexte( $ctx ) {
	$libelles = temoin_libelles_contextes();
	return isset( $libelles[ $ctx ] ) ? $libelles[ $ctx ] : (string) $ctx;
}

/**
 * @param string $jour Date au format AAAA-MM-JJ.
 * @return string Date au format choisi dans les réglages du site, dans sa langue.
 */
function temoin_date( $jour ) {
	$texte = mysql2date( (string) get_option( 'date_format' ), (string) $jour );
	return is_string( $texte ) && '' !== $texte ? $texte : (string) $jour;
}

/**
 * @param string $sig Nom du signal.
 * @return string HTML : le libellé du signal, avec son explication au survol.
 */
function temoin_libelle_survol( $sig ) {
	$libelles     = temoin_libelles_signaux();
	$explications = temoin_explications_signaux();
	$libelle      = isset( $libelles[ $sig ] ) ? $libelles[ $sig ] : $sig;
	if ( ! isset( $explications[ $sig ] ) ) {
		return esc_html( $libelle );
	}
	return '<span class="temoin-survol" title="' . esc_attr( $explications[ $sig ] ) . '">' . esc_html( $libelle ) . '</span>';
}

/**
 * Styles de la page : libellés à explication soulignés en pointillé, lien de dépliage visible.
 *
 * @param string $ecran Nom de l'écran d'administration affiché.
 */
function temoin_rapport_styles( $ecran ) {
	if ( get_plugin_page_hookname( TEMOIN_PAGE, 'tools.php' ) !== $ecran ) {
		return;
	}
	$styles = '.temoin-survol{border-bottom:1px dotted currentColor;cursor:help}'
		. '.temoin-deplier summary{cursor:pointer;color:#2271b1;margin-top:4px;list-style:none}'
		. '.temoin-deplier summary::-webkit-details-marker{display:none}'
		. '.temoin-deplier summary::before{content:"\25B8  ";}'
		. '.temoin-deplier[open] summary::before{content:"\25BE  ";}'
		. '.temoin-deplier summary:hover{text-decoration:underline}';
	wp_register_style( 'temoin-rapport', false, array(), TEMOIN_VERSION );
	wp_enqueue_style( 'temoin-rapport' );
	wp_add_inline_style( 'temoin-rapport', $styles );
}

/**
 * @return array Plugins installés : dossier => array( nom, actif ).
 */
function temoin_plugins_installes() {
	if ( ! function_exists( 'get_plugins' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}
	$liste = array();
	foreach ( get_plugins() as $fichier => $donnees ) {
		$dossier = dirname( $fichier );
		$dossier = '.' === $dossier ? $fichier : $dossier;
		if ( TEMOIN_SLUG === $dossier ) {
			continue;
		}
		$liste[ $dossier ] = array(
			'nom'   => isset( $donnees['Name'] ) ? $donnees['Name'] : $dossier,
			'actif' => is_plugin_active( $fichier ),
		);
	}
	return $liste;
}

/**
 * @return array Couverture : jours observés, premier jour, requêtes par contexte.
 */
function temoin_couverture() {
	global $wpdb;
	$table  = temoin_table();
	$lignes = $wpdb->get_results( $wpdb->prepare( "SELECT ctx, SUM(nb) AS nb, COUNT(DISTINCT jour) AS jours, MIN(jour) AS debut FROM %i WHERE plugin = '' AND sig = 'requete' GROUP BY ctx", $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension, lue fraîche à chaque fois.
	$jours  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT jour) FROM %i WHERE plugin = '' AND sig = 'requete'", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension, lue fraîche à chaque fois.

	$couverture = array( 'jours' => $jours, 'debut' => '', 'requetes' => array(), 'jours_ctx' => array() );
	foreach ( (array) $lignes as $ligne ) {
		$couverture['requetes'][ $ligne['ctx'] ]  = (int) $ligne['nb'];
		$couverture['jours_ctx'][ $ligne['ctx'] ] = (int) $ligne['jours'];
		if ( '' === $couverture['debut'] || $ligne['debut'] < $couverture['debut'] ) {
			$couverture['debut'] = $ligne['debut'];
		}
	}
	return $couverture;
}

/**
 * @return array Par plugin : jours avec signal, dernier jour, totaux par signal, contextes,
 *               et jours avec un signal fort par contexte.
 */
function temoin_synthese_plugins() {
	global $wpdb;
	$table   = temoin_table();
	$jours   = $wpdb->get_results( $wpdb->prepare( "SELECT plugin, COUNT(DISTINCT jour) AS jours, MAX(jour) AS dernier FROM %i WHERE plugin <> '' GROUP BY plugin", $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension, lue fraîche à chaque fois.
	$signaux = $wpdb->get_results( $wpdb->prepare( "SELECT plugin, sig, ctx, SUM(nb) AS nb FROM %i WHERE plugin <> '' GROUP BY plugin, sig, ctx", $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension, lue fraîche à chaque fois.
	// Signaux forts : tout sauf les accroches et les fichiers chargés dans l'administration.
	$forts = $wpdb->get_results( $wpdb->prepare( "SELECT plugin, ctx, COUNT(DISTINCT jour) AS jours FROM %i WHERE plugin <> '' AND sig <> 'action' AND NOT ( sig = 'fichier' AND ctx = 'admin' ) GROUP BY plugin, ctx", $table ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension, lue fraîche à chaque fois.

	$synthese = array();
	foreach ( (array) $jours as $ligne ) {
		$synthese[ $ligne['plugin'] ] = array(
			'jours'     => (int) $ligne['jours'],
			'dernier'   => $ligne['dernier'],
			'signaux'   => array(),
			'contextes' => array(),
			'forts'     => array(),
		);
	}
	foreach ( (array) $forts as $ligne ) {
		if ( isset( $synthese[ $ligne['plugin'] ] ) ) {
			$synthese[ $ligne['plugin'] ]['forts'][ $ligne['ctx'] ] = (int) $ligne['jours'];
		}
	}
	foreach ( (array) $signaux as $ligne ) {
		if ( ! isset( $synthese[ $ligne['plugin'] ] ) ) {
			continue;
		}
		$plugin = $ligne['plugin'];
		$sig    = $ligne['sig'];
		$avant  = isset( $synthese[ $plugin ]['signaux'][ $sig ] ) ? $synthese[ $plugin ]['signaux'][ $sig ] : 0;

		$synthese[ $plugin ]['signaux'][ $sig ]             = $avant + (int) $ligne['nb'];
		$synthese[ $plugin ]['contextes'][ $ligne['ctx'] ] = true;
	}
	return $synthese;
}

/**
 * @return array Par plugin : les détails les plus fréquents (signal, contexte, détail, nombre).
 */
function temoin_details_plugins() {
	global $wpdb;
	$table  = temoin_table();
	$lignes = $wpdb->get_results( $wpdb->prepare( "SELECT plugin, sig, ctx, detail, SUM(nb) AS nb FROM %i WHERE plugin <> '' GROUP BY plugin, sig, ctx, detail ORDER BY plugin, nb DESC LIMIT %d", $table, TEMOIN_MAX_LIGNES_LUES ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension, lue fraîche à chaque fois.

	$details = array();
	foreach ( (array) $lignes as $ligne ) {
		$plugin = $ligne['plugin'];
		if ( ! isset( $details[ $plugin ] ) ) {
			$details[ $plugin ] = array();
		}
		if ( count( $details[ $plugin ] ) < TEMOIN_MAX_DETAILS ) {
			$details[ $plugin ][] = $ligne;
		}
	}
	return $details;
}

/**
 * Présence des signaux forts, contexte par contexte, rapportée aux jours où ce contexte a été
 * observé : un plugin vu chaque fois que l'administration est ouverte y est présent 8 jours
 * sur 8, même si l'administration n'a été ouverte que 8 jours sur 19.
 *
 * @param array $forts     Contexte => jours avec un signal fort.
 * @param array $jours_ctx Contexte => jours où ce contexte a été observé.
 * @return array( meilleur taux, morceaux de phrase triés du plus présent au moins présent )
 */
function temoin_presence_forte( array $forts, array $jours_ctx ) {
	$taux     = array();
	$morceaux = array();
	foreach ( $forts as $ctx => $jours ) {
		$base = isset( $jours_ctx[ $ctx ] ) ? (int) $jours_ctx[ $ctx ] : 0;
		if ( $base < 1 ) {
			continue;
		}
		$jours        = min( (int) $jours, $base );
		$taux[ $ctx ] = $jours / $base;
		/* translators: 1: context (public pages, admin...), 2: days with a signal, 3: days observed. */
		$morceaux[ $ctx ] = sprintf( _n( '%1$s %2$d day out of %3$d', '%1$s %2$d days out of %3$d', $jours, 'usagewitness' ), temoin_libelle_contexte( $ctx ), $jours, $base );
	}
	arsort( $taux );
	$tries = array();
	foreach ( array_keys( $taux ) as $ctx ) {
		$tries[] = $morceaux[ $ctx ];
	}
	return array( empty( $taux ) ? 0.0 : (float) reset( $taux ), $tries );
}

/**
 * @param bool       $actif      Le plugin est-il actif ?
 * @param array|null $synthese   Sa synthèse, ou null s'il n'a aucun signal.
 * @param array      $couverture Résultat de temoin_couverture().
 * @return array( clé, libellé, explication )
 */
function temoin_verdict( $actif, $synthese, array $couverture ) {
	$jours_obs = (int) $couverture['jours'];
	if ( ! $actif ) {
		return array( 'desactive', __( 'Deactivated', 'usagewitness' ), __( 'Not observed: it does not run.', 'usagewitness' ) );
	}
	if ( $jours_obs < 1 ) {
		return array( 'attente', __( 'Waiting', 'usagewitness' ), __( 'Not enough observation yet.', 'usagewitness' ) );
	}
	if ( null === $synthese ) {
		/* translators: %d: number of days observed. */
		$phrase = sprintf( _n( 'No signal in %d day.', 'No signal in %d days.', $jours_obs, 'usagewitness' ), $jours_obs );
		return array( 'silencieux', __( 'Silent', 'usagewitness' ), $phrase . ' ' . __( 'It may also act while it loads, before the witness can see it, or on an event that did not happen.', 'usagewitness' ) );
	}
	/* translators: %s: date of the last signal. */
	$dernier = ' ' . sprintf( __( 'Last signal on %s.', 'usagewitness' ), temoin_date( $synthese['dernier'] ) );
	if ( empty( $synthese['forts'] ) ) {
		/* translators: 1: days with a signal, 2: days observed. */
		$phrase = sprintf( _n( 'Only hooks or files loaded in the admin, %1$d day out of %2$d: it is seen taking part, not being useful.', 'Only hooks or files loaded in the admin, %1$d days out of %2$d: it is seen taking part, not being useful.', (int) $synthese['jours'], 'usagewitness' ), $synthese['jours'], $jours_obs );
		return array( 'discret', __( 'Discreet', 'usagewitness' ), $phrase . $dernier );
	}
	$presence = temoin_presence_forte( $synthese['forts'], $couverture['jours_ctx'] );
	/* translators: %s: list such as "admin 8 days out of 8, public pages 3 days out of 19". */
	$phrase = sprintf( __( 'Strong signals: %s.', 'usagewitness' ), implode( ', ', array_slice( $presence[1], 0, 3 ) ) );
	if ( $presence[0] >= 0.5 ) {
		return array( 'actif', __( 'Active', 'usagewitness' ), $phrase . $dernier );
	}
	return array( 'discret', __( 'Discreet', 'usagewitness' ), $phrase . $dernier );
}

/**
 * Affiche la page du rapport.
 */
function temoin_rapport_afficher() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}
	if ( ! temoin_table_prete() ) {
		echo '<div class="wrap"><h1>' . esc_html__( 'UsageWitness', 'usagewitness' ) . '</h1>';
		temoin_rapport_avis();
		echo '<p>' . esc_html__( 'The database table of the plugin could not be created, so nothing is counted yet. A new attempt is made every hour.', 'usagewitness' ) . '</p></div>';
		return;
	}
	$couverture = temoin_couverture();
	$synthese   = temoin_synthese_plugins();
	$details    = temoin_details_plugins();

	echo '<div class="wrap"><h1>' . esc_html__( 'UsageWitness', 'usagewitness' ) . '</h1>';
	temoin_rapport_avis();
	temoin_rapport_couverture( $couverture );
	temoin_rapport_tableau( temoin_plugins_installes(), $synthese, $details, $couverture );

	$export = wp_nonce_url( admin_url( 'admin-post.php?action=temoin_export' ), 'temoin_export' );
	echo '<p><a class="button" href="' . esc_url( $export ) . '">' . esc_html__( 'Export the counters (CSV)', 'usagewitness' ) . '</a></p>';
	echo '<p class="description">' . esc_html__( 'Known limit: what a plugin does while it loads, before WordPress fires its first hooks, stays out of sight (a firewall or a country blocker, for example). The report never says "remove": it says what it saw, and over how long.', 'usagewitness' ) . '</p>';
	echo '</div>';
}

/**
 * Avis : dernière erreur du témoin, plafond atteint.
 */
function temoin_rapport_avis() {
	$erreur = get_option( TEMOIN_OPTION_ERREUR );
	if ( is_array( $erreur ) && isset( $erreur['message'], $erreur['quand'] ) ) {
		$quand = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), (int) $erreur['quand'] );
		/* translators: 1: date and time, 2: error message. */
		$texte = sprintf( __( 'Last error of the witness (%1$s): %2$s', 'usagewitness' ), $quand, $erreur['message'] );
		echo '<div class="notice notice-warning"><p>' . esc_html( $texte ) . '</p></div>';
	}
	if ( 1 === (int) get_option( TEMOIN_OPTION_PLEIN, 0 ) ) {
		echo '<div class="notice notice-warning"><p>' . esc_html__( 'Row limit reached: collection is paused until the oldest days are erased.', 'usagewitness' ) . '</p></div>';
	}
}

/**
 * @param array $couverture Résultat de temoin_couverture().
 */
function temoin_rapport_couverture( array $couverture ) {
	if ( 0 === $couverture['jours'] ) {
		echo '<p>' . esc_html__( 'No request observed yet. Come back in a few days.', 'usagewitness' ) . '</p>';
		return;
	}
	$morceaux = array();
	foreach ( $couverture['requetes'] as $ctx => $nb ) {
		$morceaux[] = number_format_i18n( $nb ) . ' ' . temoin_libelle_contexte( $ctx );
	}
	/* translators: 1: first day, 2: number of days, 3: requests per context. */
	$texte = sprintf( _n( 'Watching since %1$s: %2$d day, requests observed: %3$s.', 'Watching since %1$s: %2$d days, requests observed: %3$s.', $couverture['jours'], 'usagewitness' ), temoin_date( $couverture['debut'] ), $couverture['jours'], implode( ', ', $morceaux ) );
	echo '<p>' . esc_html( $texte ) . '</p>';
	if ( empty( $couverture['requetes']['connexion'] ) ) {
		echo '<p>' . esc_html__( 'No login page observed: a plugin that only acts at login cannot be judged yet.', 'usagewitness' ) . '</p>';
	}
}

/**
 * @param array $installes  Plugins installés.
 * @param array $synthese   Synthèse par plugin.
 * @param array $details    Détails par plugin.
 * @param array $couverture Résultat de temoin_couverture().
 */
function temoin_rapport_tableau( array $installes, array $synthese, array $details, array $couverture ) {
	$titres = array( __( 'Plugin', 'usagewitness' ), __( 'Verdict', 'usagewitness' ), __( 'What the witness saw', 'usagewitness' ), __( 'Contexts', 'usagewitness' ) );
	echo '<table class="widefat striped"><thead><tr>';
	foreach ( $titres as $titre ) {
		echo '<th>' . esc_html( $titre ) . '</th>';
	}
	echo '</tr></thead><tbody>';
	foreach ( $installes as $dossier => $plugin ) {
		$cle      = temoin_nettoyer( $dossier, 100 ); // Même nettoyage qu'à l'écriture.
		$s        = isset( $synthese[ $cle ] ) ? $synthese[ $cle ] : null;
		$verdict  = temoin_verdict( $plugin['actif'], $s, $couverture );
		$contexte = $s ? implode( ', ', array_map( 'temoin_libelle_contexte', array_keys( $s['contextes'] ) ) ) : '';
		echo '<tr><td><strong>' . esc_html( $plugin['nom'] ) . '</strong><br><code>' . esc_html( $dossier ) . '</code></td>';
		echo '<td><strong>' . esc_html( $verdict[1] ) . '</strong><br>' . esc_html( $verdict[2] ) . '</td>';
		echo '<td>';
		temoin_rapport_signaux( $s, isset( $details[ $cle ] ) ? $details[ $cle ] : array() );
		echo '</td><td>' . esc_html( $contexte ) . '</td></tr>';
	}
	echo '</tbody></table>';
}

/**
 * @param array|null $s       Synthèse du plugin.
 * @param array      $details Détails du plugin.
 */
function temoin_rapport_signaux( $s, array $details ) {
	if ( null === $s ) {
		echo '&nbsp;';
		return;
	}
	$resume = array();
	foreach ( $s['signaux'] as $sig => $nb ) {
		$resume[] = temoin_libelle_survol( $sig ) . ': ' . esc_html( number_format_i18n( (int) $nb ) );
	}
	echo wp_kses_post( implode( ' · ', $resume ) );
	/* translators: %d: number of detail lines. */
	$deplier = sprintf( __( 'Show details (%d)', 'usagewitness' ), count( $details ) );
	echo '<details class="temoin-deplier"><summary>' . esc_html( $deplier ) . '</summary><ul>';
	foreach ( $details as $ligne ) {
		$detail = TEMOIN_AUTRES_PAGES === $ligne['detail'] ? __( 'other pages', 'usagewitness' ) : $ligne['detail'];
		$suite  = ' (' . temoin_libelle_contexte( $ligne['ctx'] ) . ') ' . $detail . ': ' . number_format_i18n( (int) $ligne['nb'] );
		echo '<li>' . wp_kses_post( temoin_libelle_survol( $ligne['sig'] ) ) . esc_html( $suite ) . '</li>';
	}
	echo '</ul></details>';
}

/**
 * Export CSV des compteurs agrégés, par plugin, signal, contexte et détail.
 * Les colonnes gardent les noms internes : le fichier sert à l'analyse, pas à la lecture.
 */
function temoin_rapport_export() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Access denied.', 'usagewitness' ) );
	}
	check_admin_referer( 'temoin_export' );
	if ( ! temoin_table_prete() ) {
		wp_die( esc_html__( 'Export failed.', 'usagewitness' ) );
	}

	global $wpdb;
	$table  = temoin_table();
	$lignes = $wpdb->get_results( $wpdb->prepare( "SELECT plugin, sig, ctx, detail, SUM(nb) AS nb, COUNT(DISTINCT jour) AS jours, MAX(jour) AS dernier FROM %i GROUP BY plugin, sig, ctx, detail ORDER BY plugin, sig LIMIT %d", $table, TEMOIN_MAX_LIGNES ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension, lue fraîche à chaque fois.

	nocache_headers();
	header( 'Content-Type: text/csv; charset=utf-8' );
	header( 'Content-Disposition: attachment; filename=usagewitness-' . gmdate( 'Y-m-d' ) . '.csv' );
	$sortie = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
	if ( false === $sortie ) {
		wp_die( esc_html__( 'Export failed.', 'usagewitness' ) );
	}
	fputcsv( $sortie, array( 'plugin', 'signal', 'context', 'detail', 'count', 'days', 'last_day' ) );
	foreach ( (array) $lignes as $ligne ) {
		fputcsv( $sortie, array_values( $ligne ) );
	}
	fclose( $sortie ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
	exit;
}
