<?php
/**
 * OAuth sign-in for MCP clients: wiring, requirements and configuration.
 *
 * @package AbilitiesCatalog
 */

declare(strict_types=1);

namespace GalatanOvidiu\AbilitiesCatalog\Mcp\OAuth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Boots the OAuth authorization server when the site can run it.
 *
 * OAuth here only authenticates. An access token acts as the WordPress user who approved
 * the connection, on the whole REST API of the site where it was approved, and that
 * user's capabilities decide what it can do. There are no OAuth scopes and no
 * per-connection permissions; `general` exists only because MCP clients expect a scope
 * name in the challenge and metadata, and it is never enforced.
 *
 * The protocol surface is the minimum MCP clients need: protected resource metadata
 * (RFC 9728), authorization server metadata (RFC 8414), the authorization code flow with
 * PKCE S256, refresh token rotation, public clients identified by a Client ID Metadata
 * Document or by stateless dynamic registration (RFC 7591), and bearer tokens (RFC 6750).
 * The only stored state is one user meta row per connection ({@see Grants}). Why
 * connections are not backed by Application Passwords is recorded in
 * docs/adr/0001-oauth-connection-store.md.
 *
 * @since 0.6.0
 */
final class Module {

	/**
	 * Path of the issuer identifier under the site root.
	 *
	 * @var string
	 */
	public const ISSUER_PATH = '/abilities-catalog/oauth';

	/**
	 * The one scope name advertised. Requested scopes are accepted and ignored.
	 *
	 * @var string
	 */
	public const SCOPE = 'general';

	/**
	 * REST namespace of the token and registration endpoints.
	 *
	 * @var string
	 */
	public const REST_NAMESPACE = 'abilities-catalog/v1';

	/**
	 * Registers the hooks. Called on `plugins_loaded`.
	 *
	 * Connections stay listed and revocable on the profile, are cleaned up when a user
	 * leaves a site, and survive a password rehash, even while sign-in is off. Whether
	 * sign-in itself runs is decided on `init`, the first point where the permalink
	 * settings can be read.
	 *
	 * @return void
	 */
	public static function boot(): void {
		ProfileConnections::register();
		add_action( 'remove_user_from_blog', array( Grants::class, 'deleteForUserOnSite' ), 10, 2 );
		add_action( 'wp_set_password', array( Grants::class, 'rebindPassword' ), 10, 3 );
		add_action( 'init', array( self::class, 'start' ) );
	}

	/**
	 * Starts the endpoints and bearer authentication when sign-in is enabled.
	 *
	 * @return void
	 */
	public static function start(): void {
		if ( ! self::isEnabled() ) {
			return;
		}

		Discovery::register();
		BearerAuth::register();
		Endpoints::register();
		AuthorizeScreen::register();
	}

	/**
	 * Whether OAuth sign-in is on for this site.
	 *
	 * @return bool True when every requirement is met and no filter turned it off.
	 */
	public static function isEnabled(): bool {
		if ( array() !== self::unmetRequirements() ) {
			return false;
		}

		/**
		 * Filters whether OAuth sign-in is offered once its requirements are met.
		 *
		 * Return false to keep the MCP server on while refusing OAuth, for example to
		 * allow only Application Passwords. A filter cannot turn sign-in on when a
		 * requirement is missing.
		 *
		 * @since 0.6.0
		 *
		 * @param bool $enabled Whether sign-in is offered. Default true.
		 */
		return (bool) apply_filters( 'abilities_catalog_oauth_enabled', true );
	}

	/**
	 * The requirements this site does not meet, in plain language.
	 *
	 * @return list<string> One sentence per unmet requirement; empty when all are met.
	 */
	public static function unmetRequirements(): array {
		global $wp_rewrite;

		$unmet = array();
		if ( ! abilities_catalog_mcp_is_enabled() ) {
			$unmet[] = __( 'The MCP server is turned off.', 'abilities-catalog' );
		}

		if ( 'https' !== wp_parse_url( home_url(), PHP_URL_SCHEME ) && ! self::isLocal() ) {
			$unmet[] = __( 'The site address must use HTTPS.', 'abilities-catalog' );
		}

		if ( ! $wp_rewrite instanceof \WP_Rewrite || ! $wp_rewrite->using_mod_rewrite_permalinks() ) {
			$unmet[] = __( 'Permalinks must use any structure other than Plain (Settings → Permalinks).', 'abilities-catalog' );
		}

		if ( '' !== trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' ) ) {
			$unmet[] = __( 'The site must be at the root of its domain. Sites in a subdirectory are not supported yet.', 'abilities-catalog' );
		}

		return $unmet;
	}

	/**
	 * One sentence for the settings page about the state of sign-in.
	 *
	 * @return string The status message.
	 */
	public static function statusMessage(): string {
		if ( self::isEnabled() ) {
			return __( 'OAuth sign-in is on. Apps that support it, such as Claude and ChatGPT, can connect with the endpoint below, and each person approves the app with their own WordPress account.', 'abilities-catalog' );
		}

		$unmet = self::unmetRequirements();
		if ( array() === $unmet ) {
			return __( 'OAuth sign-in is turned off by the abilities_catalog_oauth_enabled filter.', 'abilities-catalog' );
		}

		return __( 'OAuth sign-in is off:', 'abilities-catalog' ) . ' ' . implode( ' ', $unmet );
	}

	/**
	 * Whether this request may carry tokens: HTTPS, or a local development site.
	 *
	 * @return bool True when tokens may be sent and accepted on this request.
	 */
	public static function isSecureRequest(): bool {
		return is_ssl() || self::isLocal();
	}

	/**
	 * How long an access token stays valid.
	 *
	 * @return int Seconds; at least 60.
	 */
	public static function accessTokenTtl(): int {
		/**
		 * Filters how long an OAuth access token stays valid.
		 *
		 * @since 0.6.0
		 *
		 * @param int $seconds Lifetime in seconds. Default one hour.
		 */
		return max( MINUTE_IN_SECONDS, (int) apply_filters( 'abilities_catalog_oauth_access_token_ttl', HOUR_IN_SECONDS ) );
	}

	/**
	 * How long a connection survives without a refresh.
	 *
	 * Every refresh restarts this window, so a client used at least this often stays
	 * connected until it is revoked or the user's password changes.
	 *
	 * @return int Seconds; at least one hour.
	 */
	public static function inactivityTtl(): int {
		/**
		 * Filters how long an OAuth connection survives without a token refresh.
		 *
		 * @since 0.6.0
		 *
		 * @param int $seconds Inactivity window in seconds. Default 30 days.
		 */
		return max( HOUR_IN_SECONDS, (int) apply_filters( 'abilities_catalog_oauth_refresh_token_ttl', 30 * DAY_IN_SECONDS ) );
	}

	/**
	 * The issuer identifier.
	 *
	 * @return string The issuer URL, without a trailing slash.
	 */
	public static function issuer(): string {
		return self::origin() . self::ISSUER_PATH;
	}

	/**
	 * The scheme, host and port of the site, taken from the configured home URL.
	 *
	 * Request headers never feed this, so a forged Host header cannot change an
	 * advertised URL. A default port is dropped, so every URL built here compares equal
	 * to the ones clients send.
	 *
	 * @return string The origin, for example `https://example.com`.
	 */
	public static function origin(): string {
		$parts = wp_parse_url( home_url() );

		return self::originOf( is_array( $parts ) ? $parts : array() );
	}

	/**
	 * The well-known URL for an identifier, with the identifier's path inserted after
	 * the well-known segment (RFC 8414 section 3.1, RFC 9728 section 3.1).
	 *
	 * @param string $suffix     Well-known suffix, for example `oauth-protected-resource`.
	 * @param string $identifier Issuer or resource URL on this site.
	 * @return string The metadata URL.
	 */
	public static function wellKnownUrl( string $suffix, string $identifier ): string {
		// The metadata must name the identifier exactly, so only a bare "/" path is dropped.
		$path = (string) wp_parse_url( $identifier, PHP_URL_PATH );

		return self::origin() . '/.well-known/' . $suffix . ( '/' === $path ? '' : $path );
	}

	/**
	 * Whether a `resource` parameter names this site.
	 *
	 * A token covers the whole REST API of the site, so any URL on the site's origin is
	 * an acceptable audience (RFC 8707). URLs on any other origin are refused.
	 *
	 * @param string $url The requested resource.
	 * @return bool True when the resource belongs to this site.
	 */
	public static function acceptsResource( string $url ): bool {
		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || ! isset( $parts['scheme'], $parts['host'] ) || isset( $parts['fragment'] ) ) {
			return false;
		}

		return self::originOf( $parts ) === self::origin();
	}

	/**
	 * The lowercase scheme, host and non-default port of parsed URL parts.
	 *
	 * @param array<string, mixed> $parts Parts from wp_parse_url().
	 * @return string The origin.
	 */
	private static function originOf( array $parts ): string {
		$scheme  = strtolower( (string) ( $parts['scheme'] ?? 'https' ) );
		$default = 'https' === $scheme ? 443 : 80;
		$port    = isset( $parts['port'] ) && $default !== (int) $parts['port'] ? ':' . $parts['port'] : '';

		return $scheme . '://' . strtolower( (string) ( $parts['host'] ?? '' ) ) . $port;
	}

	/**
	 * Whether WordPress reports a local development environment.
	 *
	 * @return bool True on a local site.
	 */
	private static function isLocal(): bool {
		return 'local' === wp_get_environment_type();
	}
}
