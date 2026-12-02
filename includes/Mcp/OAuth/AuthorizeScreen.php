<?php
/**
 * The consent screen of the authorization endpoint.
 *
 * @package AbilitiesCatalog
 */

declare(strict_types=1);

namespace GalatanOvidiu\AbilitiesCatalog\Mcp\OAuth;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A hidden wp-admin screen where a signed-in user approves or denies an app.
 *
 * It lives in wp-admin, as core's `authorize-application.php` does, so WordPress handles
 * login (including two-factor plugins), requires the admin auth cookie, sends no-cache
 * headers and refuses to be framed. Any user who can read the site's dashboard can
 * approve an app; the app then acts with that user's capabilities.
 *
 * The request is validated in the order OAuth requires. Until the client and its return
 * address are known to match, errors are shown here and never sent anywhere. Later
 * errors are shown with a link back to the app instead of an automatic redirect, because
 * anyone can register a client with any return address, and an automatic redirect from
 * this site would make it an open redirector.
 *
 * Approval is a form post protected by a nonce bound to the exact request, so the app's
 * metadata document is fetched only once, when the screen loads.
 *
 * @since 0.6.0
 */
final class AuthorizeScreen {

	/**
	 * Admin page slug.
	 *
	 * @var string
	 */
	public const SLUG = 'abilities-catalog-oauth-authorize';

	/**
	 * Request fields carried from the screen to the decision, in signing order.
	 *
	 * @var list<string>
	 */
	private const FIELDS = array( 'client_id', 'client_name', 'redirect_uri', 'code_challenge', 'state', 'verified' );

	/**
	 * What the screen shows: an `error` (with an optional `return` link) or a `request`.
	 *
	 * @var array<string, mixed>
	 */
	private static array $view = array();

	/**
	 * Registers the menu hook.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'addPage' ) );
	}

	/**
	 * Adds the hidden screen. Hooked to `admin_menu`.
	 *
	 * @return void
	 */
	public static function addPage(): void {
		$hook = add_submenu_page( '', __( 'Connect an app', 'abilities-catalog' ), '', 'read', self::SLUG, array( self::class, 'render' ) );
		if ( false === $hook ) {
			return;
		}

		add_action( 'load-' . $hook, array( self::class, 'load' ) );
	}

	/**
	 * Validates the request or applies the decision, before any output.
	 *
	 * @return void
	 */
	public static function load(): void {
		nocache_headers();

		if ( isset( $_SERVER['REQUEST_METHOD'] ) && 'POST' === $_SERVER['REQUEST_METHOD'] ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- decide() verifies the nonce; protocol values must stay exact.
			self::decide( wp_unslash( $_POST ) );

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Showing the form changes nothing; protocol values must stay exact.
		self::$view = self::validate( wp_unslash( $_GET ) );
	}

	/**
	 * Prints the screen.
	 *
	 * @return void
	 */
	public static function render(): void {
		echo '<div class="wrap">';
		if ( isset( self::$view['request'] ) ) {
			self::renderConsent( self::$view['request'] );
		} else {
			self::renderError( (string) ( self::$view['error'] ?? __( 'This connection request is not valid.', 'abilities-catalog' ) ), self::$view['return'] ?? null );
		}
		echo '</div>';
	}

	/**
	 * Validates an authorization request.
	 *
	 * @param array<string, mixed> $query The query parameters.
	 * @return array<string, mixed> The view: `request` fields, or an `error`.
	 */
	private static function validate( array $query ): array {
		$client_id = self::text( $query, 'client_id' );
		if ( '' === $client_id ) {
			return array( 'error' => __( 'The request does not say which app is connecting.', 'abilities-catalog' ) );
		}

		$client = Clients::resolve( $client_id );
		if ( is_wp_error( $client ) ) {
			return array( 'error' => $client->get_error_message() );
		}

		$redirect = Clients::matchRedirect( $client['redirect_uris'], isset( $query['redirect_uri'] ) ? self::text( $query, 'redirect_uri' ) : null );
		if ( null === $redirect ) {
			return array( 'error' => __( 'The app asked to return to an address it has not registered.', 'abilities-catalog' ) );
		}

		// From here on the return address is trusted, so the app can be told what failed.
		$state = self::text( $query, 'state' );
		if ( 'code' !== self::text( $query, 'response_type' ) ) {
			return self::failure( $redirect, $state, 'unsupported_response_type', __( 'The app asked for a sign-in flow this site does not support.', 'abilities-catalog' ) );
		}

		$challenge = self::text( $query, 'code_challenge' );
		if ( 'S256' !== self::text( $query, 'code_challenge_method' ) || 1 !== preg_match( '/^[A-Za-z0-9_-]{43}$/', $challenge ) ) {
			return self::failure( $redirect, $state, 'invalid_request', __( 'The app did not send a valid PKCE S256 code challenge.', 'abilities-catalog' ) );
		}

		if ( isset( $query['resource'] ) && ! Module::acceptsResource( self::text( $query, 'resource' ) ) ) {
			return self::failure( $redirect, $state, 'invalid_target', __( 'The app asked for access to a resource that is not on this site.', 'abilities-catalog' ) );
		}

		return array(
			'request' => array(
				'client_id'      => $client['id'],
				'client_name'    => $client['name'],
				'redirect_uri'   => $redirect,
				'code_challenge' => $challenge,
				'state'          => $state,
				'verified'       => $client['verified'] ? '1' : '',
			),
		);
	}

	/**
	 * Applies an approve or deny decision.
	 *
	 * @param array<string, mixed> $post The posted form.
	 * @return void
	 */
	private static function decide( array $post ): void {
		$request = array();
		foreach ( self::FIELDS as $field ) {
			$request[ $field ] = self::text( $post, $field );
		}

		if ( false === wp_verify_nonce( self::text( $post, '_wpnonce' ), self::nonceAction( $request ) ) ) {
			self::$view = array( 'error' => __( 'This approval form has expired or was changed. Start the connection again from the app.', 'abilities-catalog' ) );

			return;
		}

		if ( ! isset( $post['approve'] ) ) {
			self::redirect( self::callbackUrl( $request['redirect_uri'], $request['state'], array( 'error' => 'access_denied' ) ) );
		}

		$user   = wp_get_current_user();
		$secret = Tokens::secret();
		$now    = time();
		$id     = Grants::create(
			$user,
			array(
				'client_id'    => $request['client_id'],
				'client_name'  => $request['client_name'],
				'redirect_uri' => $request['redirect_uri'],
				'challenge'    => $request['code_challenge'],
				'gen'          => 0,
				'code'         => Tokens::digest( $secret ),
				'created'      => $now,
				'used'         => $now,
				'pw'           => Tokens::passwordBinding( $user ),
			)
		);
		if ( null === $id ) {
			self::$view = array( 'error' => __( 'The connection could not be saved. Try again.', 'abilities-catalog' ) );

			return;
		}

		$code = Tokens::sign(
			Tokens::CODE,
			array(
				'u' => $user->ID,
				'g' => $id,
				'x' => $now + Grants::CODE_TTL,
				's' => $secret,
			)
		);
		self::redirect( self::callbackUrl( $request['redirect_uri'], $request['state'], array( 'code' => $code ) ) );
	}

	/**
	 * Prints the consent form.
	 *
	 * @param array<string, string> $request The validated request.
	 * @return void
	 */
	private static function renderConsent( array $request ): void {
		$user      = wp_get_current_user();
		$return_to = Clients::returnLabel( $request['redirect_uri'] );
		$identity  = '1' === $request['verified']
			/* translators: %s: host name that publishes the app's details. */
			? sprintf( __( 'The app\'s details are published by %s.', 'abilities-catalog' ), (string) wp_parse_url( $request['client_id'], PHP_URL_HOST ) )
			: __( 'The app registered itself, so WordPress cannot confirm who made it.', 'abilities-catalog' );

		/* translators: %s: app name. */
		echo '<h1>' . esc_html( sprintf( __( 'Connect %s?', 'abilities-catalog' ), $request['client_name'] ) ) . '</h1>';
		echo '<p>' . esc_html(
			sprintf(
				/* translators: 1: app name, 2: site name, 3: user display name. */
				__( '%1$s wants to use %2$s as you (%3$s).', 'abilities-catalog' ),
				$request['client_name'],
				get_bloginfo( 'name' ),
				$user->display_name
			)
		) . '</p>';
		echo '<p>' . esc_html__( 'It will be able to do anything your account can do through the WordPress REST API, until you disconnect it.', 'abilities-catalog' );
		if ( is_multisite() ) {
			echo ' ' . esc_html__( 'That includes the other sites in this network where your account has access.', 'abilities-catalog' );
		}
		echo '</p>';
		echo '<ul class="ul-disc">';
		echo '<li>' . esc_html( $identity ) . '</li>';
		/* translators: %s: host name the browser returns to. */
		echo '<li>' . esc_html( sprintf( __( 'After you decide, your browser returns to %s.', 'abilities-catalog' ), $return_to ) ) . '</li>';
		echo '<li>' . esc_html__( 'You can disconnect it at any time from your profile.', 'abilities-catalog' ) . '</li>';
		echo '</ul>';

		if ( Clients::isLoopback( $request['redirect_uri'] ) || Clients::isAppScheme( $request['redirect_uri'] ) ) {
			echo '<div class="notice notice-warning inline"><p>' . esc_html__( 'This app receives the approval on your own computer. Approve only if you just started this connection yourself.', 'abilities-catalog' ) . '</p></div>';
		}

		echo '<form method="post" action="' . esc_url( add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) ) ) . '">';
		wp_nonce_field( self::nonceAction( $request ), '_wpnonce', false );
		foreach ( self::FIELDS as $field ) {
			echo '<input type="hidden" name="' . esc_attr( $field ) . '" value="' . esc_attr( $request[ $field ] ) . '" />';
		}
		echo '<p class="submit">';
		echo '<button type="submit" name="approve" value="1" class="button button-primary">' . esc_html__( 'Approve', 'abilities-catalog' ) . '</button> ';
		echo '<button type="submit" name="deny" value="1" class="button">' . esc_html__( 'Deny', 'abilities-catalog' ) . '</button>';
		echo '</p></form>';
	}

	/**
	 * Prints an error, with a link back to the app when its address is trusted.
	 *
	 * @param string      $message What went wrong.
	 * @param string|null $return_url The app's error callback, or null.
	 * @return void
	 */
	private static function renderError( string $message, ?string $return_url ): void {
		echo '<h1>' . esc_html__( 'This connection cannot be completed', 'abilities-catalog' ) . '</h1>';
		echo '<div class="notice notice-error inline"><p>' . esc_html( $message ) . '</p></div>';
		if ( null === $return_url ) {
			return;
		}

		// esc_url() drops schemes WordPress does not know, such as an app's own `cursor://`.
		$protocols = array( 'http', 'https', (string) wp_parse_url( $return_url, PHP_URL_SCHEME ) );
		/* translators: %s: host name of the app. */
		echo '<p><a class="button" href="' . esc_url( $return_url, $protocols ) . '">' . esc_html( sprintf( __( 'Return to %s', 'abilities-catalog' ), Clients::returnLabel( $return_url ) ) ) . '</a></p>';
	}

	/**
	 * An error view that links back to the app with an OAuth error.
	 *
	 * @param string $redirect    The trusted return address.
	 * @param string $state       The request's state.
	 * @param string $code        The OAuth error code.
	 * @param string $description What to show the user.
	 * @return array<string, mixed> The view.
	 */
	private static function failure( string $redirect, string $state, string $code, string $description ): array {
		return array(
			'error'  => $description,
			'return' => self::callbackUrl( $redirect, $state, array( 'error' => $code ) ),
		);
	}

	/**
	 * The app's return address with the response parameters, `state` and `iss` added.
	 *
	 * @param string                $redirect The return address.
	 * @param string                $state    The request's state; omitted when empty.
	 * @param array<string, string> $params   The response parameters.
	 * @return string The URL.
	 */
	private static function callbackUrl( string $redirect, string $state, array $params ): string {
		if ( '' !== $state ) {
			$params['state'] = $state;
		}
		$params['iss'] = Module::issuer();

		return $redirect . ( false === strpos( $redirect, '?' ) ? '?' : '&' ) . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * Sends the browser back to the app and ends the request.
	 *
	 * @param string $url The callback URL.
	 * @return never
	 */
	private static function redirect( string $url ): void {
		// Not wp_safe_redirect(): the app's return address is on another host by design.
		wp_redirect( $url, 303, 'Abilities Catalog' ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect -- Validated against the client's registered addresses.
		exit;
	}

	/**
	 * The nonce action, bound to the exact request shown on the screen.
	 *
	 * @param array<string, string> $request The request fields.
	 * @return string The action.
	 */
	private static function nonceAction( array $request ): string {
		$values = array();
		foreach ( self::FIELDS as $field ) {
			$values[] = (string) ( $request[ $field ] ?? '' );
		}

		return 'abilities_catalog_oauth_' . hash( 'sha256', (string) wp_json_encode( $values ) );
	}

	/**
	 * A string parameter, or an empty string.
	 *
	 * @param array<string, mixed> $values The parameters.
	 * @param string               $key    The name.
	 * @return string The value.
	 */
	private static function text( array $values, string $key ): string {
		return isset( $values[ $key ] ) && is_string( $values[ $key ] ) ? $values[ $key ] : '';
	}
}
