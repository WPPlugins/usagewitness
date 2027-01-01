<?php
/**
 * Stockage : une table de compteurs agrégés, par jour, plugin, signal, contexte et détail.
 *
 * Jamais de journal brut : une requête ajoute des compteurs, elle ne crée pas de ligne
 * nouvelle si la combinaison existe déjà. L'entretien quotidien efface les jours trop
 * anciens, resserre les chemins de pages des jours passés (les plus vus gardés, le reste
 * regroupé) et arrête la collecte si le plafond de lignes est atteint.
 *
 * @package UsageWitness
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TEMOIN_VERSION_SCHEMA', '1' );
define( 'TEMOIN_JOURS_GARDES', 60 );
define( 'TEMOIN_MAX_LIGNES', 100000 );
define( 'TEMOIN_MAX_PAGES', 20 );
define( 'TEMOIN_AUTRES_PAGES', '(other pages)' );
define( 'TEMOIN_MAX_GROUPES', 500 );
define( 'TEMOIN_MAX_LIGNES_GROUPE', 5000 );
define( 'TEMOIN_OPTION_SCHEMA', 'temoin_version_schema' );
define( 'TEMOIN_OPTION_PLEIN', 'temoin_plein' );
define( 'TEMOIN_OPTION_ERREUR', 'temoin_derniere_erreur' );
define( 'TEMOIN_OPTION_ECHANTILLON', 'temoin_echantillon' );
define( 'TEMOIN_PAUSE_INSTALLATION', 'temoin_pause_installation' );

/**
 * @return string Nom complet de la table.
 */
function temoin_table() {
	global $wpdb;
	return $wpdb->prefix . 'temoin_usage';
}

/**
 * Crée ou met à jour la table, et programme l'entretien quotidien. Si la table n'a pas pu être
 * créée, la version du schéma n'est pas posée : rien n'est compté, le rapport montre l'erreur et
 * un nouvel essai a lieu au plus une fois par heure.
 *
 * @return bool Vrai si la table est prête.
 */
function temoin_installer() {
	global $wpdb;
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$table   = temoin_table();
	$charset = $wpdb->get_charset_collate();
	// These columns only hold printable ASCII (see temoin_nettoyer): one byte per character keeps
	// the unique key near 330 bytes, under every index limit (767 bytes InnoDB, 1000 bytes MyISAM).
	$sql = "CREATE TABLE {$table} (
		id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
		jour date NOT NULL,
		plugin varchar(100) CHARACTER SET ascii NOT NULL DEFAULT '',
		sig varchar(20) CHARACTER SET ascii NOT NULL DEFAULT '',
		ctx varchar(12) CHARACTER SET ascii NOT NULL DEFAULT '',
		detail varchar(191) CHARACTER SET ascii NOT NULL DEFAULT '',
		nb int(10) unsigned NOT NULL DEFAULT 0,
		PRIMARY KEY  (id),
		UNIQUE KEY cle (jour,plugin,sig,ctx,detail),
		KEY plugin_jour (plugin,jour)
	) {$charset};";

	// Un échec va dans le rapport, pas à l'écran pendant l'activation.
	$silence = $wpdb->suppress_errors( true );
	dbDelta( $sql );
	$erreur = (string) $wpdb->last_error;
	$trouve = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- vérifie que la table existe vraiment.
	$wpdb->suppress_errors( $silence );
	if ( null === $trouve || 0 !== strcasecmp( $table, (string) $trouve ) ) {
		temoin_memoriser_erreur( 'installation: ' . $erreur );
		set_transient( TEMOIN_PAUSE_INSTALLATION, 1, HOUR_IN_SECONDS );
		return false;
	}

	if ( ! temoin_table_prete() ) {
		delete_option( TEMOIN_OPTION_ERREUR );
		delete_transient( TEMOIN_PAUSE_INSTALLATION );
	}
	update_option( TEMOIN_OPTION_SCHEMA, TEMOIN_VERSION_SCHEMA, false );
	add_option( TEMOIN_OPTION_ECHANTILLON, 1, '', false );
	if ( ! wp_next_scheduled( 'temoin_entretien' ) ) {
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', 'temoin_entretien' );
	}
	return true;
}

/**
 * @return bool Vrai si la table a été créée : la version du schéma n'est posée qu'à ce moment.
 */
function temoin_table_prete() {
	return get_option( TEMOIN_OPTION_SCHEMA ) === TEMOIN_VERSION_SCHEMA;
}

/**
 * Rattrape une installation faite sans le crochet d'activation (copie par fichiers), ou une
 * création de table qui a échoué.
 */
function temoin_verifier_schema() {
	if ( ! temoin_table_prete() && false === get_transient( TEMOIN_PAUSE_INSTALLATION ) ) {
		temoin_installer();
	}
}

/**
 * À la désactivation : on arrête l'entretien, les données restent jusqu'à la désinstallation.
 */
function temoin_desactiver() {
	wp_clear_scheduled_hook( 'temoin_entretien' );
}

/**
 * Efface les jours trop anciens, puis bloque la collecte si le plafond est atteint.
 */
function temoin_entretien_quotidien() {
	global $wpdb;
	if ( ! temoin_table_prete() ) {
		return;
	}
	$table  = temoin_table();
	$limite = gmdate( 'Y-m-d', time() - TEMOIN_JOURS_GARDES * DAY_IN_SECONDS );

	$efface = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE jour < %s", $table, $limite ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension, lue fraîche à chaque fois.
	if ( false === $efface ) {
		temoin_memoriser_erreur( 'maintenance: ' . $wpdb->last_error );
		return;
	}

	temoin_resserrer_pages();

	$lignes = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i", $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension, lue fraîche à chaque fois.
	update_option( TEMOIN_OPTION_PLEIN, $lignes >= TEMOIN_MAX_LIGNES ? 1 : 0, false );
}

/**
 * Pour chaque jour passé, chaque plugin et chaque contexte : garde les TEMOIN_MAX_PAGES chemins
 * les plus vus et regroupe les autres sous TEMOIN_AUTRES_PAGES. Sans ça, la table grandit avec
 * le nombre de pages du site. Un groupe trop gros pour un passage finit au passage suivant.
 */
function temoin_resserrer_pages() {
	global $wpdb;
	$table   = temoin_table();
	$groupes = $wpdb->get_results( $wpdb->prepare( "SELECT jour, plugin, ctx FROM %i WHERE sig = 'page' AND detail <> %s AND jour < %s GROUP BY jour, plugin, ctx HAVING COUNT(*) > %d LIMIT %d", $table, TEMOIN_AUTRES_PAGES, current_time( 'Y-m-d' ), TEMOIN_MAX_PAGES, TEMOIN_MAX_GROUPES ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension, lue fraîche à chaque fois.
	if ( null === $groupes || '' !== $wpdb->last_error ) {
		temoin_memoriser_erreur( 'maintenance: ' . $wpdb->last_error );
		return;
	}
	foreach ( $groupes as $groupe ) {
		if ( ! temoin_resserrer_groupe( $groupe['jour'], $groupe['plugin'], $groupe['ctx'] ) ) {
			return;
		}
	}
}

/**
 * Regroupe les chemins au-delà des TEMOIN_MAX_PAGES premiers, pour un jour, un plugin, un contexte.
 *
 * @param string $jour   Jour (Y-m-d).
 * @param string $plugin Dossier du plugin.
 * @param string $ctx    Contexte.
 * @return bool Faux si une requête a échoué (l'erreur est gardée).
 */
function temoin_resserrer_groupe( $jour, $plugin, $ctx ) {
	global $wpdb;
	$table  = temoin_table();
	$lignes = $wpdb->get_results( $wpdb->prepare( "SELECT id, nb FROM %i WHERE jour = %s AND plugin = %s AND sig = 'page' AND ctx = %s AND detail <> %s ORDER BY nb DESC, id LIMIT %d, %d", $table, $jour, $plugin, $ctx, TEMOIN_AUTRES_PAGES, TEMOIN_MAX_PAGES, TEMOIN_MAX_LIGNES_GROUPE ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension, lue fraîche à chaque fois.
	if ( null === $lignes || '' !== $wpdb->last_error ) {
		temoin_memoriser_erreur( 'maintenance: ' . $wpdb->last_error );
		return false;
	}
	if ( empty( $lignes ) ) {
		return true;
	}

	$ids   = array_map( 'intval', wp_list_pluck( $lignes, 'id' ) );
	$total = array_sum( array_map( 'intval', wp_list_pluck( $lignes, 'nb' ) ) );

	$ajout = $wpdb->query( $wpdb->prepare( "INSERT INTO %i (jour,plugin,sig,ctx,detail,nb) VALUES (%s,%s,'page',%s,%s,%d) ON DUPLICATE KEY UPDATE nb = nb + VALUES(nb)", $table, $jour, $plugin, $ctx, TEMOIN_AUTRES_PAGES, $total ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- table propre à l'extension.
	if ( false === $ajout ) {
		temoin_memoriser_erreur( 'maintenance: ' . $wpdb->last_error );
		return false;
	}

	// Les identifiants viennent de la table et passent par intval : la liste ne contient que des entiers.
	$marqueurs = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
	$efface    = $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($marqueurs)", array_merge( array( $table ), $ids ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery -- $marqueurs ne contient que des %d.
	if ( false === $efface ) {
		temoin_memoriser_erreur( 'maintenance: ' . $wpdb->last_error );
		return false;
	}
	return true;
}

/**
 * Garde la dernière erreur pour le rapport : le témoin ne doit jamais casser une page.
 *
 * @param string $message Texte de l'erreur.
 */
function temoin_memoriser_erreur( $message ) {
	$message = substr( (string) $message, 0, 500 );
	update_option( TEMOIN_OPTION_ERREUR, array( 'quand' => time(), 'message' => $message ), false );
}

/**
 * Écrit les compteurs d'une requête, en une seule requête SQL.
 *
 * @param array  $compteurs Clé "plugin\tsignal\tdétail" => nombre.
 * @param string $ctx       Contexte de la requête.
 * @return bool
 */
function temoin_enregistrer( array $compteurs, $ctx ) {
	global $wpdb;
	if ( empty( $compteurs ) || '' === $ctx ) {
		return false;
	}

	$jour     = current_time( 'Y-m-d' );
	$morceaux = array();
	$valeurs  = array();
	foreach ( $compteurs as $cle => $nb ) {
		$parties = explode( "\t", $cle, 3 );
		if ( 3 !== count( $parties ) ) {
			continue;
		}
		$morceaux[] = '(%s,%s,%s,%s,%s,%d)';
		array_push( $valeurs, $jour, $parties[0], $parties[1], $ctx, $parties[2], (int) $nb );
	}
	if ( empty( $morceaux ) ) {
		return false;
	}

	// La requête n'est faite que de marqueurs (%i, %s, %d) : chaque valeur passe par prepare().
	array_unshift( $valeurs, temoin_table() );
	$sql  = 'INSERT INTO %i (jour,plugin,sig,ctx,detail,nb) VALUES ' . implode( ',', $morceaux )
		. ' ON DUPLICATE KEY UPDATE nb = nb + VALUES(nb)';
	$fait = $wpdb->query( $wpdb->prepare( $sql, $valeurs ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery, PluginCheck.Security.DirectDB.UnescapedDBParameter -- $sql ne contient que des marqueurs.
	if ( false === $fait ) {
		temoin_memoriser_erreur( 'recording: ' . $wpdb->last_error );
		return false;
	}
	return true;
}
