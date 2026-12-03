<?php
/**
 * Factory for creating Content objects from various sources.
 *
 * @package Automattic\Akismet
 */

declare(strict_types=1);

namespace Automattic\Akismet\Factory;

use Automattic\Akismet\DTO\Content;
use Automattic\Akismet\Enum\ContentType;
use Automattic\Akismet\Exception\ValidationException;
use DateTimeInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Factory for creating Content DTOs from HTTP requests and other sources.
 */
final class ContentFactory {

	/**
	 * Non-HTTP server variables sent to Akismet, alongside every HTTP_* header.
	 *
	 * An allowlist (the same rule the WP plugin uses) keeps environment values
	 * that frameworks load into $_SERVER, such as DB_PASSWORD, out of the request.
	 * Content drops credential and IP-override headers on every path.
	 *
	 * @var array<string, true>
	 */
	private const SERVER_VARIABLE_KEYS = [
		'REMOTE_ADDR'  => true,
		'REQUEST_URI'  => true,
		'DOCUMENT_URI' => true,
	];

	/**
	 * Create a Content from a PSR-7 server request.
	 *
	 * Automatically extracts IP, user agent, referrer, and server variables.
	 *
	 * @param ServerRequestInterface   $request       The incoming HTTP request.
	 * @param string|null              $body          The content to check (e.g., comment body).
	 * @param string|null              $authorName    The content author's name.
	 * @param string|null              $authorEmail   The content author's email.
	 * @param string|null              $authorUrl     The content author's website.
	 * @param ContentType|string|null  $type          The type of content.
	 * @param string|null              $permalink     The permanent URL of the entry.
	 * @param DateTimeInterface|null   $dateGmt       When the content was created.
	 * @param string|null              $userRole      The user's role (e.g., 'administrator').
	 * @param string|null              $recheckReason Reason for rechecking content.
	 * @param string|null              $honeypotFieldName  Name of honeypot field.
	 * @param string|null              $honeypotFieldValue Value of honeypot field.
	 * @param string|null              $context            The context or location of the content.
	 * @param string|null              $callback            Webhook URL for verdict update callbacks.
	 * @param array<string>           $trustedProxies     Trusted proxy IPs or CIDR ranges (e.g. '10.0.1.0/24'); '*' trusts only
	 *                                                      the connecting peer. See "Trusted Proxies" in the README.
	 * @param string|null              $blogLang           Languages in use on the site.
	 * @param array<int, string>       $contextValues      Context values to send as repeated comment_context[] fields.
	 * @param bool                     $classify           Request extended classification metadata from the API.
	 * @param string|null              $blogCharset        Character encoding for comment_* form values.
	 * @param string|null              $userIp             Client IP you already resolved, e.g. from your framework's
	 *                                                      getClientIp(). When non-empty, $trustedProxies isn't read.
	 * @throws ValidationException If the client IP is invalid, or a trustedProxies entry is (when $userIp is empty).
	 */
	public static function fromRequest(
		ServerRequestInterface $request,
		?string $body = null,
		?string $authorName = null,
		?string $authorEmail = null,
		?string $authorUrl = null,
		ContentType|string|null $type = null,
		?string $permalink = null,
		?DateTimeInterface $dateGmt = null,
		?string $userRole = null,
		?string $recheckReason = null,
		?string $honeypotFieldName = null,
		?string $honeypotFieldValue = null,
		?string $context = null,
		?string $callback = null,
		array $trustedProxies = [],
		?string $blogLang = null,
		array $contextValues = [],
		bool $classify = false,
		?string $blogCharset = null,
		?string $userIp = null,
	): Content {
		/** @var array<string, mixed> $serverParams */
		$serverParams = $request->getServerParams();

		// Empty counts as unset so a missing header, e.g. getHeaderLine( 'CF-Connecting-IP' ), falls back.
		if ( $userIp === null || $userIp === '' ) {
			$userIp = self::extractIpAddress( $request, $serverParams, $trustedProxies );
		}

		// Extract user agent
		$userAgentHeader = $request->getHeaderLine( 'User-Agent' );
		$userAgent       = $userAgentHeader !== '' ? $userAgentHeader : null;

		// Extract referrer
		$referrerHeader = $request->getHeaderLine( 'Referer' );
		$referrer       = $referrerHeader !== '' ? $referrerHeader : null;

		// Collect relevant server variables
		$serverVariables = self::extractServerVariables( $serverParams );

		return new Content(
			userIp: $userIp,
			userAgent: $userAgent,
			body: $body,
			authorName: $authorName,
			authorEmail: $authorEmail,
			authorUrl: $authorUrl,
			type: $type,
			permalink: $permalink,
			referrer: $referrer,
			dateGmt: $dateGmt,
			userRole: $userRole,
			recheckReason: $recheckReason,
			honeypotFieldName: $honeypotFieldName,
			honeypotFieldValue: $honeypotFieldValue,
			context: $context,
			callback: $callback,
			serverVariables: $serverVariables,
			blogLang: $blogLang,
			contextValues: $contextValues,
			classify: $classify,
			blogCharset: $blogCharset,
		);
	}

	/**
	 * Create a Content from an array of data.
	 *
	 * Useful for creating content from form submissions or stored data.
	 *
	 * @param array<string, mixed> $data Content data with keys matching Content properties.
	 */
	public static function fromArray( array $data ): Content {
		$type = self::getContentType( $data );

		// Extract server variables with proper type checking
		$serverVars = $data['serverVariables'] ?? [];
		/** @var array<string, string> $serverVariables */
		$serverVariables = is_array( $serverVars ) ? $serverVars : [];

		$honeypotFieldName = self::getString( $data, 'honeypotFieldName', 'honeypot_field_name' );
		$context           = self::getString( $data, 'context', 'comment_context' );
		$contextValues     = self::getList( $data, 'contextValues', 'comment_context' );
		if ( $contextValues === [] ) {
			$contextValues = self::getList( $data, 'comment_context[]' );
		}

		return new Content(
			userIp: self::getString( $data, 'userIp', 'user_ip' ) ?? '',
			userAgent: self::getString( $data, 'userAgent', 'user_agent' ),
			body: self::getString( $data, 'body' ) ?? self::getString( $data, 'content', 'comment_content' ),
			authorName: self::getString( $data, 'authorName', 'comment_author' ),
			authorEmail: self::getString( $data, 'authorEmail', 'comment_author_email' ),
			authorUrl: self::getString( $data, 'authorUrl', 'comment_author_url' ),
			type: $type,
			permalink: self::getString( $data, 'permalink' ),
			referrer: self::getString( $data, 'referrer' ),
			dateGmt: self::getDateTime( $data, 'dateGmt', 'comment_date_gmt' ),
			postModifiedGmt: self::getDateTime( $data, 'postModifiedGmt', 'comment_post_modified_gmt' ),
			parentId: self::getString( $data, 'parentId', 'comment_parent' ),
			userRole: self::getString( $data, 'userRole', 'user_role' ),
			recheckReason: self::getString( $data, 'recheckReason', 'recheck_reason' ),
			honeypotFieldName: $honeypotFieldName,
			honeypotFieldValue: self::getHoneypotValue( $data, $honeypotFieldName ),
			context: $context,
			reporter: self::getString( $data, 'reporter' ),
			commentCheckResponse: self::getString( $data, 'commentCheckResponse', 'comment_check_response' ),
			callback: self::getString( $data, 'callback' ),
			serverVariables: $serverVariables,
			blogLang: self::getString( $data, 'blogLang', 'blog_lang' ),
			contextValues: $contextValues,
			classify: self::getBool( $data, 'classify' ),
			blogCharset: self::getString( $data, 'blogCharset', 'blog_charset' ),
		);
	}

	/**
	 * Resolve a value from the data array, trying the primary key then an optional fallback.
	 *
	 * @param array<string, mixed> $data        Source data.
	 * @param string               $key         Primary key.
	 * @param string|null          $fallbackKey Fallback key if primary not found.
	 */
	private static function resolve( array $data, string $key, ?string $fallbackKey = null ): mixed {
		return $data[ $key ] ?? ( $fallbackKey !== null ? ( $data[ $fallbackKey ] ?? null ) : null );
	}

	/**
	 * Get a string value from data array with fallback key.
	 *
	 * @param array<string, mixed> $data        Source data.
	 * @param string               $key         Primary key.
	 * @param string|null          $fallbackKey Fallback key if primary not found.
	 */
	private static function getString( array $data, string $key, ?string $fallbackKey = null ): ?string {
		$value = self::resolve( $data, $key, $fallbackKey );
		return is_string( $value ) ? $value : null;
	}

	/**
	 * Get a list value from data array with fallback key. Returns the raw list
	 * unchanged so downstream validators (e.g. Content::normalizeContextValues)
	 * remain the single source of truth for element-type rejection.
	 *
	 * @param array<string, mixed> $data        Source data.
	 * @param string               $key         Primary key.
	 * @param string|null          $fallbackKey Fallback key if primary not found.
	 * @return array<int, mixed>
	 */
	private static function getList( array $data, string $key, ?string $fallbackKey = null ): array {
		$value = self::resolve( $data, $key, $fallbackKey );
		if ( ! is_array( $value ) ) {
			return [];
		}

		return array_values( $value );
	}

	/**
	 * Get a boolean value from data array. Throws on values that don't unambiguously
	 * resolve to true or false, to surface caller bugs rather than silently defaulting.
	 *
	 * @param array<string, mixed> $data Source data.
	 * @param string               $key  Key to read.
	 * @throws ValidationException If the value isn't a bool, 0/1, or "0"/"1"/"true"/"false".
	 */
	private static function getBool( array $data, string $key ): bool {
		$value = $data[ $key ] ?? null;
		if ( $value === null ) {
			return false;
		}
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_int( $value ) ) {
			return match ( $value ) {
				0       => false,
				1       => true,
				default => throw ValidationException::invalidValue(
					$key,
					sprintf( 'unrecognized integer %d (expected 0 or 1)', $value )
				),
			};
		}
		if ( is_string( $value ) ) {
			return match ( strtolower( $value ) ) {
				'0', 'false' => false,
				'1', 'true'  => true,
				default      => throw ValidationException::invalidValue(
					$key,
					sprintf( 'unrecognized string "%s" (expected "0", "1", "true", or "false")', $value )
				),
			};
		}
		throw ValidationException::invalidValue(
			$key,
			sprintf( 'expected bool/int/string, got %s', get_debug_type( $value ) )
		);
	}

	/**
	 * Get a DateTimeInterface value from data array with fallback key.
	 *
	 * @param array<string, mixed> $data        Source data.
	 * @param string               $key         Primary key.
	 * @param string|null          $fallbackKey Fallback key if primary not found.
	 * @throws ValidationException If the value is a string that cannot be parsed as a date.
	 */
	private static function getDateTime( array $data, string $key, ?string $fallbackKey = null ): ?DateTimeInterface {
		$value = self::resolve( $data, $key, $fallbackKey );
		if ( $value instanceof DateTimeInterface ) {
			return $value;
		}
		if ( is_string( $value ) && $value !== '' ) {
			try {
				return new \DateTimeImmutable( $value );
			} catch ( \Exception $e ) {
				throw ValidationException::invalidValue(
					$key,
					sprintf( 'invalid date string "%s": %s', $value, $e->getMessage() )
				);
			}
		}
		return null;
	}

	/**
	 * Get the honeypot field value, checking multiple possible keys.
	 *
	 * @param array<string, mixed> $data              Source data.
	 * @param string|null          $honeypotFieldName The honeypot field name, if set.
	 */
	private static function getHoneypotValue( array $data, ?string $honeypotFieldName ): ?string {
		// Check canonical keys first.
		$value = self::getString( $data, 'honeypotFieldValue', 'honeypot_field_value' );
		if ( $value !== null ) {
			return $value;
		}

		// Fall back to the dynamic key used by toArray().
		if ( $honeypotFieldName !== null ) {
			return self::getString( $data, $honeypotFieldName );
		}

		return null;
	}

	/**
	 * Get ContentType from data array.
	 *
	 * @param array<string, mixed> $data Source data.
	 * @return ContentType|string|null
	 */
	private static function getContentType( array $data ): ContentType|string|null {
		$type = $data['type'] ?? $data['comment_type'] ?? null;

		if ( $type instanceof ContentType ) {
			return $type;
		}

		if ( is_string( $type ) ) {
			return ContentType::tryFrom( $type ) ?? $type;
		}

		return null;
	}

	/**
	 * Extract the client IP address from the request.
	 *
	 * Each proxy appends the address that connected to it, so entries added by
	 * your own proxies sit at the right and anything left of the first untrusted
	 * hop may be forged. X-Forwarded-For is read only when REMOTE_ADDR is trusted;
	 * the walk goes right to left and returns the first hop that isn't a trusted
	 * proxy. Single-value headers such as X-Real-IP are ignored: they carry no
	 * chain, so a proxy that doesn't set them passes the visitor's value through.
	 *
	 * @param ServerRequestInterface $request        The HTTP request.
	 * @param array<string, mixed>   $serverParams   Server parameters.
	 * @param array<mixed>           $trustedProxies Trusted proxy IPs or CIDR ranges, or '*' for the connecting peer.
	 * @return string The client IP address.
	 * @throws ValidationException If a trustedProxies entry is invalid.
	 */
	private static function extractIpAddress(
		ServerRequestInterface $request,
		array $serverParams,
		array $trustedProxies,
	): string {
		$ranges     = self::parseTrustedProxies( $trustedProxies );
		$remoteAddr = $serverParams['REMOTE_ADDR'] ?? '';
		$remoteAddr = is_string( $remoteAddr ) ? $remoteAddr : '';
		$peer       = self::normalizeIp( $remoteAddr );

		// Without a usable peer there is no proxy to trust; Content rejects the raw value.
		if ( $peer === null ) {
			return $remoteAddr;
		}

		if ( ! in_array( '*', $trustedProxies, true ) && ! self::isTrusted( $peer, $ranges ) ) {
			return $peer;
		}

		// When every hop is trusted, the leftmost one is the closest to the client.
		$closestTrusted = $peer;
		$hops           = explode( ',', $request->getHeaderLine( 'X-Forwarded-For' ) );

		foreach ( array_reverse( $hops ) as $hop ) {
			$ip = self::normalizeIp( $hop );
			if ( $ip === null ) {
				continue;
			}
			if ( ! self::isTrusted( $ip, $ranges ) ) {
				return $ip;
			}
			$closestTrusted = $ip;
		}

		return $closestTrusted;
	}

	/**
	 * Parse trusted proxy entries into masked network addresses and their masks.
	 * '*' is skipped; extractIpAddress() handles it.
	 *
	 * @param array<mixed> $entries IPs or CIDR ranges.
	 * @return list<array{string, string}> Packed network address (already masked) and mask for each entry.
	 * @throws ValidationException If an entry isn't an IP or a valid CIDR range.
	 */
	private static function parseTrustedProxies( array $entries ): array {
		$ranges = [];

		foreach ( $entries as $entry ) {
			if ( $entry === '*' ) {
				continue;
			}
			if ( ! is_string( $entry ) ) {
				throw ValidationException::invalidValue(
					'trustedProxies',
					sprintf( 'expected string, got %s', get_debug_type( $entry ) )
				);
			}

			$parts   = explode( '/', $entry, 2 );
			$address = $parts[0];
			$prefix  = $parts[1] ?? null;
			$network = self::packIp( $address );
			if ( $network === null ) {
				throw self::invalidTrustedProxy( $entry );
			}

			$bits = strlen( $network ) * 8;
			if ( $prefix !== null ) {
				// packIp() stores ::ffff:a.b.c.d as IPv4, so drop the 96-bit ::ffff:0:0 head from its prefix.
				$offset  = $bits === 32 && str_contains( $address, ':' ) ? 96 : 0;
				$maxBits = $bits;
				$bits    = ctype_digit( $prefix ) ? (int) $prefix - $offset : -1;
				if ( $bits < 0 || $bits > $maxBits ) {
					throw self::invalidTrustedProxy( $entry );
				}
			}

			$mask = str_repeat( "\xff", intdiv( $bits, 8 ) );
			if ( $bits % 8 !== 0 ) {
				$mask .= chr( ( 0xFF << ( 8 - $bits % 8 ) ) & 0xFF );
			}
			$mask = str_pad( $mask, strlen( $network ), "\0" );

			$ranges[] = [ $network & $mask, $mask ];
		}

		return $ranges;
	}

	/**
	 * @param string $entry The rejected trustedProxies entry.
	 */
	private static function invalidTrustedProxy( string $entry ): ValidationException {
		return ValidationException::invalidValue(
			'trustedProxies',
			sprintf( '"%s" is not an IP address or CIDR range', $entry )
		);
	}

	/**
	 * Whether an IP falls inside any of the trusted ranges.
	 *
	 * @param string                      $ip     The IP to check.
	 * @param list<array{string, string}> $ranges Masked network address and mask pairs.
	 */
	private static function isTrusted( string $ip, array $ranges ): bool {
		$packed = self::packIp( $ip );
		if ( $packed === null ) {
			return false;
		}

		foreach ( $ranges as [ $network, $mask ] ) {
			// String & truncates to the shorter operand, so the length check keeps IPv4 and IPv6 apart.
			if ( strlen( $packed ) === strlen( $mask ) && ( $packed & $mask ) === $network ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Pack an IP into binary form. IPv4-mapped IPv6 addresses (::ffff:a.b.c.d),
	 * which dual-stack servers report in REMOTE_ADDR, pack as IPv4 so they match
	 * IPv4 ranges.
	 *
	 * @param string $ip The IP address.
	 * @return string|null Packed address, or null if the input isn't an IP.
	 */
	private static function packIp( string $ip ): ?string {
		$packed = filter_var( $ip, FILTER_VALIDATE_IP ) === false ? false : inet_pton( $ip );
		if ( $packed === false ) {
			return null;
		}

		if ( strlen( $packed ) === 16 && str_starts_with( $packed, str_repeat( "\0", 10 ) . "\xff\xff" ) ) {
			return substr( $packed, 12 );
		}

		return $packed;
	}

	/**
	 * Normalize an address from REMOTE_ADDR or one X-Forwarded-For entry: strip
	 * any port and convert IPv4-mapped addresses to IPv4.
	 *
	 * @param string $address e.g. "203.0.113.9", "203.0.113.9:4711", or "[2001:db8::1]:443".
	 * @return string|null The IP, or null if the input isn't one.
	 */
	private static function normalizeIp( string $address ): ?string {
		$address = trim( $address );

		if ( str_starts_with( $address, '[' ) ) {
			$end     = strpos( $address, ']' );
			$address = $end === false ? '' : substr( $address, 1, $end - 1 );
		} elseif ( substr_count( $address, ':' ) === 1 ) {
			$address = explode( ':', $address, 2 )[0];
		}

		$packed = self::packIp( $address );
		if ( $packed === null ) {
			return null;
		}

		$ip = inet_ntop( $packed );
		return $ip === false ? null : $ip;
	}

	/**
	 * Extract the server variables the SDK sends: HTTP_* headers and the keys in
	 * SERVER_VARIABLE_KEYS. REQUEST_URI is the path being posted to, so its
	 * query string and fragment are dropped along with anything they carry.
	 *
	 * @param array<string, mixed> $serverParams Server parameters.
	 * @return array<string, string> Filtered server variables.
	 */
	private static function extractServerVariables( array $serverParams ): array {
		$variables = [];

		foreach ( $serverParams as $key => $value ) {
			if ( ! is_string( $value ) ) {
				continue;
			}
			if ( $key === 'REQUEST_URI' ) {
				$value = substr( $value, 0, strcspn( $value, '?#' ) );
			}
			if ( str_starts_with( $key, 'HTTP_' ) || isset( self::SERVER_VARIABLE_KEYS[ $key ] ) ) {
				$variables[ $key ] = $value;
			}
		}

		return $variables;
	}
}
