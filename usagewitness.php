<?php
/**
 * Plugin Name:       UsageWitness - What Really Runs on Your Site
 * Description:       Watches the site at work and notes, plugin by plugin, what really acts: hooks, shortcodes, blocks, loaded files, admin screens, scheduled tasks, background calls. Nothing leaves the site.
 * Version:           1.0.2
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            ClaudyRetz
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       usagewitness
 * Domain Path:       /languages
 *
 * @package UsageWitness
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TEMOIN_VERSION', '1.0.2' );
define( 'TEMOIN_DOSSIER', plugin_dir_path( __FILE__ ) );
// Le dossier de l'extension, lu et non écrit en dur : le témoin s'exclut lui-même sous
// n'importe quel nom de dossier.
define( 'TEMOIN_SLUG', dirname( plugin_basename( __FILE__ ) ) );

require_once TEMOIN_DOSSIER . 'includes/stockage.php';
require_once TEMOIN_DOSSIER . 'includes/attribution.php';
require_once TEMOIN_DOSSIER . 'includes/collecte.php';
require_once TEMOIN_DOSSIER . 'includes/ecriture.php';
if ( is_admin() ) {
	require_once TEMOIN_DOSSIER . 'includes/rapport.php';
}

register_activation_hook( __FILE__, 'temoin_installer' );
register_deactivation_hook( __FILE__, 'temoin_desactiver' );
add_action( 'temoin_entretien', 'temoin_entretien_quotidien' );
add_action( 'plugins_loaded', 'temoin_verifier_schema', 1 );

// Pas de load_plugin_textdomain : WordPress charge seul les traductions, celles de
// translate.wordpress.org comme celles du dossier languages/.

// La collecte se branche dès le chargement du fichier : les shortcodes et les blocs
// des autres plugins doivent passer devant elle, quel que soit leur ordre de chargement.
temoin_collecte_brancher();
