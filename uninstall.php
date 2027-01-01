<?php
/**
 * Désinstallation : efface la table, les réglages et l'entretien programmé. Rien ne reste.
 *
 * @package UsageWitness
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;
$temoin_table = $wpdb->prefix . 'temoin_usage';
$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $temoin_table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- la désinstallation retire la table de l'extension.

delete_option( 'temoin_version_schema' );
delete_option( 'temoin_echantillon' );
delete_option( 'temoin_plein' );
delete_option( 'temoin_derniere_erreur' );
delete_transient( 'temoin_pause_installation' );
wp_clear_scheduled_hook( 'temoin_entretien' );
