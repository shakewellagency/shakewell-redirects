<?php
/**
 * Pure matching and validation rules. No database access except the live-page warning.
 *
 * @package Shakewell\Redirects
 */

namespace Shakewell\Redirects;

defined( 'ABSPATH' ) || exit;

/**
 * A redirect is an array: source, target, code, match, enabled, plus live (enabled and published) on stored ones.
 */
final class Rules {

	public const CODES = array( 301, 302, 307, 308 );

	/**
	 * Cleans a source or target for storage without changing it: trims, and drops control characters.
	 *
	 * Not sanitize_text_field, which deletes percent-encoded octets (%20, %E2%80%93) and so would change URLs.
	 * validate() refuses anything else that is unsafe.
	 *
	 * @param mixed $value Raw value.
	 */
	public static function clean( $value ): string {
		return trim( (string) preg_replace( '/[\x00-\x1f\x7f]/', '', (string) $value ) );
	}

	/**
	 * Normalises a path for matching: no query or fragment, decoded, lower case, one leading slash, no trailing slash.
	 *
	 * @param string $path Request or source path.
	 */
	public static function norm( string $path ): string {
		$path = rawurldecode( (string) preg_replace( '/[?#].*$/s', '', $path ) );
		return '/' . trim( mb_strtolower( $path ), '/' );
	}

	/**
	 * Finds the rule for a path. An exact match wins; otherwise the longest prefix.
	 *
	 * @param string $path  Request path.
	 * @param array  $rules Redirects to search.
	 * @return array|null
	 */
	public static function find( string $path, array $rules ): ?array {
		$path = self::norm( $path );
		$best = null;
		$len  = -1;
		foreach ( $rules as $rule ) {
			$source = self::norm( $rule['source'] );
			if ( 'exact' === $rule['match'] ) {
				if ( $source === $path ) {
					return $rule;
				}
				continue;
			}
			$under = '/' === $source || $source === $path || str_starts_with( $path, $source . '/' );
			if ( $under && strlen( $source ) > $len ) {
				$best = $rule;
				$len  = strlen( $source );
			}
		}
		return $best;
	}

	/**
	 * The path of a target on this site, or null for an external one.
	 *
	 * @param string $target Redirect target.
	 */
	public static function local_path( string $target ): ?string {
		if ( str_starts_with( $target, '/' ) ) {
			return $target;
		}
		$host = wp_parse_url( $target, PHP_URL_HOST );
		/**
		 * Host names that count as this site when checking for loops and double hops.
		 *
		 * A headless site adds its public front-end host here, for example www.example.com.
		 *
		 * @param string[] $hosts Host names. Starts with the host of home_url().
		 */
		$hosts = (array) apply_filters( 'shakewell_redirects_local_hosts', array( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		if ( $host && in_array( strtolower( $host ), array_map( 'strtolower', array_filter( $hosts, 'is_string' ) ), true ) ) {
			$path = (string) wp_parse_url( $target, PHP_URL_PATH );
			return '' === $path ? '/' : $path;
		}
		return null;
	}

	/**
	 * Whether a path on this site is a published post or page (not a redirect).
	 *
	 * @param string $path Path on this site.
	 */
	private static function is_published( string $path ): bool {
		$id = url_to_postid( home_url( $path ) );
		return $id && 'publish' === get_post_status( $id ) && Store::CPT !== get_post_type( $id );
	}

	/**
	 * Validates one redirect against the others already stored (or pending in an import).
	 *
	 * @param array $f      Fields: source, target, code, match, enabled (bool).
	 * @param array $others Other redirects, each with a live flag.
	 * @return array{errors: string[], warnings: string[]}
	 */
	public static function validate( array $f, array $others ): array {
		$errors   = array();
		$warnings = array();

		if ( ! preg_match( '#^/(?!/)[^\s?\#\\\\\x00-\x1f]*$#', $f['source'] ) ) {
			$errors[] = __( 'The source must be a path that starts with a single "/" and has no spaces, "?" or "#".', 'shakewell-redirects' );
		} elseif ( 'prefix' === $f['match'] && '/' === self::norm( $f['source'] ) ) {
			$errors[] = __( 'A prefix rule on "/" would redirect the whole site.', 'shakewell-redirects' );
		}

		$relative = (bool) preg_match( '#^/(?![/\\\\])[^\s\\\\\x00-\x1f]*$#', $f['target'] );
		$absolute = (bool) preg_match( '#^https?://[^\s\\\\\x00-\x1f]+$#i', $f['target'] ) && wp_parse_url( $f['target'], PHP_URL_HOST );
		if ( ! $relative && ! $absolute ) {
			$errors[] = __( 'The target must be a path that starts with a single "/" or a full http(s) URL, with no spaces.', 'shakewell-redirects' );
		}
		if ( ! in_array( $f['code'], self::CODES, true ) ) {
			$errors[] = __( 'The status code must be 301, 302, 307 or 308.', 'shakewell-redirects' );
		}
		if ( ! in_array( $f['match'], array( 'exact', 'prefix' ), true ) ) {
			$errors[] = __( 'The match type must be exact or prefix.', 'shakewell-redirects' );
		}
		if ( ! is_bool( $f['enabled'] ) ) {
			$errors[] = __( 'Enabled must be yes or no.', 'shakewell-redirects' );
		}
		if ( $errors ) {
			return compact( 'errors', 'warnings' );
		}

		foreach ( $others as $o ) {
			if ( $o['match'] === $f['match'] && self::norm( $o['source'] ) === self::norm( $f['source'] ) ) {
				/* translators: 1: match type (exact or prefix), 2: source path */
				$errors[] = sprintf( __( 'A redirect with match type "%1$s" for %2$s already exists.', 'shakewell-redirects' ), $f['match'], $f['source'] );
				return compact( 'errors', 'warnings' );
			}
		}

		if ( $f['enabled'] ) {
			$self       = $f;
			$self['me'] = true;
			$live       = array_values( array_filter( $others, static fn( $o ) => ! empty( $o['live'] ) ) );
			$local      = self::local_path( $f['target'] );
			$hit        = null === $local ? null : self::find( $local, array_merge( $live, array( $self ) ) );
			if ( $hit && ! empty( $hit['me'] ) ) {
				$errors[] = __( 'The target would be redirected again by this same rule (a loop).', 'shakewell-redirects' );
			} elseif ( $hit ) {
				/* translators: %s: source path of the other redirect */
				$errors[] = sprintf( __( 'The target is itself redirected by %s. Point at the final URL to avoid a double hop or loop.', 'shakewell-redirects' ), $hit['source'] );
			}
			foreach ( $live as $o ) {
				$o_local = self::local_path( $o['target'] );
				if ( null !== $o_local && self::find( $o_local, array( $self ) ) ) {
					/* translators: %s: source path of the other redirect */
					$errors[] = sprintf( __( 'The redirect %s points at this source, which would make a double hop or loop.', 'shakewell-redirects' ), $o['source'] );
				}
			}
		}

		if ( ! $errors && $f['enabled'] ) {
			// A warning, not a block. Only for a path or a URL on this WordPress site's own host: a front-end host added with
			// shakewell_redirects_local_hosts is a headless site's pages, which WordPress does not know.
			$own  = strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
			$host = strtolower( (string) wp_parse_url( $f['target'], PHP_URL_HOST ) );
			$path = '' === $host || $host === $own ? (string) strtok( (string) self::local_path( $f['target'] ), '?#' ) : '';
			if ( '' !== $path && '/' !== $path && ! self::is_published( $path ) ) {
				$warnings[] = __( 'WordPress could not match the target to a published page or post. If it is an archive, a file or another kind of address, you can ignore this; otherwise check that the page exists.', 'shakewell-redirects' );
			}
		}

		if ( ! $errors ) {
			$id = url_to_postid( home_url( $f['source'] ) );
			if ( $id && 'publish' === get_post_status( $id ) && Store::CPT !== get_post_type( $id ) ) {
				/* translators: %s: title of the published page */
				$warnings[] = sprintf( __( 'This source is the URL of the published page "%s". The redirect will hide that page.', 'shakewell-redirects' ), get_the_title( $id ) );
			}
		}
		return compact( 'errors', 'warnings' );
	}
}
