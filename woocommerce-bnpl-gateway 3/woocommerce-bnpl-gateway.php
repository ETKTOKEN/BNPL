<?php
/*
Plugin Name: E-Talk BNPL Gateway
Description: Integrate E-Talk's Buy Now Pay Later solution with your WooCommerce store
Version: 1.1.1
Author: E-Talk
*/

if (!defined('ABSPATH')) exit;

// Show admin notice if WooCommerce is not active
if (!in_array('woocommerce/woocommerce.php', apply_filters('active_plugins', get_option('active_plugins')))) {
    add_action('admin_notices', function () {
        echo '<div class="error"><p><strong>E-Talk BNPL Gateway</strong> requires WooCommerce to be installed and active.</p></div>';
    });
    return;
}

// Enqueue custom styles on checkout page
add_action('wp_enqueue_scripts', 'enqueue_bnpl_styles');
function enqueue_bnpl_styles() {
    if (is_checkout()) {
        wp_enqueue_style(
            'etalk-bnpl',
            plugins_url('assets/css/bnpl-merchant.css', __FILE__),
            [],
            '1.0.0'
        );
    }
}

// Initialize gateway after all plugins are loaded
add_action('plugins_loaded', function () {
    // Check if WooCommerce is available
    if (!class_exists('WC_Payment_Gateway')) {
        return;
    }

    // Check for minimum WooCommerce version
    if (!defined('WC_VERSION') || version_compare(WC_VERSION, '3.0', '<')) {
        add_action('admin_notices', function () {
            echo '<div class="error"><p><strong>E-Talk BNPL Gateway</strong> requires WooCommerce 3.0 or newer.</p></div>';
        });
        return;
    }

    // Include core classes
    require_once plugin_dir_path(__FILE__) . 'includes/class-wc-gateway-etalk-bnpl.php';
    require_once plugin_dir_path(__FILE__) . 'includes/class-bnpl-api.php';

    // Register the gateway
    add_filter('woocommerce_payment_gateways', function ($gateways) {
        $gateways[] = 'WC_Gateway_Etalk_BNPL';
        return $gateways;
    });
});

// Uninstall cleanup
register_uninstall_hook(__FILE__, 'etalk_bnpl_uninstall');
function etalk_bnpl_uninstall() {
    delete_option('woocommerce_etalk_bnpl_settings');
}

// Register plugin settings
add_action('admin_init', 'etalk_bnpl_register_settings');
function etalk_bnpl_register_settings() {
    register_setting('etalk_bnpl_options', 'etalk_bnpl_api_key');
    register_setting('etalk_bnpl_options', 'etalk_bnpl_api_secret');
    register_setting('etalk_bnpl_options', 'etalk_bnpl_merchant_email');
}


// Add settings page
add_action('admin_menu', 'etalk_bnpl_add_admin_menu');
function etalk_bnpl_add_admin_menu() {
    add_submenu_page(
        'woocommerce',
        'E-Talk BNPL Settings',
        'E-Talk BNPL',
        'manage_options',
        'etalk-bnpl-settings',
        'etalk_bnpl_settings_page'
    );
}

// Settings page content
function etalk_bnpl_settings_page() {
    if (!current_user_can('manage_options')) {
        return;
    }
    
    ?>
    <div class="wrap">
        <h1><?php echo esc_html(get_admin_page_title()); ?></h1>
        <form action="options.php" method="post">
            <?php
            settings_fields('etalk_bnpl_options');
            do_settings_sections('etalk_bnpl_options');
            ?>
            <table class="form-table">
                <tr valign="top">
                    <th scope="row">Merchant Email</th>
                    <td>
                        <input type="email" name="etalk_bnpl_merchant_email" 
                               value="<?php echo esc_attr(get_option('etalk_bnpl_merchant_email')); ?>" 
                               class="regular-text" required />
                        <p class="description">Your registered email on e-talk.xyz</p>
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row">API Key</th>
                    <td>
                        <input type="text" name="etalk_bnpl_api_key" 
                               value="<?php echo esc_attr(get_option('etalk_bnpl_api_key')); ?>" 
                               class="regular-text" required />
                    </td>
                </tr>
                <tr valign="top">
                    <th scope="row">API Secret</th>
                    <td>
                        <input type="password" name="etalk_bnpl_api_secret" 
                               value="<?php echo esc_attr(get_option('etalk_bnpl_api_secret')); ?>" 
                               class="regular-text" required />
                    </td>
                </tr>
            </table>
            <?php submit_button('Save Settings'); ?>
        </form>
    </div>
    <?php
}

// Add user connection to checkout
add_action('woocommerce_before_checkout_form', 'etalk_bnpl_checkout_connection');
function etalk_bnpl_checkout_connection() {
    if (!is_user_logged_in()) {
        return;
    }
    
    $user = wp_get_current_user();
    $connected = get_user_meta($user->ID, 'etalk_bnpl_connected', true);
    
    if ($connected) {
        return;
    }
    
    ?>
    <div class="etalk-bnpl-connect">
        <h3>Connect to E-Talk BNPL</h3>
        <p>To use BNPL, please connect your E-Talk account</p>
        <form id="etalk-bnpl-connect-form">
            <input type="email" name="etalk_email" placeholder="Your E-Talk email" required />
            <input type="password" name="etalk_password" placeholder="Your E-Talk password" required />
            <button type="submit" class="button">Connect Account</button>
        </form>
        <div id="etalk-bnpl-connect-message"></div>
    </div>
    
    <script>
    jQuery(document).ready(function($) {
        $('#etalk-bnpl-connect-form').on('submit', function(e) {
            e.preventDefault();
            
            $.ajax({
                url: '<?php echo admin_url('admin-ajax.php'); ?>',
                type: 'POST',
                data: {
                    action: 'etalk_bnpl_connect_account',
                    email: $('input[name="etalk_email"]').val(),
                    password: $('input[name="etalk_password"]').val(),
                    security: '<?php echo wp_create_nonce("etalk-bnpl-connect"); ?>'
                },
                beforeSend: function() {
                    $('#etalk-bnpl-connect-message').html('<p class="processing">Processing...</p>');
                },
                success: function(response) {
                    if (response.success) {
                        $('#etalk-bnpl-connect-message').html('<p class="success">' + response.data.message + '</p>');
                        location.reload();
                    } else {
                        $('#etalk-bnpl-connect-message').html('<p class="error">' + response.data.message + '</p>');
                    }
                }
            });
        });
    });
    </script>
    <?php
}

// Handle account connection
add_action('wp_ajax_etalk_bnpl_connect_account', 'etalk_bnpl_connect_account');
add_action('wp_ajax_nopriv_etalk_bnpl_connect_account', 'etalk_bnpl_connect_account');
function etalk_bnpl_connect_account() {
    check_ajax_referer('etalk-bnpl-connect', 'security');
    
    if (!is_user_logged_in()) {
        wp_send_json_error(['message' => 'You must be logged in to connect your account']);
    }
    
    $email = sanitize_email($_POST['email']);
    $password = $_POST['password'];
    
    // Validate with E-Talk API
    $api = new BNPL_API(
        get_option('etalk_bnpl_api_key'),
        get_option('etalk_bnpl_api_secret')
    );
    
    $response = $api->check_eligibility($email);
    
    if ($response['status'] === 'success') {
        $user_id = get_current_user_id();
        update_user_meta($user_id, 'etalk_bnpl_connected', true);
        update_user_meta($user_id, 'etalk_bnpl_email', $email);
        
        wp_send_json_success(['message' => 'Account connected successfully!']);
    } else {
        wp_send_json_error(['message' => $response['message'] ?? 'Failed to connect account']);
    }
}