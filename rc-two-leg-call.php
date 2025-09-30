<?php
/**
 * Plugin Name: RingCentral Two-Leg Call Connect
 * Description: Create two-leg calls via RingCentral API - dial an agent extension first, then connect to an external number with an optional whisper message.
 * Version: 1.0.0
 * Author: Tyler Batten / Ralli
 * Author URI: mailto:batten.tyler@gmail.com
 * Text Domain: rc-two-leg-call
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if (!defined('ABSPATH')) exit;

/**
 * Config helper: reads settings with priority: constants > saved options > env > defaults
 */
function rc2leg_get_config($key, $default = '') {
    $const_map = [
        'api_base' => 'RC_API_BASE',
        'client_id' => 'RC_CLIENT_ID',
        'client_secret' => 'RC_CLIENT_SECRET',
        'jwt' => 'RC_JWT',
        'from_extension' => 'RC_FROM_EXTENSION',
        'from_field' => 'RC_FROM_FIELD',
        'sandbox' => 'CPL_SANDBOX',
        'whisper_message' => 'CPL_WHISPER_MESSAGE',
    ];
    
    // 1. Check constant
    if (isset($const_map[$key]) && defined($const_map[$key])) {
        return constant($const_map[$key]);
    }
    
    // 2. Check saved option
    $option_key = 'rc2leg_' . $key;
    $val = get_option($option_key);
    if ($val !== false && $val !== '') {
        return $val;
    }
    
    // 3. Check env
    if (isset($const_map[$key])) {
        $env_val = getenv($const_map[$key]);
        if ($env_val !== false && $env_val !== '') return $env_val;
    }
    
    // 4. Default
    return $default;
}

// Test endpoint: GET /wp-json/rc-two-leg/v1/ping
add_action('rest_api_init', function () {
    register_rest_route('rc-two-leg/v1', '/ping', [
        'methods'  => 'GET',
        'permission_callback' => '__return_true',
        'callback' => function () {
            return ['ok' => true, 'message' => 'RingCentral Two-Leg Call plugin is working'];
        }
    ]);
});

// Endpoint: GET /wp-json/rc-two-leg/v1/token
add_action('rest_api_init', function () {
    register_rest_route('rc-two-leg/v1', '/token', [
        'methods'  => 'GET',
        'permission_callback' => function (WP_REST_Request $request) {
            // Check nonce first for cookie-based auth
            $nonce = $request->get_header('X-WP-Nonce');
            if ($nonce && wp_verify_nonce($nonce, 'wp_rest')) {
                return current_user_can('manage_options');
            }
            return current_user_can('manage_options');
        },
        'callback' => function () {
            $api_base   = rc2leg_get_config('api_base', 'https://platform.ringcentral.com');
            $client_id  = rc2leg_get_config('client_id');
            $client_sec = rc2leg_get_config('client_secret');
            $jwt        = rc2leg_get_config('jwt');

            if (!$client_id || !$client_sec || !$jwt) {
                return new WP_REST_Response(['ok' => false, 'error' => 'Missing RC configuration'], 500);
            }

            $url  = $api_base . '/restapi/oauth/token';
            $body = http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
                'scope'      => 'CallControl'
            ]);

            $args = [
                'headers' => [
                    'Authorization' => 'Basic' . base64_encode($client_id . ':' . $client_sec),
                    'Content-Type'  => 'application/x-www-form-urlencoded',
                ],
                'body' => $body,
                'timeout' => 15,
            ];

            $res = wp_remote_post($url, $args);
            if (is_wp_error($res)) {
                return new WP_REST_Response(['ok' => false, 'error' => $res->get_error_message()], 500);
            }
            $json = json_decode(wp_remote_retrieve_body($res), true);

            if (!isset($json['access_token'])) {
                return new WP_REST_Response(['ok' => false, 'error' => 'Auth failed', 'data' => $json], 500);
            }

            return ['ok' => true, 'token' => substr($json['access_token'], 0, 20) . '...'];
        }
    ]);
});

// Endpoint: POST /wp-json/rc-two-leg/v1/connect
add_action('rest_api_init', function () {
    register_rest_route('rc-two-leg/v1', '/connect', [
        'methods'  => 'POST',
        'permission_callback' => function () {
            return wp_verify_nonce(isset($_SERVER['HTTP_X_WP_NONCE']) ? $_SERVER['HTTP_X_WP_NONCE'] : '', 'wp_rest');
        },
        'callback' => function (WP_REST_Request $request) {
            $raw_phone = sanitize_text_field($request->get_param('phone'));
            if (!$raw_phone) {
                return new WP_REST_Response(['ok' => false, 'error' => 'Missing phone number'], 400);
            }

            // Normalize to E.164 (assume NANP +1 if 10 digits)
            $digits = preg_replace('/\D+/', '', $raw_phone);
            if (strlen($digits) === 10) {
                $e164 = '+1' . $digits;
            } elseif (strlen($digits) === 11 && substr($digits, 0, 1) === '1') {
                $e164 = '+' . $digits;
            } elseif (strlen($digits) > 0 && substr($digits, 0, 1) === '+') {
                $e164 = $digits;
            } else {
                return new WP_REST_Response(['ok' => false, 'error' => 'Invalid phone number'], 400);
            }

            // Read config via helper
            $api_base   = rc2leg_get_config('api_base', 'https://platform.ringcentral.com');
            $client_id  = rc2leg_get_config('client_id');
            $client_sec = rc2leg_get_config('client_secret');
            $jwt        = rc2leg_get_config('jwt');
            $from_ext   = rc2leg_get_config('from_extension', '5006');
            $from_field = rc2leg_get_config('from_field', 'extensionNumber');
            $sandbox    = (bool) rc2leg_get_config('sandbox', false);
            $whisper    = rc2leg_get_config('whisper_message', 'You are about to be connected with a high value applicant.');

            if ($sandbox) {
                return [
                    'ok' => true,
                    'sandbox' => true,
                    'message' => 'Sandbox mode enabled; no call placed',
                    'normalizedPhone' => $e164,
                ];
            }

            // --- Step 1: get access token ---
            $token_url  = $api_base . '/restapi/oauth/token';
            $body = http_build_query([
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion'  => $jwt,
                'scope'      => 'CallControl'
            ]);

            $args = [
                'headers' => [
                    'Authorization' => 'Basic ' . base64_encode($client_id . ':' . $client_sec),
                    'Content-Type'  => 'application/x-www-form-urlencoded',
                ],
                'body' => $body,
                'timeout' => 15,
            ];

            $res = wp_remote_post($token_url, $args);
            if (is_wp_error($res)) {
                return new WP_REST_Response(['ok' => false, 'error' => $res->get_error_message()], 500);
            }
            $json = json_decode(wp_remote_retrieve_body($res), true);
            if (!isset($json['access_token'])) {
                return new WP_REST_Response(['ok' => false, 'error' => 'Auth failed', 'data' => $json], 500);
            }
            $access_token = $json['access_token'];

            // --- Step 2: create telephony session ---
            $session_url = $api_base . '/restapi/v1.0/account/~/telephony/sessions';
            $from = $from_field === 'phoneNumber' ? ['phoneNumber' => $from_ext] : ['extensionNumber' => $from_ext];
            $payload = [
                'from' => $from,
                'to'   => [ 'phoneNumber' => $e164 ],
                'playPrompt' => [
                    'tts' => [
                        'language' => 'en-US',
                        'voice'    => 'Female',
                        'text'     => $whisper
                    ]
                ]
            ];

            $args2 = [
                'headers' => [
                    'Authorization' => 'Bearer ' . $access_token,
                    'Content-Type'  => 'application/json',
                ],
                'body' => wp_json_encode($payload),
                'timeout' => 20,
            ];

            $res2 = wp_remote_post($session_url, $args2);
            if (is_wp_error($res2)) {
                return new WP_REST_Response(['ok' => false, 'error' => $res2->get_error_message()], 500);
            }

            $json2 = json_decode(wp_remote_retrieve_body($res2), true);
            return ['ok' => true, 'session' => $json2, 'normalizedPhone' => $e164];
        }
    ]);
});

// Enqueue modal assets
add_action('wp_enqueue_scripts', function () {
    $style_path = plugin_dir_path(__FILE__) . 'modal.css';
    $script_path = plugin_dir_path(__FILE__) . 'modal.js';
    $style_ver = file_exists($style_path) ? filemtime($style_path) : null;
    $script_ver = file_exists($script_path) ? filemtime($script_path) : null;

    wp_enqueue_style('rc-two-leg-call-style', plugin_dir_url(__FILE__) . 'modal.css', [], $style_ver);
    wp_enqueue_script('rc-two-leg-call-script', plugin_dir_url(__FILE__) . 'modal.js', ['jquery'], $script_ver, true);

    wp_localize_script('rc-two-leg-call-script', 'RC2LegCall', [
        'restUrl' => esc_url_raw(get_rest_url(null, 'rc-two-leg/v1')),
        'nonce'   => wp_create_nonce('wp_rest'),
        'sandbox' => (bool) rc2leg_get_config('sandbox', false),
    ]);
});

// Inject modal HTML into footer (optional demo trigger commented out)
add_action('wp_footer', function () {
    $modal_title = get_option('rc2leg_modal_title', 'Request a Call');
    $modal_desc = get_option('rc2leg_modal_description', 'Would you like to speak with one of our representatives? Enter your phone number below and we\'ll connect you right away.');
    $phone_label = get_option('rc2leg_modal_phone_label', 'Enter your phone number:');
    $button_yes = get_option('rc2leg_modal_button_yes', 'Yes, please');
    $button_no = get_option('rc2leg_modal_button_no', 'No, thanks');
    ?>
    <!-- Uncomment to add a demo trigger button site-wide:
    <a href="#" id="rc-two-leg-modal-trigger" class="rc-two-leg-trigger">
      Request a Quote
    </a>
    -->

    <div id="rc-two-leg-modal" class="rc-two-leg-modal" role="dialog" aria-modal="true" aria-labelledby="rc-two-leg-modal-title" aria-describedby="rc-two-leg-modal-desc" hidden>
        <div class="rc-two-leg-modal-content" tabindex="-1">
            <h2 id="rc-two-leg-modal-title"><?php echo esc_html($modal_title); ?></h2>
            <p id="rc-two-leg-modal-desc"><?php echo esc_html($modal_desc); ?></p>
            <label for="rc-two-leg-phone"><?php echo esc_html($phone_label); ?></label>
            <input type="tel" id="rc-two-leg-phone" placeholder="(902) 999-9999" maxlength="14" autocomplete="tel">

            <div id="rc-two-leg-feedback" class="rc-two-leg-feedback" aria-live="polite"></div>

            <div class="rc-two-leg-buttons">
            <button id="rc-two-leg-yes"><?php echo esc_html($button_yes); ?></button>
            <button id="rc-two-leg-no"><?php echo esc_html($button_no); ?></button>
            </div>
        </div>
    </div>

    <?php
});

// Admin settings page
add_action('admin_menu', function () {
    add_options_page(
        'RingCentral Two-Leg Call Settings',
        'RC Two-Leg Call',
        'manage_options',
        'rc-two-leg-call',
        'rc2leg_render_settings_page'
    );
});

add_action('admin_init', function () {
    register_setting('rc2leg_settings', 'rc2leg_api_base', ['sanitize_callback' => 'esc_url_raw']);
    register_setting('rc2leg_settings', 'rc2leg_client_id', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('rc2leg_settings', 'rc2leg_client_secret', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('rc2leg_settings', 'rc2leg_jwt', ['sanitize_callback' => 'sanitize_textarea_field']);
    register_setting('rc2leg_settings', 'rc2leg_from_extension', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('rc2leg_settings', 'rc2leg_from_field', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('rc2leg_settings', 'rc2leg_sandbox', ['sanitize_callback' => 'rest_sanitize_boolean']);
    register_setting('rc2leg_settings', 'rc2leg_whisper_message', ['sanitize_callback' => 'sanitize_textarea_field']);
    register_setting('rc2leg_settings', 'rc2leg_modal_title', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('rc2leg_settings', 'rc2leg_modal_description', ['sanitize_callback' => 'sanitize_textarea_field']);
    register_setting('rc2leg_settings', 'rc2leg_modal_phone_label', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('rc2leg_settings', 'rc2leg_modal_button_yes', ['sanitize_callback' => 'sanitize_text_field']);
    register_setting('rc2leg_settings', 'rc2leg_modal_button_no', ['sanitize_callback' => 'sanitize_text_field']);
});

function rc2leg_render_settings_page() {
    if (!current_user_can('manage_options')) return;
    
    if (isset($_GET['settings-updated'])) {
        add_settings_error('rc2leg_messages', 'rc2leg_message', 'Settings saved successfully', 'updated');
    }
    settings_errors('rc2leg_messages');
    ?>
    <div class="wrap">
        <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
        <form method="post" action="options.php">
            <?php settings_fields('rc2leg_settings'); ?>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row"><label for="rc2leg_api_base">RingCentral API Base</label></th>
                        <td>
                            <input type="text" id="rc2leg_api_base" name="rc2leg_api_base" 
                                   value="<?php echo esc_attr(get_option('rc2leg_api_base', 'https://platform.ringcentral.com')); ?>" 
                                   class="regular-text">
                            <p class="description">Default: https://platform.ringcentral.com</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rc2leg_client_id">Client ID</label></th>
                        <td>
                            <input type="text" id="rc2leg_client_id" name="rc2leg_client_id" 
                                   value="<?php echo esc_attr(get_option('rc2leg_client_id')); ?>" 
                                   class="regular-text" required>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rc2leg_client_secret">Client Secret</label></th>
                        <td>
                            <input type="password" id="rc2leg_client_secret" name="rc2leg_client_secret" 
                                   value="<?php echo esc_attr(get_option('rc2leg_client_secret')); ?>" 
                                   class="regular-text" required>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rc2leg_jwt">JWT</label></th>
                        <td>
                            <textarea id="rc2leg_jwt" name="rc2leg_jwt" rows="4" class="large-text code" required><?php echo esc_textarea(get_option('rc2leg_jwt')); ?></textarea>
                            <p class="description">Your RingCentral JWT token</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rc2leg_from_extension">From Extension/Number</label></th>
                        <td>
                            <input type="text" id="rc2leg_from_extension" name="rc2leg_from_extension" 
                                   value="<?php echo esc_attr(get_option('rc2leg_from_extension', '5006')); ?>" 
                                   class="regular-text">
                            <p class="description">Extension or DID to dial first (default: 5006)</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rc2leg_from_field">From Field Type</label></th>
                        <td>
                            <select id="rc2leg_from_field" name="rc2leg_from_field">
                                <option value="extensionNumber" <?php selected(get_option('rc2leg_from_field', 'extensionNumber'), 'extensionNumber'); ?>>Extension Number</option>
                                <option value="phoneNumber" <?php selected(get_option('rc2leg_from_field'), 'phoneNumber'); ?>>Phone Number (DID)</option>
                            </select>
                            <p class="description">Use "Extension Number" for internal extensions, "Phone Number" for DIDs</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rc2leg_whisper_message">Whisper Message</label></th>
                        <td>
                            <textarea id="rc2leg_whisper_message" name="rc2leg_whisper_message" rows="2" class="large-text"><?php echo esc_textarea(get_option('rc2leg_whisper_message', 'You are about to be connected with a caller.')); ?></textarea>
                            <p class="description">TTS message played to the agent before connecting the caller</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Sandbox Mode</th>
                        <td>
                            <fieldset>
                                <label>
                                    <input type="checkbox" name="rc2leg_sandbox" value="1" <?php checked(get_option('rc2leg_sandbox'), '1'); ?>>
                                    Enable sandbox mode (no calls placed)
                                </label>
                                <p class="description">When enabled, the plugin will not place real calls. Use for testing.</p>
                            </fieldset>
                        </td>
                    </tr>
                </tbody>
            </table>
            
            <h2>Modal Customization</h2>
            <table class="form-table" role="presentation">
                <tbody>
                    <tr>
                        <th scope="row"><label for="rc2leg_modal_title">Modal Title</label></th>
                        <td>
                            <input type="text" id="rc2leg_modal_title" name="rc2leg_modal_title" 
                                   value="<?php echo esc_attr(get_option('rc2leg_modal_title', 'Request a Call')); ?>" 
                                   class="regular-text">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rc2leg_modal_description">Modal Description</label></th>
                        <td>
                            <textarea id="rc2leg_modal_description" name="rc2leg_modal_description" rows="3" class="large-text"><?php echo esc_textarea(get_option('rc2leg_modal_description', 'Would you like to speak with one of our representatives? Enter your phone number below and we\'ll connect you right away.')); ?></textarea>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rc2leg_modal_phone_label">Phone Label</label></th>
                        <td>
                            <input type="text" id="rc2leg_modal_phone_label" name="rc2leg_modal_phone_label" 
                                   value="<?php echo esc_attr(get_option('rc2leg_modal_phone_label', 'Enter your phone number:')); ?>" 
                                   class="regular-text">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rc2leg_modal_button_yes">Accept Button Text</label></th>
                        <td>
                            <input type="text" id="rc2leg_modal_button_yes" name="rc2leg_modal_button_yes" 
                                   value="<?php echo esc_attr(get_option('rc2leg_modal_button_yes', 'Yes, please')); ?>" 
                                   class="regular-text">
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="rc2leg_modal_button_no">Decline Button Text</label></th>
                        <td>
                            <input type="text" id="rc2leg_modal_button_no" name="rc2leg_modal_button_no" 
                                   value="<?php echo esc_attr(get_option('rc2leg_modal_button_no', 'No, thanks')); ?>" 
                                   class="regular-text">
                        </td>
                    </tr>
                </tbody>
            </table>
            
            <?php submit_button('Save Settings'); ?>
        </form>
        
        <hr>
        <h2>Modal Trigger</h2>
        <p>Add this ID to any element on your site to trigger the modal when clicked:</p>
        <pre style="background: #f5f5f5; padding: 10px; border: 1px solid #ddd;"><code>id="rc-two-leg-modal-trigger"</code></pre>
        <p class="description">Example: <code>&lt;button id="rc-two-leg-modal-trigger"&gt;Request a Call&lt;/button&gt;</code></p>
        <p class="description">Or open programmatically: <code>jQuery('#rc-two-leg-modal').show();</code></p>
        
        <hr>
        <h2>Test Endpoints</h2>
        <p>
            <a href="<?php echo esc_url(get_rest_url(null, 'rc-two-leg/v1/ping')); ?>" target="_blank" class="button">Test Ping</a>
            <button type="button" id="rc2leg-test-auth" class="button">Test Auth</button>
            <span id="rc2leg-test-result" style="margin-left: 10px;"></span>
        </p>
        <script>
        jQuery(document).ready(function($) {
            $('#rc2leg-test-auth').on('click', function() {
                var $btn = $(this);
                var $result = $('#rc2leg-test-result');
                $btn.prop('disabled', true).text('Testing...');
                $result.html('');
                
                $.ajax({
                    url: '<?php echo esc_url(get_rest_url(null, 'rc-two-leg/v1/token')); ?>',
                    method: 'GET',
                    beforeSend: function(xhr) {
                        xhr.setRequestHeader('X-WP-Nonce', '<?php echo wp_create_nonce('wp_rest'); ?>');
                    },
                    success: function(res) {
                        $result.html('<span style="color: green;">✓ Auth successful! Token: ' + (res.token || 'OK') + '</span>');
                        $btn.prop('disabled', false).text('Test Auth');
                    },
                    error: function(xhr) {
                        var msg = 'Auth failed';
                        try {
                            var err = JSON.parse(xhr.responseText);
                            msg += ': ' + (err.message || err.error || xhr.statusText);
                        } catch(e) {
                            msg += ': ' + xhr.statusText;
                        }
                        $result.html('<span style="color: red;">✗ ' + msg + '</span>');
                        $btn.prop('disabled', false).text('Test Auth');
                    }
                });
            });
        });
        </script>
    </div>
    <?php
}
