<?php
/**
 * Plugin Name: WC Wallet WhatsApp Gateway
 * Plugin URI: https://github.com/dreamer5eg-hash/wc-wallet-whatsapp-gateway
 * Description: WooCommerce gateway for wallet payments via WhatsApp (MVP).
 * Version: 0.1.0
 * Author: dreamer5eg-hash
 * Author URI: https://github.com/dreamer5eg-hash
 * Text Domain: wc-wallet-whatsapp
 * GitHub Plugin URI: dreamer5eg-hash/wc-wallet-whatsapp-gateway
 * GitHub Branch: main
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

add_filter( 'woocommerce_payment_gateways', 'ww_add_wallet_gateway' );
function ww_add_wallet_gateway( $methods ) {
    $methods[] = 'WC_Gateway_Wallet_WhatsApp';
    return $methods;
}

add_action( 'plugins_loaded', 'ww_init_gateway_class' );
function ww_init_gateway_class() {

    class WC_Gateway_Wallet_WhatsApp extends WC_Payment_Gateway {

        public function __construct() {
            $this->id = 'wallet_whatsapp';
            $this->icon = ''; 
            $this->has_fields = true;
            $this->method_title = __('Wallet via WhatsApp', 'wc-wallet-whatsapp');
            $this->method_description = __('Allow customers to pay via local wallets and confirm via WhatsApp transaction ID.', 'wc-wallet-whatsapp');

            $this->init_form_fields();
            $this->init_settings();

            $this->title = $this->get_option( 'title' );
            $this->description = $this->get_option( 'description' );
            $this->instructions = $this->get_option( 'instructions' );
            $this->seller_whatsapp = $this->get_option( 'seller_whatsapp' );
            $this->saas_api_url = rtrim( $this->get_option( 'saas_api_url' ), '/' );
            $this->saas_api_key = $this->get_option( 'saas_api_key' );

            add_action( 'woocommerce_update_options_payment_gateways_' . $this->id, array( $this, 'process_admin_options' ) );
            add_action( 'woocommerce_thankyou_' . $this->id, array( $this, 'thankyou_page' ) );

            add_action( 'rest_api_init', function() {
                register_rest_route( 'wc-wallet-whatsapp/v1', '/webhook', array(
                    'methods' => 'POST',
                    'callback' => array( $this, 'handle_saas_webhook' ),
                    'permission_callback' => '__return_true',
                ) );
            } );
        }

        public function init_form_fields() {
            $this->form_fields = array(
                'enabled' => array(
                    'title' => __('Enable/Disable', 'wc-wallet-whatsapp'),
                    'type' => 'checkbox',
                    'label' => __('Enable Wallet via WhatsApp gateway', 'wc-wallet-whatsapp'),
                    'default' => 'yes'
                ),
                'title' => array(
                    'title' => __('Title', 'wc-wallet-whatsapp'),
                    'type' => 'text',
                    'description' => __('Title shown during checkout.', 'wc-wallet-whatsapp'),
                    'default' => __('Pay via Wallet (WhatsApp)', 'wc-wallet-whatsapp')
                ),
                'description' => array(
                    'title' => __('Description', 'wc-wallet-whatsapp'),
                    'type' => 'textarea',
                    'default' => __('You will receive instructions to pay via a mobile wallet and confirm via WhatsApp transaction ID.', 'wc-wallet-whatsapp')
                ),
                'instructions' => array(
                    'title' => __('Instructions', 'wc-wallet-whatsapp'),
                    'type' => 'textarea',
                    'default' => __('Please transfer the amount to the merchant wallet. Enter the Transaction ID below or send it via WhatsApp.', 'wc-wallet-whatsapp')
                ),
                'seller_whatsapp' => array(
                    'title' => __('Seller WhatsApp Number (in international format)', 'wc-wallet-whatsapp'),
                    'type' => 'text',
                    'description' => __('Example: 20123xxxxxxx (no + or spaces). Messages will be sent using wa.me link.', 'wc-wallet-whatsapp'),
                    'default' => ''
                ),
                'saas_api_url' => array(
                    'title' => __('SaaS Verify API URL (optional)', 'wc-wallet-whatsapp'),
                    'type' => 'text',
                    'description' => __('URL of your verification API (e.g., http://localhost:3000/verify). Leave empty to use manual confirmation.', 'wc-wallet-whatsapp'),
                ),
                'saas_api_key' => array(
                    'title' => __('SaaS API Key (optional)', 'wc-wallet-whatsapp'),
                    'type' => 'password',
                    'description' => __('API key used to authenticate requests to the SaaS.', 'wc-wallet-whatsapp'),
                ),
                'merchant_wallet' => array(
                    'title' => __('Merchant Wallet Details', 'wc-wallet-whatsapp'),
                    'type' => 'textarea',
                    'description' => __('Instructions or wallet numbers customers should transfer to (one per line: provider|country|number).', 'wc-wallet-whatsapp'),
                ),
            );
        }

        public function payment_fields() {
            if ( $this->description ) {
                echo wpautop( wp_kses_post( $this->description ) );
            }
            if ( $this->instructions ) {
                echo '<p class="instructions">' . wp_kses_post( $this->instructions ) . '</p>';
            }

            $merchant_wallets = $this->get_option( 'merchant_wallet' );
            if ( $merchant_wallets ) {
                echo '<div class="merchant-wallets"><strong>Payment Instructions:</strong><br/>';
                echo nl2br( esc_html( $merchant_wallets ) );
                echo '</div><br/>';
            }
            ?>
            <p class="form-row form-row-wide">
                <label for="ww_transaction_id"><?php esc_html_e( 'Transaction ID (from your wallet notification)', 'wc-wallet-whatsapp' ); ?></label>
                <input id="ww_transaction_id" name="ww_transaction_id" type="text" class="input-text" />
            </p>
            <?php
        }

        public function process_payment( $order_id ) {
            $order = wc_get_order( $order_id );

            $txid = isset( $_POST['ww_transaction_id'] ) ? sanitize_text_field( wp_unslash( $_POST['ww_transaction_id'] ) ) : '';

            $order->update_status( 'on-hold', __( 'Awaiting wallet payment confirmation', 'wc-wallet-whatsapp' ) );

            // Generate WhatsApp link for user to contact merchant (if seller number provided)
            if ( ! empty( $this->seller_whatsapp ) ) {
                $message = rawurlencode( "I have completed the transfer for Order #{$order->get_id()} (Amount: {$order->get_total()} {$order->get_currency()}). My transaction ID is: ");
                $wa_link = "https://wa.me/{$this->seller_whatsapp}?text={$message}";
                // store wa_link in order meta to show on thank you page
                $order->update_meta_data( '_ww_whatsapp_link', $wa_link );
                $order->save();
            }

            if ( empty( $txid ) ) {
                wc_add_notice( __('Please complete the transfer and provide the Transaction ID to confirm your order.', 'wc-wallet-whatsapp'), 'notice' );
                return array(
                    'result'   => 'success',
                    'redirect' => $this->get_return_url( $order ),
                );
            }

            $verified = $this->verify_transaction_with_saas( $txid, $order );

            if ( $verified ) {
                $order->payment_complete();
                $order->reduce_order_stock();
                wc_add_notice( __('Payment confirmed. Thank you!', 'wc-wallet-whatsapp'), 'success' );
                return array(
                    'result'   => 'success',
                    'redirect' => $this->get_return_url( $order ),
                );
            } else {
                wc_add_notice( __('Transaction not verified yet. We will update your order when verification completes.', 'wc-wallet-whatsapp'), 'notice' );
                return array(
                    'result'   => 'success',
                    'redirect' => $this->get_return_url( $order ),
                );
            }
        }

        private function verify_transaction_with_saas( $txid, $order ) {
            if ( empty( $this->saas_api_url ) ) {
                return false;
            }

            $body = array(
                'transaction_id' => $txid,
                'amount'         => floatval( $order->get_total() ),
                'currency'       => $order->get_currency(),
                'order_id'       => $order->get_id(),
                'merchant_id'    => get_bloginfo( 'url' ),
            );

            $args = array(
                'method'      => 'POST',
                'timeout'     => 20,
                'headers'     => array(
                    'Content-Type'  => 'application/json',
                    'X-API-KEY'     => $this->saas_api_key,
                ),
                'body'        => wp_json_encode( $body ),
            );

            $response = wp_remote_post( $this->saas_api_url . '/verify', $args );

            if ( is_wp_error( $response ) ) {
                error_log( 'SaaS verify error: ' . $response->get_error_message() );
                return false;
            }

            $code = wp_remote_retrieve_response_code( $response );
            $resp_body = wp_remote_retrieve_body( $response );

            if ( $code === 200 ) {
                $data = json_decode( $resp_body, true );
                if ( is_array( $data ) && isset( $data['status'] ) && $data['status'] === 'confirmed' ) {
                    return true;
                }
            }

            return false;
        }

        public function handle_saas_webhook( WP_REST_Request $request ) {
            $payload = $request->get_body();
            $sig = $request->get_header( 'x-saas-signature' );

            $secret = $this->saas_api_key;
            $expected = hash_hmac( 'sha256', $payload, $secret );

            if ( $sig !== $expected ) {
                return new WP_REST_Response( array( 'error' => 'Invalid signature' ), 401 );
            }

            $data = json_decode( $payload, true );
            if ( empty( $data ) || ! isset( $data['order_id'] ) ) {
                return new WP_REST_Response( array( 'error' => 'Bad payload' ), 400 );
            }

            $order_id = intval( $data['order_id'] );
            $status = $data['status'];

            $order = wc_get_order( $order_id );
            if ( ! $order ) {
                return new WP_REST_Response( array( 'error' => 'Order not found' ), 404 );
            }

            if ( $status === 'confirmed' ) {
                $order->payment_complete();
                $order->add_order_note( 'Payment confirmed via SaaS webhook. TX: ' . ( isset( $data['transaction_id'] ) ? $data['transaction_id'] : '' ) );
            } else {
                $order->add_order_note( 'Payment status update: ' . esc_html( $status ) );
            }

            return new WP_REST_Response( array( 'success' => true ), 200 );
        }

        public function thankyou_page() {
            if ( $this->instructions ) {
                echo wpautop( wp_kses_post( $this->instructions ) );
            }
            $order_id = absint( get_query_var( 'order-received' ) );
            if ( $order_id ) {
                $order = wc_get_order( $order_id );
                $wa = $order->get_meta('_ww_whatsapp_link');
                if ( $wa ) {
                    echo '<p><a class="button" href="' . esc_url( $wa ) . '" target="_blank">Send payment details via WhatsApp</a></p>';
                }
            }
        }
    }
}
