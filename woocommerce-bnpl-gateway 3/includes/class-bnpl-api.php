<?php
if (!defined('ABSPATH')) {
    exit; // Exit if accessed directly
}

class BNPL_API {
    private $api_key;
    private $api_secret;
    private $api_version = 'v1';
    private $base_url = 'https://e-talk.xyz/api/bnpl/';
    
    public function __construct($api_key, $api_secret) {
        $this->api_key = $api_key;
        $this->api_secret = $api_secret;
    }
    
    public function check_eligibility($user_email) {
        $endpoint = $this->base_url . $this->api_version . '/eligibility';
        
        $payload = [
            'user_email' => sanitize_email($user_email),
            'timestamp' => time()
        ];
        
        return $this->make_request($endpoint, $payload);
    }
    
    public function create_order($user_email, $amount, $order_details) {
        $endpoint = $this->base_url . $this->api_version . '/orders';
        
        $payload = [
            'user_email' => sanitize_email($user_email),
            'amount' => floatval($amount),
            'order_details' => $this->sanitize_order_details($order_details),
            'timestamp' => time()
        ];
        
        return $this->make_request($endpoint, $payload);
    }
    
    public function get_user_locks($user_email) {
        $endpoint = $this->base_url . $this->api_version . '/locks';
        
        $payload = [
            'user_email' => sanitize_email($user_email),
            'timestamp' => time()
        ];
        
        return $this->make_request($endpoint, $payload);
    }
    
    private function make_request($endpoint, $payload) {
        $payload['signature'] = $this->generate_signature($payload);
        
        $args = [
            'headers' => [
                'Content-Type' => 'application/json',
                'X-BNPL-API-KEY' => $this->api_key
            ],
            'body' => json_encode($payload),
            'timeout' => 30
        ];
        
        $response = wp_remote_post($endpoint, $args);
        
        if (is_wp_error($response)) {
            return [
                'status' => 'error',
                'message' => $response->get_error_message()
            ];
        }
        
        $body = wp_remote_retrieve_body($response);
        $data = json_decode($body, true);
        
        if (json_last_error() !== JSON_ERROR_NONE) {
            return [
                'status' => 'error',
                'message' => 'Invalid API response'
            ];
        }
        
        return $data;
    }
    
    private function generate_signature($payload) {
        ksort($payload);
        $query_string = http_build_query($payload);
        return hash_hmac('sha256', $query_string, $this->api_secret);
    }
    
    private function sanitize_order_details($details) {
        return [
            'order_id' => isset($details['order_id']) ? absint($details['order_id']) : null,
            'items' => isset($details['items']) ? $this->sanitize_items($details['items']) : [],
            'billing' => isset($details['billing']) ? $this->sanitize_address($details['billing']) : [],
            'shipping' => isset($details['shipping']) ? $this->sanitize_address($details['shipping']) : []
        ];
    }
    
    private function sanitize_items($items) {
        $sanitized = [];
        foreach ($items as $item) {
            $sanitized[] = [
                'name' => sanitize_text_field($item->get_name()),
                'quantity' => $item->get_quantity(),
                'price' => $item->get_price()
            ];
        }
        return $sanitized;
    }
    
    private function sanitize_address($address) {
        return [
            'first_name' => sanitize_text_field($address['first_name'] ?? ''),
            'last_name' => sanitize_text_field($address['last_name'] ?? ''),
            'email' => sanitize_email($address['email'] ?? ''),
            'phone' => sanitize_text_field($address['phone'] ?? ''),
            'address_1' => sanitize_text_field($address['address_1'] ?? ''),
            'city' => sanitize_text_field($address['city'] ?? ''),
            'state' => sanitize_text_field($address['state'] ?? ''),
            'postcode' => sanitize_text_field($address['postcode'] ?? ''),
            'country' => sanitize_text_field($address['country'] ?? '')
        ];
    }
}