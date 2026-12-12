<?php
/**
 * How often one visitor may submit the public E-Care forms.
 *
 * Bookings, provider registrations and family members can all be sent by a
 * guest through admin-ajax, so without a limit a script can fill the admin's
 * queue and the database as fast as it likes.
 *
 * Who is counted: a signed-in visitor by user id; a guest by IP address.
 * Hostinger CDN hands PHP the visitor's own address in REMOTE_ADDR, so no
 * forwarded header is read (the caller could forge one and reset their own
 * count). An IPv6 address counts by its /64.
 *
 * A refused request does not move the counter: waiting out the window is
 * always enough.
 */

defined('ABSPATH') || exit;

class ECare_Rate_Limit {

    const PREFIX = 'ecare_rl_';

    /**
     * admin-ajax action => array(requests allowed, window in seconds).
     *
     * @return array
     */
    public static function limits() {
        return apply_filters('ecare_rate_limits', array(
            'ecare_submit_caregiver_booking'      => array(5, 600),
            'ecare_submit_ambulance_request'      => array(5, 600),
            'ecare_submit_caregiver_registration' => array(5, HOUR_IN_SECONDS),
            'ecare_submit_ambulance_registration' => array(5, HOUR_IN_SECONDS),
            'ecare_create_family_member'          => array(20, HOUR_IN_SECONDS),
            'ecare_lab_cart_add'                  => array(60, 600),
        ));
    }

    /**
     * Run ahead of each limited handler (priority 1), before its nonce check,
     * so even a forged flood is counted and stopped.
     */
    public static function init() {
        foreach (array_keys(self::limits()) as $action) {
            add_action('wp_ajax_' . $action, array(__CLASS__, 'guard'), 1);
            add_action('wp_ajax_nopriv_' . $action, array(__CLASS__, 'guard'), 1);
        }
    }

    /**
     * Stop the request here if this visitor is over the limit.
     *
     * Answers HTTP 200 with success:false on purpose: the forms post with
     * jQuery, whose success handlers show response.data.message, while their
     * error handlers only say "Something went wrong". A 429 would hide the
     * one thing the visitor needs to know, how long to wait.
     */
    public static function guard() {
        $action = preg_replace('/^wp_ajax_(nopriv_)?/', '', (string) current_action());
        $limits = self::limits();
        if (!isset($limits[$action])) {
            return;
        }

        $wait = self::hit($action, self::who(), (int) $limits[$action][0], (int) $limits[$action][1]);
        if (!$wait) {
            return;
        }

        if (!headers_sent()) {
            header('Retry-After: ' . $wait);
        }

        wp_send_json_error(array(
            'code'        => 'rate_limited',
            'message'     => self::message($wait),
            'retry_after' => $wait,
        ));
    }

    /**
     * Count one request; seconds to wait if it is one too many, else 0.
     *
     * @param string $bucket What is counted.
     * @param string $who    Who is counted.
     * @param int    $limit  Requests per window.
     * @param int    $window Window in seconds.
     * @return int
     */
    public static function hit($bucket, $who, $limit, $window) {
        $key   = self::PREFIX . md5($bucket . '|' . $who);
        $now   = time();
        $state = get_transient($key);

        if (!is_array($state) || !isset($state['count'], $state['until']) || (int) $state['until'] <= $now) {
            $state = array('count' => 0, 'until' => $now + (int) $window);
        }

        if ((int) $state['count'] >= $limit) {
            return max(1, (int) $state['until'] - $now);
        }

        $state['count'] = (int) $state['count'] + 1;
        set_transient($key, $state, max(1, (int) $state['until'] - $now));

        return 0;
    }

    /**
     * The visitor: user id when signed in, otherwise address.
     *
     * @return string
     */
    public static function who() {
        $user_id = get_current_user_id();
        return $user_id ? 'u:' . $user_id : 'ip:' . self::client_ip();
    }

    /**
     * The visitor's address, IPv6 cut to its /64.
     *
     * @return string
     */
    public static function client_ip() {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR']) : '';

        if (!filter_var($ip, FILTER_VALIDATE_IP)) {
            $ip = 'unknown';
        } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $ip = inet_ntop(substr(inet_pton($ip), 0, 8) . str_repeat("\0", 8)) . '/64';
        }

        return (string) apply_filters('ecare_rate_limit_ip', $ip);
    }

    /**
     * "Please wait 40 seconds" / "Please wait 12 minutes".
     *
     * @param int $seconds Seconds.
     * @return string
     */
    public static function message($seconds) {
        $seconds = max(1, (int) $seconds);
        if ($seconds < 60) {
            /* translators: %d: seconds. */
            $wait = sprintf(_n('%d second', '%d seconds', $seconds, 'ecare-health-services'), $seconds);
        } else {
            $minutes = (int) ceil($seconds / 60);
            /* translators: %d: minutes. */
            $wait = sprintf(_n('%d minute', '%d minutes', $minutes, 'ecare-health-services'), $minutes);
        }

        /* translators: %s: how long to wait. */
        return sprintf(__('Too many requests. Please wait %s and try again.', 'ecare-health-services'), $wait);
    }
}
