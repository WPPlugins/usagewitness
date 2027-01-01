<?php
/**
 * Écriture dans la page (0.4.0) : une accroche à wp_head ou wp_footer qui écrit quelque chose
 * (un script de mesure, une balise, un menu) fait un vrai travail ; une accroche qui n'écrit
 * rien ne prouve qu'une participation. Le bilan du 12 novembre 2026 l'a montré : Header Footer
 * Code Manager insère Matomo sur chaque page publique, et le témoin n'y voyait qu'une accroche.
 *
 * Au début de wp_head et de wp_footer, chaque fonction d'un plugin accrochée à ce crochet est
 * remplacée par une enveloppe qui compare la longueur de la page avant et après son passage. Si
 * elle a grandi, la fonction a écrit (signal « ecriture »). À la fin du crochet, les fonctions
 * d'origine sont remises, pour que la suite (le relevé des accroches en fin de requête, un
 * has_action tardif) les retrouve.
 *
 * Aucun tampon n'est ouvert ici (1.0.2) : l'enveloppe lit seulement celui de WordPress (depuis la
 * 6.9, « template enhancement output buffer »), que WordPress ouvre et ferme lui-même. Sans
 * tampon ouvert, ou si la fonction en ouvre ou en ferme un, rien n'est noté et rien n'est touché.
 *
 * @package UsageWitness
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'TEMOIN_MAX_ENVELOPPES', 200 );

/**
 * Branche l'écriture sur wp_head et wp_footer (pages publiques seulement : l'admin a les siens).
 */
function temoin_ecriture_brancher() {
	// WordPress 6.9 and later: ask core for its own output buffer. Core opens and closes it, we only read its length.
	add_filter( 'wp_should_output_buffer_template_for_enhancement', '__return_true' );
	foreach ( array( 'wp_head', 'wp_footer' ) as $crochet ) {
		add_action( $crochet, 'temoin_envelopper', PHP_INT_MIN, 0 );
		add_action( $crochet, 'temoin_desenvelopper', PHP_INT_MAX, 0 );
	}
}

/**
 * Fonctions d'origine remplacées, par crochet : [crochet][priorité][identifiant] => fonction.
 *
 * @param string|null $crochet   Crochet à enregistrer, ou null pour lire.
 * @param array|null  $originaux Fonctions d'origine de ce crochet.
 * @return array
 */
function temoin_originaux( $crochet = null, $originaux = null ) {
	static $registre = array();
	if ( is_string( $crochet ) && is_array( $originaux ) ) {
		$registre[ $crochet ] = $originaux;
	}
	return $registre;
}

/**
 * Début du crochet : enveloppe les fonctions des plugins.
 */
function temoin_envelopper() {
	$crochet = current_action();
	$hook    = isset( $GLOBALS['wp_filter'][ $crochet ] ) ? $GLOBALS['wp_filter'][ $crochet ] : null;
	if ( ! ( $hook instanceof WP_Hook ) ) {
		return;
	}
	$originaux = array();
	$nombre    = 0;
	foreach ( $hook->callbacks as $priorite => $rappels ) {
		if ( PHP_INT_MIN === $priorite || PHP_INT_MAX === $priorite ) {
			continue;
		}
		foreach ( $rappels as $id => $rappel ) {
			if ( $nombre >= TEMOIN_MAX_ENVELOPPES ) {
				break 2;
			}
			$fonction = isset( $rappel['function'] ) ? $rappel['function'] : null;
			$plugin   = temoin_plugin_du_rappel( $fonction );
			if ( '' === $plugin || TEMOIN_SLUG === $plugin || ! is_callable( $fonction ) ) {
				continue;
			}
			$nombre++;
			$originaux[ $priorite ][ $id ]                    = $fonction;
			$hook->callbacks[ $priorite ][ $id ]['function'] = temoin_enveloppe( $fonction, $plugin, $crochet );
		}
	}
	temoin_originaux( $crochet, $originaux );
}

/**
 * Fin du crochet : remet les fonctions d'origine.
 */
function temoin_desenvelopper() {
	$crochet  = current_action();
	$registre = temoin_originaux();
	$hook     = isset( $GLOBALS['wp_filter'][ $crochet ] ) ? $GLOBALS['wp_filter'][ $crochet ] : null;
	if ( ! ( $hook instanceof WP_Hook ) || empty( $registre[ $crochet ] ) ) {
		return;
	}
	foreach ( $registre[ $crochet ] as $priorite => $fonctions ) {
		foreach ( $fonctions as $id => $fonction ) {
			if ( isset( $hook->callbacks[ $priorite ][ $id ] ) ) {
				$hook->callbacks[ $priorite ][ $id ]['function'] = $fonction;
			}
		}
	}
	temoin_originaux( $crochet, array() );
}

/**
 * @param callable $fonction Fonction d'origine.
 * @param string   $plugin   Plugin auquel elle appartient.
 * @param string   $crochet  wp_head ou wp_footer.
 * @return Closure Enveloppe qui appelle la fonction et note si elle a écrit dans la page.
 */
function temoin_enveloppe( $fonction, $plugin, $crochet ) {
	return function ( ...$arguments ) use ( $fonction, $plugin, $crochet ) {
		$niveau = ob_get_level();
		$avant  = ob_get_length();
		$retour = call_user_func_array( $fonction, $arguments );
		if ( false !== $avant && ob_get_level() === $niveau && temoin_a_ecrit( $avant ) ) {
			temoin_noter( $plugin, 'ecriture', $crochet );
		}
		return $retour;
	};
}

/**
 * @param int $avant Longueur du tampon en cours avant l'appel.
 * @return bool Vrai si autre chose que des blancs ou des commentaires HTML a été ajouté depuis.
 */
function temoin_a_ecrit( $avant ) {
	if ( (int) ob_get_length() <= $avant ) {
		return false;
	}
	$ajout = substr( (string) ob_get_contents(), $avant );
	// Un simple commentaire HTML (une mention de crédit, par exemple) n'est pas un travail.
	return '' !== trim( (string) preg_replace( '/<!--.*?-->/s', '', $ajout ) );
}
