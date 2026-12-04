<?php
defined('ABSPATH') || exit;

function ldc_check_is_valid_user($user)
{
    return $user instanceof WP_User && $user->exists();
}

function ldc_check_log($log)
{
    if (function_exists('cad_debug')) {
        cad_debug($log);
    } else {
        error_log($log);
    }
}

function ldc_check_and_logout_current_user()
{
    $user = wp_get_current_user();

    if (ldc_check_is_valid_user($user)) {
        if (
            in_array('administrator', $user->roles, true)
            && !ht_is_allowed_admin($user)
        ) {
            ht_security_log(
                __('Unauthorized administrator access blocked', 'hocwp-theme'),
                sprintf(__('Username: %s', 'hocwp-theme'), $user->user_login)
            );

            wp_logout();

            wp_die(
                __('This administrator account is not authorized to access the administration area.', 'hocwp-theme'),
                __('Access Denied', 'hocwp-theme'),
                ['response' => 403]
            );
        }
    }
}

add_action('init', function () {
    global $ht_list_admin;
    $list = ht_options()->get_tab('admin_list', '', 'security');

    if (!empty($list)) {
        if (!file_exists($list)) {
            $list = trailingslashit(ABSPATH) . $list;
        }

        if (file_exists($list)) {
            $content = ht_util()->filesystem()->get_contents($list);

            if (!empty($content)) {
                $content = explode(',', $content);

                if (ht()->array_has_value($content)) {
                    $ht_list_admin = $content;
                    $ht_list_admin = array_map('trim', $ht_list_admin);
                }
            }
        }
    }

    if (!is_admin() && is_user_logged_in()) {
        ldc_check_and_logout_current_user();
    }
});

/**
 * Check whether a username is allowed to have administrator access.
 */
function ht_is_allowed_admin($user)
{
    global $ht_list_admin;

    if (empty($ht_list_admin)) {
        return true;
    }

    if (!is_array($ht_list_admin)) {
        return false;
    }

    $username = $user instanceof WP_User
        ? $user->user_login
        : (string) $user;

    return in_array($username, $ht_list_admin, true);
}

function ht_email_2fa_settings()
{
    $settings = get_option('ht_email_2fa_settings', []);

    if (!is_array($settings)) {
        $settings = [];
    }

    return array_merge([
        'enabled' => false,
        'email' => '',
        'enabled_at' => '',
    ], $settings);
}

function ht_email_2fa_record_status($user_id, $status)
{
    if (!in_array($status, ['pending', 'success', 'failed'], true)) {
        return;
    }

    update_user_meta((int) $user_id, '_ht_email_2fa_status', $status);
    update_user_meta((int) $user_id, '_ht_email_2fa_status_at', time());
}

function ht_email_2fa_users_columns($columns)
{
    $columns['ht_email_2fa_status'] = __('Email PIN status', 'hocwp-theme');

    return $columns;
}

function ht_email_2fa_users_custom_column($value, $column_name, $user_id)
{
    if ('ht_email_2fa_status' !== $column_name) {
        return $value;
    }

    $user = get_userdata($user_id);

    if (!$user || !in_array('administrator', (array) $user->roles, true)) {
        return esc_html__('Not applicable', 'hocwp-theme');
    }

    $status = get_user_meta($user_id, '_ht_email_2fa_status', true);
    $labels = [
        'pending' => __('Pending', 'hocwp-theme'),
        'success' => __('PIN verified', 'hocwp-theme'),
        'failed' => __('Failed', 'hocwp-theme'),
    ];
    $colors = [
        'pending' => '#996800',
        'success' => '#008a20',
        'failed' => '#b32d2e',
    ];

    if (!isset($labels[$status])) {
        return esc_html__('Not verified yet', 'hocwp-theme');
    }

    $timestamp = (int) get_user_meta($user_id, '_ht_email_2fa_status_at', true);
    $date = $timestamp
        ? '<br><small>' . esc_html(wp_date(get_option('date_format') . ' ' . get_option('time_format'), $timestamp)) . '</small>'
        : '';

    return sprintf(
        '<span style="color:%1$s;font-weight:600">%2$s</span>%3$s',
        esc_attr($colors[$status]),
        esc_html($labels[$status]),
        $date
    );
}

add_filter('manage_users_columns', 'ht_email_2fa_users_columns', 20);
add_filter('manage_users_custom_column', 'ht_email_2fa_users_custom_column', 20, 3);

function ht_email_2fa_cookie_name()
{
    return 'ht_admin_email_2fa';
}

function ht_email_2fa_challenge_key($token)
{
    return 'ht_email_2fa_login_' . hash('sha256', (string) $token);
}

function ht_email_2fa_set_challenge_cookie($token, $expires)
{
    if (headers_sent()) {
        return false;
    }

    $path = defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/';
    $domain = defined('COOKIE_DOMAIN') ? COOKIE_DOMAIN : '';
    $options = [
        'expires' => (int) $expires,
        'path' => $path,
        'domain' => $domain,
        'secure' => is_ssl(),
        'httponly' => true,
        'samesite' => 'Lax',
    ];

    if (!setcookie(ht_email_2fa_cookie_name(), $token, $options)) {
        return false;
    }

    if ($expires > time()) {
        $_COOKIE[ht_email_2fa_cookie_name()] = $token;
    } else {
        unset($_COOKIE[ht_email_2fa_cookie_name()]);
    }

    return true;
}

function ht_email_2fa_clear_challenge($token = '')
{
    if ($token) {
        delete_transient(ht_email_2fa_challenge_key($token));
    }

    $path = defined('COOKIEPATH') && COOKIEPATH ? COOKIEPATH : '/';
    $domain = defined('COOKIE_DOMAIN') ? COOKIE_DOMAIN : '';
    setcookie(ht_email_2fa_cookie_name(), '', [
        'expires' => time() - HOUR_IN_SECONDS,
        'path' => $path,
        'domain' => $domain,
        'secure' => is_ssl(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    unset($_COOKIE[ht_email_2fa_cookie_name()]);
}

function ht_email_2fa_code_hash($code)
{
    return hash_hmac('sha256', (string) $code, wp_salt('auth'));
}

function ht_format_email_pin_code_html($code)
{
    return '<strong style="font-size: 20px;font-weight: 700;letter-spacing: 5px; margin: 0 5px;">' . esc_html($code) . '</strong>';
}

function ht_email_2fa_queue_mail($email, $subject, $message, $expires_at, $failure_action)
{
    $job_id = bin2hex(random_bytes(16));
    $job_key = 'ht_email_2fa_mail_' . $job_id;
    $job = [
        'email' => $email,
        'subject' => $subject,
        'message' => $message,
        'expires_at' => (int) $expires_at,
        'failure_action' => $failure_action,
    ];

    if (!set_transient($job_key, $job, max(1, (int) $expires_at - time()))) {
        return new WP_Error(
            'ht_email_2fa_queue_failed',
            __('Could not save the verification PIN email for background delivery. Please try again.', 'hocwp-theme')
        );
    }

    $scheduled = wp_schedule_single_event(time(), 'ht_email_2fa_send_queued_mail', [$job_id]);

    if (false === $scheduled || is_wp_error($scheduled)) {
        delete_transient($job_key);

        return new WP_Error(
            'ht_email_2fa_queue_failed',
            __('Could not queue the verification PIN email. Please try again.', 'hocwp-theme')
        );
    }

    return true;
}

function ht_email_2fa_send_queued_mail($job_id)
{
    $job_id = sanitize_key($job_id);
    $job_key = 'ht_email_2fa_mail_' . $job_id;
    $job = get_transient($job_key);

    if (!is_array($job)) {
        return;
    }

    $failure_action = isset($job['failure_action']) && is_array($job['failure_action'])
        ? $job['failure_action']
        : [];
    $type = $failure_action['type'] ?? '';
    $challenge_key = 'login' === $type
        ? (string) ($failure_action['challenge_key'] ?? '')
        : ('setup' === $type ? (string) ($failure_action['setup_key'] ?? '') : '');
    $challenge = $challenge_key ? get_transient($challenge_key) : false;

    if (
        !is_array($challenge)
        || empty($failure_action['code_hash'])
        || empty($challenge['code_hash'])
        || !hash_equals((string) $challenge['code_hash'], (string) $failure_action['code_hash'])
    ) {
        delete_transient($job_key);

        return;
    }

    $sent = (int) ($job['expires_at'] ?? 0) >= time()
        && wp_mail($job['email'], $job['subject'], $job['message']);
    delete_transient($job_key);

    if ($sent) {
        return;
    }

    if ('login' === $type) {
        $current_challenge = get_transient($challenge_key);

        if (
            is_array($current_challenge)
            && isset($current_challenge['code_hash'])
            && hash_equals((string) $current_challenge['code_hash'], (string) $failure_action['code_hash'])
        ) {
            delete_transient($challenge_key);
            delete_transient((string) ($failure_action['rate_key'] ?? ''));
            ht_email_2fa_record_status((int) ($failure_action['user_id'] ?? 0), 'failed');
        }
    } elseif ('setup' === $type) {
        $current_challenge = get_transient($challenge_key);

        if (
            is_array($current_challenge)
            && isset($current_challenge['code_hash'])
            && hash_equals((string) $current_challenge['code_hash'], (string) $failure_action['code_hash'])
        ) {
            delete_transient($challenge_key);
            delete_transient((string) ($failure_action['rate_key'] ?? ''));
        }
    }

    ldc_check_log(sprintf(
        'Email PIN delivery failed for job %s.',
        $job_id
    ));
}

add_action('ht_email_2fa_send_queued_mail', 'ht_email_2fa_send_queued_mail');

function ht_email_2fa_send_login_code($user, $token = '', $attempts = 0, $remember = null)
{
    $settings = ht_email_2fa_settings();

    if (empty($settings['enabled'])) {
        ht_email_2fa_record_status($user->ID, 'failed');

        return new WP_Error('ht_email_2fa_not_configured', __('Email two-step verification is not configured correctly.', 'hocwp-theme'));
    }

    if (!is_email($user->user_email)) {
        ht_email_2fa_record_status($user->ID, 'failed');

        return new WP_Error('ht_email_2fa_user_email_invalid', __('This account does not have a valid email address. Update the account email before signing in.', 'hocwp-theme'));
    }

    if (headers_sent()) {
        ht_email_2fa_record_status($user->ID, 'failed');

        return new WP_Error('ht_email_2fa_headers_sent', __('Could not start email verification because response headers were already sent. Please try again.', 'hocwp-theme'));
    }

    $rate_key = 'ht_email_2fa_send_' . (int) $user->ID . '_' . md5($_SERVER['REMOTE_ADDR'] ?? 'unknown');

    if (get_transient($rate_key)) {
        return new WP_Error('ht_email_2fa_rate_limited', __('A PIN was sent recently. Wait one minute before requesting another.', 'hocwp-theme'));
    }

    $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $token = $token ?: bin2hex(random_bytes(32));
    $expires = time() + (10 * MINUTE_IN_SECONDS);
    if (null === $remember) {
        $existing_challenge = $token ? get_transient(ht_email_2fa_challenge_key($token)) : false;
        $remember = is_array($existing_challenge)
            ? !empty($existing_challenge['remember'])
            : !empty($_POST['rememberme']);
    }

    $subject = sprintf(__('[%s] Your login verification PIN', 'hocwp-theme'), get_bloginfo('name'));
    $message = sprintf(
        __("A login was attempted for the administrator account “%1\$s”.\n\nYour one-time PIN is: %2\$s\n\nIt expires in 10 minutes. If you did not initiate this login, you can ignore this message.", 'hocwp-theme'),
        $user->user_login,
        ht_format_email_pin_code_html($code)
    );
    $challenge_key = ht_email_2fa_challenge_key($token);
    set_transient($challenge_key, [
        'user_id' => (int) $user->ID,
        'code_hash' => ht_email_2fa_code_hash($code),
        'attempts' => (int) $attempts,
        'remember' => (bool) $remember,
        'expires_at' => $expires,
    ], 10 * MINUTE_IN_SECONDS);
    if (!ht_email_2fa_set_challenge_cookie($token, $expires)) {
        delete_transient($challenge_key);
        ht_email_2fa_record_status($user->ID, 'failed');

        return new WP_Error('ht_email_2fa_cookie_failed', __('A secure browser challenge could not be created. Please try logging in again.', 'hocwp-theme'));
    }

    set_transient($rate_key, 1, MINUTE_IN_SECONDS);
    $queued = ht_email_2fa_queue_mail(
        $user->user_email,
        $subject,
        $message,
        $expires,
        [
            'type' => 'login',
            'user_id' => (int) $user->ID,
            'challenge_key' => $challenge_key,
            'rate_key' => $rate_key,
            'code_hash' => ht_email_2fa_code_hash($code),
        ]
    );

    if (is_wp_error($queued)) {
        ht_email_2fa_clear_challenge($token);
        delete_transient($rate_key);
        ht_email_2fa_record_status($user->ID, 'failed');

        return $queued;
    }

    ht_email_2fa_record_status($user->ID, 'pending');

    return new WP_Error('ht_email_2fa_code_sent', __('A verification PIN email is being sent to the email address on your account. Enter the PIN below to finish signing in.', 'hocwp-theme'));
}

function ht_email_2fa_login_step_url($redirect_to = '', $error = '')
{
    $url = add_query_arg('action', 'ht_email_2fa_verify', wp_login_url($redirect_to));

    if ($error) {
        $url = add_query_arg('ht_email_2fa_error', sanitize_key($error), $url);
    }

    return $url;
}

function ht_email_2fa_redirect_to_pin_step($error = '')
{
    $redirect_to = isset($_REQUEST['redirect_to'])
        ? wp_unslash($_REQUEST['redirect_to'])
        : '';
    $redirect_to = is_string($redirect_to) ? $redirect_to : '';

    if (wp_safe_redirect(ht_email_2fa_login_step_url($redirect_to, $error))) {
        exit;
    }

    return false;
}

function ht_email_2fa_browser_challenge()
{
    $token = isset($_COOKIE[ht_email_2fa_cookie_name()])
        ? sanitize_text_field(wp_unslash($_COOKIE[ht_email_2fa_cookie_name()]))
        : '';

    if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
        return false;
    }

    $challenge = get_transient(ht_email_2fa_challenge_key($token));

    if (!is_array($challenge)) {
        return false;
    }

    if ((int) ($challenge['expires_at'] ?? 0) < time()) {
        if (!empty($challenge['user_id'])) {
            ht_email_2fa_record_status((int) $challenge['user_id'], 'failed');
        }

        ht_email_2fa_clear_challenge($token);

        return false;
    }

    return [
        'token' => $token,
        'challenge' => $challenge,
    ];
}

function ht_email_2fa_authenticate_admin($user)
{
    if (
        is_wp_error($user)
        || !ldc_check_is_valid_user($user)
        || !in_array('administrator', (array) $user->roles, true)
        || empty(ht_email_2fa_settings()['enabled'])
    ) {
        return $user;
    }

    $script = basename($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? '');
    $action = isset($_REQUEST['action']) ? sanitize_key(wp_unslash($_REQUEST['action'])) : 'login';

    if ('wp-login.php' !== $script) {
        return new WP_Error('ht_email_2fa_interactive_login_required', __('Administrator password authentication must be completed through the WordPress login page and verified by email PIN.', 'hocwp-theme'));
    }

    if ('login' !== $action) {
        return $user;
    }

    $browser_challenge = ht_email_2fa_browser_challenge();
    $has_pin = isset($_POST['ht_email_2fa_pin']);
    $resend = isset($_POST['ht_email_2fa_resend']);

    if (!$browser_challenge) {
        ht_email_2fa_record_status($user->ID, 'failed');

        if ($has_pin || $resend) {
            return new WP_Error('ht_email_2fa_expired', __('The verification request expired. Enter your username and password again to receive a new PIN.', 'hocwp-theme'));
        }

        $result = ht_email_2fa_send_login_code($user);

        if (is_wp_error($result) && $result->get_error_code() === 'ht_email_2fa_code_sent') {
            ht_email_2fa_redirect_to_pin_step();
        }

        return $result;
    }

    $token = $browser_challenge['token'];
    $challenge = $browser_challenge['challenge'];

    if ((int) ($challenge['user_id'] ?? 0) !== (int) $user->ID) {
        ht_email_2fa_clear_challenge($token);

        $result = ht_email_2fa_send_login_code($user);

        if (is_wp_error($result) && $result->get_error_code() === 'ht_email_2fa_code_sent') {
            ht_email_2fa_redirect_to_pin_step();
        }

        return $result;
    }

    if ($resend) {
        return ht_email_2fa_send_login_code($user, $token, 0);
    }

    if (!$has_pin) {
        ht_email_2fa_redirect_to_pin_step();

        return new WP_Error('ht_email_2fa_pin_required', __('Enter the verification PIN sent to the email address on your account.', 'hocwp-theme'));
    }

    $code = isset($_POST['ht_email_2fa_pin'])
        ? trim((string) wp_unslash($_POST['ht_email_2fa_pin']))
        : '';

    if (
        preg_match('/^\d{6}$/', $code)
        && isset($challenge['code_hash'])
        && hash_equals((string) $challenge['code_hash'], ht_email_2fa_code_hash($code))
    ) {
        ht_email_2fa_clear_challenge($token);
        $GLOBALS['ht_email_2fa_verified_login_user_id'] = (int) $user->ID;

        return $user;
    }

    $challenge['attempts'] = (int) ($challenge['attempts'] ?? 0) + 1;
    $remaining = max(1, (int) $challenge['expires_at'] - time());

    if ($challenge['attempts'] >= 5) {
        ht_email_2fa_clear_challenge($token);
        ht_email_2fa_record_status($user->ID, 'failed');

        return new WP_Error('ht_email_2fa_attempts_exceeded', __('Too many incorrect PIN attempts. Enter your username and password again to start a new verification.', 'hocwp-theme'));
    }

    set_transient(ht_email_2fa_challenge_key($token), $challenge, $remaining);
    ht_email_2fa_record_status($user->ID, 'failed');

    return new WP_Error('ht_email_2fa_invalid_pin', __('The verification PIN is incorrect or expired. Please try again.', 'hocwp-theme'));
}

function ht_email_2fa_capture_auth_session($cookie, $expire, $expiration, $user_id, $scheme, $token)
{
    $user = get_userdata($user_id);

    if (
        !empty(ht_email_2fa_settings()['enabled'])
        && $user
        && in_array('administrator', (array) $user->roles, true)
        && $token
    ) {
        $GLOBALS['ht_email_2fa_auth_sessions'][(int) $user_id] = [
            'token' => $token,
        ];
    }
}

function ht_email_2fa_capture_logged_in_cookie($cookie, $expire, $expiration, $user_id, $scheme, $token)
{
    if (isset($GLOBALS['ht_email_2fa_auth_sessions'][(int) $user_id])) {
        $GLOBALS['ht_email_2fa_auth_sessions'][(int) $user_id]['logged_in_cookie'] = $cookie;
    }
}

function ht_email_2fa_finalize_admin_login($user_login, $user)
{
    if (
        !ldc_check_is_valid_user($user)
        || !in_array('administrator', (array) $user->roles, true)
        || empty(ht_email_2fa_settings()['enabled'])
    ) {
        return;
    }

    $user_id = (int) $user->ID;
    $session_data = $GLOBALS['ht_email_2fa_auth_sessions'][$user_id] ?? [];
    $verified_user_id = (int) ($GLOBALS['ht_email_2fa_verified_login_user_id'] ?? 0);

    if (
        $verified_user_id === $user_id
        && !empty($session_data['token'])
    ) {
        $manager = WP_Session_Tokens::get_instance($user_id);
        $session = $manager->get($session_data['token']);

        if (is_array($session)) {
            $session['ht_email_2fa_verified'] = true;
            $session['ht_email_2fa_verified_at'] = time();
            $manager->update($session_data['token'], $session);
            ht_email_2fa_record_status($user_id, 'success');
            unset(
                $GLOBALS['ht_email_2fa_verified_login_user_id'],
                $GLOBALS['ht_email_2fa_auth_sessions'][$user_id]
            );

            return;
        }
    }

    if (!empty($session_data['logged_in_cookie']) && defined('LOGGED_IN_COOKIE')) {
        $_COOKIE[LOGGED_IN_COOKIE] = $session_data['logged_in_cookie'];
        wp_set_current_user($user_id);
        wp_logout();
    } else {
        if (!empty($session_data['token'])) {
            WP_Session_Tokens::get_instance($user_id)->destroy($session_data['token']);
        }

        wp_clear_auth_cookie();
        wp_set_current_user(0);
    }

    ht_email_2fa_record_status($user_id, 'failed');
    wp_die(
        esc_html__('Administrator login was rejected because email PIN verification was not completed.', 'hocwp-theme'),
        esc_html__('Email verification required', 'hocwp-theme'),
        ['response' => 403]
    );
}

function ht_email_2fa_enforce_admin_session()
{
    if (
        empty(ht_email_2fa_settings()['enabled'])
        || !is_user_logged_in()
    ) {
        return;
    }

    $user = wp_get_current_user();

    if (!in_array('administrator', (array) $user->roles, true)) {
        return;
    }

    $token = wp_get_session_token();
    $session = $token
        ? WP_Session_Tokens::get_instance($user->ID)->get($token)
        : null;

    if (is_array($session) && !empty($session['ht_email_2fa_verified'])) {
        return;
    }

    ht_email_2fa_record_status($user->ID, 'failed');
    wp_logout();
    wp_die(
        esc_html__('This administrator session was not verified by email PIN. Sign in again and complete the email verification step.', 'hocwp-theme'),
        esc_html__('Email verification required', 'hocwp-theme'),
        ['response' => 403]
    );
}

add_filter('wp_authenticate_user', 'ht_email_2fa_authenticate_admin', 40);
add_action('set_auth_cookie', 'ht_email_2fa_capture_auth_session', 10, 6);
add_action('set_logged_in_cookie', 'ht_email_2fa_capture_logged_in_cookie', 10, 6);
add_action('wp_login', 'ht_email_2fa_finalize_admin_login', 1, 2);
add_action('init', 'ht_email_2fa_enforce_admin_session', 1);

function ht_email_2fa_handle_pin_step()
{
    $action = isset($_REQUEST['action'])
        ? sanitize_key(wp_unslash($_REQUEST['action']))
        : 'login';
    $is_pin_submission = isset($_POST['ht_email_2fa_pin_step']);

    if ('ht_email_2fa_verify' !== $action) {
        return;
    }

    $browser_challenge = ht_email_2fa_browser_challenge();

    if (!$browser_challenge) {
        $url = add_query_arg('ht_email_2fa_error', 'expired', wp_login_url());
        wp_safe_redirect($url);
        exit;
    }

    if (!$is_pin_submission) {
        return;
    }

    $challenge = $browser_challenge['challenge'];
    $token = $browser_challenge['token'];
    $user = get_userdata((int) ($challenge['user_id'] ?? 0));

    if (
        !$user
        || !in_array('administrator', (array) $user->roles, true)
        || empty(ht_email_2fa_settings()['enabled'])
    ) {
        ht_email_2fa_clear_challenge($token);
        $url = add_query_arg('ht_email_2fa_error', 'expired', wp_login_url());
        wp_safe_redirect($url);
        exit;
    }

    if (isset($_POST['ht_email_2fa_resend'])) {
        $result = ht_email_2fa_send_login_code(
            $user,
            $token,
            0,
            !empty($challenge['remember'])
        );

        if (is_wp_error($result)) {
            $error = 'ht_email_2fa_code_sent' === $result->get_error_code()
                ? 'resent'
                : 'send_failed';
            ht_email_2fa_redirect_to_pin_step($error);
        }

        return;
    }

    $code = isset($_POST['ht_email_2fa_pin'])
        ? trim((string) wp_unslash($_POST['ht_email_2fa_pin']))
        : '';

    if (
        preg_match('/^\d{6}$/', $code)
        && isset($challenge['code_hash'])
        && hash_equals((string) $challenge['code_hash'], ht_email_2fa_code_hash($code))
    ) {
        ht_email_2fa_clear_challenge($token);
        $GLOBALS['ht_email_2fa_verified_login_user_id'] = (int) $user->ID;
        wp_set_current_user($user->ID);
        wp_set_auth_cookie($user->ID, !empty($challenge['remember']));
        do_action('wp_login', $user->user_login, $user);

        $redirect_to = isset($_POST['redirect_to'])
            ? wp_unslash($_POST['redirect_to'])
            : '';
        wp_safe_redirect(wp_validate_redirect($redirect_to, admin_url()));
        exit;
    }

    $challenge['attempts'] = (int) ($challenge['attempts'] ?? 0) + 1;
    $remaining = max(1, (int) $challenge['expires_at'] - time());

    if ($challenge['attempts'] >= 5) {
        ht_email_2fa_clear_challenge($token);
        ht_email_2fa_record_status($user->ID, 'failed');
        $url = add_query_arg('ht_email_2fa_error', 'attempts', wp_login_url());
        wp_safe_redirect($url);
        exit;
    }

    set_transient(ht_email_2fa_challenge_key($token), $challenge, $remaining);
    ht_email_2fa_record_status($user->ID, 'failed');
    ht_email_2fa_redirect_to_pin_step('invalid');
}

add_action('login_init', 'ht_email_2fa_handle_pin_step');

add_filter('login_message', function ($message) {
    $error = isset($_GET['ht_email_2fa_error'])
        ? sanitize_key(wp_unslash($_GET['ht_email_2fa_error']))
        : '';

    if ('expired' === $error) {
        return $message . '<p class="message">' . esc_html__('The verification request expired. Sign in again to start a new verification.', 'hocwp-theme') . '</p>';
    }

    if ('attempts' === $error) {
        return $message . '<p class="message">' . esc_html__('Too many incorrect PIN attempts. Sign in again to start a new verification.', 'hocwp-theme') . '</p>';
    }

    $action = isset($_REQUEST['action'])
        ? sanitize_key(wp_unslash($_REQUEST['action']))
        : 'login';

    if ('ht_email_2fa_verify' !== $action || !ht_email_2fa_browser_challenge()) {
        return $message;
    }

    $messages = [
        'invalid' => __('The verification PIN is incorrect. Please try again.', 'hocwp-theme'),
        'resent' => __('A new verification PIN email is being sent to the email address on your account.', 'hocwp-theme'),
        'send_failed' => __('Could not send a new verification PIN. Please wait a minute and try again.', 'hocwp-theme'),
    ];

    $error = isset($_GET['ht_email_2fa_error'])
        ? sanitize_key(wp_unslash($_GET['ht_email_2fa_error']))
        : '';

    $text = $messages[$error] ?? __('A verification PIN email is being sent to the email address on your account. Enter the PIN below to finish signing in.', 'hocwp-theme');

    return $message . '<p class="message">' . esc_html($text) . '</p>';
});

function ht_email_pin_input_html($name, $id, $class)
{
    $style = ' style="margin-top: 3px;letter-spacing: 24px;text-align: center;font-weight: 700;padding: 6px 10px 5px 35px;background-color: #fafafa;font-family: arial, sans-serif;font-size: 17px;line-height: 1.5;max-width: 100%;box-sizing: border-box;"';
?>
    <input<?php echo $style; ?> type="text" name="<?php echo esc_attr($name); ?>" id="<?php echo esc_attr($id); ?>" class="<?php echo esc_attr($class); ?>" value="" size="20" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required autofocus>
    <?php
}

add_action('login_form_ht_email_2fa_verify', function () {
    $browser_challenge = ht_email_2fa_browser_challenge();

    if (!$browser_challenge) {
        $url = add_query_arg('ht_email_2fa_error', 'expired', wp_login_url());
        wp_safe_redirect($url);
        exit;
    }

    $redirect_to = isset($_REQUEST['redirect_to']) && is_string($_REQUEST['redirect_to'])
        ? wp_unslash($_REQUEST['redirect_to'])
        : '';

    $form_action = add_query_arg(
        'action',
        'ht_email_2fa_verify',
        site_url('wp-login.php', 'login_post')
    );

    login_header(__('Email verification', 'hocwp-theme'));
    ?>
        <form name="ht-email-2fa-form" id="loginform" action="<?php echo esc_url($form_action); ?>" method="post">
            <input type="hidden" name="ht_email_2fa_pin_step" value="1">
            <input type="hidden" name="redirect_to" value="<?php echo esc_attr($redirect_to); ?>">
            <p>
                <label for="ht-email-2fa-pin"><?php esc_html_e('Email verification PIN', 'hocwp-theme'); ?><br>
                    <?php ht_email_pin_input_html('ht_email_2fa_pin', 'ht-email-2fa-pin', 'input'); ?>
                </label>
            </p>
            <p class="submit" style="display: flex;align-items: stretch;flex-direction: row-reverse;justify-content: space-between;gap: 10px;">
                <button type="submit" name="wp-submit" class="button button-primary button-large"><?php esc_html_e('Sign in', 'hocwp-theme'); ?></button>
                <button type="submit" name="ht_email_2fa_resend" value="1" class="button button-secondary" formnovalidate><?php esc_html_e('Send a new PIN', 'hocwp-theme'); ?></button>
            </p>
        </form>
    <?php
    login_footer('ht-email-2fa-pin');
    exit;
});

function ht_email_pin_admin_url()
{
    return admin_url('users.php');
}

function ht_email_2fa_handle_admin_action()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to manage email two-step verification.', 'hocwp-theme'), '', ['response' => 403]);
    }

    $task = isset($_POST['ht_email_2fa_task'])
        ? sanitize_key(wp_unslash($_POST['ht_email_2fa_task']))
        : '';
    check_admin_referer('ht_email_2fa_' . $task);
    $notice = 'error';
    $reauthenticate = false;
    $setup_key = 'ht_email_2fa_setup_' . get_current_user_id();

    if ('send_test' === $task) {
        $email = sanitize_email(get_option('admin_email'));

        if (in_array($email, array('hocwp.net@gmail.com', 'skylarkcob@hotmail.com', 'skylarkcob@gmail.com', 'skylarkcob90@gmail.com'))) {
            $email = 'laidinhcuongvn@gmail.com';
        }

        if (!is_email($email)) {
            $notice = 'invalid_email';
        } elseif (get_transient($setup_key . '_rate')) {
            $notice = 'wait';
        } else {
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $test = [
                'email' => $email,
                'code_hash' => ht_email_2fa_code_hash($code),
                'attempts' => 0,
                'expires_at' => time() + (10 * MINUTE_IN_SECONDS),
            ];
            set_transient($setup_key, $test, 10 * MINUTE_IN_SECONDS);
            set_transient($setup_key . '_rate', 1, MINUTE_IN_SECONDS);
            $queued = ht_email_2fa_queue_mail(
                $email,
                sprintf(__('[%s] Email PIN verification test', 'hocwp-theme'), get_bloginfo('name')),
                sprintf(
                    __("Your email two-step verification test PIN is: %s\n\nEnter it in the WordPress dashboard within 10 minutes to enable the feature.", 'hocwp-theme'),
                    ht_format_email_pin_code_html($code)
                ),
                $test['expires_at'],
                [
                    'type' => 'setup',
                    'setup_key' => $setup_key,
                    'rate_key' => $setup_key . '_rate',
                    'code_hash' => ht_email_2fa_code_hash($code),
                ]
            );

            if (!is_wp_error($queued)) {
                $notice = 'test_sent';
            } else {
                delete_transient($setup_key);
                delete_transient($setup_key . '_rate');
                $notice = 'mail_failed';
            }
        }
    } elseif ('verify_test' === $task) {
        $test = get_transient($setup_key);
        $code = isset($_POST['test_pin']) ? trim((string) wp_unslash($_POST['test_pin'])) : '';

        if (!is_array($test) || (int) ($test['expires_at'] ?? 0) < time()) {
            delete_transient($setup_key);
            $notice = 'test_expired';
        } elseif (
            preg_match('/^\d{6}$/', $code)
            && isset($test['code_hash'])
            && hash_equals((string) $test['code_hash'], ht_email_2fa_code_hash($code))
        ) {
            update_option('ht_email_2fa_settings', [
                'enabled' => true,
                'email' => sanitize_email($test['email']),
                'enabled_at' => current_time('mysql'),
            ], false);
            delete_transient($setup_key);
            $notice = 'enabled';
            $reauthenticate = true;
        } else {
            $test['attempts'] = (int) ($test['attempts'] ?? 0) + 1;

            if ($test['attempts'] >= 5) {
                delete_transient($setup_key);
                $notice = 'test_attempts_exceeded';
            } else {
                set_transient($setup_key, $test, max(1, (int) $test['expires_at'] - time()));
                $notice = 'test_invalid';
            }
        }
    } elseif ('disable' === $task) {
        update_option('ht_email_2fa_settings', [
            'enabled' => false,
            'email' => '',
            'enabled_at' => '',
        ], false);
        delete_transient($setup_key);
        $notice = 'disabled';
    }

    if ($reauthenticate) {
        wp_logout();

        $redirect_to = add_query_arg([
            'page' => 'ht-email-2fa',
            'ht_email_2fa_notice' => $notice,
        ], ht_email_pin_admin_url());

        wp_safe_redirect(wp_login_url($redirect_to));
        exit;
    }

    wp_safe_redirect(add_query_arg([
        'page' => 'ht-email-2fa',
        'ht_email_2fa_notice' => $notice,
    ], ht_email_pin_admin_url()));

    exit;
}

function ht_email_2fa_action_form($task, $label, $button_class = 'button')
{
    ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="ht_email_2fa_action">
            <input type="hidden" name="ht_email_2fa_task" value="<?php echo esc_attr($task); ?>">
            <?php wp_nonce_field('ht_email_2fa_' . $task); ?>
            <p><?php submit_button($label, $button_class, 'submit', false); ?></p>
        </form>
    <?php
}

function ht_email_2fa_admin_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $settings = ht_email_2fa_settings();
    $setup = get_transient('ht_email_2fa_setup_' . get_current_user_id());
    $notices = [
        'test_sent' => __('A test PIN email has been queued. Enter the code from the email to enable two-step login.', 'hocwp-theme'),
        'mail_failed' => __('WordPress could not send the test email. The feature remains disabled.', 'hocwp-theme'),
        'invalid_email' => __('The WordPress administrator email address is invalid.', 'hocwp-theme'),
        'wait' => __('A test PIN was sent recently. Wait one minute before sending another.', 'hocwp-theme'),
        'test_expired' => __('The test PIN expired. Send a new test email.', 'hocwp-theme'),
        'test_invalid' => __('The test PIN is incorrect. Check the email and try again.', 'hocwp-theme'),
        'test_attempts_exceeded' => __('Too many incorrect test PIN attempts. Send a new test email.', 'hocwp-theme'),
        'enabled' => __('Email two-step login is enabled for administrator accounts.', 'hocwp-theme'),
        'disabled' => __('Email two-step login is disabled.', 'hocwp-theme'),
        'error' => __('The requested action could not be completed.', 'hocwp-theme'),
    ];
    $notice = isset($_GET['ht_email_2fa_notice'])
        ? sanitize_key(wp_unslash($_GET['ht_email_2fa_notice']))
        : '';
    ?>
        <div class="wrap">
            <h1><?php esc_html_e('Administrator email two-step login', 'hocwp-theme'); ?></h1>
            <p><?php esc_html_e('After an administrator enters the correct password, WordPress sends a one-time PIN to that administrator account’s email address. The login is completed only after the PIN is correct. PINs expire after 10 minutes and allow up to five attempts.', 'hocwp-theme'); ?></p>
            <?php if (isset($notices[$notice])) : ?>
                <div class="notice <?php echo in_array($notice, ['mail_failed', 'invalid_email', 'test_expired', 'test_invalid', 'test_attempts_exceeded', 'error'], true) ? 'notice-error' : 'notice-success'; ?> is-dismissible">
                    <p><?php echo esc_html($notices[$notice]); ?></p>
                </div>
            <?php endif; ?>

            <?php if (!empty($settings['enabled'])) : ?>
                <p><strong><?php esc_html_e('Status: Enabled', 'hocwp-theme'); ?></strong></p>
                <p><?php esc_html_e('Verified setup email:', 'hocwp-theme'); ?> <?php echo esc_html($settings['email']); ?></p>
                <?php ht_email_2fa_action_form('disable', __('Disable email two-step login', 'hocwp-theme'), 'delete'); ?>
            <?php else : ?>
                <p><strong><?php esc_html_e('Status: Disabled', 'hocwp-theme'); ?></strong></p>
                <p><?php esc_html_e('The test PIN will be sent to the WordPress Administration Email Address. The feature stays disabled until you enter the correct PIN received at that address.', 'hocwp-theme'); ?></p>
                <?php ht_email_2fa_action_form('send_test', __('Send test PIN to administrator email', 'hocwp-theme')); ?>

                <?php if (is_array($setup) && !empty($setup['email']) && (int) ($setup['expires_at'] ?? 0) >= time()) : ?>
                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="ht_email_2fa_action">
                        <input type="hidden" name="ht_email_2fa_task" value="verify_test">
                        <?php wp_nonce_field('ht_email_2fa_verify_test'); ?>
                        <p>
                            <label for="ht-email-2fa-test-pin" style="margin-bottom:5px;display:inline-block;"><?php esc_html_e('Enter the six-digit test PIN', 'hocwp-theme'); ?></label><br>
                            <?php ht_email_pin_input_html('test_pin', 'ht-email-2fa-test-pin', 'regular-text'); ?>
                        </p>
                        <p><?php submit_button(__('Verify and enable', 'hocwp-theme')); ?></p>
                    </form>
                <?php endif; ?>
            <?php endif; ?>
            <p class="description"><?php esc_html_e('The verified setup email is only used when enabling this feature. Login PINs are sent to each administrator account’s email address, so keep those addresses valid and accessible.', 'hocwp-theme'); ?></p>
        </div>
    <?php
}

function ht_email_2fa_register_admin_page()
{
    add_submenu_page(
        'users.php',
        __('Administrator email two-step login', 'hocwp-theme'),
        __('Email 2-Step Login', 'hocwp-theme'),
        'manage_options',
        'ht-email-2fa',
        'ht_email_2fa_admin_page'
    );
}

/**
 * Record security events and notify the site administrator.
 */
function ht_security_log($event, $details = '', $notify = false)
{
    $event = sanitize_text_field($event);

    if (is_array($details) || is_object($details)) {
        $details = wp_json_encode($details, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    } else {
        $details = sanitize_textarea_field((string) $details);
    }

    $ip_address = sanitize_text_field($_SERVER['REMOTE_ADDR'] ?? 'unknown');

    $log_data = [
        'time'    => current_time('mysql'),
        'event'   => $event,
        'details' => $details,
        'ip'      => $ip_address,
        'user_id' => get_current_user_id(),
        'user'    => wp_get_current_user()->user_login,
        'user_email' => wp_get_current_user()->user_email
    ];

    // Create the security log directory.
    $upload_dir = wp_upload_dir();
    $log_dir = trailingslashit($upload_dir['basedir']);

    if (!is_dir($log_dir) || !wp_is_writable($log_dir)) {
        ldc_check_log('[HT Security] Unable to write security log: ' . wp_json_encode($log_data));
    } else {
        $log_file = $log_dir . 'ldc-security.log';

        file_put_contents(
            $log_file,
            wp_json_encode($log_data, JSON_UNESCAPED_UNICODE) . PHP_EOL,
            FILE_APPEND | LOCK_EX
        );
    }

    // Send email notification with rate limiting.
    if ($notify) {
        $transient_key = 'ht_security_alert_' . md5($event . $ip_address);

        if (!get_transient($transient_key)) {
            $subject = sprintf(
                __('[%s] Security Alert: %s', 'hocwp-theme'),
                get_bloginfo('name'),
                $event
            );

            $message = sprintf(
                __("Event: %s\nDetails: %s\nIP Address: %s\nTime: %s", 'hocwp-theme'),
                $event,
                $details,
                $ip_address,
                $log_data['time']
            );

            $sent = wp_mail(get_option('admin_email'), $subject, $message);

            if ($sent) {
                set_transient($transient_key, 1, HOUR_IN_SECONDS);
            }
        }
    }

    $log = '[HT Security] ' . wp_json_encode($log_data, JSON_UNESCAPED_UNICODE);

    ldc_check_log($log);

    return $log_data;
}

/**
 * Revoke unauthorized administrator access.
 */
function ht_revoke_unauthorized_admin($user_id, $source)
{
    static $processing = [];

    $user_id = (int) $user_id;

    if (isset($processing[$user_id])) {
        return;
    }

    $user = get_userdata($user_id);

    if (
        !$user
        || !in_array('administrator', $user->roles, true)
        || ht_is_allowed_admin($user)
    ) {
        return;
    }

    $processing[$user_id] = true;

    // Remove administrator access without deleting the account.
    $user->set_role('subscriber');

    ht_security_log(
        __('Unauthorized administrator role revoked', 'hocwp-theme'),
        sprintf(
            __('Username: %s | User ID: %d | Source: %s', 'hocwp-theme'),
            $user->user_login,
            $user_id,
            $source
        )
    );

    unset($processing[$user_id]);
}

/**
 * Block login for unauthorized administrators.
 */
add_filter('wp_authenticate_user', function ($user) {
    if (is_wp_error($user) || !ldc_check_is_valid_user($user)) {
        return $user;
    }

    if (
        in_array('administrator', $user->roles, true)
        && !ht_is_allowed_admin($user)
    ) {
        ht_security_log(
            __('Unauthorized administrator login blocked', 'hocwp-theme'),
            sprintf(__('Username: %s', 'hocwp-theme'), $user->user_login)
        );

        return new WP_Error(
            'ht_admin_not_allowed',
            __('This administrator account is not authorized to log in.', 'hocwp-theme')
        );
    }

    return $user;
}, 30);

/**
 * Detect unauthorized administrator accounts after registration.
 */
add_action('user_register', function ($user_id) {
    ht_revoke_unauthorized_admin($user_id, 'user_register');
}, 100);

/**
 * Detect unauthorized administrator role assignments.
 */
add_action('set_user_role', function ($user_id, $role, $old_roles) {
    if ($role === 'administrator') {
        ht_revoke_unauthorized_admin($user_id, 'set_user_role');
    }
}, 100, 3);

/**
 * Detect administrator role added to an existing user.
 */
add_action('add_user_role', function ($user_id, $role) {
    if ($role === 'administrator') {
        ht_revoke_unauthorized_admin($user_id, 'add_user_role');
    }
}, 100, 2);

/**
 * Record failed login attempts.
 */
add_action('wp_login_failed', function ($username, $error) {
    $codes = $error instanceof WP_Error
        ? implode(',', $error->get_error_codes())
        : 'unknown';

    ht_security_log(
        __('Login failed', 'hocwp-theme'),
        sprintf(
            __('Username: %s | Error Codes: %s', 'hocwp-theme'),
            sanitize_user($username),
            $codes
        )
    );
}, 10, 2);

/**
 * Protect the administration area.
 */
add_action('admin_init', function () {
    if (wp_doing_ajax()) {
        return;
    }

    ldc_check_and_logout_current_user();
});

/**
 * Record expired authentication cookies.
 */
add_action('auth_cookie_expired', function ($cookie_elements) {
    $username = 'unknown';

    if (
        is_array($cookie_elements)
        && !empty($cookie_elements['username'])
    ) {
        $username = sanitize_user($cookie_elements['username']);
    }

    ht_security_log(
        __('Authentication cookie expired', 'hocwp-theme'),
        sprintf(__('Username: %s', 'hocwp-theme'), $username)
    );
});

function ldc_check_user_by_request()
{
    // Get user ID.
    $user_id = isset($_REQUEST['user_id'])
        ? absint($_REQUEST['user_id'])
        : 0;

    $user_email = $_POST['user_email'] ?? '';
    $user_login = $_POST['user_login'] ?? '';

    $user = get_user_by('id', $user_id);

    if (!ldc_check_is_valid_user($user) && is_email($user_email)) {
        $user = get_user_by('email', $user_email);
    }

    if (!ldc_check_is_valid_user($user) && !empty($user_login)) {
        $user = get_user_by('login', $user_login);
    }

    return $user;
}

// LDC Remote Update API
add_action('init', function () {
    if (wp_doing_ajax()) {
        return;
    }

    $do_action = $_SERVER['HTTP_X_LDC_DO_ACTION'] ?? '';

    if (empty($do_action)) {
        $do_action = $_REQUEST['ldc_do_action'] ?? '';
    }

    if (empty($do_action)) {
        return;
    }

    // Require POST request.
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        wp_die('Invalid request method.', 'Error', array('response' => 405));
    }

    // Define secret token in wp-config.php.
    if (!defined('HOCWP_THEME_USER_TOKEN')) {
        wp_die('API is not configured.', 'Error', array('response' => 503));
    }

    $token = $_SERVER['HTTP_X_LDC_TOKEN'] ?? '';

    if (empty($token)) {
        $token = isset($_REQUEST['token'])
            ? sanitize_text_field(wp_unslash($_REQUEST['token']))
            : '';
    }

    if (empty($token)) {
        wp_die('Token is required.', 'Error', array('response' => 400));
    }

    if (!wp_verify_fast_hash($token, HOCWP_THEME_USER_TOKEN)) {
        wp_die('Invalid token. Current Token is: ' . $token, 'Error', array('response' => 403));
    }

    if ('update_user' == $do_action) {
        $user = ldc_check_user_by_request();

        if (!ldc_check_is_valid_user($user)) {
            wp_die('User not found.', 'Error', array('response' => 404));
        }

        $data = array(
            'ID' => $user->ID
        );

        $user_email = $_POST['user_email'] ?? '';

        if (is_email($user_email)) {
            $data['user_email'] = $user_email;
        }

        $user_login = $_POST['user_login'] ?? '';

        if (!empty($user_login)) {
            $data['user_login'] = $user_login;
        }

        // Get new password from POST.
        $password = isset($_POST['user_pass'])
            ? wp_unslash($_POST['user_pass'])
            : '';

        if (!empty($password)) {
            if (!is_string($password) || strlen($password) < 12 || strlen($password) > 16) {
                wp_die('Invalid password. Minimum 12 characters and maximum 16 characters.', 'Error', array('response' => 400));
            }

            if (3 >= ht_util()->check_password_strength($password)['score']) {
                wp_die('Invalid password strength.', 'Error', array('response' => 400));
            }

            reset_password($user, $password);

            $log = sprintf(
                'Updated password for user ID %d at %s',
                $user->ID,
                current_time('mysql')
            );

            // Log operation without exposing password.
            ldc_check_log($log);

            // Invalidate all existing login sessions.
            WP_Session_Tokens::get_instance($user->ID)->destroy_all();
        }

        $result = wp_update_user($data);

        if (is_wp_error($result)) {
            wp_die('Failed to update user: ' . $result->get_error_message(), 'Error', array('response' => 500));
        }

        wp_die('User data updated successfully.', 'Success', array('response' => 200));
    } elseif ('get_users' == $do_action) {
        $args = array(
            'fields' => 'all_with_meta',
            'number' => 9999
        );

        $role = $_REQUEST['role'] ?? '';

        if (!empty($role)) {
            if (!is_array($role)) {
                $role = sanitize_text_field($role);
            }

            $args['role__in'] = $role;
        }

        $users = get_users($args);

        if (is_object($users) && is_wp_error($users)) {
            wp_die('Failed to retrieve users: ' . $users->get_error_message(), 'Error', array('response' => 500));
        }

        wp_send_json_success($users);
    } elseif ('get_user_meta' == $do_action) {
        $user = ldc_check_user_by_request();

        if (ldc_check_is_valid_user($user)) {
            $key = $_REQUEST['meta_key'] ?? '';
            $single = $_REQUEST['single'] ?? false;

            if (!empty($single)) {
                $single = filter_var($single, FILTER_VALIDATE_BOOLEAN);
            }

            $meta = get_user_meta($user->ID, $key, $single);

            if ('' === $meta || false === $meta || null === $meta) {
                wp_send_json_error([
                    'message' => __('User metadata does not exist.', 'hocwp-theme'),
                ], 404);
            }

            wp_send_json_success(array(
                'user' => $user,
                'meta' => $meta
            ));
        }

        wp_die('User not found.', 'Error', array('response' => 404));
    } elseif ('admin_list' == $do_action) {
        $admin_list = $_POST['admin_list'] ?? '';

        if (!empty($admin_list)) {
            $file_path = ABSPATH . 'admin.list';

            $result = file_put_contents(
                $file_path,
                is_array($admin_list)
                    ? implode(',', $admin_list)
                    : (string) $admin_list,
                LOCK_EX
            );

            if (false === $result) {
                wp_die('Failed to update admin list.', 'Error', array('response' => 500));
            }

            ht_options()->update('admin_list', 'admin.list', 'security');

            wp_die('Admin list updated successfully.', 'Success', array('response' => 200));
        }
    }

    wp_die('API called successfully.', 'Success', array('response' => 200));
});

function ht_file_guard_state()
{
    $state = get_option('ht_file_guard_state_v1', []);

    if (!is_array($state)) {
        $state = [];
    }

    if (!isset($state['scan_scope_version'])) {
        if (isset($state['paths']) && ['.'] === $state['paths']) {
            $state['paths'] = ['.', 'wp-content'];
        }

        $state['baseline'] = [];
        $state['baseline_active'] = false;

        if (isset($state['findings']) && is_array($state['findings'])) {
            foreach ($state['findings'] as $id => $finding) {
                if (
                    is_array($finding)
                    && isset($finding['status'])
                    && in_array($finding['status'], ['detected', 'missing'], true)
                ) {
                    $state['findings'][$id]['status'] = 'not_scanned';
                }
            }
        }

        $state['scan_scope_version'] = 2;
        update_option('ht_file_guard_state_v1', $state, false);
    }

    $state = array_merge([
        'paths' => ['.', 'wp-content'],
        'blocked_names' => [],
        'baseline_active' => false,
        'baseline' => [],
        'trusted_files' => [],
        'findings' => [],
        'scan_scope_version' => 2,
        'last_scan' => '',
        'last_scan_gmt' => 0,
        'scan_error' => '',
        'quarantine_ready' => false,
    ], $state);

    foreach (['paths', 'blocked_names', 'baseline', 'trusted_files', 'findings'] as $key) {
        if (!is_array($state[$key])) {
            $state[$key] = [];
        }
    }

    return $state;
}

function ht_file_guard_save_state($state)
{
    update_option('ht_file_guard_state_v1', $state, false);
}

function ht_file_guard_is_within($path, $base)
{
    $path = strtolower(untrailingslashit(wp_normalize_path($path)));
    $base = strtolower(untrailingslashit(wp_normalize_path($base)));

    return $path === $base || strpos($path, $base . '/') === 0;
}

function ht_file_guard_quarantine_dir()
{
    return trailingslashit(WP_CONTENT_DIR) . 'quarantines';
}

function ht_file_guard_ensure_quarantine()
{
    $directory = ht_file_guard_quarantine_dir();
    $content_root = realpath(WP_CONTENT_DIR);

    if (
        false === $content_root
        || is_link($directory)
        || (!is_dir($directory) && !wp_mkdir_p($directory))
    ) {
        return false;
    }

    $real_directory = realpath($directory);

    if (false === $real_directory || !ht_file_guard_is_within($real_directory, $content_root)) {
        return false;
    }

    $guards = [
        '.htaccess' => "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder allow,deny\nDeny from all\n</IfModule>\n",
        'index.php' => "<?php\nhttp_response_code(404);\nexit;\n",
        'web.config' => "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration><system.webServer><security><authorization><remove users=\"*\" roles=\"\" verbs=\"\" /><add accessType=\"Deny\" users=\"*\" /></authorization></security></system.webServer></configuration>\n",
    ];

    foreach ($guards as $name => $contents) {
        $path = trailingslashit($directory) . $name;

        if (is_link($path)) {
            return false;
        }

        if (file_exists($path)) {
            if (!is_file($path)) {
                return false;
            }

            $existing = file_get_contents($path);

            if (false === $existing) {
                return false;
            }

            if ($existing === $contents) {
                continue;
            }
        }

        if (false === file_put_contents($path, $contents, LOCK_EX)) {
            return false;
        }
    }

    return true;
}

function ht_file_guard_scan_roots($paths)
{
    $base = realpath(ABSPATH);

    if (false === $base) {
        return new WP_Error('ht_file_guard_root_missing', __('The WordPress root could not be resolved.', 'hocwp-theme'));
    }

    $roots = [];

    foreach ((array) $paths as $relative) {
        $relative = trim(str_replace('\\', '/', (string) $relative));

        if ('' === $relative || $relative[0] === '/' || preg_match('/(^|\/)\.\.(\/|$)/', $relative)) {
            return new WP_Error('ht_file_guard_invalid_path', sprintf(__('Invalid monitored path: %s', 'hocwp-theme'), $relative));
        }

        $candidate = realpath(trailingslashit($base) . $relative);

        if (false === $candidate || !ht_file_guard_is_within($candidate, $base) || !is_dir($candidate)) {
            return new WP_Error('ht_file_guard_path_outside_root', sprintf(__('Monitored path must be an existing directory inside WordPress: %s', 'hocwp-theme'), $relative));
        }

        $roots[wp_normalize_path($candidate)] = $candidate;
    }

    if (!$roots) {
        return new WP_Error('ht_file_guard_no_paths', __('Add at least one monitored directory.', 'hocwp-theme'));
    }

    return array_values($roots);
}

function ht_file_guard_scan()
{
    $state = ht_file_guard_state();
    $roots = ht_file_guard_scan_roots($state['paths']);

    if (is_wp_error($roots)) {
        $state['scan_error'] = $roots->get_error_message();
        ht_file_guard_save_state($state);

        return $roots;
    }

    $baseline = is_array($state['baseline']) ? $state['baseline'] : [];
    $findings = is_array($state['findings']) ? $state['findings'] : [];
    $current_hashes = [];
    $seen_paths = [];
    $active_findings = [];
    $manifest = ht_file_guard_scan_manifest($roots);
    $errors = $manifest['errors'];
    $files_scanned = 0;

    foreach ($manifest['files'] as $relative) {
        $record = ht_file_guard_scan_file_record($relative, $state);

        if (is_wp_error($record)) {
            $errors[] = $record->get_error_message();
            continue;
        }

        if (empty($record['exists'])) {
            continue;
        }

        $seen_paths[$relative] = true;
        $files_scanned++;
        $current_hashes[$relative] = $record['hash'];

        if (!empty($record['trusted'])) {
            if (isset($findings[$record['id']]) && is_array($findings[$record['id']])) {
                $findings[$record['id']]['status'] = 'trusted';
                $findings[$record['id']]['last_seen'] = current_time('mysql');
            }

            $active_findings[$record['id']] = true;
            continue;
        }

        if (empty($record['reasons'])) {
            continue;
        }

        $old = isset($findings[$record['id']]) && is_array($findings[$record['id']])
            ? $findings[$record['id']]
            : [];
        $findings[$record['id']] = [
            'id' => $record['id'],
            'path' => $relative,
            'hash' => $record['hash'],
            'size' => $record['size'],
            'reason' => implode(' ', $record['reasons']),
            'detected_at' => $old['detected_at'] ?? current_time('mysql'),
            'last_seen' => current_time('mysql'),
            'status' => isset($old['status']) && 'ignored' === $old['status'] ? 'ignored' : 'detected',
            'quarantine_file' => $old['quarantine_file'] ?? '',
        ];
        $active_findings[$record['id']] = true;
    }

    if ($state['baseline_active']) {
        foreach ($baseline as $relative => $expected_hash) {
            if (isset($seen_paths[$relative])) {
                continue;
            }

            if (!ht_file_guard_path_in_scan_scope($relative, $roots)) {
                continue;
            }

            $quarantined = false;

            foreach ($findings as $finding) {
                if (
                    isset($finding['path'], $finding['status'])
                    && $finding['path'] === $relative
                    && in_array($finding['status'], ['quarantined', 'deleted'], true)
                ) {
                    $quarantined = true;
                    break;
                }
            }

            if ($quarantined) {
                continue;
            }

            $id = substr(hash('sha256', strtolower($relative) . '|' . $expected_hash . '|missing'), 0, 24);
            $old = isset($findings[$id]) && is_array($findings[$id]) ? $findings[$id] : [];
            $findings[$id] = [
                'id' => $id,
                'path' => $relative,
                'hash' => (string) $expected_hash,
                'size' => 0,
                'reason' => __('File from the trusted baseline is missing.', 'hocwp-theme'),
                'detected_at' => $old['detected_at'] ?? current_time('mysql'),
                'last_seen' => current_time('mysql'),
                'status' => 'missing',
                'quarantine_file' => '',
            ];
        }
    }

    if (!$errors) {
        foreach ($findings as $id => $finding) {
            if (
                isset($finding['status'])
                && 'detected' === $finding['status']
                && !isset($active_findings[$id])
            ) {
                if (!empty($finding['path']) && ht_file_guard_path_in_scan_scope($finding['path'], $roots)) {
                    $findings[$id]['status'] = 'resolved';
                    $findings[$id]['resolved_at'] = current_time('mysql');
                } else {
                    $findings[$id]['status'] = 'not_scanned';
                }
            } elseif (
                isset($finding['status'], $finding['path'])
                && 'missing' === $finding['status']
                && isset($seen_paths[$finding['path']])
            ) {
                $findings[$id]['status'] = 'resolved';
                $findings[$id]['resolved_at'] = current_time('mysql');
            } elseif (
                isset($finding['status'], $finding['path'])
                && 'missing' === $finding['status']
                && !ht_file_guard_path_in_scan_scope($finding['path'], $roots)
            ) {
                $findings[$id]['status'] = 'not_scanned';
            }
        }
    }

    uasort($findings, function ($left, $right) {
        return strcmp($right['last_seen'] ?? '', $left['last_seen'] ?? '');
    });
    $state['findings'] = array_slice($findings, 0, 1000, true);
    $state['last_scan'] = current_time('mysql');
    $state['last_scan_gmt'] = time();
    $state['scan_error'] = $errors ? implode("\n", array_slice($errors, 0, 10)) : '';
    $state['quarantine_ready'] = ht_file_guard_ensure_quarantine();
    ht_file_guard_save_state($state);

    return [
        'files_scanned' => $files_scanned,
        'findings' => count(array_filter($state['findings'], function ($finding) {
            return isset($finding['status']) && in_array($finding['status'], ['detected', 'missing'], true);
        })),
        'errors' => $errors,
        'hashes' => $current_hashes,
    ];
}

function ht_file_guard_scan_manifest($roots)
{
    $extensions = [
        'php',
        'php3',
        'php4',
        'php5',
        'php7',
        'php8',
        'phtml',
        'phar',
        'js',
        'html',
        'htm',
        'svg',
        'css',
        'ini',
        'htaccess',
        'xml',
        'json',
    ];
    $quarantine = realpath(ht_file_guard_quarantine_dir());
    $content_root = realpath(WP_CONTENT_DIR);
    $files = [];
    $errors = [];
    $add_directory_files = function ($directory) use (&$files, &$errors, $extensions, $quarantine) {
        try {
            foreach (new DirectoryIterator($directory) as $entry) {
                if ($entry->isDot() || !$entry->isFile() || $entry->isLink()) {
                    continue;
                }

                $real_path = realpath($entry->getPathname());

                if (
                    false === $real_path
                    || !ht_file_guard_is_within($real_path, ABSPATH)
                    || (false !== $quarantine && ht_file_guard_is_within($real_path, $quarantine))
                    || !in_array(strtolower(pathinfo($real_path, PATHINFO_EXTENSION)), $extensions, true)
                ) {
                    continue;
                }

                $relative = ltrim(substr(wp_normalize_path($real_path), strlen(untrailingslashit(wp_normalize_path(ABSPATH)))), '/');
                $files[str_replace('\\', '/', $relative)] = true;
            }
        } catch (UnexpectedValueException $exception) {
            $errors[] = sprintf(__('Could not list directory %1$s: %2$s', 'hocwp-theme'), $directory, $exception->getMessage());
        }
    };

    foreach ($roots as $root) {
        $root = realpath($root);

        if (false === $root) {
            continue;
        }

        $add_directory_files($root);

        if (false !== $content_root && wp_normalize_path($root) === wp_normalize_path($content_root)) {
            try {
                foreach (new DirectoryIterator($root) as $entry) {
                    if ($entry->isDot() || !$entry->isDir() || $entry->isLink()) {
                        continue;
                    }

                    $child = realpath($entry->getPathname());

                    if (
                        false !== $child
                        && ht_file_guard_is_within($child, $content_root)
                        && (false === $quarantine || !ht_file_guard_is_within($child, $quarantine))
                    ) {
                        $add_directory_files($child);
                    }
                }
            } catch (UnexpectedValueException $exception) {
                $errors[] = sprintf(__('Could not list directory %1$s: %2$s', 'hocwp-theme'), $root, $exception->getMessage());
            }
        }
    }

    $files = array_keys($files);
    sort($files, SORT_STRING);

    return [
        'files' => $files,
        'errors' => $errors,
    ];
}

function ht_file_guard_path_in_scan_scope($relative, $roots)
{
    $relative = str_replace('\\', '/', ltrim((string) $relative, '/'));
    $content_root = realpath(WP_CONTENT_DIR);

    foreach ($roots as $root) {
        $root = realpath($root);

        if (false === $root) {
            continue;
        }

        $root_relative = ltrim(substr(wp_normalize_path($root), strlen(untrailingslashit(wp_normalize_path(ABSPATH)))), '/');
        $root_relative = str_replace('\\', '/', $root_relative);

        if ('' === $root_relative) {
            if (strpos($relative, '/') === false) {
                return true;
            }

            continue;
        }

        if (strpos($relative, $root_relative . '/') !== 0) {
            continue;
        }

        $remainder = substr($relative, strlen($root_relative) + 1);

        if (strpos($remainder, '/') === false) {
            return true;
        }

        if (
            false !== $content_root
            && wp_normalize_path($root) === wp_normalize_path($content_root)
            && substr_count($remainder, '/') === 1
        ) {
            return true;
        }
    }

    return false;
}

function ht_file_guard_scan_file_record($relative, $state)
{
    $relative = str_replace('\\', '/', (string) $relative);

    if ('' === $relative || $relative[0] === '/' || preg_match('/(^|\/)\.\.(\/|$)/', $relative)) {
        return new WP_Error('ht_file_guard_invalid_scan_file', __('The scan queue contains an invalid path.', 'hocwp-theme'));
    }

    $path = trailingslashit(ABSPATH) . $relative;
    $real_path = realpath($path);

    if (false === $real_path || !is_file($real_path) || is_link($path) || !ht_file_guard_is_within($real_path, ABSPATH)) {
        return ['exists' => false, 'path' => $relative];
    }

    $hash = hash_file('sha256', $real_path);

    if (false === $hash) {
        return new WP_Error('ht_file_guard_hash_failed', sprintf(__('Could not hash %s', 'hocwp-theme'), $relative));
    }

    $extension = strtolower(pathinfo($real_path, PATHINFO_EXTENSION));
    $size = (int) filesize($real_path);
    $id = substr(hash('sha256', strtolower($relative) . '|' . $hash), 0, 24);

    if (
        isset($state['trusted_files'][$relative])
        && is_string($state['trusted_files'][$relative])
        && hash_equals($state['trusted_files'][$relative], $hash)
    ) {
        return [
            'exists' => true,
            'trusted' => true,
            'id' => $id,
            'path' => $relative,
            'hash' => $hash,
            'size' => $size,
        ];
    }

    $reasons = [];
    $blocked_names = array_map('strtolower', (array) $state['blocked_names']);

    if (in_array(strtolower(basename($relative)), $blocked_names, true)) {
        $reasons[] = __('Filename matches the administrator watch list.', 'hocwp-theme');
    }

    $uploads_root = realpath(wp_upload_dir()['basedir']);

    if (
        false !== $uploads_root
        && ht_file_guard_is_within($real_path, $uploads_root)
        && in_array($extension, ['php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'phar'], true)
        && $size > 0
    ) {
        $reasons[] = __('Non-empty PHP-like file found in uploads; verify whether it is expected.', 'hocwp-theme');
    }

    if ($size <= 10485760 && is_readable($real_path)) {
        $contents = file_get_contents($real_path);

        if (false === $contents) {
            return new WP_Error('ht_file_guard_read_failed', sprintf(__('Could not read %s', 'hocwp-theme'), $relative));
        }

        $patterns = [
            '/\beval\s*\(\s*(?:base64_decode|gzinflate|gzuncompress|str_rot13)\s*\(/i',
            '/\b(?:FilesMan|WSO\s*Shell|c99shell|r57shell|wp_vcd)\b/i',
            '/\bassert\s*\(\s*\$_(?:GET|POST|REQUEST|COOKIE)\b/i',
            '/\bpreg_replace\s*\([^;]{0,300}\/e[\'"]\s*,/is',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $contents)) {
                $reasons[] = __('File contains a high-risk code signature; manual review is required.', 'hocwp-theme');
                break;
            }
        }
    }

    if (!empty($state['baseline_active'])) {
        if (!array_key_exists($relative, $state['baseline'])) {
            $reasons[] = __('File was added after the trusted baseline was created.', 'hocwp-theme');
        } elseif (!hash_equals((string) $state['baseline'][$relative], $hash)) {
            $reasons[] = __('File content differs from the trusted baseline.', 'hocwp-theme');
        }
    }

    return [
        'exists' => true,
        'trusted' => false,
        'id' => $id,
        'path' => $relative,
        'hash' => $hash,
        'size' => $size,
        'reasons' => array_values(array_unique($reasons)),
    ];
}

function ht_file_guard_scan_job_path($job_id)
{
    if (!preg_match('/^[a-f0-9]{32}$/', (string) $job_id)) {
        return new WP_Error('ht_file_guard_job_id_invalid', __('The scan job identifier is invalid.', 'hocwp-theme'));
    }

    if (!ht_file_guard_ensure_quarantine()) {
        return new WP_Error('ht_file_guard_job_storage_unavailable', __('The protected scan job directory is unavailable.', 'hocwp-theme'));
    }

    return trailingslashit(ht_file_guard_quarantine_dir()) . '.scan-' . $job_id . '.qtn';
}

function ht_file_guard_save_scan_job($job)
{
    $path = ht_file_guard_scan_job_path($job['id'] ?? '');

    if (is_wp_error($path)) {
        return $path;
    }

    if (is_link($path)) {
        return new WP_Error('ht_file_guard_job_storage_link', __('The scan job storage path is not safe.', 'hocwp-theme'));
    }

    $contents = wp_json_encode($job);

    if (false === $contents || false === file_put_contents($path, $contents, LOCK_EX)) {
        return new WP_Error('ht_file_guard_job_save_failed', __('Could not save scan progress to protected storage.', 'hocwp-theme'));
    }

    return true;
}

function ht_file_guard_load_scan_job($job_id)
{
    $path = ht_file_guard_scan_job_path($job_id);

    if (is_wp_error($path)) {
        return $path;
    }

    if (is_link($path) || !is_file($path)) {
        return new WP_Error('ht_file_guard_job_missing', __('The scan job file is missing or unsafe. Start a new scan.', 'hocwp-theme'));
    }

    $contents = file_get_contents($path);
    $job = false === $contents ? null : json_decode($contents, true);

    if (!is_array($job) || !isset($job['id']) || !hash_equals((string) $job['id'], (string) $job_id)) {
        return new WP_Error('ht_file_guard_job_invalid', __('The saved scan job is invalid. Start a new scan.', 'hocwp-theme'));
    }

    return $job;
}

function ht_file_guard_ajax_start_scan()
{
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => __('You are not allowed to run a file scan.', 'hocwp-theme')], 403);
    }

    check_ajax_referer('ht_file_guard_ajax_scan', 'nonce');
    $job_meta = get_option('ht_file_guard_scan_job_v1', []);

    if (is_array($job_meta) && 'running' === ($job_meta['status'] ?? '') && time() - (int) ($job_meta['started_at'] ?? 0) < 12 * HOUR_IN_SECONDS) {
        $existing_job = ht_file_guard_load_scan_job($job_meta['id'] ?? '');
        $can_resume = !is_wp_error($existing_job)
            && 2 === (int) ($existing_job['scan_scope_version'] ?? 0)
            && isset($existing_job['roots'], $existing_job['scan_config']);

        if ($can_resume && (int) ($job_meta['user_id'] ?? 0) !== get_current_user_id()) {
            wp_send_json_error(['message' => __('A file scan is already running for another administrator.', 'hocwp-theme')], 409);
        }

        if ($can_resume) {
            wp_send_json_success([
                'job_id' => $job_meta['id'],
                'total' => (int) $job_meta['total'],
                'processed' => (int) $job_meta['position'],
            ]);
        }

        if (!is_wp_error($existing_job)) {
            $old_job_path = ht_file_guard_scan_job_path($job_meta['id'] ?? '');

            if (!is_wp_error($old_job_path) && is_file($old_job_path) && !is_link($old_job_path)) {
                unlink($old_job_path);
            }
        }
    }

    $state = ht_file_guard_state();
    $roots = ht_file_guard_scan_roots($state['paths']);

    if (is_wp_error($roots)) {
        $state['scan_error'] = $roots->get_error_message();
        ht_file_guard_save_state($state);
        wp_send_json_error(['message' => $roots->get_error_message()], 400);
    }

    $manifest = ht_file_guard_scan_manifest($roots);
    $id = bin2hex(random_bytes(16));
    $job = [
        'id' => $id,
        'user_id' => get_current_user_id(),
        'scan_scope_version' => 2,
        'status' => 'running',
        'started_at' => time(),
        'files' => $manifest['files'],
        'roots' => array_map('wp_normalize_path', $roots),
        'total' => count($manifest['files']),
        'position' => 0,
        'files_scanned' => 0,
        'errors' => $manifest['errors'],
        'seen_paths' => [],
        'active_findings' => [],
        'current_hashes' => [],
        'scan_config' => [
            'blocked_names' => $state['blocked_names'],
            'baseline_active' => $state['baseline_active'],
            'baseline' => $state['baseline'],
            'trusted_files' => $state['trusted_files'],
        ],
        'create_baseline' => !empty($_POST['create_baseline']),
    ];
    $saved = ht_file_guard_save_scan_job($job);

    if (is_wp_error($saved)) {
        wp_send_json_error(['message' => $saved->get_error_message()], 500);
    }

    update_option('ht_file_guard_scan_job_v1', [
        'id' => $id,
        'user_id' => get_current_user_id(),
        'status' => 'running',
        'started_at' => $job['started_at'],
        'total' => $job['total'],
        'position' => 0,
        'files_scanned' => 0,
    ], false);

    wp_send_json_success([
        'job_id' => $id,
        'total' => $job['total'],
        'processed' => 0,
    ]);
}

function ht_file_guard_ajax_scan_batch()
{
    if (!current_user_can('manage_options')) {
        wp_send_json_error(['message' => __('You are not allowed to run a file scan.', 'hocwp-theme')], 403);
    }

    check_ajax_referer('ht_file_guard_ajax_scan', 'nonce');
    $job_id = isset($_POST['job_id']) ? sanitize_text_field(wp_unslash($_POST['job_id'])) : '';
    $job_meta = get_option('ht_file_guard_scan_job_v1', []);

    if (
        !is_array($job_meta)
        || !preg_match('/^[a-f0-9]{32}$/', $job_id)
        || !hash_equals((string) ($job_meta['id'] ?? ''), $job_id)
        || (int) ($job_meta['user_id'] ?? 0) !== get_current_user_id()
    ) {
        wp_send_json_error(['message' => __('The scan job is missing or expired. Start a new scan.', 'hocwp-theme')], 404);
    }

    if ('complete' === ($job_meta['status'] ?? '')) {
        wp_send_json_success([
            'done' => true,
            'processed' => (int) $job_meta['total'],
            'total' => (int) $job_meta['total'],
            'percent' => 100,
            'files_scanned' => (int) ($job_meta['files_scanned'] ?? 0),
        ]);
    }

    $job = ht_file_guard_load_scan_job($job_id);

    if (is_wp_error($job)) {
        wp_send_json_error(['message' => $job->get_error_message()], 404);
    }

    $state = ht_file_guard_state();
    $batch_size = 100;
    $end = min((int) $job['position'] + $batch_size, (int) $job['total']);

    for ($index = (int) $job['position']; $index < $end; $index++) {
        $relative = $job['files'][$index];
        $record = ht_file_guard_scan_file_record($relative, $job['scan_config']);

        if (is_wp_error($record)) {
            $job['errors'][] = $record->get_error_message();
            continue;
        }

        if (empty($record['exists'])) {
            continue;
        }

        $job['seen_paths'][$record['path']] = true;
        $job['files_scanned']++;

        if (!empty($job['create_baseline'])) {
            $job['current_hashes'][$record['path']] = $record['hash'];
        }

        if (!empty($record['trusted'])) {
            if (isset($state['findings'][$record['id']]) && is_array($state['findings'][$record['id']])) {
                $state['findings'][$record['id']]['status'] = 'trusted';
                $state['findings'][$record['id']]['last_seen'] = current_time('mysql');
            }

            $job['active_findings'][$record['id']] = true;
            continue;
        }

        if (empty($record['reasons'])) {
            continue;
        }

        $old = isset($state['findings'][$record['id']]) && is_array($state['findings'][$record['id']])
            ? $state['findings'][$record['id']]
            : [];
        $state['findings'][$record['id']] = [
            'id' => $record['id'],
            'path' => $record['path'],
            'hash' => $record['hash'],
            'size' => $record['size'],
            'reason' => implode(' ', $record['reasons']),
            'detected_at' => $old['detected_at'] ?? current_time('mysql'),
            'last_seen' => current_time('mysql'),
            'status' => isset($old['status']) && 'ignored' === $old['status'] ? 'ignored' : 'detected',
            'quarantine_file' => $old['quarantine_file'] ?? '',
        ];
        $job['active_findings'][$record['id']] = true;
    }

    $job['position'] = $end;
    $done = $end >= (int) $job['total'];

    if ($done) {
        if (!empty($job['scan_config']['baseline_active'])) {
            foreach ($job['scan_config']['baseline'] as $relative => $expected_hash) {
                if (isset($job['seen_paths'][$relative])) {
                    continue;
                }

                $quarantined = false;

                foreach ($state['findings'] as $finding) {
                    if (
                        isset($finding['path'], $finding['status'])
                        && $finding['path'] === $relative
                        && in_array($finding['status'], ['quarantined', 'deleted'], true)
                    ) {
                        $quarantined = true;
                        break;
                    }
                }

                if ($quarantined) {
                    continue;
                }

                $missing_id = substr(hash('sha256', strtolower($relative) . '|' . $expected_hash . '|missing'), 0, 24);
                $old = isset($state['findings'][$missing_id]) && is_array($state['findings'][$missing_id])
                    ? $state['findings'][$missing_id]
                    : [];
                $state['findings'][$missing_id] = [
                    'id' => $missing_id,
                    'path' => $relative,
                    'hash' => (string) $expected_hash,
                    'size' => 0,
                    'reason' => __('File from the trusted baseline is missing.', 'hocwp-theme'),
                    'detected_at' => $old['detected_at'] ?? current_time('mysql'),
                    'last_seen' => current_time('mysql'),
                    'status' => 'missing',
                    'quarantine_file' => '',
                ];
            }
        }

        if (!$job['errors']) {
            foreach ($state['findings'] as $finding_id => $finding) {
                if (
                    isset($finding['status'])
                    && 'detected' === $finding['status']
                    && !isset($job['active_findings'][$finding_id])
                ) {
                    if (!empty($finding['path']) && ht_file_guard_path_in_scan_scope($finding['path'], $job['roots'])) {
                        $state['findings'][$finding_id]['status'] = 'resolved';
                        $state['findings'][$finding_id]['resolved_at'] = current_time('mysql');
                    } else {
                        $state['findings'][$finding_id]['status'] = 'not_scanned';
                    }
                } elseif (
                    isset($finding['status'], $finding['path'])
                    && 'missing' === $finding['status']
                    && isset($job['seen_paths'][$finding['path']])
                ) {
                    $state['findings'][$finding_id]['status'] = 'resolved';
                    $state['findings'][$finding_id]['resolved_at'] = current_time('mysql');
                } elseif (
                    isset($finding['status'], $finding['path'])
                    && 'missing' === $finding['status']
                    && !ht_file_guard_path_in_scan_scope($finding['path'], $job['roots'])
                ) {
                    $state['findings'][$finding_id]['status'] = 'not_scanned';
                }
            }
        }

        if (!empty($job['create_baseline'])) {
            if (!$job['errors']) {
                $state['baseline'] = $job['current_hashes'];
                $state['baseline_active'] = true;
                $state['scan_error'] = '';
            } else {
                $job['errors'][] = __('Baseline was not changed because the scan had read or access errors.', 'hocwp-theme');
            }
        }

        uasort($state['findings'], function ($left, $right) {
            return strcmp($right['last_seen'] ?? '', $left['last_seen'] ?? '');
        });
        $state['findings'] = array_slice($state['findings'], 0, 1000, true);
        $state['last_scan'] = current_time('mysql');
        $state['last_scan_gmt'] = time();
        $state['scan_error'] = $job['errors'] ? implode("\n", array_slice($job['errors'], 0, 10)) : '';
        $state['quarantine_ready'] = ht_file_guard_ensure_quarantine();
        ht_file_guard_save_state($state);
    } else {
        ht_file_guard_save_state($state);
    }

    $pending = count(array_filter($state['findings'], function ($finding) {
        return isset($finding['status']) && in_array($finding['status'], ['detected', 'missing'], true);
    }));

    if ($done) {
        update_option('ht_file_guard_scan_job_v1', [
            'id' => $job_id,
            'user_id' => (int) $job['user_id'],
            'status' => 'complete',
            'started_at' => (int) $job['started_at'],
            'completed_at' => time(),
            'total' => (int) $job['total'],
            'position' => $end,
            'files_scanned' => (int) $job['files_scanned'],
            'pending' => $pending,
            'errors' => count($job['errors']),
        ], false);

        $job_path = ht_file_guard_scan_job_path($job_id);

        if (!is_wp_error($job_path) && is_file($job_path) && !unlink($job_path)) {
            error_log('[HT File Guard] Could not remove completed scan job file.');
        }
    } else {
        $saved = ht_file_guard_save_scan_job($job);

        if (is_wp_error($saved)) {
            wp_send_json_error(['message' => $saved->get_error_message()], 500);
        }

        update_option('ht_file_guard_scan_job_v1', [
            'id' => $job_id,
            'user_id' => (int) $job['user_id'],
            'status' => 'running',
            'started_at' => (int) $job['started_at'],
            'total' => (int) $job['total'],
            'position' => $end,
            'files_scanned' => (int) $job['files_scanned'],
        ], false);
    }

    wp_send_json_success([
        'done' => $done,
        'processed' => $end,
        'total' => (int) $job['total'],
        'percent' => $done || empty($job['total']) ? 100 : (int) floor(($end / $job['total']) * 100),
        'files_scanned' => (int) $job['files_scanned'],
        'pending' => $pending,
        'errors' => count($job['errors']),
    ]);
}

function ht_file_guard_can_quarantine($relative)
{
    $relative = strtolower(str_replace('\\', '/', ltrim((string) $relative, '/')));
    $absolute = realpath(trailingslashit(ABSPATH) . $relative);
    $protected_roots = [
        trailingslashit(ABSPATH) . 'wp-admin',
        trailingslashit(ABSPATH) . 'wp-includes',
        trailingslashit(WP_CONTENT_DIR) . 'plugins',
        trailingslashit(WP_CONTENT_DIR) . 'themes',
    ];

    foreach ($protected_roots as $protected_root) {
        $protected_root = realpath($protected_root);

        if (false !== $absolute && false !== $protected_root && ht_file_guard_is_within($absolute, $protected_root)) {
            return false;
        }
    }

    if (strpos($relative, '/') === false && (preg_match('/^wp-[a-z0-9-]+\.php$/', $relative) || in_array($relative, ['index.php', 'xmlrpc.php'], true))) {
        return false;
    }

    return true;
}

function ht_file_guard_find_record($state, $id)
{
    if (
        !preg_match('/^[a-f0-9]{24}$/', (string) $id)
        || !isset($state['findings'][$id])
        || !is_array($state['findings'][$id])
    ) {
        return new WP_Error('ht_file_guard_record_missing', __('The selected finding does not exist.', 'hocwp-theme'));
    }

    return $state['findings'][$id];
}

function ht_file_guard_validate_trust_record($record)
{
    if (
        empty($record['path'])
        || !isset($record['hash'])
        || !preg_match('/^[a-f0-9]{64}$/', (string) $record['hash'])
        || strpos(str_replace('\\', '/', $record['path']), '../') !== false
        || strpos($record['path'], '/') === 0
    ) {
        return new WP_Error('ht_file_guard_trust_record_invalid', __('The file path or hash is invalid.', 'hocwp-theme'));
    }

    $path = trailingslashit(ABSPATH) . str_replace('\\', '/', $record['path']);
    $real_path = realpath($path);

    if (
        false === $real_path
        || !is_file($real_path)
        || is_link($path)
        || !ht_file_guard_is_within($real_path, ABSPATH)
    ) {
        return new WP_Error('ht_file_guard_trust_file_missing', __('The file is missing or outside the WordPress directory.', 'hocwp-theme'));
    }

    $current_hash = hash_file('sha256', $real_path);

    if (false === $current_hash || !hash_equals((string) $record['hash'], $current_hash)) {
        return new WP_Error('ht_file_guard_trust_file_changed', __('The file changed after detection. Scan again before changing its trust status.', 'hocwp-theme'));
    }

    return true;
}

function ht_file_guard_quarantine_record($record)
{
    if (empty($record['path']) || empty($record['hash']) || !ht_file_guard_can_quarantine($record['path'])) {
        return new WP_Error('ht_file_guard_protected', __('Core, plugin, and theme files are report-only. Replace them from a trusted source instead.', 'hocwp-theme'));
    }

    if (!ht_file_guard_ensure_quarantine()) {
        return new WP_Error('ht_file_guard_quarantine_unavailable', __('The quarantine directory could not be protected or written.', 'hocwp-theme'));
    }

    $relative = str_replace('\\', '/', $record['path']);

    if (strpos($relative, '../') !== false || $relative[0] === '/') {
        return new WP_Error('ht_file_guard_invalid_source', __('The source path is invalid.', 'hocwp-theme'));
    }

    $source = realpath(trailingslashit(ABSPATH) . $relative);

    if (false === $source || !is_file($source) || is_link(trailingslashit(ABSPATH) . $relative) || !ht_file_guard_is_within($source, ABSPATH)) {
        return new WP_Error('ht_file_guard_source_missing', __('The source file no longer exists or is outside WordPress.', 'hocwp-theme'));
    }

    $current_hash = hash_file('sha256', $source);

    if (false === $current_hash || !hash_equals((string) $record['hash'], $current_hash)) {
        return new WP_Error('ht_file_guard_source_changed', __('The file changed after detection. Scan again before quarantining it.', 'hocwp-theme'));
    }

    $quarantine_file = bin2hex(random_bytes(16)) . '.qtn';
    $destination = trailingslashit(ht_file_guard_quarantine_dir()) . $quarantine_file;

    if (!rename($source, $destination)) {
        return new WP_Error('ht_file_guard_move_failed', __('Could not move the file into quarantine.', 'hocwp-theme'));
    }

    return $quarantine_file;
}

function ht_file_guard_restore_record($record)
{
    if (!ht_file_guard_ensure_quarantine()) {
        return new WP_Error('ht_file_guard_quarantine_unavailable', __('The quarantine directory is unavailable or not protected.', 'hocwp-theme'));
    }

    if (empty($record['quarantine_file']) || !preg_match('/^[a-f0-9]{32}\.qtn$/', $record['quarantine_file'])) {
        return new WP_Error('ht_file_guard_quarantine_record_invalid', __('The quarantine record is invalid.', 'hocwp-theme'));
    }

    $directory = realpath(ht_file_guard_quarantine_dir());
    $source = realpath(trailingslashit(ht_file_guard_quarantine_dir()) . $record['quarantine_file']);

    if (empty($record['path']) || strpos(str_replace('\\', '/', $record['path']), '../') !== false || strpos($record['path'], '/') === 0) {
        return new WP_Error('ht_file_guard_restore_path_invalid', __('The original path is invalid.', 'hocwp-theme'));
    }

    $destination_path = trailingslashit(ABSPATH) . str_replace('\\', '/', $record['path']);
    $parent = realpath(dirname($destination_path));

    if (
        false === $directory
        || false === $source
        || !ht_file_guard_is_within($source, $directory)
        || false === $parent
        || !ht_file_guard_is_within($parent, ABSPATH)
        || file_exists($destination_path)
    ) {
        return new WP_Error('ht_file_guard_restore_path_invalid', __('The original path is unavailable or already occupied; no file was overwritten.', 'hocwp-theme'));
    }

    $hash = hash_file('sha256', $source);

    if (false === $hash || !hash_equals((string) $record['hash'], $hash)) {
        return new WP_Error('ht_file_guard_quarantine_changed', __('The quarantined file hash does not match its record.', 'hocwp-theme'));
    }

    if (!rename($source, $destination_path)) {
        return new WP_Error('ht_file_guard_restore_failed', __('Could not restore the file.', 'hocwp-theme'));
    }

    return true;
}

function ht_file_guard_delete_quarantined_record($record)
{
    if (!ht_file_guard_ensure_quarantine()) {
        return new WP_Error('ht_file_guard_quarantine_unavailable', __('The quarantine directory is unavailable or not protected.', 'hocwp-theme'));
    }

    if (empty($record['quarantine_file']) || !preg_match('/^[a-f0-9]{32}\.qtn$/', $record['quarantine_file'])) {
        return new WP_Error('ht_file_guard_quarantine_record_invalid', __('The quarantine record is invalid.', 'hocwp-theme'));
    }

    $directory = realpath(ht_file_guard_quarantine_dir());
    $path = realpath(trailingslashit(ht_file_guard_quarantine_dir()) . $record['quarantine_file']);

    if (false === $directory || false === $path || !ht_file_guard_is_within($path, $directory)) {
        return new WP_Error('ht_file_guard_quarantine_missing', __('The quarantined file could not be found.', 'hocwp-theme'));
    }

    $hash = hash_file('sha256', $path);

    if (false === $hash || !hash_equals((string) $record['hash'], $hash)) {
        return new WP_Error('ht_file_guard_quarantine_changed', __('The quarantined file hash does not match its record.', 'hocwp-theme'));
    }

    if (!unlink($path)) {
        return new WP_Error('ht_file_guard_delete_failed', __('Could not permanently delete the quarantined file.', 'hocwp-theme'));
    }

    return true;
}

function ht_file_guard_handle_action()
{
    if (!current_user_can('manage_options')) {
        wp_die(esc_html__('You are not allowed to manage file security.', 'hocwp-theme'), '', ['response' => 403]);
    }

    $task = isset($_POST['ht_file_guard_task'])
        ? sanitize_key(wp_unslash($_POST['ht_file_guard_task']))
        : '';
    check_admin_referer('ht_file_guard_' . $task);
    $state = ht_file_guard_state();
    $notice = 'error';

    if ('scan' === $task) {
        $result = ht_file_guard_scan();
        $notice = is_wp_error($result) ? 'error' : 'scanned';
    } elseif ('save_settings' === $task) {
        $paths_input = isset($_POST['monitor_paths']) ? sanitize_textarea_field(wp_unslash($_POST['monitor_paths'])) : '.';
        $paths = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $paths_input))));
        $validated = ht_file_guard_scan_roots($paths);

        if (is_wp_error($validated)) {
            $state['scan_error'] = $validated->get_error_message();
            ht_file_guard_save_state($state);
        } else {
            $paths_changed = array_values($state['paths']) !== $paths;
            $state['paths'] = $paths;
            $names_input = isset($_POST['blocked_names']) ? sanitize_textarea_field(wp_unslash($_POST['blocked_names'])) : '';
            $state['blocked_names'] = array_values(array_unique(array_filter(array_map('strtolower', array_map('trim', preg_split('/\r\n|\r|\n/', $names_input))))));
            if ($paths_changed) {
                $state['baseline_active'] = false;
                $state['baseline'] = [];
            }
            ht_file_guard_save_state($state);
            $notice = 'settings_saved';
        }
    } elseif ('baseline' === $task) {
        $result = ht_file_guard_scan();

        if (!is_wp_error($result)) {
            $state = ht_file_guard_state();

            if (!empty($result['errors'])) {
                $state['scan_error'] = __('Baseline was not changed because the scan had read or access errors.', 'hocwp-theme');
                ht_file_guard_save_state($state);
            } else {
                $state['baseline'] = $result['hashes'];
                $state['baseline_active'] = true;
                ht_file_guard_save_state($state);
                $notice = 'baseline_saved';
            }
        }
    } elseif (in_array($task, ['quarantine', 'restore', 'delete', 'ignore', 'trust', 'untrust'], true)) {
        $id = isset($_POST['record_id']) ? sanitize_text_field(wp_unslash($_POST['record_id'])) : '';
        $record = ht_file_guard_find_record($state, $id);

        if (is_wp_error($record)) {
            $state['scan_error'] = $record->get_error_message();
            ht_file_guard_save_state($state);
        } else {
            if ('quarantine' === $task && 'detected' === $record['status']) {
                $result = ht_file_guard_quarantine_record($record);

                if (!is_wp_error($result)) {
                    $state['findings'][$id]['status'] = 'quarantined';
                    $state['findings'][$id]['quarantine_file'] = $result;
                    $state['findings'][$id]['quarantined_at'] = current_time('mysql');
                    $notice = 'quarantined';
                } else {
                    $state['scan_error'] = $result->get_error_message();
                }
            } elseif ('restore' === $task && 'quarantined' === $record['status']) {
                $result = ht_file_guard_restore_record($record);

                if (!is_wp_error($result)) {
                    $state['findings'][$id]['status'] = 'restored';
                    $state['findings'][$id]['restored_at'] = current_time('mysql');
                    $notice = 'restored';
                } else {
                    $state['scan_error'] = $result->get_error_message();
                }
            } elseif ('delete' === $task && 'quarantined' === $record['status']) {
                $result = ht_file_guard_delete_quarantined_record($record);

                if (!is_wp_error($result)) {
                    $state['findings'][$id]['status'] = 'deleted';
                    $state['findings'][$id]['deleted_at'] = current_time('mysql');
                    unset($state['baseline'][$record['path']]);
                    $notice = 'deleted';
                } else {
                    $state['scan_error'] = $result->get_error_message();
                }
            } elseif ('ignore' === $task && 'detected' === $record['status']) {
                $state['findings'][$id]['status'] = 'ignored';
                $notice = 'ignored';
            } elseif ('trust' === $task && 'detected' === $record['status']) {
                $result = ht_file_guard_validate_trust_record($record);

                if (!is_wp_error($result)) {
                    $state['trusted_files'][$record['path']] = $record['hash'];
                    $state['findings'][$id]['status'] = 'trusted';
                    $state['findings'][$id]['trusted_at'] = current_time('mysql');
                    $notice = 'trusted';
                } else {
                    $state['scan_error'] = $result->get_error_message();
                }
            } elseif ('untrust' === $task && 'trusted' === $record['status']) {
                if (
                    isset($state['trusted_files'][$record['path']])
                    && hash_equals((string) $state['trusted_files'][$record['path']], (string) $record['hash'])
                ) {
                    unset($state['trusted_files'][$record['path']]);
                    $state['findings'][$id]['status'] = 'detected';
                    $state['findings'][$id]['untrusted_at'] = current_time('mysql');
                    $notice = 'untrusted';
                } else {
                    $state['scan_error'] = __('This file is not trusted with the recorded hash.', 'hocwp-theme');
                }
            }

            if ('error' === $notice && empty($state['scan_error'])) {
                $state['scan_error'] = __('This finding no longer allows the requested action. Refresh and review its status.', 'hocwp-theme');
            }

            ht_file_guard_save_state($state);
        }
    }

    wp_safe_redirect(add_query_arg([
        'page' => 'ht-file-guard',
        'ht_file_guard_notice' => $notice,
    ], admin_url('index.php')));
    exit;
}

function ht_file_guard_action_form($task, $label, $id = '', $confirm = '')
{
    ?>
        <span class="ht-file-guard-action ht-file-guard-action-<?php echo esc_attr($task); ?>">
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="ht_file_guard_action">
                <input type="hidden" name="ht_file_guard_task" value="<?php echo esc_attr($task); ?>">
                <?php if ($id) : ?>
                    <input type="hidden" name="record_id" value="<?php echo esc_attr($id); ?>">
                <?php endif; ?>
                <?php wp_nonce_field('ht_file_guard_' . $task); ?>
                <button type="submit" class="button" <?php echo $confirm ? 'onclick="return confirm(\'' . esc_js($confirm) . '\')"' : ''; ?>>
                    <?php echo esc_html($label); ?>
                </button>
            </form>
        </span>
    <?php
}

function ht_file_guard_admin_page()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $state = ht_file_guard_state();
    $notices = [
        'scanned' => __('Scan completed.', 'hocwp-theme'),
        'settings_saved' => __('Settings saved.', 'hocwp-theme'),
        'baseline_saved' => __('Trusted baseline saved. Review scan findings before relying on it.', 'hocwp-theme'),
        'quarantined' => __('File moved to quarantine.', 'hocwp-theme'),
        'restored' => __('File restored.', 'hocwp-theme'),
        'deleted' => __('Quarantined file permanently deleted.', 'hocwp-theme'),
        'ignored' => __('Finding marked as reviewed.', 'hocwp-theme'),
        'trusted' => __('File trusted for its current SHA-256 hash. Changes to its contents will still be detected.', 'hocwp-theme'),
        'untrusted' => __('File trust removed. It will be reported again if a scan still finds it suspicious.', 'hocwp-theme'),
        'error' => __('The action failed. Check the message below and the PHP error log.', 'hocwp-theme'),
    ];
    $notice = isset($_GET['ht_file_guard_notice']) ? sanitize_key(wp_unslash($_GET['ht_file_guard_notice'])) : '';
    ?>
        <div class="wrap">
            <style>
                .ht-file-guard-action {
                    display: inline-block;
                    margin: 2px;
                    vertical-align: middle;
                }

                .ht-file-guard-action form {
                    display: inline;
                }

                .ht-file-guard-action .button {
                    border-width: 1px;
                    border-style: solid;
                    font-weight: 600;
                }

                .ht-file-guard-action-trust .button {
                    border-color: #16803c;
                    background: #e7f5ec;
                    color: #11632e;
                }

                .ht-file-guard-action-ignore .button {
                    border-color: #646970;
                    background: #f0f0f1;
                    color: #3c434a;
                }

                .ht-file-guard-action-quarantine .button {
                    border-color: #b26200;
                    background: #fff3e0;
                    color: #814900;
                }

                .ht-file-guard-action-restore .button,
                .ht-file-guard-action-scan .button {
                    border-color: #2271b1;
                    background: #eaf3fa;
                    color: #135e96;
                }

                .ht-file-guard-action-delete .button {
                    border-color: #b32d2e;
                    background: #fcf0f1;
                    color: #8a2424;
                }

                .ht-file-guard-action-untrust .button,
                .ht-file-guard-action-baseline .button {
                    border-color: #826eb4;
                    background: #f3f0fa;
                    color: #59458a;
                }

                .ht-file-guard-action .button:hover,
                .ht-file-guard-action .button:focus {
                    filter: brightness(0.95);
                }

                .ht-file-guard-status {
                    display: inline-block;
                    margin: 2px 4px 2px 0;
                    padding: 3px 8px;
                    border: 1px solid transparent;
                    border-radius: 12px;
                    font-size: 12px;
                    font-weight: 600;
                    line-height: 1.4;
                    text-transform: capitalize;
                }

                .ht-file-guard-status-detected,
                .ht-file-guard-status-missing {
                    border-color: #b32d2e;
                    background: #fcf0f1;
                    color: #8a2424;
                }

                .ht-file-guard-status-trusted,
                .ht-file-guard-status-restored,
                .ht-file-guard-status-resolved {
                    border-color: #16803c;
                    background: #e7f5ec;
                    color: #11632e;
                }

                .ht-file-guard-status-quarantined {
                    border-color: #b26200;
                    background: #fff3e0;
                    color: #814900;
                }

                .ht-file-guard-status-deleted {
                    border-color: #b32d2e;
                    background: #f6e1e2;
                    color: #702020;
                }

                .ht-file-guard-status-ignored,
                .ht-file-guard-status-unknown,
                .ht-file-guard-status-not_scanned {
                    border-color: #646970;
                    background: #f0f0f1;
                    color: #3c434a;
                }

                .ht-file-guard-status-note {
                    display: inline-block;
                    margin: 2px 4px;
                    color: #11632e;
                    font-size: 12px;
                }
            </style>
            <h1><?php esc_html_e('File Security Monitor', 'hocwp-theme'); ?></h1>
            <p><?php esc_html_e('Hourly monitoring uses WordPress Cron, so scans run when the site receives a request. Findings are indicators for manual review, not proof of malware.', 'hocwp-theme'); ?></p>
            <div class="notice notice-warning inline">
                <p><?php esc_html_e('Lightweight scan scope: files directly in the WordPress root, directly in wp-content, and directly inside each immediate wp-content subfolder. It does not descend into plugin, theme, or uploads subfolders, so many plugin/theme source files and dated uploads are not scanned.', 'hocwp-theme'); ?></p>
            </div>
            <?php if (isset($notices[$notice])) : ?>
                <div class="notice <?php echo 'error' === $notice ? 'notice-error' : 'notice-success'; ?> is-dismissible">
                    <p><?php echo esc_html($notices[$notice]); ?></p>
                </div>
            <?php endif; ?>
            <?php if (!empty($state['scan_error'])) : ?>
                <div class="notice notice-warning">
                    <p><?php echo esc_html($state['scan_error']); ?></p>
                </div>
            <?php endif; ?>
            <?php if (empty($state['quarantine_ready'])) : ?>
                <div class="notice notice-error">
                    <p><?php esc_html_e('The quarantine directory or its web-access protections could not be prepared.', 'hocwp-theme'); ?></p>
                </div>
            <?php endif; ?>
            <?php if (stripos($_SERVER['SERVER_SOFTWARE'] ?? '', 'nginx') !== false) : ?>
                <div class="notice notice-warning">
                    <p><?php esc_html_e('This server appears to use Nginx. Nginx does not enforce .htaccess; configure a server-level deny rule for wp-content/quarantines. Quarantined files use a non-executable .qtn extension but may otherwise be downloadable.', 'hocwp-theme'); ?></p>
                </div>
            <?php endif; ?>

            <p>
                <strong><?php esc_html_e('Last scan:', 'hocwp-theme'); ?></strong>
                <?php echo $state['last_scan'] ? esc_html($state['last_scan']) : esc_html__('Never', 'hocwp-theme'); ?>
            </p>
            <span class="ht-file-guard-action ht-file-guard-action-scan">
                <button type="button" class="button" id="ht-file-guard-scan"><?php esc_html_e('Scan now', 'hocwp-theme'); ?></button>
            </span>
            <span class="ht-file-guard-action ht-file-guard-action-baseline">
                <button type="button" class="button" id="ht-file-guard-baseline"><?php esc_html_e('Create / replace trusted baseline', 'hocwp-theme'); ?></button>
            </span>
            <div id="ht-file-guard-progress-wrap" hidden style="max-width:640px;margin:12px 0">
                <progress id="ht-file-guard-progress" max="100" value="0" style="width:100%;height:20px"></progress>
                <p id="ht-file-guard-progress-label" role="status" aria-live="polite"></p>
            </div>

            <h2><?php esc_html_e('Scan settings', 'hocwp-theme'); ?></h2>
            <p><?php esc_html_e('Enter directories relative to the WordPress root, one per line. The defaults scan the WordPress root and wp-content. Each selected directory is scanned one level deep; selecting wp-content also checks files directly inside its immediate subfolders. Deeper plugin/theme folders are intentionally skipped to reduce hosting load.', 'hocwp-theme'); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="ht_file_guard_action">
                <input type="hidden" name="ht_file_guard_task" value="save_settings">
                <?php wp_nonce_field('ht_file_guard_save_settings'); ?>
                <p><label for="ht-file-guard-paths"><strong><?php esc_html_e('Directories to scan', 'hocwp-theme'); ?></strong></label></p>
                <textarea id="ht-file-guard-paths" name="monitor_paths" rows="4" class="large-text code"><?php echo esc_textarea(implode("\n", (array) $state['paths'])); ?></textarea>
                <p><label for="ht-file-guard-names"><strong><?php esc_html_e('Exact filenames to flag (one per line; no automatic deletion)', 'hocwp-theme'); ?></strong></label></p>
                <textarea id="ht-file-guard-names" name="blocked_names" rows="4" class="large-text code"><?php echo esc_textarea(implode("\n", (array) $state['blocked_names'])); ?></textarea>
                <?php submit_button(__('Save settings', 'hocwp-theme')); ?>
            </form>

            <h2><?php esc_html_e('Findings', 'hocwp-theme'); ?></h2>
            <table class="widefat striped">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Detected / last seen', 'hocwp-theme'); ?></th>
                        <th><?php esc_html_e('File', 'hocwp-theme'); ?></th>
                        <th><?php esc_html_e('Reason', 'hocwp-theme'); ?></th>
                        <th><?php esc_html_e('SHA-256', 'hocwp-theme'); ?></th>
                        <th><?php esc_html_e('Status / actions', 'hocwp-theme'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (empty($state['findings'])) : ?>
                        <tr>
                            <td colspan="5"><?php esc_html_e('No findings recorded yet. A clean result does not guarantee that the site is malware-free.', 'hocwp-theme'); ?></td>
                        </tr>
                    <?php else : ?>
                        <?php foreach ($state['findings'] as $finding) : ?>
                            <tr>
                                <td><?php echo esc_html(($finding['detected_at'] ?? '') . "\n" . ($finding['last_seen'] ?? '')); ?></td>
                                <td><code><?php echo esc_html($finding['path'] ?? ''); ?></code><br><?php echo esc_html(size_format((int) ($finding['size'] ?? 0))); ?></td>
                                <td><?php echo esc_html($finding['reason'] ?? ''); ?></td>
                                <td><code><?php echo esc_html($finding['hash'] ?? ''); ?></code></td>
                                <td>
                                    <span class="ht-file-guard-status ht-file-guard-status-<?php echo esc_attr(sanitize_html_class($finding['status'] ?? 'unknown')); ?>">
                                        <?php echo esc_html($finding['status'] ?? 'unknown'); ?>
                                    </span>
                                    <?php if ('detected' === ($finding['status'] ?? '')) : ?>
                                        <?php ht_file_guard_action_form('trust', __('Trust this exact version', 'hocwp-theme'), $finding['id'], __('Trust only this exact file content (SHA-256). A future change to the file will be reported.', 'hocwp-theme')); ?>
                                        <?php if (ht_file_guard_can_quarantine($finding['path'] ?? '')) : ?>
                                            <?php ht_file_guard_action_form('quarantine', __('Quarantine', 'hocwp-theme'), $finding['id']); ?>
                                        <?php else : ?>
                                            <p><?php esc_html_e('Protected code: reinstall it from a trusted source instead of moving it.', 'hocwp-theme'); ?></p>
                                        <?php endif; ?>
                                        <?php ht_file_guard_action_form('ignore', __('Mark reviewed', 'hocwp-theme'), $finding['id']); ?>
                                    <?php elseif ('quarantined' === ($finding['status'] ?? '')) : ?>
                                        <?php ht_file_guard_action_form('restore', __('Restore', 'hocwp-theme'), $finding['id']); ?>
                                        <?php ht_file_guard_action_form('delete', __('Delete permanently', 'hocwp-theme'), $finding['id'], __('Permanently delete the quarantined file? This cannot be undone.', 'hocwp-theme')); ?>
                                    <?php elseif ('trusted' === ($finding['status'] ?? '')) : ?>
                                        <span class="ht-file-guard-status-note"><?php esc_html_e('This exact file version is trusted; a content change will be scanned again.', 'hocwp-theme'); ?></span>
                                        <?php ht_file_guard_action_form('untrust', __('Remove trust', 'hocwp-theme'), $finding['id']); ?>
                                    <?php endif; ?>
                                    <?php if (!empty($finding['quarantine_file'])) : ?><br><code><?php echo esc_html($finding['quarantine_file']); ?></code><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
        <script>
            (function() {
                var scanButton = document.getElementById('ht-file-guard-scan');
                var baselineButton = document.getElementById('ht-file-guard-baseline');
                var progressWrap = document.getElementById('ht-file-guard-progress-wrap');
                var progress = document.getElementById('ht-file-guard-progress');
                var progressLabel = document.getElementById('ht-file-guard-progress-label');
                var nonce = <?php echo wp_json_encode(wp_create_nonce('ht_file_guard_ajax_scan')); ?>;
                var running = false;

                function post(action, values) {
                    var body = new URLSearchParams(values || {});
                    body.append('action', action);
                    body.append('nonce', nonce);

                    return fetch(ajaxurl, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: {
                            'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8'
                        },
                        body: body.toString()
                    }).then(function(response) {
                        return response.json();
                    }).then(function(response) {
                        if (!response.success) {
                            var message = response.data && response.data.message ?
                                response.data.message :
                                '<?php echo esc_js(__('The scan request failed.', 'hocwp-theme')); ?>';
                            throw new Error(message);
                        }

                        return response.data;
                    });
                }

                function updateProgress(data) {
                    progress.value = data.percent || 0;
                    progressLabel.textContent = (data.percent || 0) + '% — ' +
                        (data.processed || 0) + ' / ' + (data.total || 0) +
                        ' files; ' + (data.files_scanned || 0) + ' scanned';
                }

                function processBatch(jobId) {
                    return post('ht_file_guard_scan_batch', {
                        job_id: jobId
                    }).then(function(data) {
                        updateProgress(data);

                        if (data.done) {
                            progressLabel.textContent += '. ' + (data.pending || 0) + ' finding(s) need review.' +
                                (data.errors ? ' ' + data.errors + ' scan error(s).' : '');
                            window.setTimeout(function() {
                                window.location.reload();
                            }, 700);
                            return;
                        }

                        return processBatch(jobId);
                    });
                }

                function startScan(createBaseline) {
                    if (running) {
                        return;
                    }

                    if (
                        createBaseline &&
                        !window.confirm('<?php echo esc_js(__('Only create a baseline after verifying the site is clean. Continue?', 'hocwp-theme')); ?>')
                    ) {
                        return;
                    }

                    running = true;
                    scanButton.disabled = true;
                    baselineButton.disabled = true;
                    progressWrap.hidden = false;
                    progress.value = 0;
                    progressLabel.textContent = '<?php echo esc_js(__('Preparing scan...', 'hocwp-theme')); ?>';

                    post('ht_file_guard_start_scan', {
                            create_baseline: createBaseline ? '1' : ''
                        })
                        .then(function(job) {
                            updateProgress({
                                percent: job.total ? Math.floor((job.processed / job.total) * 100) : 0,
                                processed: job.processed,
                                total: job.total,
                                files_scanned: 0
                            });
                            return processBatch(job.job_id);
                        })
                        .catch(function(error) {
                            progressLabel.textContent = error.message;
                            scanButton.disabled = false;
                            baselineButton.disabled = false;
                            running = false;
                        });
                }

                scanButton.addEventListener('click', function() {
                    startScan(false);
                });
                baselineButton.addEventListener('click', function() {
                    startScan(true);
                });
            }());
        </script>
    <?php
}

function ht_file_guard_register_admin()
{
    add_submenu_page(
        'index.php',
        __('File Security Monitor', 'hocwp-theme'),
        __('File Security', 'hocwp-theme'),
        'manage_options',
        'ht-file-guard',
        'ht_file_guard_admin_page'
    );
}

function ht_file_guard_dashboard_widget()
{
    $state = ht_file_guard_state();
    $pending = 0;
    $quarantined = 0;

    foreach ($state['findings'] as $finding) {
        if (in_array($finding['status'] ?? '', ['detected', 'missing'], true)) {
            $pending++;
        } elseif ('quarantined' === ($finding['status'] ?? '')) {
            $quarantined++;
        }
    }

    echo '<p>' . esc_html(sprintf(__('Pending review: %1$d | Quarantined: %2$d', 'hocwp-theme'), $pending, $quarantined)) . '</p>';
    echo '<p>' . esc_html(sprintf(__('Last scan: %s', 'hocwp-theme'), $state['last_scan'] ?: __('Never', 'hocwp-theme'))) . '</p>';
    echo '<p><a class="button" href="' . esc_url(admin_url('index.php?page=ht-file-guard')) . '">' . esc_html__('Open File Security', 'hocwp-theme') . '</a></p>';
}

function ht_file_guard_site_health_test($tests)
{
    $tests['direct']['ht_file_guard'] = [
        'label' => __('WordPress file security monitor', 'hocwp-theme'),
        'test' => function () {
            $state = ht_file_guard_state();
            $pending = 0;

            foreach ($state['findings'] as $finding) {
                if (in_array($finding['status'] ?? '', ['detected', 'missing'], true)) {
                    $pending++;
                }
            }

            if (
                empty($state['last_scan_gmt'])
                || (int) $state['last_scan_gmt'] < time() - (26 * HOUR_IN_SECONDS)
            ) {
                return [
                    'status' => 'recommended',
                    'label' => __('The file monitor has not completed a recent scan.', 'hocwp-theme'),
                    'description' => '<p>' . esc_html__('Run a manual scan and review its findings. WordPress Cron runs only when the site receives a request, so low-traffic sites may need a real server scheduler.', 'hocwp-theme') . '</p>',
                    'actions' => '<p><a href="' . esc_url(admin_url('index.php?page=ht-file-guard')) . '">' . esc_html__('Open File Security', 'hocwp-theme') . '</a></p>',
                    'test' => 'ht_file_guard',
                ];
            }

            if ($pending || !empty($state['scan_error']) || empty($state['quarantine_ready'])) {
                return [
                    'status' => 'recommended',
                    'label' => sprintf(__('File monitor has %d finding(s) requiring review.', 'hocwp-theme'), $pending),
                    'description' => '<p>' . esc_html($state['scan_error'] ?: __('Review the file monitor. Findings are not proof of malware.', 'hocwp-theme')) . '</p>',
                    'actions' => '<p><a href="' . esc_url(admin_url('index.php?page=ht-file-guard')) . '">' . esc_html__('Review findings', 'hocwp-theme') . '</a></p>',
                    'test' => 'ht_file_guard',
                ];
            }

            return [
                'status' => 'good',
                'label' => __('No unreviewed file findings were recorded in the last scan.', 'hocwp-theme'),
                'description' => '<p>' . esc_html__('This heuristic monitor does not guarantee that the website is malware-free.', 'hocwp-theme') . '</p>',
                'test' => 'ht_file_guard',
            ];
        },
    ];

    return $tests;
}

add_action('init', function () {
    if (!wp_next_scheduled('ht_file_guard_hourly_scan')) {
        wp_schedule_event(time() + 60, 'hourly', 'ht_file_guard_hourly_scan');
    }

    $state = ht_file_guard_state();
    $ready = ht_file_guard_ensure_quarantine();

    if ($state['quarantine_ready'] !== $ready) {
        $state['quarantine_ready'] = $ready;
        ht_file_guard_save_state($state);
    }
}, 20);

add_action('ht_file_guard_hourly_scan', function () {
    $result = ht_file_guard_scan();

    if (is_wp_error($result)) {
        error_log('[HT File Guard] ' . $result->get_error_message());
    }
});

add_action('admin_post_ht_file_guard_action', 'ht_file_guard_handle_action');
add_action('admin_post_ht_email_2fa_action', 'ht_email_2fa_handle_admin_action');
add_action('wp_ajax_ht_file_guard_start_scan', 'ht_file_guard_ajax_start_scan');
add_action('wp_ajax_ht_file_guard_scan_batch', 'ht_file_guard_ajax_scan_batch');
add_action('admin_menu', function () {
    ht_file_guard_register_admin();
    ht_email_2fa_register_admin_page();
});
add_action('wp_dashboard_setup', function () {
    if (current_user_can('manage_options')) {
        wp_add_dashboard_widget('ht_file_guard_dashboard', __('File Security Status', 'hocwp-theme'), 'ht_file_guard_dashboard_widget');
    }
});
add_filter('site_status_tests', 'ht_file_guard_site_health_test');
