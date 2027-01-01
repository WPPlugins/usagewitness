<?php
/**
 * Attribution : retrouver le plugin d'où vient une fonction ou un fichier.
 *
 * PHP sait dire dans quel fichier une fonction est écrite (Reflection). Si ce fichier est
 * dans le dossier des plugins, le premier dossier du chemin est le plugin. Le témoin
 * s'exclut lui-même : il ne doit jamais se voir agir.
 *
 * @package UsageWitness
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TEMOIN_MAX_CACHE', 4000 );

/**
 * @return string Dossier des plugins, normalisé, avec la barre finale.
 */
function temoin_racine_plugins() {
	static $racine = null;
	if ( null === $racine ) {
		$racine = trailingslashit( wp_normalize_path( WP_PLUGIN_DIR ) );
	}
	return $racine;
}

/**
 * @param string $fichier Chemin d'un fichier PHP.
 * @return string Dossier du plugin (ou nom du fichier pour un plugin d'un seul fichier), ou ''.
 */
function temoin_plugin_du_fichier( $fichier ) {
	if ( ! is_string( $fichier ) || '' === $fichier ) {
		return '';
	}
	$fichier = wp_normalize_path( $fichier );
	$racine  = temoin_racine_plugins();
	if ( 0 !== strpos( $fichier, $racine ) ) {
		return '';
	}
	$reste  = substr( $fichier, strlen( $racine ) );
	$plugin = strtok( $reste, '/' );
	if ( false === $plugin || TEMOIN_SLUG === $plugin ) {
		return '';
	}
	return temoin_nettoyer( $plugin, 100 );
}

/**
 * @param string $src Adresse d'un script ou d'une feuille de style.
 * @return string Dossier du plugin qui le fournit, ou ''.
 */
function temoin_plugin_de_url( $src ) {
	if ( ! is_string( $src ) || '' === $src ) {
		return '';
	}
	static $base = null;
	if ( null === $base ) {
		$base = trailingslashit( (string) wp_parse_url( plugins_url(), PHP_URL_PATH ) );
	}
	$chemin = (string) wp_parse_url( $src, PHP_URL_PATH );
	if ( '' === $chemin || 0 !== strpos( $chemin, $base ) ) {
		return '';
	}
	$plugin = strtok( substr( $chemin, strlen( $base ) ), '/' );
	if ( false === $plugin || TEMOIN_SLUG === $plugin ) {
		return '';
	}
	return temoin_nettoyer( $plugin, 100 );
}

/**
 * @param mixed $rappel Fonction accrochée (nom, tableau objet/méthode, closure, objet appelable).
 * @return string Plugin d'où elle vient, ou ''.
 */
function temoin_plugin_du_rappel( $rappel ) {
	static $cache = array();
	$cle = temoin_cle_rappel( $rappel );
	if ( '' !== $cle && isset( $cache[ $cle ] ) ) {
		return $cache[ $cle ];
	}
	$plugin = temoin_plugin_du_fichier( temoin_fichier_du_rappel( $rappel ) );
	if ( '' !== $cle && count( $cache ) < TEMOIN_MAX_CACHE ) {
		$cache[ $cle ] = $plugin;
	}
	return $plugin;
}

/**
 * @param mixed $rappel Fonction accrochée.
 * @return string Clé stable pour la durée de la requête, ou '' si on ne sait pas en faire une.
 */
function temoin_cle_rappel( $rappel ) {
	if ( is_string( $rappel ) ) {
		return $rappel;
	}
	if ( is_object( $rappel ) ) {
		return 'o' . spl_object_id( $rappel );
	}
	if ( is_array( $rappel ) && 2 === count( $rappel ) && is_string( $rappel[1] ) ) {
		$cible = is_object( $rappel[0] ) ? get_class( $rappel[0] ) : (string) $rappel[0];
		return $cible . '::' . $rappel[1];
	}
	return '';
}

/**
 * @param mixed $rappel Fonction accrochée.
 * @return string Fichier où elle est écrite, ou '' (fonction interne de PHP, méthode magique).
 */
function temoin_fichier_du_rappel( $rappel ) {
	try {
		if ( is_string( $rappel ) && false !== strpos( $rappel, '::' ) ) {
			$reflet = new ReflectionMethod( $rappel );
		} elseif ( is_string( $rappel ) || $rappel instanceof Closure ) {
			$reflet = new ReflectionFunction( $rappel );
		} elseif ( is_array( $rappel ) && 2 === count( $rappel ) ) {
			$reflet = new ReflectionMethod( $rappel[0], (string) $rappel[1] );
		} elseif ( is_object( $rappel ) && method_exists( $rappel, '__invoke' ) ) {
			$reflet = new ReflectionMethod( $rappel, '__invoke' );
		} else {
			return '';
		}
	} catch ( ReflectionException $e ) {
		return '';
	}
	$fichier = $reflet->getFileName();
	return is_string( $fichier ) ? $fichier : '';
}

/**
 * Ne garde que l'ASCII imprimable : la base peut être en utf8mb3, où un caractère sur
 * 4 octets fait échouer toute l'écriture sans bruit.
 *
 * @param string $texte  Texte à nettoyer.
 * @param int    $taille Longueur maximale.
 * @return string
 */
function temoin_nettoyer( $texte, $taille ) {
	$texte = preg_replace( '/[^\x20-\x7E]/', '', (string) $texte );
	return substr( (string) $texte, 0, max( 1, (int) $taille ) );
}
