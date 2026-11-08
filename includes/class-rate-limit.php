<?php
/**
 * How often one person may call the REST API, register, or fail to sign in.
 *
 * @package EG Care
 */

namespace EGCare;

use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Fixed-window counters kept in transients.
 *
 * Who is counted:
 *   - a signed-in caller by user id, so a family behind one router never
 *     shares a limit;
 *   - a guest by IP address. Hostinger CDN hands PHP the visitor's own
 *     address in REMOTE_ADDR, so no forwarded header is read: those can be
 *     forged by the caller and would let anyone reset their own counter.
 *     An IPv6 address counts by its /64, the block one connection is given.
 *
 * A refused call does not move the counter, so waiting out the window is
 * always enough; hammering does not lengthen it.
 */
class RateLimit {

	/**
	 * Transient prefix.
	 */
	const PREFIX = 'egc_rl_';

	/**
	 * REST namespace this class watches.
	 */
	const NS = '/eg-care/v1/';

	/**
	 * Failed sign-ins allowed for one account from one address per window.
	 */
	const LOGIN_PER_ACCOUNT = 5;

	/**
	 * Failed sign-ins allowed from one address, any account, per window.
	 */
	const LOGIN_PER_IP = 20;

	/**
	 * Sign-in window, in seconds.
	 */
	const LOGIN_WINDOW = 900;

	/**
	 * Doctor registrations allowed from one address per hour.
	 */
	const REGISTER_PER_HOUR = 10;

	/**
	 * Register hooks.
	 */
	public static function init() {
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'check_rest' ), 10, 3 );
		// After core has checked the password (priority 20), so a locked
		// account gets the same answer whether the password was right or not.
		add_filter( 'authenticate', array( __CLASS__, 'refuse_locked_login' ), 99, 2 );
		add_action( 'wp_login_failed', array( __CLASS__, 'record_failed_login' ), 10, 2 );
		add_action( 'wp_login', array( __CLASS__, 'clear_account_failures' ), 10, 2 );
	}

	/**
	 * REST limits, first match wins. Routes are relative to the namespace.
	 *
	 * methods: GET (also HEAD), POST, WRITE (POST, PUT, PATCH, DELETE) or *.
	 * limit 0 means never limited.
	 *
	 * The polling screens set the floor for the general limits: a patient
	 * waiting for an instant doctor asks every 2 s, the ring check every 6 s,
	 * a doctor's queue every 5 s, and the prescription editor autosaves.
	 *
	 * @return array[]
	 */
	public static function rules() {
		$rules = array(
			// SSLCommerz calls this; a missed call is a lost payment.
			array( 'name' => 'webhook', 'methods' => '*', 'route' => '#^payment/webhook/#', 'limit' => 0, 'window' => 0 ),
			array( 'name' => 'booking', 'methods' => 'POST', 'route' => '#^appointments$#', 'limit' => 10, 'window' => 600 ),
			array( 'name' => 'instant', 'methods' => 'POST', 'route' => '#^instant-requests$#', 'limit' => 5, 'window' => 600 ),
			array( 'name' => 'review', 'methods' => 'POST', 'route' => '#^appointments/\d+/reviews$#', 'limit' => 5, 'window' => 3600 ),
			array( 'name' => 'reports', 'methods' => 'POST', 'route' => '#^appointments/\d+/reports$#', 'limit' => 20, 'window' => 3600 ),
			array( 'name' => 'payment', 'methods' => 'POST', 'route' => '#^payment/init$#', 'limit' => 10, 'window' => 600 ),
			array( 'name' => 'video', 'methods' => 'POST', 'route' => '#^video/token$#', 'limit' => 30, 'window' => 600 ),
			array( 'name' => 'family', 'methods' => 'WRITE', 'route' => '#^patient/me/family#', 'limit' => 20, 'window' => 3600 ),
			array( 'name' => 'doctor-write', 'methods' => 'WRITE', 'route' => '#^doctor/me/#', 'limit' => 120, 'window' => 60 ),
			array( 'name' => 'write', 'methods' => 'WRITE', 'route' => '#.#', 'limit' => 60, 'window' => 60 ),
			array( 'name' => 'read', 'methods' => 'GET', 'route' => '#.#', 'limit' => 300, 'window' => 60 ),
		);

		/**
		 * Filter the REST rate-limit rules.
		 *
		 * @param array[] $rules See RateLimit::rules().
		 */
		return apply_filters( 'eg_care_rate_limit_rules', $rules );
	}

	/**
	 * Refuse an eg-care/v1 request once its caller is over the limit.
	 *
	 * @param mixed            $result  Response so far; null to carry on.
	 * @param \WP_REST_Server  $server  Server instance.
	 * @param \WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function check_rest( $result, $server, $request ) {
		if ( null !== $result ) {
			return $result;
		}

		$route = (string) $request->get_route();
		if ( 0 !== strpos( $route, self::NS ) ) {
			return $result;
		}

		$method = strtoupper( (string) $request->get_method() );
		if ( 'OPTIONS' === $method ) {
			return $result;
		}

		$rule = self::match( $method, substr( $route, strlen( self::NS ) ) );
		if ( ! $rule || (int) $rule['limit'] <= 0 ) {
			return $result;
		}

		$wait = self::hit( 'rest:' . $rule['name'], self::who(), (int) $rule['limit'], (int) $rule['window'] );
		if ( ! $wait ) {
			return $result;
		}

		$response = rest_convert_error_to_response(
			new WP_Error( 'eg_care_rate_limited', self::message( $wait ), array( 'status' => 429 ) )
		);
		$response->header( 'Retry-After', (string) $wait );

		return $response;
	}

	/**
	 * The first rule matching a method and a namespace-relative route.
	 *
	 * @param string $method HTTP method, upper case.
	 * @param string $path   Route without the namespace.
	 * @return array|null
	 */
	public static function match( $method, $path ) {
		$write = in_array( $method, array( 'POST', 'PUT', 'PATCH', 'DELETE' ), true );
		$read  = in_array( $method, array( 'GET', 'HEAD' ), true );

		foreach ( self::rules() as $rule ) {
			$want = $rule['methods'];
			$ok   = '*' === $want
				|| ( 'WRITE' === $want && $write )
				|| ( 'GET' === $want && $read )
				|| $want === $method;

			if ( $ok && preg_match( $rule['route'], $path ) ) {
				return $rule;
			}
		}

		return null;
	}

	/**
	 * Count one call and say how long to wait if it is one too many.
	 *
	 * @param string $bucket What is being counted.
	 * @param string $who    Who is being counted.
	 * @param int    $limit  Calls allowed per window.
	 * @param int    $window Window length in seconds.
	 * @return int Seconds to wait, or 0 when the call may go ahead.
	 */
	public static function hit( $bucket, $who, $limit, $window ) {
		$key   = self::key( $bucket, $who );
		$now   = time();
		$state = self::state( $key, $now, $window );

		if ( $state['count'] >= $limit ) {
			return max( 1, $state['until'] - $now );
		}

		++$state['count'];
		set_transient( $key, $state, max( 1, $state['until'] - $now ) );

		return 0;
	}

	/**
	 * How long to wait, without counting anything.
	 *
	 * @param string $bucket What is being counted.
	 * @param string $who    Who is being counted.
	 * @param int    $limit  Calls allowed per window.
	 * @return int Seconds to wait, or 0.
	 */
	public static function wait( $bucket, $who, $limit ) {
		$now   = time();
		$state = self::state( self::key( $bucket, $who ), $now, 0 );

		return $state['count'] >= $limit ? max( 1, $state['until'] - $now ) : 0;
	}

	/**
	 * Forget a counter.
	 *
	 * @param string $bucket What was counted.
	 * @param string $who    Who was counted.
	 */
	public static function reset( $bucket, $who ) {
		delete_transient( self::key( $bucket, $who ) );
	}

	/**
	 * Refuse a sign-in while its account or address is locked.
	 *
	 * @param \WP_User|\WP_Error|null $user     Result so far.
	 * @param string                  $username As typed.
	 * @return \WP_User|\WP_Error|null
	 */
	public static function refuse_locked_login( $user, $username ) {
		$name = self::login_name( $username );
		if ( '' === $name ) {
			return $user;
		}

		$wait = max(
			self::wait( 'login-account', self::login_who( $name ), self::LOGIN_PER_ACCOUNT ),
			self::wait( 'login-ip', 'ip:' . self::client_ip(), self::LOGIN_PER_IP )
		);

		if ( ! $wait ) {
			return $user;
		}

		return new WP_Error(
			'eg_care_login_locked',
			sprintf(
				/* translators: %s: how long to wait, e.g. "12 minutes". */
				__( 'Too many failed sign-in attempts. Please try again in %s.', 'eg-care' ),
				self::duration( $wait )
			)
		);
	}

	/**
	 * Count a failed sign-in.
	 *
	 * @param string         $username As typed.
	 * @param \WP_Error|null $error    Why it failed.
	 */
	public static function record_failed_login( $username, $error = null ) {
		// Already refused for being locked: counting it would only push the
		// lock further out for someone who is simply retrying.
		if ( $error instanceof WP_Error && 'eg_care_login_locked' === $error->get_error_code() ) {
			return;
		}

		$name = self::login_name( $username );
		if ( '' === $name ) {
			return;
		}

		self::hit( 'login-account', self::login_who( $name ), self::LOGIN_PER_ACCOUNT, self::LOGIN_WINDOW );
		self::hit( 'login-ip', 'ip:' . self::client_ip(), self::LOGIN_PER_IP, self::LOGIN_WINDOW );
	}

	/**
	 * A good sign-in clears that account's count from this address.
	 * The per-address count stays: it is what stops one address trying
	 * many accounts.
	 *
	 * @param string        $user_login Login name.
	 * @param \WP_User|null $user       User.
	 */
	public static function clear_account_failures( $user_login, $user = null ) {
		$names = array( $user_login );
		if ( $user && ! empty( $user->user_email ) ) {
			$names[] = $user->user_email;
		}

		foreach ( $names as $name ) {
			$name = self::login_name( $name );
			if ( '' !== $name ) {
				self::reset( 'login-account', self::login_who( $name ) );
			}
		}
	}

	/**
	 * Count a doctor registration attempt from this address.
	 *
	 * @return int Seconds to wait, or 0.
	 */
	public static function hit_registration() {
		return self::hit( 'register', 'ip:' . self::client_ip(), self::REGISTER_PER_HOUR, HOUR_IN_SECONDS );
	}

	/**
	 * The caller: user id when signed in, otherwise address.
	 *
	 * @return string
	 */
	public static function who() {
		$user_id = get_current_user_id();

		return $user_id ? 'u:' . $user_id : 'ip:' . self::client_ip();
	}

	/**
	 * The visitor's address, with IPv6 cut to its /64.
	 *
	 * @return string
	 */
	public static function client_ip() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? trim( (string) $_SERVER['REMOTE_ADDR'] ) : '';

		if ( ! filter_var( $ip, FILTER_VALIDATE_IP ) ) {
			$ip = 'unknown';
		} elseif ( filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			$packed = inet_pton( $ip );
			$ip     = inet_ntop( substr( $packed, 0, 8 ) . str_repeat( "\0", 8 ) ) . '/64';
		}

		/**
		 * Filter the address requests are counted by.
		 *
		 * @param string $ip Address (IPv6 as its /64).
		 */
		return (string) apply_filters( 'eg_care_rate_limit_ip', $ip );
	}

	/**
	 * A wait, said in words.
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	public static function message( $seconds ) {
		return sprintf(
			/* translators: %s: how long to wait, e.g. "40 seconds". */
			__( 'Too many requests. Please wait %s and try again.', 'eg-care' ),
			self::duration( $seconds )
		);
	}

	/**
	 * Seconds as "40 seconds" or "12 minutes".
	 *
	 * @param int $seconds Seconds.
	 * @return string
	 */
	private static function duration( $seconds ) {
		$seconds = max( 1, (int) $seconds );

		if ( $seconds < 60 ) {
			/* translators: %d: number of seconds. */
			return sprintf( _n( '%d second', '%d seconds', $seconds, 'eg-care' ), $seconds );
		}

		$minutes = (int) ceil( $seconds / 60 );
		/* translators: %d: number of minutes. */
		return sprintf( _n( '%d minute', '%d minutes', $minutes, 'eg-care' ), $minutes );
	}

	/**
	 * A username or email as counted: trimmed, lower case.
	 *
	 * @param mixed $username As typed.
	 * @return string
	 */
	private static function login_name( $username ) {
		return strtolower( trim( (string) $username ) );
	}

	/**
	 * One account from one address.
	 *
	 * @param string $name Normalised login name.
	 * @return string
	 */
	private static function login_who( $name ) {
		return 'ip:' . self::client_ip() . '|' . $name;
	}

	/**
	 * Transient key for a counter.
	 *
	 * @param string $bucket What.
	 * @param string $who    Who.
	 * @return string
	 */
	private static function key( $bucket, $who ) {
		return self::PREFIX . md5( $bucket . '|' . $who );
	}

	/**
	 * A counter as it stands; a fresh one if absent or expired.
	 *
	 * @param string $key    Transient key.
	 * @param int    $now    Current time.
	 * @param int    $window Length of a fresh window.
	 * @return array{count:int,until:int}
	 */
	private static function state( $key, $now, $window ) {
		$state = get_transient( $key );

		if ( ! is_array( $state ) || ! isset( $state['count'], $state['until'] ) || (int) $state['until'] <= $now ) {
			return array(
				'count' => 0,
				'until' => $now + (int) $window,
			);
		}

		return array(
			'count' => (int) $state['count'],
			'until' => (int) $state['until'],
		);
	}
}
