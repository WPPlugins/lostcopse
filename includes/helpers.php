<?php
/**
 * Path helpers for Lostcopse.
 *
 * @package Lostcopse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalize a request path for logging and redirects.
 *
 * @param string $uri Request URI or path.
 * @return array{path:string, query:string}
 */
function lostcopse_parse_uri( $uri ) {
	$uri = (string) $uri;
	if ( preg_match( '#^https?://[^/]+(/.*)$#i', $uri, $matches ) ) {
		$uri = $matches[1];
	}
	$hash = strpos( $uri, '#' );
	if ( false !== $hash ) {
		$uri = substr( $uri, 0, $hash );
	}
	$query = '';
	$qpos  = strpos( $uri, '?' );
	if ( false !== $qpos ) {
		$query = substr( $uri, $qpos + 1 );
		$uri   = substr( $uri, 0, $qpos );
	}
	$path = rawurldecode( $uri );
	if ( '' === $path || ! isset( $path[0] ) || '/' !== $path[0] ) {
		$path = '/' . ltrim( $path, '/' );
	}
	$path = preg_replace( '#/+#', '/', $path );
	if ( '' === $path ) {
		$path = '/';
	}
	if ( preg_match( '#(^|/)\.\.(/|$)#', $path ) ) {
		$path = '/';
	}
	if ( strlen( $path ) > 191 ) {
		$path = substr( $path, 0, 191 );
	}
	if ( strlen( $query ) > 191 ) {
		$query = substr( $query, 0, 191 );
	}
	return array(
		'path'  => $path,
		'query' => $query,
	);
}

/**
 * Whether a redirect target is safe (relative path or same-host URL).
 *
 * @param string $target Target.
 * @param string $home   Home URL, optional.
 * @return string|false Sanitized target or false.
 */
function lostcopse_sanitize_target( $target, $home = '' ) {
	$target = trim( (string) $target );
	if ( '' === $target ) {
		return false;
	}
	if ( 0 === strpos( $target, '/' ) && 0 !== strpos( $target, '//' ) && ! preg_match( '#(^|/)\.\.(/|$)#', $target ) ) {
		return $target;
	}
	if ( $home && preg_match( '#^https?://#i', $target ) ) {
		$home_host   = wp_parse_url( $home );
		$target_host = wp_parse_url( $target );
		$home_host   = is_array( $home_host ) ? $home_host : array();
		$target_host = is_array( $target_host ) ? $target_host : array();
		if ( isset( $home_host['host'], $target_host['host'] ) && 0 === strcasecmp( $home_host['host'], $target_host['host'] ) ) {
			return $target;
		}
	}
	return false;
}

/**
 * Sanitized request URI from the current request.
 *
 * @return string
 */
function lostcopse_request_uri() {
	if ( ! isset( $_SERVER['REQUEST_URI'] ) ) {
		return '';
	}
	return sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) );
}

/**
 * Build one CSV row without using filesystem functions.
 *
 * @param array $fields Field values.
 * @return string
 */
function lostcopse_csv_row( $fields ) {
	$out = array();
	foreach ( $fields as $field ) {
		$field = (string) $field;
		if ( false !== strpbrk( $field, ",\"\r\n" ) ) {
			$out[] = '"' . str_replace( '"', '""', $field ) . '"';
		} else {
			$out[] = $field;
		}
	}
	return implode( ',', $out );
}

/**
 * Stable unique key for a path plus query string.
 *
 * Used instead of a composite unique index, which can exceed the 767-byte
 * InnoDB key limit under utf8mb4 on older MySQL configurations.
 *
 * @param string $path  Request path.
 * @param string $query Query string.
 * @return string 32-character hex hash.
 */
function lostcopse_path_query_hash( $path, $query ) {
	return md5( (string) $path . "\0" . (string) $query );
}
