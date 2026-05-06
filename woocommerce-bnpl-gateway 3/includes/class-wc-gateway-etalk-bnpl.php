<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

// Only load after WooCommerce is available
add_action('plugins_loaded', 'init_etalk_bnpl_gateway_class');

function init_etalk_bnpl_gateway_class() {
    if (!class_exists('WC_Payment_Gateway')) {
        return; // WooCommerce not active
    }

    class WC_Gateway_Etalk_BNPL extends WC_Payment_Gateway {
        public function __construct() {
            $this->id = 'etalk_bnpl';
            $this->method_title = 'E-Talk BNPL';
            $this->method_description = 'Buy Now Pay Later powered by E-Talk';
            $this->has_fields = true;
            
            $this->init_form_fields();
            $this->init_settings();
            
            $this->title = $this->get_option('title');
            $this->description = $this->get_option('description');
            
            add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        
        }
        
        public function init_form_fields() {
            $this->form_fields = array(
                'enabled' => array(
                    'title' => 'Enable/Disable',
                    'type' => 'checkbox',
                    'label' => 'Enable E-Talk BNPL',
                    'default' => 'yes'
                ),
                'title' => array(
                    'title' => 'Title',
                    'type' => 'text',
                    'description' => 'This controls the title which the user sees during checkout.',
                    'default' => 'Buy Now Pay Later',
                    'desc_tip' => true,
                ),
                'description' => array(
                    'title' => 'Description',
                    'type' => 'textarea',
                    'description' => 'This controls the description which the user sees during checkout.',
                    'default' => 'Pay later with your E-Talk account. 30-day repayment period.'
                ),
                'api_key' => array(
                    'title' => 'API Key',
                    'type' => 'text',
                    'description' => 'Your E-Talk BNPL API key',
                    'default' => '',
                    'desc_tip' => true
                ),
                'api_secret' => array(
                    'title' => 'API Secret',
                    'type' => 'password',
                    'description' => 'Your E-Talk BNPL API secret',
                    'default' => '',
                    'desc_tip' => true
                )
            );
        }
        
        public function payment_fields() {
            if (!is_user_logged_in()) {
                echo '<div class="etalk-bnpl-notice">';
                echo '<p>You must be logged in to use BNPL. <a href="' . esc_url(wp_login_url(wc_get_checkout_url())) . '" class="button">Login</a></p>';
                echo '</div>';
                return;
            }
            
            $user_id = get_current_user_id();
            $connected = get_user_meta($user_id, 'etalk_bnpl_connected', true);
            
            if (!$connected) {
                echo '<div class="etalk-bnpl-notice">';
                echo '<p>Please connect your E-Talk account to use BNPL.</p>';
                echo '</div>';
                return;
            }
            
            try {
                $api = new BNPL_API(
                    $this->get_option('api_key') ?: get_option('etalk_bnpl_api_key'),
                    $this->get_option('api_secret') ?: get_option('etalk_bnpl_api_secret')
                );
                
                $eligibility = $api->check_eligibility(
                    sanitize_email(get_user_meta($user_id, 'etalk_bnpl_email', true))
                );
                
                if ($eligibility['status'] === 'success') {
                    echo '<div class="etalk-bnpl-info">';
                    echo '<p>' . esc_html($this->description) . '</p>';
                    echo '<p>Your available BNPL limit: ' . wp_kses_post(wc_price($eligibility['data']['available_limit'])) . '</p>';
                    
                    if (!empty($eligibility['data']['active_locks'])) {
                        echo '<div class="etalk-active-locks">';
                        echo '<h4>Your Active Locks</h4>';
                        foreach ($eligibility['data']['active_locks'] as $lock) {
                            $due_date = date_i18n('M j, Y', $lock['due_date']);
                            echo '<p>' . wp_kses_post(wc_price($lock['amount'])) . ' due by ' . esc_html($due_date) . '</p>';
                        }
                        echo '</div>';
                    }
                    echo '</div>';
                } else {
                    echo '<div class="etalk-bnpl-error">';
                    echo '<p>' . esc_html($eligibility['message'] ?? 'Error checking eligibility') . '</p>';
                    echo '</div>';
                }
            } catch (Exception $e) {
                echo '<div class="etalk-bnpl-error">';
                echo '<p>Error connecting to BNPL service. Please try another payment method.</p>';
                echo '</div>';
                error_log('BNPL Payment Fields Error: ' . $e->getMessage());
            }
        }
        
        public function process_payment($order_id) {
            $order = wc_get_order($order_id);
            
            if (!$order) {
                wc_add_notice(__('Invalid order.', 'etalk-bnpl'), 'error');
                return false;
            }
            
            $user_id = $order->get_user_id();
            
            if (!$user_id) {
                wc_add_notice(__('You must be logged in to use BNPL', 'etalk-bnpl'), 'error');
                return false;
            }
            
            $connected = get_user_meta($user_id, 'etalk_bnpl_connected', true);
            if (!$connected) {
                wc_add_notice(__('Please connect your E-Talk account to use BNPL', 'etalk-bnpl'), 'error');
                return false;
            }
            
            try {
                $api = new BNPL_API(
                    $this->get_option('api_key') ?: get_option('etalk_bnpl_api_key'),
                    $this->get_option('api_secret') ?: get_option('etalk_bnpl_api_secret')
                );
                
                $response = $api->create_order(
                    sanitize_email(get_user_meta($user_id, 'etalk_bnpl_email', true)),
                    $order->get_total(),
                    [
                        'order_id' => $order_id,
                        'items' => $order->get_items(),
                        'billing' => $order->get_address('billing'),
                        'shipping' => $order->get_address('shipping')
                    ]
                );
                
                if ($response['status'] === 'success') {
                    // Payment complete
                    $order->payment_complete();
                    
                    // Add order note
                    $order->add_order_note(
                        sprintf(
                            __('BNPL payment processed via E-Talk. Lock ID: %s', 'etalk-bnpl'),
                            sanitize_text_field($response['data']['lock_id'])
                        )
                    );
                    
                    // Store lock ID
                    $order->update_meta_data('_etalk_bnpl_lock_id', sanitize_text_field($response['data']['lock_id']));
                    $order->save();
                    
                    // Reduce stock levels
                    wc_reduce_stock_levels($order_id);
                    
                    // Remove cart
                    WC()->cart->empty_cart();
                    
                    // Return thankyou redirect
                    return array(
                        'result' => 'success',
                        'redirect' => $this->get_return_url($order)
                    );
                } else {
                    throw new Exception($response['message'] ?? 'Unknown error creating BNPL order');
                }
            } catch (Exception $e) {
                error_log('BNPL Process Payment Error: ' . $e->getMessage());
                wc_add_notice(
                    __('Payment error: ', 'etalk-bnpl') . esc_html($e->getMessage()),
                    'error'
                );
                return false;
            }
        }
    }
}