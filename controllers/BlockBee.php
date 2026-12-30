<?php

namespace BlockBee\Controllers;

require_once BLOCKBEE_PLUGIN_PATH . 'utils/Api.php';
require_once BLOCKBEE_PLUGIN_PATH . 'utils/Helper.php';

use AllowDynamicProperties;
use Exception;

#[AllowDynamicProperties]
class WC_BlockBee_Gateway extends \WC_Payment_Gateway {
    private static $HAS_TRIGGERED = false;
    private $pending_early_thankyou_order_id = null;

    public $id;
    public $enabled;
    public $title;
    public $description;
    public $api_key;
    public $checkout_enabled;
    public $qrcode_size;
    public $qrcode_setting;
    public $coins;
    public $show_branding;
    public $show_crypto_logos;
    public $color_scheme;
    public $refresh_value_interval;
    public $order_cancellation_timeout;
    public $add_blockchain_fee;
    public $fee_order_percentage;
    public $virtual_complete;
    public $disable_conversion;
    public $tolerance;
    public $icon;

    function __construct() {
        $plugin_path = plugin_dir_path(__FILE__);

        $this->id = 'blockbee';
        $this->icon = $plugin_path . 'static/files/blockbee_logo.png';
        $this->has_fields = true;
        $this->method_title = 'BlockBee Cryptocurrency Payment Gateway';
        $this->method_description = esc_attr(__('BlockBee allows customers to pay in cryptocurrency', 'blockbee'));

        $this->supports = array(
            'products',
            'tokenization',
            'add_payment_method',
            'subscriptions',
            'subscription_cancellation',
            'subscription_amount_changes',
            'subscription_suspension',
            'subscription_reactivation',
            'subscription_date_changes',
            'multiple_subscriptions',
        );
        $this->init_form_fields();
        $this->init_settings();
        $this->blockbee_settings();

        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'process_admin_options'));
        add_action('woocommerce_thankyou_' . $this->id, array($this, 'thankyou_page'));
        add_action('woocommerce_api_wc_gateway_' . $this->id, array($this, 'validate_payment'));

        add_action('woocommerce_scheduled_subscription_payment_' . $this->id, array($this, 'scheduled_subscription_mail'), 10, 2);

        add_action('wp_ajax_nopriv_' . $this->id . '_order_status', array($this, 'order_status'));
        add_action('wp_ajax_' . $this->id . '_order_status', array($this, 'order_status'));

        add_action('wp_ajax_' . $this->id . '_validate_logs', array($this, 'validate_logs'));

        add_action('blockbee_cronjob', array($this, 'cronjob'), 10, 3);

        add_action('woocommerce_cart_calculate_fees', array($this, 'handling_fee'));

        add_action('woocommerce_checkout_update_order_review', array($this, 'chosen_currency_value_to_wc_session'));

        add_action('wp_footer', array($this, 'refresh_checkout'));

        add_action('woocommerce_email_order_details', array($this, 'add_email_link'), 10, 4);

        add_filter('woocommerce_my_account_my_orders_actions', array($this, 'add_order_link'), 10, 2);

        add_action('woocommerce_admin_order_data_after_order_details', array($this, 'order_detail_validate_logs'));

        add_action('admin_post_blockbee_refresh_coins', [$this, 'handle_admin_refresh_coins']);
    }

    function reset_load_coins() {
        $now   = time();

        try {
            $coins = \BlockBee\Utils\Api::get_supported_coins();
            if (empty($coins)) {
                throw new Exception('No cryptocurrencies available at the moment. Please choose a different payment method or try again later.');
            }

            update_option('blockbee_coins_cache', [
                'coins'   => $coins,
                'expires' => $now + 3600,
            ], false);
        } catch (\Throwable $e) {
            // We don't want to reset the cache if we can't load the coins.
        }
    }

    static function load_coins() {
        $cache = get_option('blockbee_coins_cache', []);

        try {
            // An empty list is a valid entry too: it means the last fetch failed.
            if (isset($cache['coins'], $cache['expires']) && is_array($cache['coins']) && $cache['expires'] > time()) {
                $coins = $cache['coins'];
            } else {
                $coins = \BlockBee\Utils\Api::get_supported_coins();

                if (empty($coins)) {
                    throw new Exception('No cryptocurrencies available at the moment. Please choose a different payment method or try again later.');
                }

                update_option('blockbee_coins_cache', [
                    'coins'   => $coins,
                    'expires' => time() + 3600,
                ], false);
            }
        } catch (\Throwable $e) {
            // This runs on every request, so never let it take the site down.
            // Keep the old list (or none) and wait 5 minutes before asking the
            // API again, so an outage doesn't send every page load to it.
            $coins = !empty($cache['coins']) && is_array($cache['coins']) ? $cache['coins'] : [];

            update_option('blockbee_coins_cache', [
                'coins'   => $coins,
                'expires' => time() + 300,
            ], false);
        }

        return $coins;
    }

    public function handle_admin_refresh_coins() {
        if ( ! current_user_can('manage_woocommerce') ) {
            wp_die(__('You do not have permission to do this.', 'blockbee'));
        }

        check_admin_referer('blockbee_refresh_coins');

        $this->reset_load_coins();

        $back = wp_get_referer();
        if (!$back) {
            $back = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . $this->id);
        }
        $back = add_query_arg('blockbee_refreshed', '1', $back);
        wp_safe_redirect($back);
        exit;
    }

    function admin_options()
    {
        parent::admin_options();
        if (!empty($_GET['blockbee_refreshed'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                esc_html__('Cryptocurrency cache refreshed successfully', 'blockbee') .
                '</p></div>';
        }

        $refresh_url = wp_nonce_url(
            admin_url('admin-post.php?action=blockbee_refresh_coins'),
            'blockbee_refresh_coins'
        );
        ?>
        <div style="margin-top:1rem; display:flex; gap:.5rem; align-items:center; flex-wrap:wrap;">
            <a href="<?php echo esc_url($refresh_url); ?>" class="button button-secondary">
                <?php echo esc_html__('Refresh Cryptocurrencies', 'blockbee'); ?>
            </a>
            <span class="description">
            <?php echo esc_html__('Update the cryptocurrency cache fetching the latest cryptocurrencies. Use this if there is a new token on BlockBee and you can\'t find in the plugin.', 'blockbee'); ?>
        </span>
        </div>

        <div style='margin-top: 2rem;'>
            <?php echo __("If you need any help or have any suggestion, contact us via the <b>live chat</b> on our <b><a href='https://blockbee.io' target='_blank'>website</a></b> or join our <b><a href='https://discord.gg/cryptapi' target='_blank'>Discord server</a></b>", "blockbee"); ?>
        </div>
        <div style='margin-top: .5rem;'>
            <?php echo __("If you enjoy this plugin please <b><a href='https://wordpress.org/support/plugin/blockbee-for-woocommerce/reviews/#new-post' target='_blank'>rate and review it</a></b>!", "blockbee"); ?>
        </div>
        <?php
        $this->hide_checkout_options();
    }

    /*
     * Responsible for hiding needless options if Checkout page is enabled
     * and validating the payment tolerance field in the owning settings form.
     */
    function hide_checkout_options() {
        $config = array(
            'invalidMsg' => __('Tolerance must be an integer between 0 and 10.', 'blockbee'),
            'alertMsg' => __('Please enter a valid tolerance percentage (0-10).', 'blockbee'),
        );
        $encoded_config = function_exists('wp_json_encode')
            ? wp_json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP)
            : json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP);
        ?>
        <script>
            (function (cfg) {
                function isValidTolerance(field) {
                    if (field && field.validity && field.validity.badInput) {
                        return false;
                    }
                    var raw = field && field.value != null ? String(field.value) : '';
                    if (raw === '') {
                        return true;
                    }
                    if (!/^\d+$/.test(raw)) {
                        return false;
                    }
                    var num = parseInt(raw, 10);
                    return num >= 0 && num <= 10;
                }

                function init() {
                    var checkoutCheckbox = document.querySelector('input[name="woocommerce_blockbee_checkout_enabled"]');
                    if (checkoutCheckbox && checkoutCheckbox.dataset.blockbeeBound !== '1') {
                        checkoutCheckbox.dataset.blockbeeBound = '1';
                        var toggleCheckoutDependentFields = function () {
                            var scope = checkoutCheckbox.form || document;
                            var dependents = scope.querySelectorAll('.checkout-dependent');
                            var hide = Boolean(checkoutCheckbox.checked);
                            dependents.forEach(function (el) {
                                var row = el.closest('tr');
                                if (row) {
                                    row.style.display = hide ? 'none' : '';
                                }
                            });
                            scope.querySelectorAll('.checkout-only').forEach(function (el) {
                                var row = el.closest('tr');
                                if (row) {
                                    row.style.display = hide ? '' : 'none';
                                }
                            });
                        };
                        toggleCheckoutDependentFields();
                        checkoutCheckbox.addEventListener('change', toggleCheckoutDependentFields);
                    }

                    var toleranceField = document.getElementById('woocommerce_blockbee_tolerance');
                    if (toleranceField && toleranceField.dataset.blockbeeBound !== '1') {
                        toleranceField.dataset.blockbeeBound = '1';

                        var updateToleranceFeedback = function () {
                            var valid = isValidTolerance(toleranceField);
                            var next = toleranceField.nextElementSibling;
                            var hasError = Boolean(next && next.classList && next.classList.contains('tolerance-error'));
                            if (!valid) {
                                toleranceField.style.borderColor = 'red';
                                if (!hasError) {
                                    var err = document.createElement('p');
                                    err.className = 'tolerance-error';
                                    err.style.color = 'red';
                                    err.style.marginTop = '5px';
                                    err.textContent = cfg.invalidMsg;
                                    toleranceField.insertAdjacentElement('afterend', err);
                                }
                            } else {
                                toleranceField.style.borderColor = '';
                                if (hasError) {
                                    next.remove();
                                }
                            }
                            return valid;
                        };

                        toleranceField.addEventListener('input', updateToleranceFeedback);
                        toleranceField.addEventListener('change', updateToleranceFeedback);

                        var owningForm = toleranceField.form || toleranceField.closest('form');
                        if (owningForm) {
                            owningForm.addEventListener('submit', function (e) {
                                if (!updateToleranceFeedback()) {
                                    e.preventDefault();
                                    toleranceField.focus();
                                    if (typeof window.alert === 'function') {
                                        window.alert(cfg.alertMsg);
                                    }
                                }
                            });
                        }
                    }
                }

                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', init, { once: true });
                } else {
                    init();
                }
            })(<?php echo is_string($encoded_config) ? $encoded_config : '{}'; ?>);
        </script>
        <?php
    }

    private function blockbee_settings()
    {
        $this->enabled = $this->get_option('enabled');
        $this->title = $this->get_option('title');
        $this->description = $this->get_option('description');
        $this->api_key = $this->get_option('api_key');
        $this->checkout_enabled = $this->get_option('checkout_enabled') === 'yes';
        $this->qrcode_size = $this->get_option('qrcode_size');
        $this->qrcode_setting = $this->get_option('qrcode_setting');
        $this->coins = $this->get_option('coins');
        $this->show_branding = $this->get_option('show_branding') === 'yes';
        $this->show_crypto_logos = $this->get_option('show_crypto_logos') === 'yes';
        $this->color_scheme = $this->get_option('color_scheme');
        $this->refresh_value_interval = $this->get_option('refresh_value_interval');
        $this->order_cancellation_timeout = $this->get_option('order_cancellation_timeout');
        $this->add_blockchain_fee = $this->get_option('add_blockchain_fee') === 'yes';
        $this->fee_order_percentage = $this->get_option('fee_order_percentage');
        $this->virtual_complete = $this->get_option('virtual_complete') === 'yes';
        $this->disable_conversion = $this->get_option('disable_conversion') === 'yes';
        $this->tolerance = min(10, max(0, (int) $this->get_option('tolerance'))); // clamp 0-10% server-side
        $this->icon = '';
    }

    function init_form_fields() {
        $load_coins = [];
        try {
            $load_coins = self::load_coins();
        } catch (Exception $e) {
            // pass
        }

        if (!empty($load_coins)) {
            $coin_options = [];
            foreach ($load_coins as $token => $coin) {
                $coin_options[$token] = $coin['name'];
            }

            $this->form_fields = array(
                'enabled' => array(
                    'title' => __('Enabled', 'blockbee'),
                    'type' => 'checkbox',
                    'label' => __('Enable BlockBee', 'blockbee'),
                    'default' => 'yes'
                ),
                'title' => array(
                    'title' => __('Title', 'blockbee'),
                    'type' => 'text',
                    'description' => __('This controls the title which the user sees during checkout.', 'blockbee'),
                    'default' => __('Pay with BlockBee', 'blockbee'),
                    'desc_tip' => true,
                ),
                'description' => array(
                    'title' => __('Description', 'blockbee'),
                    'type' => 'textarea',
                    'default' => '',
                    'description' => __('Payment method description that the customer will see on your checkout', 'blockbee')
                ),
                'api_key' => array(
                    'title' => __('API Key', 'blockbee'),
                    'type' => 'text',
                    'default' => '',
                    'description' => sprintf(__('Insert here your BlockBee API Key. You can get one here: %1$s', 'blockbee'), '<a href="https://dash.blockbee.io/" target="_blank">https://dash.blockbee.io/</a>')
                ),
                'checkout_enabled' => array(
                    'title' => __('<span style="color: #c79a05;">(New)</span> Enable Checkout', 'blockbee'),
                    'type' => 'checkbox',
                    'default' => 'no',
                    'description' => __('By enabling this option, your users will be redirected to our secure Checkout page to complete their payment (<a href="https://pay.blockbee.io/payment/demo/" target="_blank">see demo</a>).<br/>You can configure the Checkout page settings in your BlockBee dashboard at <a href="https://dash.blockbee.io/settings/checkout/" target="_blank">https://dash.blockbee.io/settings/checkout/</a>.', 'blockbee'),
                ),
                'checkout_qr_address_only' => array(
                    'title' => __('Checkout QR Code', 'blockbee'),
                    'type' => 'checkbox',
                    'class' => 'checkout-only',
                    'label' => __('Show only the address QR code', 'blockbee'),
                    'description' => __('Hides the QR code with the amount on the Checkout page.', 'blockbee'),
                    'default' => 'no',
                ),
                'show_branding' => array(
                    'title' => esc_attr__('Show BlockBee branding', 'blockbee'),
                    'type' => 'checkbox',
                    'label' => esc_attr__('Show BlockBee logo and credits', 'blockbee'),
                    'default' => 'yes'
                ),
                'show_crypto_logos' => array(
                    'title' => __('Show crypto logos in checkout', 'blockbee'),
                    'type' => 'checkbox',
                    'label' => sprintf(__('Enable this to show the cryptocurrencies logos in the checkout %1$s %2$s Notice: %3$s It may break in some templates. Use at your own risk.', 'blockbee'), '<br/>', '<strong>', '</strong>'),
                    'default' => 'false',
                    'class' => 'checkout-dependent'
                ),
                'add_blockchain_fee' => array(
                    'title' => __('Add the blockchain fee to the order', 'blockbee'),
                    'type' => 'checkbox',
                    'class' => 'checkout-dependent',
                    'label' => __("This will add an estimation of the blockchain fee to the order value", 'blockbee'),
                    'default' => 'no',
                ),
                'tolerance' => array(
                    'title' => __('Payment tolerance (%)', 'blockbee'),
                    'type' => 'number',
                    'description' => __('Set the payment tolerance percentage to handle minor payment discrepancies. <strong>Recommended: 1% is the safest option to prevent payment failures when customers miss a decimal, make small errors, or when exchanges deduct withdrawal fees from the sent amount.</strong><br/><strong>Warning:</strong> This allows the system to accept underpayments. For example, with 5% tolerance on a $100 order, payments of $95 or more will be accepted as complete. <strong>Higher percentages may result in fund loss if customers underpay.</strong> Set to 0 to require exact payment amounts. Range: 0-10%.', 'blockbee'),
                    'default' => 0,
                    'placeholder' => '0',
                    'custom_attributes' => array(
                        'min' => '0',
                        'max' => '10',
                        'step' => '1',
                    ),
                    'class' => 'checkout-dependent'
                ),
                'fee_order_percentage' => array(
                    'title' => __('Service fee manager', 'blockbee'),
                    'type' => 'select',
                    'default' => '0',
                    'options' => array(
                        '0.05' => '5%',
                        '0.048' => '4.8%',
                        '0.045' => '4.5%',
                        '0.042' => '4.2%',
                        '0.04' => '4%',
                        '0.038' => '3.8%',
                        '0.035' => '3.5%',
                        '0.032' => '3.2%',
                        '0.03' => '3%',
                        '0.028' => '2.8%',
                        '0.025' => '2.5%',
                        '0.022' => '2.2%',
                        '0.02' => '2%',
                        '0.018' => '1.8%',
                        '0.015' => '1.5%',
                        '0.012' => '1.2%',
                        '0.01' => '1%',
                        '0.0090' => '0.90%',
                        '0.0085' => '0.85%',
                        '0.0080' => '0.80%',
                        '0.0075' => '0.75%',
                        '0.0070' => '0.70%',
                        '0.0065' => '0.65%',
                        '0.0060' => '0.60%',
                        '0.0055' => '0.55%',
                        '0.0050' => '0.50%',
                        '0.0040' => '0.40%',
                        '0.0030' => '0.30%',
                        '0.0025' => '0.25%',
                        '0' => '0%',
                    ),
                    'description' => sprintf(__('Set the BlockBee service fee you want to charge the costumer. %1$s %2$s Note: %3$s Fee you want to charge your costumers (to cover BlockBee\'s fees fully or partially).', 'blockbee'), '<br/>', '<strong>', '</strong>')
                ),
                'qrcode_size' => array(
                    'title' => __('QR Code size', 'blockbee'),
                    'type' => 'number',
                    'default' => 300,
                    'description' => __('QR code image size.', 'blockbee'),
                    'class' => 'checkout-dependent'
                ),
                'qrcode_setting' => array(
                    'title' => __('QR Code to show', 'blockbee'),
                    'type' => 'select',
                    'default' => 'without_amount',
                    'class' => 'checkout-dependent',
                    'options' => array(
                        'without_amount' => __('Both, address-only first', 'blockbee'),
                        'amount' => __('Both, with amount first', 'blockbee'),
                        'hide_amount' => __('Address-only QR', 'blockbee'),
                        'hide_without_amount' => __('QR with amount only', 'blockbee'),
                    ),
                    'description' => __('Select how you want to show the QR Code to the user. Either select a default to show first, or hide one of them.', 'blockbee')
                ),
                'color_scheme' => array(
                    'title' => __('Color Scheme', 'blockbee'),
                    'type' => 'select',
                    'default' => 'light',
                    'class' => 'checkout-dependent',
                    'description' => __('Selects the color scheme of the plugin to match your website (Light, Dark and Auto to automatically detect it).', 'blockbee'),
                    'options' => array(
                        'light' => __('Light', 'blockbee'),
                        'dark' => __('Dark', 'blockbee'),
                        'auto' => __('Auto', 'blockbee'),
                    ),
                ),
                'refresh_value_interval' => array(
                    'title' => __('Refresh converted value', 'blockbee'),
                    'type' => 'select',
                    'default' => '300',
                    'class' => 'checkout-dependent',
                    'options' => array(
                        '300' => __('Every 5 Minutes', 'blockbee'),
                        '600' => __('Every 10 Minutes', 'blockbee'),
                        '900' => __('Every 15 Minutes', 'blockbee'),
                        '1800' => __('Every 30 Minutes', 'blockbee'),
                        '2700' => __('Every 45 Minutes', 'blockbee'),
                        '3600' => __('Every 60 Minutes', 'blockbee'),
                        '0' => __('Never', 'blockbee'),
                    ),
                    'description' => sprintf(__('The system will automatically update the conversion value of the invoices (with real-time data), every X minutes. %1$s This feature is helpful whenever a customer takes long time to pay a generated invoice and the selected crypto a volatile coin/token (not stable coin). %1$s %4$s Warning: %3$s Setting this setting to none might create conversion issues, as we advise you to keep it at 5 minutes. %3$s', 'blockbee'), '<br/>', '<strong>', '</strong>', '<strong style="color: #f44336;">'),
                ),
                'order_cancellation_timeout' => array(
                    'title' => __('Order cancellation timeout', 'blockbee'),
                    'type' => 'select',
                    'default' => '3600',
                    'options' => array(
                        '3600' => __('1 Hour', 'blockbee'),
                        '21600' => __('6 Hours', 'blockbee'),
                        '43200' => __('12 Hours', 'blockbee'),
                        '64800' => __('18 Hours', 'blockbee'),
                        '86400' => __('24 Hours', 'blockbee'),
                        '0' => __('Never', 'blockbee'),
                    ),
                    'description' => sprintf(__('Set how long customers have to pay for an order. %1$s When the time runs out, the order is marked as "Cancelled" and any payments are ignored. %1$s %2$s Notice: %3$s Funds sent to the generated address are still forwarded to you. %1$s %4$s Warning: %3$s We do not recommend a timeout longer than 1 hour.', 'blockbee'), '<br/>', '<strong>', '</strong>', '<strong style="color: #f44336;">')
                        . '<br/>' . esc_html__('A partly paid order is not cancelled: its price stops updating and it waits for your review. With "Never", customers can wait for a better rate before paying the rest, at your own risk.', 'blockbee'),
                ),
                'virtual_complete' => array(
                    'title' => __('Completed status for virtual products', 'blockbee'),
                    'type' => 'checkbox',
                    'label' => sprintf(__('When this setting is enabled, the plugin will mark the order as "completed" then payment is received. %1$s Only for virtual products %2$s.', 'blockbee'), '<strong>', '</strong>'),
                    'default' => 'no'
                ),
                'coins' => array(
                    'title' => __('Accepted cryptocurrencies', 'blockbee'),
                    'type' => 'multiselect',
                    'default' => '',
                    'css' => 'height: 300px;',
                    'class' => 'checkout-dependent',
                    'options' => $coin_options,
                    'description' => __("Select which coins do you wish to accept. CTRL + click to select multiple. Addresses must be set on the dashboard.", 'blockbee'),
                ),
                'disable_conversion' => array(
                    'title' => __('Disable price conversion', 'blockbee'),
                    'type' => 'checkbox',
                    'label' => sprintf(__('%2$s Attention: This option will disable the price conversion for ALL cryptocurrencies! %3$s %1$s If you check this, pricing will not be converted from the currency of your shop to the cryptocurrency selected by the user, and users will be requested to pay the same value as shown on your shop, regardless of the cryptocurrency selected', 'blockbee'), '<br/>', '<strong>', '</strong>'),
                    'default' => 'no',
                    'class' => 'checkout-dependent'
                ),
            );
        }
    }

    function needs_setup()
    {
        if (empty($this->coins) || !is_array($this->coins)) {
            return true;
        }

        foreach ($this->coins as $val) {
            if (!empty($this->{$val . '_address'})) {
                return false;
            }
        }

        return true;
    }

    public function get_icon()
    {
        $icon = $this->show_branding ? '<img style="position:relative" width="120" src="' . esc_url(BLOCKBEE_PLUGIN_URL) . 'static/files/blockbee_logo.png' . '" alt="' . esc_attr($this->get_title()) . '" />' : '';

        return apply_filters('woocommerce_gateway_icon', $icon, $this->id);
    }

    function payment_fields() {
        try {
            $load_coins = self::load_coins();
        } catch (Exception $e) {
            ?>
            <div class="woocommerce-error">
                <?php echo __('Sorry, there has been an error.', 'woocommerce'); ?>
            </div>
            <?php
            return;
        }

        $has_picker = !$this->checkout_enabled && !empty($this->coins) && is_array($this->coins);
        $rendered_coins = [];
        if ($has_picker && !empty($this->api_key) && is_array($load_coins)) {
            foreach ($this->coins as $val) {
                if (!isset($load_coins[$val]) || !is_array($load_coins[$val])) {
                    continue;
                }
                $rendered_coins[$val] = $load_coins[$val];
            }
        }

        $selected = (function_exists('WC') && WC() && WC()->session) ? (string) WC()->session->get('blockbee_coin') : '';
        $show_logos = (bool) $this->show_crypto_logos;
        $selected_logo = '';
        if ($show_logos && $selected !== '' && isset($rendered_coins[$selected]['logo'])) {
            $selected_logo = esc_url($rendered_coins[$selected]['logo']);
        }

        $is_order_pay = function_exists('is_checkout_pay_page') && is_checkout_pay_page();
        if ($has_picker) {
            $this->enqueue_picker_style();
            if (!$is_order_pay || $show_logos) {
                $this->enqueue_checkout_script();
            }
        } elseif ($this->has_checkout_fee() && !$is_order_pay) {
            $this->enqueue_checkout_script();
        }
        ?>
        <div class="form-row form-row-wide blockbee-payment-selection">
            <p class="blockbee-picker-description"><?php echo esc_html($this->description); ?></p>
            <?php
            if ($has_picker) {
                $wrap_classes = 'blockbee-coin-select-wrap';
                if ($show_logos) {
                    $wrap_classes .= ' has-logos';
                    if ($selected_logo !== '') {
                        $wrap_classes .= ' has-selected-logo';
                    }
                }
                ?>
                <ul class="blockbee-coin-list">
                    <li>
                        <label class="blockbee-sr-only" for="payment_blockbee_coin">
                            <?php echo esc_html__('Please select a Cryptocurrency', 'blockbee'); ?>
                        </label>
                        <div class="<?php echo esc_attr($wrap_classes); ?>"<?php echo $show_logos ? ' data-show-logos="1"' : ''; ?>>
                            <?php if ($show_logos) : ?>
                                <span class="blockbee-coin-preview" aria-hidden="true"<?php echo $selected_logo === '' ? ' hidden' : ''; ?>>
                                    <img class="blockbee-coin-preview-img"<?php echo $selected_logo !== '' ? ' src="' . esc_url($selected_logo) . '"' : ''; ?> alt="" width="20" height="20" />
                                </span>
                            <?php endif; ?>
                            <select name="blockbee_coin" id="payment_blockbee_coin" class="input-control blockbee-coin-select">
                                <option value="none"<?php selected($selected === '' || $selected === 'none', true); ?>><?php echo esc_html__('Please select a Cryptocurrency', 'blockbee'); ?></option>
                                <?php
                                foreach ($rendered_coins as $val => $coin_data) {
                                    $logo_url = isset($coin_data['logo']) ? esc_url($coin_data['logo']) : '';
                                    $crypto_name = isset($coin_data['name']) ? (string) $coin_data['name'] : strtoupper((string) $val);
                                    $option_label = __('Pay with', 'blockbee') . ' ' . $crypto_name;
                                    ?>
                                    <option<?php echo ($show_logos && $logo_url !== '') ? ' data-image="' . $logo_url . '"' : ''; ?> value="<?php echo esc_attr($val); ?>"<?php selected($selected, $val); ?>><?php echo esc_html($option_label); ?></option>
                                    <?php
                                }
                                ?>
                            </select>
                        </div>
                    </li>
                </ul>
                <?php
            }
            ?>
        </div>
        <?php
    }

    function validate_fields()
    {
        if ($this->checkout_enabled) {
            return true;
        }

        $load_coins = self::load_coins();
        return array_key_exists(sanitize_text_field($_POST['blockbee_coin'] ?? ''), $load_coins);
    }

    function process_payment($order_id)
    {
        global $woocommerce;

        $checkout_enabled = $this->checkout_enabled;

        if (!$checkout_enabled) {
            # Only check the user selection if Checkout option is disabled.
            $selected = sanitize_text_field($_POST['blockbee_coin'] ?? '');

            if ($selected === 'none' || $selected === '') {
                wc_add_notice(__('Payment error: ', 'woocommerce') . ' ' . __('Please choose a cryptocurrency', 'blockbee'), 'error');

                return null;
            }

            // Whitelist the submitted coin. validate_fields() only runs on the
            // classic checkout; the Blocks/Store-API path reaches process_payment
            // directly, so this is the single server-side check covering both flows
            // before $selected is used as a dynamic property and in outbound API URLs.
            if (!array_key_exists($selected, self::load_coins())) {
                wc_add_notice(__('Payment error: ', 'woocommerce') . ' ' . __('Please choose a cryptocurrency', 'blockbee'), 'error');

                return null;
            }
        }

        $apikey = $this->api_key;

        $nonce = $this->generate_nonce();

        if (!empty($apikey)) {
            $callback_url = add_query_arg(array(
                'wc-api' => 'WC_Gateway_BlockBee',
                'wc_api_type' => $this->checkout_enabled ? 'checkout': "custom_api",
                'order_id' => $order_id,
                'nonce' => $nonce,
            ), trailingslashit(home_url('')));

            try {
                $order = new \WC_Order($order_id);
                $currency = $order->get_currency() ?: get_woocommerce_currency();

                $total = $order->get_total('edit');

                if (in_array('woocommerce-subscriptions/woocommerce-subscriptions.php', apply_filters('active_plugins', get_option('active_plugins')))) {
                    if (wcs_order_contains_subscription($order_id)) {
                        if ($total === 0) {
                            $order->add_meta_data('blockbee_currency', $selected);
                            $order->save_meta_data();
                            $order->payment_complete();
                            $woocommerce->cart->empty_cart();

                            return array(
                                'result' => 'success',
                                'redirect' => $this->get_return_url($order)
                            );
                        }
                    }
                }

                // If Checkout is enabled flow is simpler, yet different
                if ($checkout_enabled) {
                    $api = new \BlockBee\Utils\Api(null, $apikey, $callback_url, []);

                    $payment= $api->payment_request(
                        $this->get_return_url($order),
                        $total,
                        $currency,
                        __( 'Order', 'woocommerce' ) . ' #' . $order_id,
                        (int) $this->order_cancellation_timeout
                    );

                    if (empty($payment)) {
                        wc_add_notice(__('Payment error:', 'woocommerce') . ' ' . __('There was an error with the payment. Please try again.', 'blockbee'));
                        return null;
                    }

                    $payment_url = $payment->payment_url;

                    // Ask the Checkout page for the address-only QR.
                    if ($this->get_option('checkout_qr_address_only') === 'yes') {
                        $payment_url = add_query_arg('qr_value', '0', $payment_url);
                    }

                    $this->clear_last_attempt($order);
                    $order->add_meta_data('blockbee_version', BLOCKBEE_PLUGIN_VERSION);
                    $order->add_meta_data('blockbee_checkout', 'true');
                    $order->update_meta_data('blockbee_started_at', time());
                    $order->add_meta_data('blockbee_timeout', (int)$this->order_cancellation_timeout);
                    $order->add_meta_data('blockbee_php_version', PHP_VERSION);
                    $order->add_meta_data('blockbee_success_token', $payment->success_token);
                    $order->add_meta_data('blockbee_payment_url', $payment_url);
                    $order->add_meta_data('blockbee_payment_id', $payment->payment_id);

                    $order->save_meta_data();

                    $order->update_status('on-hold', __('Awaiting payment', 'blockbee'));
                    $woocommerce->cart->empty_cart();

                    return array(
                        'result' => 'success',
                        'redirect' => $payment_url
                    );
                }

                // The blockchain fee was estimated from the session coin during
                // cart calculation; re-assert it here for the coin actually being
                // charged so a mismatched session coin cannot underpay it (P2).
                $this->reconcile_blockchain_fee($order, $selected);

                $total = $order->get_total('edit');

                $load_coins = self::load_coins();

                $info = \BlockBee\Utils\Api::get_info($selected);
                $min_tx = (is_object($info) && isset($info->minimum_transaction_coin))
                    ? self::positive_amount($info->minimum_transaction_coin)
                    : null;

                $crypto_total = self::positive_amount(\BlockBee\Utils\Api::get_conversion($currency, $selected, $total, $this->disable_conversion));

                // Refuse the order when the minimum or the quote is missing. A
                // loose `null < ""` check let such orders through with an empty
                // total, which later counted as zero.
                if ($min_tx === null || $crypto_total === null) {
                    wc_add_notice(__('Payment error:', 'woocommerce') . ' ' . __('There was an error with the payment. Please try again.', 'blockbee'), 'error');

                    return null;
                }

                if (bccomp($crypto_total, $min_tx, 8) < 0) {
                    wc_add_notice(__('Payment error:', 'woocommerce') . ' ' . __('Value too low, for the selected cryptocurrency. Please select other or contact the merchant.', 'blockbee') . strtoupper($selected), 'error');
                    return null;
                }

                $api = new \BlockBee\Utils\Api($selected, $apikey, $callback_url, [], true);

                $addr_in = $api->get_address();

                if (empty($addr_in)) {
                    wc_add_notice(__('Payment error:', 'woocommerce') . ' ' . __('There was an error with the payment. Please try again.', 'blockbee'));

                    return null;
                }

                $qr_code_data_value = \BlockBee\Utils\Api::get_static_qrcode($addr_in, $selected, $crypto_total, $apikey, $this->qrcode_size);
                $qr_code_data = \BlockBee\Utils\Api::get_static_qrcode($addr_in, $selected, '', $apikey, $this->qrcode_size);

                $this->clear_last_attempt($order);
                $order->add_meta_data('blockbee_version', BLOCKBEE_PLUGIN_VERSION);
                $order->add_meta_data('blockbee_checkout', 'false');
                $order->add_meta_data('blockbee_php_version', PHP_VERSION);
                $order->add_meta_data('blockbee_nonce', $nonce);
                $order->add_meta_data('blockbee_address', $addr_in);
                $order->add_meta_data('blockbee_total', \BlockBee\Utils\Helper::sig_fig($crypto_total, 8));
                $order->add_meta_data('blockbee_order_total', $total);
                $order->add_meta_data('blockbee_total_fiat', $total);
                $order->add_meta_data('blockbee_currency', $selected);
                $order->add_meta_data('blockbee_qr_code_value', $qr_code_data_value['qr_code']);
                $order->add_meta_data('blockbee_qr_code', $qr_code_data['qr_code']);
                $order->add_meta_data('blockbee_last_price_update', time());
                $order->update_meta_data('blockbee_started_at', time());
                $order->add_meta_data('blockbee_timeout', (int)$this->order_cancellation_timeout);
                $order->add_meta_data('blockbee_cancelled', '0');
                $order->add_meta_data('blockbee_min', $min_tx);
                $order->add_meta_data('blockbee_history', json_encode([]));
                $order->add_meta_data('blockbee_tolerance', $this->tolerance);
                $order->add_meta_data('blockbee_callback_url', $callback_url);
                $order->add_meta_data('blockbee_last_checked', $order->get_date_created()->getTimestamp());
                $order->save_meta_data();

                // Each coin is ['name' => ..., 'logo' => ...]; fall back to the ticker.
                $coin_name = isset($load_coins[$selected]['name']) ? $load_coins[$selected]['name'] : strtoupper($selected);

                $order->update_status('on-hold', __('Awaiting payment', 'blockbee') . ': ' . $coin_name);
                $woocommerce->cart->empty_cart();

                return array(
                    'result' => 'success',
                    'redirect' => $this->get_return_url($order) . '#blockbee_payment_section' // hash so it goes directly into the payment form
                );
            } catch (Exception $e) {
                wc_add_notice(__('Payment error:', 'blockbee') . 'Unknown coin', 'error');

                return null;
            }
        }

        wc_add_notice(__('Payment error:', 'woocommerce') . __('Payment could not be processed, please try again', 'blockbee'), 'error');

        return null;
    }

    /**
     * Drops what an earlier attempt to pay this order left on it. get_meta()
     * returns the oldest value, so the new address, nonce and total would be
     * ignored, and with them the new payment. The order notes keep the payments
     * already received.
     */
    private function clear_last_attempt($order)
    {
        // A payment to an earlier address may still come in: keep what identifies it.
        $old = json_decode((string)$order->get_meta('blockbee_old_nonces'), true) ?: [];
        $keys = [];

        // Collect values before deleting: delete_meta_data() clears every row
        // of the same key in place, which would hide duplicate rows still ahead
        // in the loop.
        foreach ($order->get_meta_data() as $meta) {
            // 'blockbee_paid' only records that the renewal email was sent.
            if (strpos((string)$meta->key, 'blockbee_') !== 0 || $meta->key === 'blockbee_paid') {
                continue;
            }

            if (in_array($meta->key, ['blockbee_nonce', 'blockbee_success_token'], true) && (string)$meta->value !== '') {
                $old[] = (string)$meta->value;
            }

            $keys[$meta->key] = true;
        }

        foreach (array_keys($keys) as $key) {
            $order->delete_meta_data($key);
        }

        if ($old) {
            $order->add_meta_data('blockbee_old_nonces', json_encode(array_values(array_unique($old))));
        }
    }

    /**
     * Whether a callback belongs to an earlier attempt to pay this order.
     */
    private function is_old_attempt($order, $nonce)
    {
        return $nonce !== '' && in_array($nonce, json_decode((string)$order->get_meta('blockbee_old_nonces'), true) ?: [], true);
    }

    /**
     * Tells the store owner, once per transaction, about money that came in but
     * doesn't count towards the order.
     */
    private function note_uncounted_payment($order, $text, $amount, $coin, $txid)
    {
        $txid = (string)$txid;
        $noted = json_decode((string)$order->get_meta('blockbee_late_txid'), true) ?: [];

        if (in_array($txid, $noted, true)) {
            return;
        }

        $order->add_order_note($text . ' ' . $amount . ' ' . strtoupper((string)$coin) . '. TXID: ' . $txid, false);
        $noted[] = $txid;
        $order->update_meta_data('blockbee_late_txid', json_encode($noted));
        $order->save_meta_data();
    }

    function validate_payment()
    {
        $data = \BlockBee\Utils\Api::process_callback($_GET);

        if (!$this->verify_signature($_SERVER)) {
            die('Sig not valid');
        }

        // Serialize concurrent callbacks for the same order so the
        // read-modify-write on blockbee_history / blockbee_total cannot race
        // and clobber a payment record. The named lock is released
        // automatically when this request ends (every exit below is a die(),
        // which closes the DB connection and releases the lock).
        global $wpdb;
        $lock_name = 'blockbee_order_' . (int) $data['order_id'];
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 10));

        // '0' = timed out behind another callback for this order. Confirmed
        // callbacks get a 503 so the provider re-sends them. Pending ones carry
        // on as before: they are never re-sent, and a 503 would lose their
        // history entry. NULL (no lock function, e.g. a non-MySQL database
        // layer) also keeps the old behaviour. Hosted-checkout IPNs carry no
        // 'pending' key, so they count as confirmed.
        if ((string) $locked === '0' && (int) ($data['pending'] ?? 0) === 0) {
            status_header(503);
            die('*retry*');
        }

        $order = new \WC_Order($data['order_id']);

        $type = $data['wc_api_type'] ?? null;

        if ($type === 'checkout'){
            $saved_success_token = (string) $order->get_meta('blockbee_success_token');
            $given_success_token = isset($data['success_token']) ? (string) $data['success_token'] : '';
            if ($this->is_old_attempt($order, $given_success_token)) {
                $this->note_uncounted_payment($order, __('A payment was sent to the address of an earlier attempt to pay this order, so it was not counted. Please review it.', 'blockbee'), $data['paid_amount'], $data['paid_coin'], $data['txid']);

                die('*ok*');
            }

            // If success token provided in IPN isn't the same as the one stored locally will just die here.
            // Reject when the order has no stored token so an empty/absent token can never match.
            if ($order->get_meta('blockbee_expired') === '1'
                || $saved_success_token === '' || !hash_equals($saved_success_token, $given_success_token)) {
                die('*ok*');
            }

            $known_txid = (string) $order->get_meta('blockbee_txids');
            if ($order->is_paid() || (!$order->has_status('cancelled') && self::was_paid($order) && $known_txid !== '')) {
                $txid = (string) ($data['txid'] ?? '');
                if ($txid !== $known_txid) {
                    $this->note_uncounted_payment(
                        $order,
                        __('A payment was confirmed after this order was already paid. Please review it.', 'blockbee'),
                        $data['paid_amount'] ?? '',
                        $data['paid_coin'] ?? '',
                        $txid
                    );
                }

                die('*ok*');
            }

            if ($order->get_status() === 'cancelled') {
                // Checkout only reports a payment once it confirms, which can be
                // after this plugin cancelled the order for lack of payment.
                // Don't drop it: record it and let the store owner decide.
                if ($order->get_meta('blockbee_cancelled') === '1') {
                    $this->review_late_checkout($data, $order);
                } else {
                    // The store cancelled it, so it stays cancelled.
                    $this->note_uncounted_payment($order, __('A payment was confirmed after this order was cancelled. Please review it.', 'blockbee'), $data['paid_amount'], $data['paid_coin'], $data['txid']);
                }

                die('*ok*');
            }

            $this->process_checkout_ipn($data, $order);
            return;
        }

        $expected_nonce = (string) $order->get_meta('blockbee_nonce');
        $given_nonce = isset($data['nonce']) ? (string) $data['nonce'] : '';

        if ($this->is_old_attempt($order, $given_nonce)) {
            if ((int) ($data['pending'] ?? 0) === 0) {
                $this->note_uncounted_payment($order, __('A payment was sent to the address of an earlier attempt to pay this order, so it was not counted. Please review it.', 'blockbee'), $data['value_coin'], $data['coin'], $data['txid_in']);
            }

            die("*ok*");
        }

        // Constant-time compare; reject when the order has no stored nonce so
        // an empty/absent nonce can never satisfy a loose comparison.
        if ($expected_nonce === '' || !hash_equals($expected_nonce, $given_nonce)) {
            die("*ok*");
        }

        if ($order->is_paid()) {
            $history = json_decode((string) $order->get_meta('blockbee_history'), true) ?: [];
            $uuid = isset($data['uuid']) ? (string) $data['uuid'] : '';
            $known_confirmed = $uuid !== '' && !empty($history[$uuid]) && (int) ($history[$uuid]['pending'] ?? 1) === 0;

            if ((int) ($data['pending'] ?? 0) === 0 && !$known_confirmed) {
                $this->note_uncounted_payment($order, __('A payment was confirmed after this order was already paid. Please review it.', 'blockbee'), $data['value_coin'], $data['coin'], $data['txid_in']);
            }

            die("*ok*");
        }

        if ($order->get_status() === 'cancelled') {
            // The order stays cancelled, but the store owner must know that
            // money came in.
            if ((int) ($data['pending'] ?? 0) === 0) {
                $this->note_uncounted_payment($order, __('A payment was confirmed after this order was cancelled. Please review it.', 'blockbee'), $data['value_coin'], $data['coin'], $data['txid_in']);
            }

            die("*ok*");
        }

        $order->update_meta_data('blockbee_last_checked', time());
        $order->save_meta_data();

        // Actually process the callback data
        $this->process_callback_data($data, $order);
    }

    static function load_pubkey() {
        $transient = get_transient('blockbee_pubkey');

        if (!empty($transient)) {
            $pubkey = $transient;
        } else {
            $pubkey = \BlockBee\Utils\Api::get_pubkey();
            set_transient('blockbee_pubkey', $pubkey, 86400);

            if (empty($pubkey)) {
                throw new Exception('Failed fetching the pubkey.');
            }
        }

        return $pubkey;
    }

    function verify_signature($server) {
        $pubkey = $this->load_pubkey();

        if (empty($pubkey) || !array_key_exists('HTTP_X_CA_SIGNATURE', $server)) {
            return false;
        }

        $signature = base64_decode($server['HTTP_X_CA_SIGNATURE'], true);

        if ($signature === false) {
            return false;
        }

        $algo = OPENSSL_ALGO_SHA256;

        $home_url = home_url('');

        $data = "$home_url$server[REQUEST_URI]";

        // openssl_verify() returns 1 (valid), 0 (invalid) or -1 (error).
        // Only 1 is a valid signature; 0 and -1 must both fail closed.
        // NOTE: never cast to (bool) here — (bool)(-1) === true would treat
        // a verification error as a valid signature.
        return openssl_verify($data, $signature, $pubkey, $algo) === 1;
    }

    function order_status()
    {
        $order_id = absint($_REQUEST['order_id'] ?? 0);
        $order_key = isset($_REQUEST['key']) ? sanitize_text_field(wp_unslash($_REQUEST['key'])) : '';

        $order = $order_id ? wc_get_order($order_id) : false;

        // This endpoint is unauthenticated (nopriv). Require the order key from
        // the customer's order-received URL as proof of ownership so it cannot
        // be used to enumerate and read arbitrary orders' payment data or to
        // force refresh_value() writes / outbound API calls on other orders.
        // Nor may it touch an order that was moved to another payment method.
        if (!$order instanceof \WC_Order || $order->get_payment_method() !== $this->id
            || $order_key === '' || !hash_equals((string) $order->get_order_key(), $order_key)) {
            echo json_encode(['status' => 'error', 'error' => 'Not a valid order_id']);
            die();
        }

        // Set while a callback holds the order: it may be paying it right now.
        $busy = false;

        try {
            $counter_calc = (int)$order->get_meta('blockbee_last_price_update') + (int)$this->refresh_value_interval - time();

            if (!$order->is_paid()) {
                $updated = $this->refresh_value($order);

                if ($updated) {
                    $order = $this->fresh_order($order_id) ?: new \WC_Order($order_id);
                    $counter_calc = (int)$order->get_meta('blockbee_last_price_update') + (int)$this->refresh_value_interval - time();
                }

                if ($this->settle_from_poll($order)) {
                    $order = wc_get_order($order_id);
                }

                // The page stops checking once the time to pay runs out, so cancel
                // here instead of waiting for the cron job.
                if ($this->is_expired($order)) {
                    $busy = !$this->expire_order($order_id);
                    $order = $this->fresh_order($order_id) ?: $order;
                }
            }

            $showMinFee = 0;

            $history = json_decode($order->get_meta('blockbee_history'), true);

            $blockbee_total = $order->get_meta('blockbee_total');
            $order_total = $order->get_total('edit');

            $calc = $this->calc_order($history, $blockbee_total, $order_total);

            $already_paid = $calc['already_paid'];
            $already_paid_fiat = $calc['already_paid_fiat'];

            $min_tx = (float)$order->get_meta('blockbee_min');

            $remaining_pending = $calc['remaining_pending'];
            $remaining_fiat = $calc['remaining_fiat'];

            $blockbee_pending = 0;

            // Payments that came after the time limit don't count here.
            $due = $this->calc_in_time($order);
            $covered = $due !== null ? $due['remaining_pending'] <= 0 : $remaining_pending <= 0;
            $expired = !$busy && $this->is_expired($order);
            $cancelled = $order->has_status(['cancelled', 'refunded', 'failed']);

            if ($covered && !$expired && !$cancelled && !$order->is_paid() && !empty($history)) {
                $blockbee_pending = 1;
            }

            if ($remaining_pending <= $min_tx && $remaining_pending > 0 && !$blockbee_pending) {
                $remaining_pending = $min_tx;
                $showMinFee = 1;
            }

            // Match the crypto amount shown on the page at the current rate.
            if ((float)$blockbee_total > 0) {
                $remaining_fiat = round((float)$order_total * (float)$remaining_pending / (float)$blockbee_total, wc_get_price_decimals());
            }

            $data = [
                'is_paid' => $order->is_paid(),
                'is_pending' => $blockbee_pending,
                'prompt_order_eligible' => $order->has_status(array('pending', 'on-hold')) && (float)$order_total > 0,
                'qr_code_value' => $order->get_meta('blockbee_qr_code_value'),
                'cancelled' => $cancelled ? 1 : 0,
                'expired' => $expired ? 1 : 0,
                'expired_message' => self::expired_message(),
                'coin' => strtoupper($order->get_meta('blockbee_currency')),
                'show_min_fee' => $showMinFee,
                'order_history' => json_decode($order->get_meta('blockbee_history'), true),
                'counter' => (string) max(0, $counter_calc),
                'crypto_total' => (float)$blockbee_total,
                'already_paid' => $already_paid,
                'remaining' => $remaining_pending <= 0 ? 0 : $remaining_pending,
                'fiat_remaining' => $remaining_fiat <= 0 ? 0 : $remaining_fiat,
                'already_paid_fiat' => $already_paid_fiat <= 0 ? 0 : $already_paid_fiat,
                'fiat_symbol' => get_woocommerce_currency_symbol($order->get_currency()),
            ];

            echo json_encode($data);
            die();

        } catch (Exception $e) {
            //
        }

        echo json_encode(['status' => 'error', 'error' => 'Not a valid order_id']);
        die();
    }

    /**
     * Earliest UTC timestamp reported in a callback's logs, or null if unreadable.
     * Logs arrive newest first in d/m/Y H:i:s UTC.
     */
    private static function log_first_seen($logs)
    {
        $oldest = end($logs);
        $dt = \DateTimeImmutable::createFromFormat('!d/m/Y H:i:s', (string)($oldest->timestamp ?? ''), new \DateTimeZone('UTC'));

        return $dt ? $dt->getTimestamp() : null;
    }

    function validate_logs()
    {
        check_ajax_referer('blockbee_validate_logs');

        if (!current_user_can('edit_shop_orders')) {
            wp_send_json_error('forbidden', 403);
        }

        $order_id = absint($_REQUEST['order_id'] ?? 0);
        $order = $order_id ? wc_get_order($order_id) : false;

        if (!$order) {
            wp_send_json_error('invalid order', 404);
        }

        // Custom-API orders store the string 'false', and (bool)'false' is true,
        // so compare against 'true' as the payment-link code does.
        $type = $order->get_meta('blockbee_checkout') === 'true' ? 'checkout' : 'custom_api';

        $order->update_meta_data('blockbee_last_checked', time());
        $order->save_meta_data();

        try {
            $shop_cancelled = $order->get_status() === 'cancelled' && $order->get_meta('blockbee_cancelled') !== '1';

            if ($type === 'checkout') {
                // Already paid or refunded, or a payment is already noted and waits for review.
                if ($order->is_paid() || $order->has_status('refunded') || $order->get_meta('blockbee_expired') === '1') {
                    die();
                }

                $logs = \BlockBee\Utils\Api::payment_logs($order->get_meta(('blockbee_payment_id')), $this->api_key);

                if ($logs === null) {
                    wp_send_json_error(__('The payments could not be checked. Please try again. If it keeps failing, check the plugin settings.', 'blockbee'));
                }

                if ($logs) {
                    $known_txid = (string)$order->get_meta('blockbee_txids');
                    $held = !$shop_cancelled && self::was_paid($order) && $known_txid !== '';
                    if ($shop_cancelled || $held) {
                        $note = $held
                            ? __('A payment was confirmed after this order was already paid. Please review it.', 'blockbee')
                            : __('A payment was confirmed after this order was cancelled. Please review it.', 'blockbee');
                        foreach ($logs as $log) {
                            if (empty($log->payload)) {
                                continue;
                            }
                            $payload = (array) $log->payload;
                            $txid = (string)($payload['txid'] ?? '');
                            if ($known_txid !== '' && $txid === $known_txid) {
                                continue;
                            }
                            $this->note_uncounted_payment(
                                $order,
                                $note,
                                $payload['paid_amount'] ?? '',
                                $payload['paid_coin'] ?? '',
                                $txid
                            );
                        }
                    } else {
                        $payload = (array) $logs[0]->payload;
                        $this->process_checkout_ipn($payload, $order);
                    }
                }
            } else {
                $callbacks = \BlockBee\Utils\Api::check_logs($order->get_meta('blockbee_callback_url'), $order->get_meta('blockbee_currency'), $this->api_key);

                if ($callbacks === false) {
                    wp_send_json_error(__('The payments could not be checked. Please try again. If it keeps failing, check the plugin settings.', 'blockbee'));
                }

                if ($callbacks) {
                    foreach ($callbacks as $callback) {
                        $logs = $callback->logs ?? [];
                        if (empty($logs) || empty($logs[0]->request_url)) {
                            continue;
                        }

                        $request_url = parse_url($logs[0]->request_url);
                        parse_str($request_url['query'] ?? '', $data);

                        // Read the history afresh: the previous replay may have changed it.
                        $history = json_decode($order->get_meta('blockbee_history'), true) ?: [];
                        $uuid = $data['uuid'] ?? '';

                        if ($shop_cancelled) {
                            $known_confirmed = $uuid !== '' && !empty($history[$uuid]) && (int)($history[$uuid]['pending'] ?? 1) === 0;
                            if ((int)($data['pending'] ?? 0) === 0 && !$known_confirmed) {
                                $this->note_uncounted_payment(
                                    $order,
                                    __('A payment was confirmed after this order was cancelled. Please review it.', 'blockbee'),
                                    $data['value_coin'] ?? '',
                                    $data['coin'] ?? '',
                                    $data['txid_in'] ?? ''
                                );
                            }
                            continue;
                        }

                        // Replay new payments and every confirmed one. A confirmed
                        // payment can be recorded without the order completing (its
                        // total was unavailable, or the callback crashed), and a
                        // replay is safe: notes are matched by TXID. Skip a pending
                        // log for a payment already recorded, so a replay never
                        // marks a confirmed payment as pending again.
                        if ($uuid !== '' && (empty($history[$uuid]) || (int)($data['pending'] ?? 0) === 0)) {
                            $this->process_callback_data($data, $order, true, self::log_first_seen($logs));
                        }
                    }
                }
            }

            die();
        } catch (Exception $e) {
            //
        }
        die();
    }

    private function review_late_checkout($data, $order, $note = null)
    {
        if ($note === null) {
            $note = __('This payment was confirmed after the order was cancelled for lack of payment. Please review it.', 'blockbee');
        }

        $order->add_order_note(
            '[CONFIRMED] ' . __('User sent a payment of', 'blockbee') . ' ' .
            $data['paid_amount'] . ' ' . $data['paid_coin'] .
            '. TXID(s): ' . $data['txid']
        );
        $order->update_meta_data('blockbee_address', $data['address'] ?? '');
        $order->update_meta_data('blockbee_currency', $data['paid_coin'] ?? '');
        $order->update_meta_data('blockbee_currency_amount', $data['paid_amount'] ?? '');
        $order->update_meta_data('blockbee_txids', $data['txid']);
        $order->update_meta_data('blockbee_cancelled', '0');
        $order->update_meta_data('blockbee_expired', '1');
        $order->save();

        // update_status() writes no note when the order is already on hold.
        if ($order->has_status('on-hold')) {
            $order->add_order_note($note, false);
        } else {
            $order->update_status('on-hold', $note);
        }
    }

    function process_checkout_ipn($data, $order) {
        $link_value = self::positive_amount($data['value'] ?? null);
        $order_total = self::positive_amount($order->get_total('edit'));

        // Hosted Checkout keeps the original link amount, so if the order total
        // was raised since, leave it on hold for the store owner to review.
        if ($link_value !== null && $order_total !== null && bccomp($order_total, $link_value, 8) > 0) {
            $this->review_late_checkout(
                $data,
                $order,
                __('The order total was raised after the Checkout page was created, so this payment doesn\'t cover it. Please review it.', 'blockbee')
            );
            die('*ok*');
        }

        $order->add_order_note(
            '[CONFIRMED] ' . __('User sent a payment of', 'blockbee') . ' ' .
            $data['paid_amount'] . ' ' . $data['paid_coin'] .
            '. TXID(s): ' . $data['txid']
        );

        $order->update_meta_data('blockbee_address', $data['address']);
        $order->update_meta_data('blockbee_txids', $data['txid']);
        $order->update_meta_data('blockbee_cancelled', '0');
        $order->update_meta_data('blockbee_fiat_currency', $data['currency']);
        $order->update_meta_data('blockbee_exchange_rate', $data['exchange_rate']);
        $order->update_meta_data('blockbee_currency', $data['paid_coin']);
        $order->update_meta_data('blockbee_currency_amount', $data['paid_amount']);
        $order->save_meta_data();

        if (self::is_held($order)) {
            $order->add_order_note(__('The crypto payments received cover this order in full. It stays on hold until you change its status.', 'blockbee'), false);
            die('*ok*');
        }

        $was_paid = $order->is_paid();
        $this->refresh_date_paid($order);
        $order->payment_complete($data['address']);

        $this->maybe_complete_virtual_order($order);

        $paid_fiat = self::positive_amount($data['paid_amount_fiat'] ?? null);
        if (!$was_paid && $order->is_paid() && $paid_fiat !== null && $order_total !== null
            && bccomp(bcsub($paid_fiat, $order_total, 8), bcmul($order_total, '0.05', 10), 10) > 0) {
            $order->add_order_note(__('The customer paid more than the order total. Please review the payments received.', 'blockbee'), false);
        }

        // All processed, respond with *ok*
        die('*ok*');
    }

    function process_callback_data($data, $order, $validation = false, $seen_at = null)
    {
        $coin = $data['coin'];

        $saved_coin = $order->get_meta('blockbee_currency');

        $paid = $data['value_coin'];

        $min_tx = (float)$order->get_meta('blockbee_min');

        $crypto_coin = strtoupper($order->get_meta('blockbee_currency'));

        $history = json_decode($order->get_meta('blockbee_history'), true);

        $apikey = $this->api_key;

        if ($coin !== $saved_coin) {
            $order->add_order_note(
                '[MISSMATCHED PAYMENT] Registered a ' . $paid . ' ' . strtoupper($coin) . '. Order not confirmed because requested currency is ' . $crypto_coin . '. If you wish, you may confirm it manually. (Funds were already forwarded to you).'
            );

            die("*ok*");
        }

        if (!$data['uuid']) {
            if (!$validation) {
                die("*ok*");
            } else {
                return;
            }
        }

        if (empty($history) && $order->get_meta('blockbee_timeout') === '') {
            // An order still unpaid at upgrade keeps the current timeout once
            // its first payment arrives; orders paid before the update stay unlimited.
            $order->update_meta_data('blockbee_timeout', (int)$this->order_cancellation_timeout);
        }

        $was_confirmed = !empty($history[$data['uuid']]) && (int)($history[$data['uuid']]['pending'] ?? 1) === 0;

        if (empty($history[$data['uuid']])) {
            $conversion = json_decode(stripcslashes($data['value_coin_convert']), true);

            $history[$data['uuid']] = [
                'timestamp' => time(),
                'value_paid' => \BlockBee\Utils\Helper::sig_fig($paid, 8),
                'value_paid_fiat' => $conversion[strtoupper($order->get_currency())],
                'pending' => $data['pending']
            ];
        } elseif ((int)$data['pending'] === 0) {
            // Never back to pending: a late pending notice may follow the confirmed one.
            $history[$data['uuid']]['pending'] = $data['pending'];
        }

        if ($seen_at !== null) {
            // On a replay, keep the earlier of the stored time and the provider's first report.
            $stored = !empty($history[$data['uuid']]['timestamp']) ? (int)$history[$data['uuid']]['timestamp'] : $seen_at;
            $history[$data['uuid']]['timestamp'] = min($stored, $seen_at);
        }

        $order->update_meta_data('blockbee_history', json_encode($history));
        $this->sync_order_total($order);
        $order->save_meta_data();

        // A failed rate refresh in <= 1.6.2 could store a total of "0", and the
        // next notification then completed the order. Never compute payment
        // state on an invalid total.
        $crypto_total = self::positive_amount($order->get_meta('blockbee_total'));

        // Confirmed callbacks (and admin replays of them) try one re-quote.
        // Pending ones don't: they are never re-sent, and the next poll repairs
        // the total (see refresh_value()).
        if ($crypto_total === null && (int)$data['pending'] === 0) {
            $crypto_total = $this->requote_total($order);

            if ($crypto_total !== null) {
                $order->save_meta_data();
            }
        }

        if ($crypto_total === null) {
            if ($order->get_meta('blockbee_total_unavailable') !== '1') {
                $order->add_order_note(
                    sprintf(
                        /* translators: 1: amount paid, 2: coin, 3: transaction ID */
                        __('Crypto total unavailable: payment of %1$s %2$s (TXID: %3$s) recorded, order not completed yet. It completes once a valid total is available and confirmed payments cover it, which may need another confirmed callback or the "Check for Callbacks" button.', 'blockbee'),
                        $paid,
                        $crypto_coin,
                        $data['txid_in']
                    ),
                    false
                );
                $order->update_meta_data('blockbee_total_unavailable', '1');
                $order->save_meta_data();
            }

            if ($validation) {
                return;
            }

            if ((int)$data['pending'] === 0) {
                status_header(503); // the provider re-sends confirmed callbacks that don't get HTTP 200
                die('*retry*');
            }

            die('*ok*');
        }

        // Only payments that came within the time limit complete the order.
        $calc = $this->calc_in_time($order);
        $expired = $this->is_expired($order);

        $remaining = $calc['remaining'];
        $remaining_pending = $calc['remaining_pending'];

        $order_notes = $this->get_private_order_notes($order);

        $has_pending = false;
        $has_confirmed = false;

        foreach ($order_notes as $note) {
            $note_content = $note['note_content'];

            if (strpos((string)$note_content, 'PENDING') !== false && strpos((string)$note_content, (string)$data['txid_in']) !== false) {
                $has_pending = true;
            }

            if (strpos((string)$note_content, 'CONFIRMED') !== false && strpos((string)$note_content, (string)$data['txid_in']) !== false) {
                $has_confirmed = true;
            }
        }

        if (!$has_pending) {
            $order->add_order_note(
                '[PENDING] ' .
                __('User sent a payment of', 'blockbee') . ' ' .
                $paid . ' ' . $crypto_coin .
                '. TXID: ' . $data['txid_in']
            );
        }

        if (!$has_confirmed && (int)$data['pending'] === 0) {
            $order->add_order_note(
                '[CONFIRMED] ' . __('User sent a payment of', 'blockbee') . ' ' .
                $paid . ' ' . $crypto_coin .
                '. TXID: ' . $data['txid_in']
            );

            if ($remaining > 0 && !$expired && !$order->has_status('cancelled')) {
                if ($remaining <= $min_tx) {
                    $order->add_order_note(__('Payment detected and confirmed. Customer still need to send', 'blockbee') . ' ' . $min_tx . ' ' . $crypto_coin, false);
                } else {
                    $order->add_order_note(__('Payment detected and confirmed. Customer still need to send', 'blockbee') . ' ' . $remaining . ' ' . $crypto_coin, false);
                }
            }
        }

        if ($remaining <= 0) {
            if (self::is_held($order) || (!$order->is_paid() && self::was_paid($order) && ($was_confirmed || (int)$data['pending'] !== 0))) {
                $paid_now = $history[$data['uuid']]['value_paid'] ?? '0';
                $counted = !empty($this->payments_in_time($order, [$history[$data['uuid']]]));
                if (!$was_confirmed && (int)$data['pending'] === 0 && $counted
                    && bccomp(bcadd(number_format($remaining, 8, '.', ''), (string)$paid_now, 8), '0', 8) > 0) {
                    $order->add_order_note(__('The crypto payments received cover this order in full. It stays on hold until you change its status.', 'blockbee'), false);
                }
                $order->save();
                if (!$validation) {
                    die("*ok*");
                }
                return;
            }

            /**
             * Changes the order Status to "completed"
             */
            $was_paid = $order->is_paid();
            if ($order->get_meta('blockbee_cancelled') === '1') {
                $order->update_meta_data('blockbee_cancelled', '0');
            }
            $this->refresh_date_paid($order);
            $order->payment_complete($data['address_in']);
            $this->maybe_complete_virtual_order($order);

            if (!$was_paid && $order->is_paid() && self::is_overpaid($history, $crypto_total, $order->get_meta('blockbee_min'))) {
                $order->add_order_note(__('The customer paid more than the order total. Please review the payments received.', 'blockbee'), false);
            }

            $order->save();

            if (!$validation) {
                die("*ok*");
            } else {
                return;
            }
        }

        if ($expired) {
            $this->note_expired($order);
            $order->save();

            if (!$validation) {
                die("*ok*");
            }

            return;
        }

        /**
         * Refreshes the QR Code. If payment is marked as completed, it won't get here.
         */
        if ($remaining_pending < $min_tx) {
            $order->update_meta_data('blockbee_qr_code_value', \BlockBee\Utils\Api::get_static_qrcode($order->get_meta('blockbee_address'), $order->get_meta('blockbee_currency'), $min_tx, $apikey, $this->qrcode_size)['qr_code']);
        } else {
            $order->update_meta_data('blockbee_qr_code_value', \BlockBee\Utils\Api::get_static_qrcode($order->get_meta('blockbee_address'), $order->get_meta('blockbee_currency'), $remaining_pending, $apikey, $this->qrcode_size)['qr_code']);
        }

        $order->save();

        if (!$validation) {
            die("*ok*");
        }
    }

    private function asset_url($relative_path)
    {
        if (function_exists('plugins_url') && defined('BLOCKBEE_PLUGIN_FILE')) {
            return plugins_url($relative_path, BLOCKBEE_PLUGIN_FILE);
        }

        return BLOCKBEE_PLUGIN_URL . ltrim($relative_path, '/');
    }

    public function enqueue_receipt_style()
    {
        wp_enqueue_style(
            'blockbee-loader-css',
            $this->asset_url('static/blockbee.css'),
            array(),
            BLOCKBEE_PLUGIN_VERSION
        );
    }

    public function maybe_enqueue_receipt_styles()
    {
        if (!function_exists('is_order_received_page') || !is_order_received_page()) {
            return;
        }

        $raw_order_id = function_exists('get_query_var') ? get_query_var('order-received', '') : '';
        if (($raw_order_id === '' || $raw_order_id === null) && isset($GLOBALS['wp']->query_vars['order-received'])) {
            $raw_order_id = $GLOBALS['wp']->query_vars['order-received'];
        }

        if ((!is_int($raw_order_id) && !is_string($raw_order_id)) || preg_match('/\A[0-9]+\z/', (string) $raw_order_id) !== 1) {
            return;
        }

        $order_id = (int) $raw_order_id;
        if ($order_id <= 0) {
            return;
        }

        if (!isset($_GET['key']) || !is_string($_GET['key'])) {
            return;
        }

        $order_key = function_exists('wp_unslash') ? wp_unslash($_GET['key']) : $_GET['key'];
        $order_key = function_exists('wc_clean') ? wc_clean($order_key) : sanitize_text_field($order_key);
        if (!is_string($order_key) || $order_key === '') {
            return;
        }

        if (!function_exists('wc_get_order')) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order) {
            return;
        }

        if (!$order->key_is_valid($order_key)) {
            return;
        }

        if ($order->get_payment_method() !== $this->id) {
            return;
        }

        if ($order->get_meta('blockbee_checkout') === 'true') {
            return;
        }

        $this->enqueue_receipt_style();
    }

    private function receipt_init_script($ajax_url)
    {
        $encoded_url = function_exists('wp_json_encode')
            ? wp_json_encode($ajax_url, JSON_HEX_TAG | JSON_HEX_AMP)
            : json_encode($ajax_url, JSON_HEX_TAG | JSON_HEX_AMP);

        if (!is_string($encoded_url)) {
            return '';
        }

        return '(function(u){function r(){if(window.blockbeeReceipt&&typeof window.blockbeeReceipt.init==="function"){window.blockbeeReceipt.init(u);}else{window.__blockbeeReceiptUrl=u;}}if(document.readyState==="loading"){document.addEventListener("DOMContentLoaded",r,{once:true});}else{r();}})(' . $encoded_url . ');';
    }

    private static function is_zero_amount($value): bool
    {
        if (is_int($value)) {
            return $value === 0;
        }

        if (is_float($value)) {
            return is_finite($value) && $value === 0.0;
        }

        if (!is_string($value)) {
            return false;
        }

        return preg_match('/\A0+(?:\.0+)?\z/', $value) === 1;
    }

    private function disarm_early_thankyou()
    {
        $this->pending_early_thankyou_order_id = null;
        remove_action('woocommerce_after_template_part', array($this, 'render_classic_early_thankyou'), 10);
        remove_filter('render_block_woocommerce/order-confirmation-status', array($this, 'append_blocks_early_thankyou'), 10);
    }

    public function prepare_early_thankyou($order_id)
    {
        $this->disarm_early_thankyou();

        if (WC_BlockBee_Gateway::$HAS_TRIGGERED || !is_order_received_page()) {
            return;
        }

        $raw_query_id = get_query_var('order-received', '');
        if (($raw_query_id === '' || $raw_query_id === null) && isset($GLOBALS['wp']->query_vars['order-received'])) {
            $raw_query_id = $GLOBALS['wp']->query_vars['order-received'];
        }

        if (
            (!is_int($order_id) && !is_string($order_id)) ||
            (!is_int($raw_query_id) && !is_string($raw_query_id)) ||
            preg_match('/\A[0-9]+\z/', (string) $order_id) !== 1 ||
            preg_match('/\A[0-9]+\z/', (string) $raw_query_id) !== 1 ||
            (int) $order_id <= 0 ||
            (int) $raw_query_id !== (int) $order_id
        ) {
            return;
        }

        $order_id = (int) $order_id;
        $order = wc_get_order($order_id);
        if (!$order instanceof \WC_Order || $order->get_payment_method() !== $this->id || $order->has_status('failed') || $order->get_meta('blockbee_checkout') === 'true') {
            return;
        }

        $this->pending_early_thankyou_order_id = $order_id;
        add_action('woocommerce_after_template_part', array($this, 'render_classic_early_thankyou'), 10, 4);
        add_filter('render_block_woocommerce/order-confirmation-status', array($this, 'append_blocks_early_thankyou'), 10, 1);
    }

    public function render_classic_early_thankyou($template_name, $template_path = '', $located = '', $args = array())
    {
        if ($template_name !== 'checkout/order-received.php') {
            return;
        }

        if ($this->pending_early_thankyou_order_id === null || WC_BlockBee_Gateway::$HAS_TRIGGERED) {
            $this->disarm_early_thankyou();
            return;
        }

        if (
            !is_array($args) ||
            !isset($args['order']) ||
            !$args['order'] instanceof \WC_Order ||
            (int) $args['order']->get_id() !== $this->pending_early_thankyou_order_id
        ) {
            return;
        }

        $this->thankyou_page($this->pending_early_thankyou_order_id);
    }

    public function append_blocks_early_thankyou($block_content)
    {
        if (
            $this->pending_early_thankyou_order_id === null ||
            WC_BlockBee_Gateway::$HAS_TRIGGERED ||
            !is_string($block_content) ||
            trim($block_content) === ''
        ) {
            $this->disarm_early_thankyou();
            return $block_content;
        }

        ob_start();
        try {
            $this->thankyou_page($this->pending_early_thankyou_order_id);
            $panel_html = ob_get_clean();
        } catch (\Throwable $e) {
            if (ob_get_level() > 0) {
                ob_end_clean();
            }
            throw $e;
        }

        return is_string($panel_html) && trim($panel_html) !== ''
            ? $block_content . '<div class="alignwide">' . $panel_html . '</div>'
            : $block_content;
    }

    function thankyou_page($order_id)
    {
        $this->disarm_early_thankyou();

        if (WC_BlockBee_Gateway::$HAS_TRIGGERED) {
            return;
        }
        WC_BlockBee_Gateway::$HAS_TRIGGERED = true;

        $order = new \WC_Order($order_id);

        if ($order->get_meta('blockbee_checkout') === 'true') {
            return;
        }

        if (!$order->is_paid() && !$order->has_status(['pending', 'on-hold', 'cancelled'])) {
            return;
        }

        // run value conversion
        $updated = $this->refresh_value($order);

        if ($updated) {
            $order = $this->fresh_order($order_id) ?: new \WC_Order($order_id);
        }

        $total = $order->get_total();
        $is_paid = $order->is_paid();
        $is_cancelled = !$is_paid && $order->has_status('cancelled');
        $is_expired = !$is_paid && !$is_cancelled && $this->is_expired($order);
        $is_processing = false;
        if (!$is_paid && !$is_cancelled && !$is_expired
            && !empty(json_decode((string)$order->get_meta('blockbee_history'), true))) {
            $due = $this->calc_in_time($order);
            $is_processing = $due !== null && $due['remaining_pending'] <= 0;
        }
        $show_payment_details = $total > 0 && !$is_paid && !$is_cancelled && !$is_expired && !$is_processing;

        $coins = self::load_coins();
        $currency_symbol = get_woocommerce_currency_symbol($order->get_currency());
        $address_in = $order->get_meta('blockbee_address');
        $crypto_value = $order->get_meta('blockbee_total');
        $crypto_coin = $order->get_meta('blockbee_currency');
        $qr_code_img_value = $order->get_meta('blockbee_qr_code_value');
        $qr_code_img = $order->get_meta('blockbee_qr_code');
        $qr_code_setting = $this->get_option('qrcode_setting');
        $color_scheme = $this->get_option('color_scheme');
        $min_tx = $order->get_meta('blockbee_min');

        $ajax_url = add_query_arg(array(
            'action' => 'blockbee_order_status',
            'order_id' => $order_id,
            'key' => $order->get_order_key(),
        ), home_url('/wp-admin/admin-ajax.php'));

        wp_enqueue_script('blockbee-payment', $this->asset_url('static/blockbee.js'), array(), BLOCKBEE_PLUGIN_VERSION, true);
        wp_add_inline_script('blockbee-payment', $this->receipt_init_script($ajax_url));
        $this->enqueue_receipt_style();

        $allowed_to_value = array(
            'btc',
            'eth',
            'bch',
            'ltc',
        );

        $crypto_allowed_value = false;

        $conversion_timer = max(0, ((int)$order->get_meta('blockbee_last_price_update') + (int)$this->refresh_value_interval) - time());
        $cancel_timer = max(0, (int)$this->payment_deadline($order) - time());

        if (in_array($crypto_coin, $allowed_to_value, true)) {
            $crypto_allowed_value = true;
        }
        $coin_name = (isset($coins[$crypto_coin]['name']) && is_string($coins[$crypto_coin]['name']))
            ? $coins[$crypto_coin]['name']
            : strtoupper((string) $crypto_coin);
        $qr_size = (int) $this->qrcode_size > 0 ? (int) $this->qrcode_size : 300;
        $show_payment_prompt = $order->has_status(array('pending', 'on-hold'))
            && !$order->is_paid()
            && !(int) $order->get_meta('blockbee_cancelled')
            && is_string($address_in)
            && trim($address_in) !== '';
        ?>
        <div id="blockbee_payment_section" class="blockbee_payment-panel <?php echo esc_attr($color_scheme) ?>">
            <div class="blockbee_payment_details">
                <?php
                if ($show_payment_details) {
                    ?>
                    <div class="blockbee_payments_wrapper">
                        <?php if ($show_payment_prompt) { ?>
                            <p class="blockbee_payment_prompt" hidden><?php echo esc_html__('Please complete your payment using the details below.', 'blockbee'); ?></p>
                        <?php } ?>
                        <div class="blockbee_payments_main">
                            <div class="blockbee_details_box">
                                <div class="blockbee_details_heading">
                                    <h2 class="blockbee_coin_heading"><?php echo esc_html($coin_name); ?></h2>
                                    <div class="blockbee_loader" aria-hidden="true"></div>
                                </div>
                                <div class="blockbee_details_text">
                                    <button type="button" class="blockbee_copy blockbee_details_copy"
                                            data-tocopy="<?php echo esc_attr($crypto_value); ?>">
                                        <span><b class="blockbee_value"><?php echo esc_html($crypto_value); ?></b></span>
                                        <span class="blockbee_ticker"><b><?php echo esc_html(strtoupper($crypto_coin)); ?></b></span>
                                        <span class="blockbee_copy_affordance" aria-hidden="true">
                                            <svg class="blockbee_icon_svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <g class="blockbee_copy_glyph">
                                                    <rect width="14" height="14" x="8" y="8" rx="2" ry="2"/>
                                                    <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>
                                                </g>
                                                <path class="blockbee_check_glyph" d="M4 12l5 5L20 6" pathLength="1" opacity="0"/>
                                            </svg>
                                        </span>
                                        <span class="blockbee_tooltip blockbee_copy_icon_tooltip tip"><?php echo esc_html__('COPY', 'blockbee'); ?></span>
                                        <span class="blockbee_tooltip blockbee_copy_icon_tooltip success" role="status"
                                              style="display: none"><?php echo esc_html__('COPIED!', 'blockbee'); ?></span>
                                    </button>
                                    <div class="blockbee_fiat_equiv">&#8776; <?php echo esc_html($currency_symbol); ?><span class="blockbee_fiat_total"><?php echo esc_html($total); ?></span></div>
                                </div>
                                <div class="blockbee_payment_notification blockbee_notification_payment_received"
                                     style="display: none;">
                                    <?php echo sprintf(__('So far you sent %1s. Please send a new payment to complete the order, as requested above', 'blockbee'),
                                        '<strong><span class="blockbee_notification_amount"></span></strong>'
                                    ); ?>
                                </div>
                                <div class="blockbee_payment_notification blockbee_notification_remaining"
                                     style="display: none">
                                    <?php echo '<strong>' . __('Notice', 'blockbee') . '</strong>: ' . sprintf(__('For technical reasons, the minimum amount for each transaction is %1s, so we adjusted the value by adding the remaining to it.', 'blockbee'),
                                            esc_attr($min_tx) . ' ' . esc_attr(strtoupper($coin_name)),
                                            '<span class="blockbee_notification_remaining"></span>'
                                        ); ?>
                                </div>
                                <div class="blockbee_address_section">
                                    <div class="blockbee_address_label"><?php echo esc_html__('ADDRESS', 'blockbee'); ?></div>
                                    <div class="blockbee_details_input">
                                        <span class="blockbee_address_value"><?php echo esc_html($address_in); ?></span>
                                        <button type="button" class="blockbee_copy blockbee_copy_icon"
                                                aria-label="<?php echo esc_attr__('COPY', 'blockbee'); ?>"
                                                data-tocopy="<?php echo esc_attr($address_in); ?>">
                                            <svg class="blockbee_icon_svg" aria-hidden="true" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                                <g class="blockbee_copy_glyph">
                                                    <rect width="14" height="14" x="8" y="8" rx="2" ry="2"/>
                                                    <path d="M4 16c-1.1 0-2-.9-2-2V4c0-1.1.9-2 2-2h10c1.1 0 2 .9 2 2"/>
                                                </g>
                                                <path class="blockbee_check_glyph" d="M4 12l5 5L20 6" pathLength="1" opacity="0"/>
                                            </svg>
                                            <span class="blockbee_tooltip blockbee_copy_icon_tooltip tip"><?php echo esc_html__('COPY', 'blockbee'); ?></span>
                                            <span class="blockbee_tooltip blockbee_copy_icon_tooltip success" role="status"
                                                  style="display: none"><?php echo esc_html__('COPIED!', 'blockbee'); ?></span>
                                        </button>
                                    </div>
                                </div>
                                <?php
                                if (!empty($min_tx) && (float)$min_tx > 0) {
                                    $min_tx_display = (strpos($min_tx, '.') !== false)
                                        ? rtrim(rtrim($min_tx, '0'), '.')
                                        : $min_tx;
                                    ?>
                                    <div class="blockbee_min_amount">
                                        <?php echo sprintf(
                                            esc_html__('Minimum amount per transaction: %s', 'blockbee'),
                                            '<strong>' . esc_html($min_tx_display) . ' ' . esc_html(strtoupper($coin_name)) . '</strong>'
                                        ); ?>
                                    </div>
                                    <?php
                                }
                                if ((int)$this->refresh_value_interval != 0) {
                                    ?>
                                    <div class="blockbee_time_refresh">
                                        <?php echo esc_attr(sprintf(__('The %1s conversion rate will be adjusted in', 'blockbee'),
                                            esc_attr(strtoupper($coin_name))
                                        )); ?>
                                        <span class="blockbee_time_seconds_count"
                                              data-soon="<?php echo esc_attr__('a moment', 'blockbee'); ?>"
                                              data-seconds="<?php echo esc_attr($conversion_timer); ?>"><?php echo esc_html($conversion_timer >= 3600 ? sprintf('%02d:%02d:%02d', intdiv($conversion_timer, 3600), intdiv($conversion_timer % 3600, 60), $conversion_timer % 60) : sprintf('%02d:%02d', intdiv($conversion_timer, 60), $conversion_timer % 60)); ?></span>
                                    </div>
                                    <?php
                                }
                                if ($this->payment_deadline($order) !== null) {
                                    ?>
                                    <span class="blockbee_notification_cancel"
                                          data-text="<?php echo esc_attr__('Order will be cancelled in less than a minute.', 'blockbee'); ?>">
                                        <?php echo sprintf(__('This order will be valid for %s', 'blockbee'), '<strong><span class="blockbee_cancel_timer" data-timestamp="' . esc_attr($cancel_timer) . '">' . date('H:i', $cancel_timer) . '</span></strong>'); ?>
                                    </span>
                                    <?php
                                }
                                ?>
                                <div class="blockbee_send_warning">
                                    <?php echo esc_attr__('Note: If using an exchange please add the exchange fee to the sent amount. Exchanges usually deduct the fee from the sent amount.', 'blockbee'); ?>
                                </div>
                            </div>

                            <div class="blockbee_qr_column" style="--bb-qr-size: <?php echo (int) $qr_size; ?>px;">
                                <div class="blockbee_qrcode_wrapper" style="--bb-qr-size: <?php echo (int) $qr_size; ?>px;">
                                    <?php
                                    if ($crypto_allowed_value == true) {
                                        ?>
                                        <div class="inner-wrapper">
                                            <figure>
                                                <div class="blockbee_qrcode_frame">
                                                    <?php
                                                    if ($qr_code_setting != 'hide_amount') {
                                                        ?>
                                                        <img class="blockbee_qrcode no_value" <?php
                                                        if ($qr_code_setting == 'amount') {
                                                            echo 'style="display:none;"';
                                                        }
                                                        ?> src="data:image/png;base64,<?php echo esc_attr($qr_code_img); ?>"
                                                             alt="<?php echo esc_attr__('QR Code without value', 'blockbee'); ?>"/>
                                                        <?php
                                                    }
                                                    if ($qr_code_setting != 'hide_without_amount') {
                                                        ?>
                                                        <img class="blockbee_qrcode value" <?php
                                                        if ($qr_code_setting == 'without_amount') {
                                                            echo 'style="display:none;"';
                                                        }
                                                        ?> src="data:image/png;base64,<?php echo esc_attr($qr_code_img_value); ?>"
                                                             alt="<?php echo esc_attr__('QR Code with value', 'blockbee'); ?>"/>
                                                        <?php
                                                    }
                                                    ?>
                                                </div>
                                            </figure>
                                            <?php
                                            if ($qr_code_setting != 'hide_amount' && $qr_code_setting != 'hide_without_amount') {
                                                ?>
                                                <div class="blockbee_qrcode_buttons">
                                                <?php
                                                if ($qr_code_setting != 'hide_without_amount') {
                                                    $no_val_active = ($qr_code_setting == 'without_amount');
                                                    ?>
                                                    <button type="button" class="blockbee_qrcode_btn no_value<?php echo $no_val_active ? ' active' : ''; ?>"
                                                            aria-pressed="<?php echo $no_val_active ? 'true' : 'false'; ?>"
                                                            aria-label="<?php echo esc_attr__('Show QR Code without value', 'blockbee'); ?>">
                                                        <?php echo esc_attr__('ADDRESS', 'blockbee'); ?>
                                                    </button>
                                                    <?php
                                                }
                                                if ($qr_code_setting != 'hide_amount') {
                                                    $val_active = ($qr_code_setting == 'amount');
                                                    ?>
                                                    <button type="button" class="blockbee_qrcode_btn value<?php echo $val_active ? ' active' : ''; ?>"
                                                            aria-pressed="<?php echo $val_active ? 'true' : 'false'; ?>"
                                                            aria-label="<?php echo esc_attr__('Show QR Code with value', 'blockbee'); ?>">
                                                        <?php echo esc_attr__('WITH AMOUNT', 'blockbee'); ?>
                                                    </button>
                                                    </div>
                                                    <?php
                                                }
                                            }
                                            ?>
                                        </div>
                                        <?php
                                    } else {
                                        ?>
                                        <div class="inner-wrapper">
                                            <figure>
                                                <div class="blockbee_qrcode_frame">
                                                    <img class="blockbee_qrcode no_value"
                                                         src="data:image/png;base64,<?php echo esc_attr($qr_code_img); ?>"
                                                         alt="<?php echo esc_attr__('QR Code without value', 'blockbee'); ?>"/>
                                                </div>
                                            </figure>
                                            <div class="blockbee_qrcode_buttons">
                                                <button type="button" class="blockbee_qrcode_btn no_value active"
                                                        aria-pressed="true"
                                                        aria-label="<?php echo esc_attr__('Show QR Code without value', 'blockbee'); ?>">
                                                    <?php echo esc_attr__('ADDRESS', 'blockbee'); ?>
                                                </button>
                                            </div>
                                        </div>
                                        <?php
                                    }
                                    ?>
                                </div>
                            </div>
                        </div>
                    </div>
                    <?php
                }
                if (self::is_zero_amount($total) && !$is_cancelled && !$is_expired) {
                    ?>
                    <style>
                        .blockbee_payment_confirmed {
                            display: block !important;
                            height: 100% !important;
                        }
                    </style>
                    <?php
                }
                ?>
                <div class="blockbee_payment_processing"<?php echo $is_processing ? '' : ' style="display: none;"'; ?>>
                    <div class="blockbee_payment_processing_icon">
                        <div class="blockbee_loader_payment_processing"></div>
                    </div>
                    <h2><?php echo esc_attr__('Your payment is being processed!', 'blockbee'); ?></h2>
                    <h5><?php echo esc_attr__('Processing can take some time depending on the blockchain.', 'blockbee'); ?></h5>
                </div>

                <div class="blockbee_payment_confirmed"<?php echo $is_paid ? '' : ' style="display: none;"'; ?>>
                    <div class="blockbee_payment_confirmed_icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
                            <path fill="#66BB6A"
                                  d="M504 256c0 136.967-111.033 248-248 248S8 392.967 8 256 119.033 8 256 8s248 111.033 248 248zM227.314 387.314l184-184c6.248-6.248 6.248-16.379 0-22.627l-22.627-22.627c-6.248-6.249-16.379-6.249-22.628 0L216 308.118l-70.059-70.059c-6.248-6.248-16.379-6.248-22.628 0l-22.627 22.627c-6.248 6.248-6.248 16.379 0 22.627l104 104c6.249 6.249 16.379 6.249 22.628.001z"></path>
                        </svg>
                    </div>
                    <h2><?php echo esc_attr__('Your payment has been confirmed!', 'blockbee'); ?></h2>
                </div>

                <div class="blockbee_payment_cancelled"<?php echo ($is_cancelled || $is_expired) ? '' : ' style="display: none;"'; ?>>
                    <div class="blockbee_payment_cancelled_icon">
                        <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
                            <path fill="#c62828"
                                  d="M504 256c0 136.997-111.043 248-248 248S8 392.997 8 256C8 119.083 119.043 8 256 8s248 111.083 248 248zm-248 50c-25.405 0-46 20.595-46 46s20.595 46 46 46 46-20.595 46-46-20.595-46-46-46zm-43.673-165.346l7.418 136c.347 6.364 5.609 11.346 11.982 11.346h48.546c6.373 0 11.635-4.982 11.982-11.346l7.418-136c.375-6.874-5.098-12.654-11.982-12.654h-63.383c-6.884 0-12.356 5.78-11.981 12.654z"></path>
                        </svg>
                    </div>
                    <h2><?php echo esc_attr($is_expired ? self::expired_message() : __('This order has been cancelled. Please don\'t send any payment to the address.', 'blockbee')); ?></h2>
                </div>
                <div class="blockbee_history" style="display: none;">
                    <table class="blockbee_history_fill">
                        <tr class="blockbee_history_header">
                            <th>
                                <strong><?php echo esc_attr__('Time', 'blockbee'); ?></strong>
                            </th>
                            <th>
                                <strong><?php echo esc_attr__('Value Paid', 'blockbee'); ?></strong>
                            </th>
                            <th>
                                <strong><?php echo esc_attr__('FIAT Value', 'blockbee'); ?></strong>
                            </th>
                        </tr>
                    </table>
                </div>
                <?php
                if ($total > 0 && !$is_cancelled && !$is_expired) {
                    ?>
                    <div class="blockbee_progress">
                        <div class="blockbee_progress_icon waiting_payment done">
                            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="12" r="9"/>
                                <path d="M12 7v5l3 2"/>
                            </svg>
                            <p><?php echo esc_attr__('Waiting for payment', 'blockbee'); ?></p>
                        </div>
                        <div class="blockbee_progress_icon waiting_network<?php echo ($is_paid || $is_processing) ? ' done' : ''; ?>">
                            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <circle cx="12" cy="5" r="2.5"/>
                                <circle cx="5.5" cy="18" r="2.5"/>
                                <circle cx="18.5" cy="18" r="2.5"/>
                                <path d="M10.9 7.2 6.6 15.8M13.1 7.2l4.3 8.6M8 18h8"/>
                            </svg>
                            <p><?php echo esc_attr__('Waiting for network confirmation', 'blockbee'); ?></p>
                        </div>
                        <div class="blockbee_progress_icon payment_done<?php echo $is_paid ? ' done' : ''; ?>">
                            <svg aria-hidden="true" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                                <path d="M5 12.5 9.5 17 19 7.5"/>
                            </svg>
                            <p><?php echo esc_attr__('Payment confirmed', 'blockbee'); ?></p>
                        </div>
                    </div>
                    <?php
                    if ($this->show_branding) {
                        ?>
                        <div class="blockbee_branding">
                            <a href="https://blockbee.io/" target="_blank" rel="noopener noreferrer">
                                <span>Powered by</span>
                                <img width="94" class="img-fluid"
                                     src="<?php echo esc_url(BLOCKBEE_PLUGIN_URL . 'static/files/blockbee_logo.png') ?>"
                                     alt="BlockBee Logo"/>
                            </a>
                        </div>
                        <?php
                    }
                }
                ?>
            </div>
        </div>
        <?php
    }

    function cronjob()
    {
        $order_timeout = (int)$this->order_cancellation_timeout;

        // Always check open orders that carry their own limit, even when the
        // setting is now "Never" or longer than before.
        $order_ids = wc_get_orders(array(
            'status' => array('wc-on-hold'),
            'payment_method' => 'blockbee',
            'meta_key' => 'blockbee_timeout',
            'meta_value' => '0',
            'meta_compare' => '>',
            'meta_type' => 'NUMERIC',
            'limit' => -1,
            'return' => 'ids',
        ));

        // Orders placed before this version have no blockbee_timeout meta:
        // keep checking them against the current setting when it is not "Never".
        if ($order_timeout > 0) {
            $legacy_ids = wc_get_orders(array(
                'status' => array('wc-on-hold'),
                'payment_method' => 'blockbee',
                'date_created' => '<' . (time() - $order_timeout),
                'meta_key' => 'blockbee_timeout',
                'meta_compare' => 'NOT EXISTS',
                'limit' => -1,
                'return' => 'ids',
            ));

            if (!empty($legacy_ids)) {
                $order_ids = array_merge($order_ids, $legacy_ids);
            }
        }

        if (empty($order_ids)) {
            return;
        }

        foreach ($order_ids as $order_id) {
            $order = $this->fresh_order($order_id);
            if ($order && $this->sync_order_total($order, false)) {
                $this->refresh_value($order);
            }
            $this->expire_order($order_id);
        }
    }

    /**
     * Cancels an order nobody paid in time, or asks the store owner to review
     * one that was only partly paid. Under the callback's lock, so a payment
     * being recorded right now isn't cancelled; if the lock is taken, it returns
     * false and the next poll or cron run tries again.
     */
    private function expire_order($order_id)
    {
        global $wpdb;
        $lock_name = 'blockbee_order_' . (int)$order_id;
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 0));

        if ((string)$locked === '0') {
            return false;
        }

        try {
            $order = $this->fresh_order($order_id);

            if (!$order || $order->get_payment_method() !== $this->id
                || !$order->has_status('on-hold')) {
                return true;
            }

            // WooCommerce keeps date_paid when a paid order goes back on hold,
            // and Checkout payments aren't in the history.
            if ($order->get_date_paid()) {
                return true;
            }

            $deadline = $this->payment_deadline($order);

            if ($deadline === null) {
                return true;
            }

            // Hosted Checkout closes its page 60 s after the limit and reports
            // a payment only once it confirms: give it an extra hour to confirm.
            if ($order->get_meta('blockbee_checkout') === 'true') {
                $deadline += 60 + 3600;
            }

            if (time() <= $deadline) {
                return true;
            }

            // A Checkout payment that came after the cancellation: the store
            // owner decides (see validate_payment()).
            if ($order->get_meta('blockbee_expired') === '1') {
                return true;
            }

            // Do not cancel an order that already received a (pending or
            // confirmed) crypto payment: the customer paid and funds were
            // forwarded, so it must not be silently killed. Only orders with
            // no recorded payment at all are timed out.
            $history = json_decode($order->get_meta('blockbee_history'), true);
            if (!empty($history)) {
                if ($this->is_expired($order)) {
                    $this->note_expired($order);
                }

                return true;
            }

            $order->update_status('cancelled', __('Order cancelled due to lack of payment.', 'blockbee'));
            $order->update_meta_data('blockbee_cancelled', '1');
            $order->save();

            return true;
        } finally {
            if ((string)$locked === '1') {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
            }
        }
    }

    /**
     * When the time to pay for an order runs out, or null without a limit.
     * Counts from when the customer chose to pay with crypto, not from when the
     * order was made: an invoice may be paid days after the store sends it.
     */
    private function payment_deadline($order)
    {
        // The limit in force when the customer chose to pay: changing the setting
        // must not change what an open order was promised.
        $timeout = $order->get_meta('blockbee_timeout');

        // Orders that already received a payment before this version keep the old
        // rules (no deadline), while unpaid ones still expire as before.
        if ($timeout === '' && !empty(json_decode((string)$order->get_meta('blockbee_history'), true))) {
            return null;
        }

        $timeout = (int)($timeout === '' ? $this->order_cancellation_timeout : $timeout);

        if ($timeout <= 0) {
            return null;
        }

        $start = (int)$order->get_meta('blockbee_started_at');

        // Orders placed before this version.
        if ($start <= 0) {
            $created = $order->get_date_created();
            $start = $created ? $created->getTimestamp() : time();
        }

        return $start + $timeout;
    }

    private function deadline_passed($order)
    {
        $deadline = $this->payment_deadline($order);

        return $deadline !== null && time() > $deadline;
    }

    /**
     * The payments that count towards the order: those first seen within the
     * time limit, even if they confirm later. Without this, a customer could
     * pay a part, wait for a better rate and pay less than the order's value.
     */
    private function payments_in_time($order, $history)
    {
        $deadline = $this->payment_deadline($order);

        if (empty($history)) {
            return [];
        }

        if ($deadline === null) {
            return $history;
        }

        return array_filter($history, function ($item) use ($deadline) {
            return (int)($item['timestamp'] ?? 0) <= $deadline;
        });
    }

    /**
     * calc_order() over the payments that count and the total less the
     * tolerance, or null when the order has no valid total.
     */
    private function calc_in_time($order)
    {
        $crypto_total = self::positive_amount($order->get_meta('blockbee_total'));

        if ($crypto_total === null) {
            return null;
        }

        $tolerance = min(10, max(0, (int)$order->get_meta('blockbee_tolerance')));
        $in_time = $this->payments_in_time($order, json_decode($order->get_meta('blockbee_history'), true));
        $total_fiat = $order->get_meta('blockbee_total_fiat');

        $current = $this->calc_order(
            $in_time,
            self::amount_due($crypto_total, $tolerance),
            $total_fiat
        );

        $previous_total = self::positive_amount($order->get_meta('blockbee_previous_total'));
        $until = (int)$order->get_meta('blockbee_previous_total_until');

        // Accept the previous price for 5 minutes after an update, only when
        // payments seen up to that time cover it.
        if ($previous_total !== null && $until > 0 && !empty($in_time)) {
            $grace = array_filter($in_time, function ($item) use ($until) {
                return (int)($item['timestamp'] ?? 0) <= $until;
            });
            $prev = $this->calc_order(
                $grace,
                self::amount_due($previous_total, $tolerance),
                $total_fiat
            );

            if ($prev['remaining_pending'] <= 0 && $prev['remaining'] < $current['remaining']) {
                return $prev;
            }
        }

        return $current;
    }

    /**
     * Whether confirmed payments exceed the current total (without tolerance)
     * by more than 5% of it and by more than the coin's minimum.
     */
    private static function is_overpaid($history, $crypto_total, $min_tx)
    {
        if (empty($history)) {
            return false;
        }

        $confirmed = '0';
        foreach ($history as $item) {
            if ((int)($item['pending'] ?? 1) === 0) {
                $paid = self::positive_amount($item['value_paid'] ?? null);
                if ($paid !== null) {
                    $confirmed = bcadd($confirmed, $paid, 8);
                }
            }
        }

        $over = bcsub($confirmed, $crypto_total, 8);
        $min = self::positive_amount($min_tx);

        return bccomp($over, bcmul($crypto_total, '0.05', 10), 10) > 0
            && bccomp($over, $min !== null ? $min : '0', 8) > 0;
    }

    /**
     * Whether the time ran out before enough was paid. Not while payments that
     * came in time, confirmed or not, cover the total.
     */
    private function is_expired($order)
    {
        if ($order->is_paid() || !$order->has_status(['on-hold', 'pending']) || !$this->deadline_passed($order)) {
            return false;
        }

        $calc = $this->calc_in_time($order);

        return $calc !== null && $calc['remaining_pending'] > 0;
    }

    private static function expired_message()
    {
        return __('The time to pay for this order has run out. Please don\'t send any more payments. If you already sent one, please contact the store.', 'blockbee');
    }

    /**
     * Tells the store owner, once, that a partly paid order needs a decision.
     */
    private function note_expired($order)
    {
        if ($order->get_meta('blockbee_expired') === '1') {
            return;
        }

        $order->add_order_note(__('The time to pay ran out before the order was fully paid, so it was not marked as paid. Please review the payments received.', 'blockbee'), false);
        $order->update_meta_data('blockbee_expired', '1');
        $order->save();
    }

    /**
     * A strictly positive crypto amount as a plain decimal string, or null.
     * Strings keep their form ('100' stays '100'; fractions are rounded to 8
     * decimals, as sig_fig() does); ints and finite floats are formatted with
     * 8 decimals. Rejects null, '', negatives, whitespace and exponent form
     * ("1E-7"; such amounts are below every coin's minimum).
     */
    private static function positive_amount($value)
    {
        if (is_int($value) || is_float($value)) {
            if (!is_finite((float) $value)) {
                return null;
            }
            $value = number_format((float) $value, 8, '.', '');
        }

        if (!is_string($value) || !preg_match('/\A[0-9]+(\.[0-9]+)?\z/', $value)) {
            return null;
        }

        $value = \BlockBee\Utils\Helper::sig_fig($value, 8);

        return bccomp($value, '0', 8) > 0 ? $value : null;
    }

    /**
     * Re-quote the order in its own currency. Stores and returns the new
     * total, or returns null and leaves the stored total untouched.
     * $tries / $timeout are passed to the API request (3 x 30 s by default).
     */
    private function requote_total($order, $tries = 3, $timeout = 30)
    {
        // The order's currency, not get_woocommerce_currency(): with a currency
        // switcher that is the shopper's current pick, and a callback request
        // has no shopper session at all.
        $currency = $order->get_currency();
        if (empty($currency)) {
            $currency = get_woocommerce_currency();
        }

        $order_total = $order->get_total('edit');

        $total = self::positive_amount(\BlockBee\Utils\Api::get_conversion(
            $currency,
            $order->get_meta('blockbee_currency'),
            $order_total,
            $this->disable_conversion,
            $tries,
            $timeout
        ));

        if ($total !== null) {
            $previous = self::positive_amount($order->get_meta('blockbee_total'));
            if ($previous !== null) {
                $order->update_meta_data('blockbee_previous_total', $previous);
                $order->update_meta_data('blockbee_previous_total_until', time() + 300);
            }
            $order->update_meta_data('blockbee_total', $total);
            $order->update_meta_data('blockbee_order_total', $order_total);
        }

        return $total;
    }

    /**
     * Scales stored crypto totals when the order's fiat total changed, keeping
     * the existing rate. Pass $apply = false to only check.
     */
    private function sync_order_total($order, $apply = true)
    {
        if ($order->is_paid()) {
            return false;
        }

        $saved = self::positive_amount($order->get_meta('blockbee_order_total'));
        $raw_total = $order->get_total('edit');
        $current = self::positive_amount($raw_total);
        $crypto_total = self::positive_amount($order->get_meta('blockbee_total'));

        if ($saved === null || $current === null || $crypto_total === null || bccomp($current, $saved, 8) === 0) {
            return false;
        }

        $scaled = self::positive_amount(bcdiv(bcmul($crypto_total, $current, 16), $saved, 8));
        if ($scaled === null) {
            return false;
        }

        if (!$apply) {
            return true;
        }

        $order->update_meta_data('blockbee_total', $scaled);

        $previous = self::positive_amount($order->get_meta('blockbee_previous_total'));
        if ($previous !== null) {
            $scaled_previous = self::positive_amount(bcdiv(bcmul($previous, $current, 16), $saved, 8));
            if ($scaled_previous !== null) {
                $order->update_meta_data('blockbee_previous_total', $scaled_previous);
            }
        }

        $order->update_meta_data('blockbee_order_total', $raw_total);

        return true;
    }

    /**
     * The crypto total less the tolerance (0-10%), rounded up to 8 decimals.
     * Rounding down could turn a tiny total into 0, which any payment, even one
     * still pending, would cover.
     */
    private static function amount_due($crypto_total, $tolerance)
    {
        $scaled = bcmul($crypto_total, (string)(100 - $tolerance), 10);
        $due = bcdiv($scaled, '100', 8);

        if (bccomp(bcmul($due, '100', 10), $scaled, 10) < 0) {
            $due = bcadd($due, '0.00000001', 8);
        }

        return $due;
    }

    function calc_order($history, $total, $total_fiat)
    {
        $already_paid = 0;
        $already_paid_fiat = 0;
        $remaining = $total;
        $remaining_pending = $total;
        $remaining_fiat = $total_fiat;

        if (!empty($history)) {
            foreach ($history as $uuid => $item) {
                if ((int)$item['pending'] === 0) {
                    $remaining = bcsub(\BlockBee\Utils\Helper::sig_fig($remaining, 8), $item['value_paid'], 8);
                }

                $remaining_pending = bcsub(\BlockBee\Utils\Helper::sig_fig($remaining_pending, 8), $item['value_paid'], 8);
                $remaining_fiat = bcsub(\BlockBee\Utils\Helper::sig_fig($remaining_fiat, 8), $item['value_paid_fiat'], 8);

                $already_paid = bcadd(\BlockBee\Utils\Helper::sig_fig($already_paid, 8), $item['value_paid'], 8);
                $already_paid_fiat = bcadd(\BlockBee\Utils\Helper::sig_fig($already_paid_fiat, 8), $item['value_paid_fiat'], 8);
            }
        }

        return [
            'already_paid' => (float)$already_paid,
            'already_paid_fiat' => (float)$already_paid_fiat,
            'remaining' => (float)$remaining,
            'remaining_pending' => (float)$remaining_pending,
            'remaining_fiat' => (float)$remaining_fiat
        ];
    }

    /**
     * WooCommerce Subscriptions Integration
     */
    function scheduled_subscription_mail($amount, $renewal_order)
    {

        $order = $renewal_order;

        if (empty($order->get_meta('blockbee_paid'))) {
            $mailer = WC()->mailer();

            // HPOS-safe recipient resolution. get_post_meta('_customer_user')
            // is empty under authoritative HPOS (orders are not posts), which
            // previously sent the reminder to an empty address.
            $recipient = $order->get_billing_email();
            if (empty($recipient)) {
                $customer = new \WC_Customer($order->get_customer_id());
                $recipient = $customer->get_email();
            }

            $subject = sprintf('[%s] %s', get_bloginfo('name'), __('Please renew your subscription', 'blockbee'));
            $headers = 'From: ' . get_bloginfo('name') . ' <' . get_option('admin_email') . '>';

            $content = wc_get_template_html('emails/renewal-email.php', array(
                'order' => $order,
                'email_heading' => get_bloginfo('name'),
                'sent_to_admin' => false,
                'plain_text' => false,
                'email' => $mailer
            ), plugin_dir_path(dirname(__FILE__)), plugin_dir_path(dirname(__FILE__)));

            $mailer->send($recipient, $subject, $content, $headers);

            $order->add_meta_data('blockbee_paid', '1');
            $order->save_meta_data();
        }
    }

    private function maybe_complete_virtual_order($order)
    {
        // payment_complete() leaves e.g. a refunded order as it is: so must this.
        if (!$this->virtual_complete || !$order->is_paid()) {
            return;
        }

        $count_products = count($order->get_items());
        $count_virtual = 0;

        foreach ($order->get_items() as $order_item) {
            $item = wc_get_product($order_item->get_product_id());

            if (!$item) {
                continue;
            }

            $variation_id = $order_item->get_variation_id();
            $item_obj = ($item->get_type() === 'variable' && $variation_id)
                ? wc_get_product($variation_id)
                : $item;

            if ($item_obj && $item_obj->is_virtual()) {
                $count_virtual += 1;
            }
        }

        if ($count_products > 0 && $count_virtual === $count_products) {
            $order->update_status('completed');
        }
    }

    private function generate_nonce($len = 32)
    {
        $data = str_split('abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789');

        $nonce = [];
        for ($i = 0; $i < $len; $i++) {
            $nonce[] = $data[random_int(0, count($data) - 1)];
        }

        return implode('', $nonce);
    }

    function handling_fee()
    {
        if (is_admin() && !defined('DOING_AJAX')) {
            return;
        }

        $chosen_payment_id = WC()->session->get('chosen_payment_method');

        if ($chosen_payment_id != 'blockbee') {
            return;
        }

        $apikey = $this->get_option('api_key');

        $total_fee = $this->get_option('fee_order_percentage') === '0' ? 0 : (float)$this->get_option('fee_order_percentage');

        $fee_order = 0;

        if ($total_fee !== 0 || $this->add_blockchain_fee) {
            if ($total_fee !== 0) {
                $fee_order = (float)WC()->cart->subtotal * $total_fee;
            }

            $selected = WC()->session->get('blockbee_coin');

            if (!empty($selected) && $selected !== 'none' && $this->add_blockchain_fee) {
                $est = \BlockBee\Utils\Api::get_estimate($selected, $apikey);

                // get_estimate() returns null on API error; guard before deref.
                $currency = get_woocommerce_currency();
                if (is_object($est) && isset($est->{$currency})) {
                    $fee_order += (float)$est->{$currency};
                }
            }

            if (empty($fee_order)) {
                return;
            }

            WC()->cart->add_fee(__('Service Fee', 'blockbee'), $fee_order, true);
        }
    }

    /**
     * Re-assert the BlockBee "Service Fee" on the order for the coin actually
     * being charged. handling_fee() estimates the blockchain portion from the
     * session coin during cart calculation, which a shopper can set to a
     * different (cheaper-fee) coin than the one they submit (P2). This recomputes
     * the fee from $coin and rewrites the fee line so the order total is correct.
     */
    private function reconcile_blockchain_fee($order, $coin)
    {
        if (!$this->add_blockchain_fee) {
            // Only the coin-independent percentage fee applies; nothing to reconcile.
            return;
        }

        $fee_name = __('Service Fee', 'blockbee');

        $fee_item = null;
        foreach ($order->get_items('fee') as $item) {
            if ($item->get_name() === $fee_name) {
                $fee_item = $item;
                break;
            }
        }

        // Percentage portion (coin-independent), recomputed from the order subtotal.
        $total_fee = $this->get_option('fee_order_percentage') === '0' ? 0 : (float)$this->get_option('fee_order_percentage');
        $percentage_fee = $total_fee !== 0 ? (float)$order->get_subtotal() * $total_fee : 0;

        // Blockchain portion for the coin actually being charged.
        $blockchain_fee = 0;
        $est = \BlockBee\Utils\Api::get_estimate($coin, $this->get_option('api_key'));
        $currency = $order->get_currency() ?: get_woocommerce_currency();
        if (is_object($est) && isset($est->{$currency})) {
            $blockchain_fee = (float)$est->{$currency};
        }

        $correct_fee = round($percentage_fee + $blockchain_fee, wc_get_price_decimals());

        if ($fee_item) {
            if ($correct_fee > 0) {
                $fee_item->set_amount($correct_fee);
                $fee_item->set_total($correct_fee);
                $fee_item->save();
            } else {
                $order->remove_item($fee_item->get_id());
            }
        } elseif ($correct_fee > 0) {
            // No fee line existed (e.g. session coin was 'none' at cart time);
            // add the correct one now.
            $fee_item = new \WC_Order_Item_Fee();
            $fee_item->set_name($fee_name);
            $fee_item->set_amount($correct_fee);
            $fee_item->set_total($correct_fee);
            $fee_item->set_tax_status('taxable');
            $order->add_item($fee_item);
        }

        // Recompute order totals so $order->get_total('edit') reflects the fee.
        $order->calculate_totals();
    }

    private function is_gateway_active(): bool
    {
        return $this->enabled === 'yes' && !empty($this->api_key);
    }

    private function is_picker_enabled(): bool
    {
        return $this->is_gateway_active() && !$this->checkout_enabled && !empty($this->coins) && is_array($this->coins);
    }

    private function has_checkout_fee(): bool
    {
        return (float) $this->fee_order_percentage > 0;
    }

    public function enqueue_picker_style()
    {
        wp_enqueue_style(
            'blockbee-blocks-styles',
            $this->asset_url('static/blocks-styles.css'),
            array(),
            BLOCKBEE_PLUGIN_VERSION
        );
    }

    public function enqueue_checkout_script()
    {
        wp_enqueue_script(
            'blockbee-checkout',
            $this->asset_url('static/checkout.js'),
            array(),
            BLOCKBEE_PLUGIN_VERSION,
            true
        );
    }

    public function maybe_enqueue_checkout_assets()
    {
        if (function_exists('is_admin') && is_admin()) {
            return;
        }

        if (!$this->is_gateway_active()) {
            return;
        }

        if (function_exists('is_order_received_page') && is_order_received_page()) {
            return;
        }

        $is_order_pay = function_exists('is_checkout_pay_page') && is_checkout_pay_page();
        if ($is_order_pay) {
            if ($this->is_picker_enabled()) {
                $this->enqueue_picker_style();
                if ($this->show_crypto_logos) {
                    $this->enqueue_checkout_script();
                }
            }
            return;
        }

        if (
            !function_exists('is_checkout') ||
            !is_checkout() ||
            (function_exists('is_wc_endpoint_url') && is_wc_endpoint_url()) ||
            \BlockBee\Utils\Helper::is_checkout_block_page()
        ) {
            return;
        }

        if ($this->is_picker_enabled()) {
            $this->enqueue_picker_style();
            $this->enqueue_checkout_script();
        } elseif ($this->has_checkout_fee()) {
            $this->enqueue_checkout_script();
        }
    }

    function refresh_checkout()
    {
        $this->maybe_enqueue_checkout_assets();
    }

    function chosen_currency_value_to_wc_session($posted_data)
    {
        parse_str($posted_data, $fields);

        if (isset($fields['blockbee_coin'])) {
            $coin = sanitize_text_field($fields['blockbee_coin']);

            // Mirror the coin validation: only store 'none' or a currently-
            // supported coin, so an arbitrary string cannot reach handling_fee()
            // -> get_estimate() and outbound API URLs.
            if ($coin === 'none' || array_key_exists($coin, self::load_coins())) {
                WC()->session->set('blockbee_coin', $coin);
            }
        }
    }

    public function process_admin_options()
    {
        parent::process_admin_options();
    }

    function add_email_link($order, $sent_to_admin, $plain_text, $email)
    {
        if ($order->get_meta('_blockbee_email_link_added') === 'yes') {
            return;
        }

        if ($email->id == 'customer_on_hold_order') {
            $link = esc_url($order->get_meta('blockbee_checkout') === 'true' ? $order->get_meta('blockbee_payment_url') : $order->get_checkout_order_received_url());

            if ($plain_text) {
                echo $link;
            } else {
                echo wp_kses_post('<div style="text-align:center; margin-bottom: 30px;"><a style="display:block;text-align:center;margin: 40px auto; font-size: 16px; font-weight: bold;" href="' . esc_url($link) . '" target="_blank">' . __('Check your payment status', 'blockbee') . '</a></div>');
            }

            $order->update_meta_data('_blockbee_email_link_added', 'yes');
            $order->save();
        }
    }

    function add_order_link($actions, $order)
    {
        if ($order->has_status('on-hold') && $order->get_payment_method() === 'blockbee' && $order->get_meta('blockbee_expired') !== '1') {
            $is_checkout = $order->get_meta('blockbee_checkout') === 'true';

            if ($is_checkout && $this->deadline_passed($order)) {
                return $actions;
            }

            $action_slug = 'blockbee_payment_url';
            $link = esc_url($is_checkout ? $order->get_meta('blockbee_payment_url') : $order->get_checkout_order_received_url());

            $actions[$action_slug] = array(
                'url' => $link,
                'name' => __('Pay', 'blockbee'),
            );
        }
        return $actions;
    }

    function get_private_order_notes($order)
    {
        $results = wc_get_order_notes([
            'order_in' => $order->get_id(),
            'order__in' => $order->get_id()
        ]);

        foreach ($results as $note) {
            if (!$note->customer_note) {
                $order_note[] = array(
                    'note_id' => $note->id,
                    'note_date' => $note->date_created,
                    'note_content' => $note->content,
                );
            }
        }

        return $order_note;
    }

    private function render_order_payment_details($order)
    {
        $coin = strtoupper(trim((string) $order->get_meta('blockbee_currency')));
        $format = trim(get_option('date_format') . ' ' . get_option('time_format')) ?: 'Y-m-d H:i';
        $total = $this->sync_order_total($order, false) ? '' : (string) $order->get_meta('blockbee_total');
        $rows = array_filter([
            [__('Cryptocurrency', 'blockbee'), $coin],
            [__('Payment address', 'blockbee'), (string) $order->get_meta('blockbee_address')],
            [__('Order total in crypto', 'blockbee'), $total !== '' ? trim($total . ' ' . $coin) : ''],
        ], function ($r) {
            return $r[1] !== '';
        });

        $history = json_decode((string) $order->get_meta('blockbee_history'), true);
        $payments = [];
        foreach (is_array($history) ? $history : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $amount = isset($item['value_paid']) && is_scalar($item['value_paid']) ? (string) $item['value_paid'] : '';
            $parts = array_filter([
                trim($amount . ' ' . $coin),
                isset($item['timestamp']) && is_numeric($item['timestamp']) && (int) $item['timestamp'] > 0 ? wp_date($format, (int) $item['timestamp']) : '',
                !empty($item['pending']) ? __('Waiting for network confirmation', 'blockbee') : '',
            ], 'strlen');
            if ($parts) {
                $payments[] = implode(' — ', $parts);
            }
        }
        if (!$payments && ($paid = (string) $order->get_meta('blockbee_currency_amount')) !== '') {
            $payments[] = trim($paid . ' ' . $coin);
        }
        if ($payments) {
            $rows[] = [__('Payments received', 'blockbee'), $payments];
        }
        if (!$order->get_date_paid() && (string) $order->get_meta('blockbee_version') !== '') {
            $deadline = $this->payment_deadline($order);
            $rows[] = [__('Payment deadline', 'blockbee'), $deadline !== null ? wp_date($format, $deadline) : __('Never', 'blockbee')];
        }

        foreach ($rows as [$label, $value]) {
            echo '<p class="form-field form-field-wide" style="overflow-wrap:anywhere"><strong>' . esc_html($label) . ':</strong>';
            echo is_array($value) ? '<br/>' . implode('<br/>', array_map('esc_html', $value)) : ' ' . esc_html($value);
            echo "</p>\n";
        }
    }

    function order_detail_validate_logs($order)
    {
        if (WC_BlockBee_Gateway::$HAS_TRIGGERED) {
            return;
        }

        if ($order->get_payment_method() !== 'blockbee') {
            return;
        }

        $this->render_order_payment_details($order);
        WC_BlockBee_Gateway::$HAS_TRIGGERED = true;

        if ($order->is_paid()) {
            return;
        }

        $ajax_url = add_query_arg(array(
            'action' => 'blockbee_validate_logs',
            'order_id' => $order->get_ID(),
            '_wpnonce' => wp_create_nonce('blockbee_validate_logs'),
        ), home_url('/wp-admin/admin-ajax.php'));
        $validate_config = array(
            'url' => $ajax_url,
            'checkingText' => __('Checking', 'blockbee'),
        );
        $encoded_validate_config = function_exists('wp_json_encode')
            ? wp_json_encode($validate_config, JSON_HEX_TAG | JSON_HEX_AMP)
            : json_encode($validate_config, JSON_HEX_TAG | JSON_HEX_AMP);
        ?>
        <p class="form-field form-field-wide wc-customer-user">
            <small style="display: block;">
                <?php echo sprintf(esc_attr__('If the order is not being updated, your ISP is probably blocking our IPs (%1$s and %2$s): please try to get them whitelisted and feel free to contact us anytime to get support (link to our contact page). In the meantime you can refresh the status of any payment by clicking this button below:', 'blockbee'), '51.77.105.132', '135.125.112.47'); ?>
            </small>
        </p>
        <a style="margin-top: 1rem;margin-bottom: 1rem;" id="validate_callbacks" class="button action" href="#">
            <?php echo esc_attr__('Check for Callbacks', 'blockbee'); ?>
        </a>
        <script>
            (function (cfg) {
                function init() {
                    var btn = document.getElementById('validate_callbacks');
                    if (!btn || btn.dataset.blockbeeBound === '1') {
                        return;
                    }
                    btn.dataset.blockbeeBound = '1';
                    var inFlight = false;

                    btn.addEventListener('click', function (e) {
                        e.preventDefault();
                        if (inFlight) {
                            return;
                        }
                        inFlight = true;
                        btn.textContent = cfg.checkingText;
                        btn.setAttribute('aria-disabled', 'true');
                        btn.setAttribute('aria-busy', 'true');

                        var reloaded = false;
                        var reload = function () {
                            if (reloaded) {
                                return;
                            }
                            reloaded = true;
                            if (window.location && typeof window.location.reload === 'function') {
                                window.location.reload();
                            }
                        };

                        if (typeof window.fetch === 'function') {
                            try {
                                Promise.resolve(window.fetch(cfg.url, {
                                    method: 'GET',
                                    credentials: 'same-origin',
                                    cache: 'no-store',
                                    headers: {
                                        'Accept': 'application/json',
                                        'X-Requested-With': 'XMLHttpRequest'
                                    }
                                })).then(function (res) {
                                    return res && typeof res.text === 'function' ? res.text() : null;
                                }).then(function (body) {
                                    if (typeof body === 'string' && body) {
                                        try {
                                            var parsed = JSON.parse(body);
                                            if (parsed && parsed.success === false && typeof parsed.data === 'string' && parsed.data && typeof window.alert === 'function') {
                                                window.alert(parsed.data);
                                            }
                                        } catch (err) {
                                            // Non-JSON reply only reloads.
                                        }
                                    }
                                    reload();
                                }, reload);
                            } catch (err) {
                                reload();
                            }
                        } else if (typeof window.XMLHttpRequest === 'function') {
                            try {
                                var xhr = new window.XMLHttpRequest();
                                xhr.open('GET', cfg.url, true);
                                xhr.setRequestHeader('Accept', 'application/json');
                                xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
                                xhr.onloadend = reload;
                                xhr.onerror = reload;
                                xhr.send();
                            } catch (err) {
                                reload();
                            }
                        } else {
                            reload();
                        }
                    });
                }

                if (document.readyState === 'loading') {
                    document.addEventListener('DOMContentLoaded', init, { once: true });
                } else {
                    init();
                }
            })(<?php echo is_string($encoded_validate_config) ? $encoded_validate_config : '{}'; ?>);
        </script>
        <?php
    }

    /**
     * The order as the database holds it now. WordPress keeps orders it has
     * loaded in an in-request cache, so a plain wc_get_order() after taking the
     * lock could return the state from before a callback finished.
     */
    private function fresh_order($order_id)
    {
        if (function_exists('clean_post_cache')) {
            clean_post_cache($order_id);
        }

        // The order cache WooCommerce adds with HPOS.
        $cache_class = 'Automattic\\WooCommerce\\Caches\\OrderCache';

        if (function_exists('wc_get_container') && class_exists($cache_class)) {
            try {
                wc_get_container()->get($cache_class)->remove($order_id);
            } catch (\Throwable $e) {
                // No order cache to clear.
            }
        }

        // WooCommerce's optional HPOS datastore cache (order data and meta).
        if (class_exists('\\WC_Data_Store')) {
            try {
                \WC_Data_Store::load('order')->clear_cached_data([$order_id]);
            } catch (\Throwable $e) {
                // No datastore cache to clear.
            }
        }

        $order = wc_get_order($order_id);

        // With orders stored as posts, WooCommerce keeps the order's meta in one
        // more cache, which clean_post_cache() doesn't clear.
        if ($order) {
            $order->read_meta_data(true);
        }

        return $order;
    }

    /**
     * Whether the order was already paid in the current attempt (a newer
     * payment attempt sets a later blockbee_started_at), whatever its status.
     */
    private static function was_paid($order)
    {
        $paid = $order->get_date_paid();

        return $paid && $paid->getTimestamp() >= (int) $order->get_meta('blockbee_started_at');
    }

    /**
     * Whether the order is on hold after already being paid in the current
     * attempt (a newer payment attempt sets a later blockbee_started_at).
     */
    private static function is_held($order)
    {
        return $order->has_status('on-hold') && self::was_paid($order);
    }

    public static function note_held_order($order_id, $order = null)
    {
        $order = $order instanceof \WC_Order ? $order : wc_get_order($order_id);

        if ($order instanceof \WC_Order && $order->get_payment_method() === 'blockbee' && self::is_held($order)) {
            $unpaid = empty(json_decode((string) $order->get_meta('blockbee_history'), true))
                && empty(json_decode((string) $order->get_meta('blockbee_late_txid'), true))
                && (string) $order->get_meta('blockbee_txids') === '';
            $order->add_order_note(
                $unpaid
                    ? __('This order was marked as paid, but no crypto payment has been received. It stays on hold, even if the customer pays, until you change its status.', 'blockbee')
                    : __('This order was already paid. It stays on hold until you change its status.', 'blockbee'),
                false
            );
        }
    }

    /**
     * Whether the order's confirmed payments cover its total due, tolerance
     * included. Only reads: the history holds signed callback data only.
     */
    private function is_covered($order)
    {
        // Only an order still waiting for payment: never one that was already
        // paid in this attempt (even if put back on hold or pending), or closed.
        if ($order->is_paid() || !$order->has_status(['on-hold', 'pending'])
            || $order->get_meta('blockbee_checkout') === 'true' || self::was_paid($order)) {
            return false;
        }

        if (empty(json_decode($order->get_meta('blockbee_history'), true))) {
            return false;
        }

        $calc = $this->calc_in_time($order);

        return $calc !== null && $calc['remaining'] <= 0;
    }

    /**
     * Refreshes an older payment date from an earlier attempt right before
     * payment_complete(), so the new attempt can still be held later.
     */
    private function refresh_date_paid($order)
    {
        $valid = apply_filters('woocommerce_valid_order_statuses_for_payment_complete', ['on-hold', 'pending', 'failed', 'cancelled'], $order);
        $paid = $order->get_date_paid();
        if ($order->has_status($valid) && $paid && $paid->getTimestamp() < (int) $order->get_meta('blockbee_started_at')) {
            $order->set_date_paid(time());
        }
    }

    /**
     * Marks the order paid when its confirmed payments already cover the total
     * due. The callback normally does this, but a re-quote can lower the total
     * below what was paid after the last callback, and then no callback comes
     * to settle the order. The caller holds the order lock.
     */
    private function settle_if_covered($order)
    {
        if (!$this->is_covered($order)) {
            return false;
        }

        $order->add_order_note(__('Confirmed payments cover the updated total. Order marked as paid.', 'blockbee'), false);
        $this->refresh_date_paid($order);
        $order->payment_complete($order->get_meta('blockbee_address'));
        $this->maybe_complete_virtual_order($order);
        $order->save();

        return true;
    }

    /**
     * settle_if_covered() for the status poll. Takes the order lock without
     * waiting (if a callback or re-quote holds it, the next poll tries again)
     * and re-reads the order under it.
     */
    private function settle_from_poll($order)
    {
        if (!$this->is_covered($order)) {
            return false;
        }

        global $wpdb;
        $lock_name = 'blockbee_order_' . (int)$order->get_id();
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 0));

        if ((string)$locked === '0') {
            return false;
        }

        try {
            $fresh = $this->fresh_order($order->get_id());

            return $fresh ? $this->settle_if_covered($fresh) : false;
        } finally {
            if ((string)$locked === '1') {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
            }
        }
    }

    function refresh_value($order)
    {
        // thankyou_page() calls this unconditionally; paid and cancelled orders stay as they are.
        if ($order->is_paid() || !$order->has_status(['on-hold', 'pending'])) {
            return false;
        }

        $value_refresh = (int)$this->refresh_value_interval;
        $last_price_update = $order->get_meta('blockbee_last_price_update');
        $interval_elapsed = $value_refresh > 0
            && !empty($last_price_update)
            && (int)$last_price_update + $value_refresh < time();

        // Nothing to do until a refresh interval elapsed or the order total changed.
        if (!$interval_elapsed && !$this->sync_order_total($order, false)) {
            return false;
        }

        // The payment page polls every 5 s without waiting for the previous
        // answer, so during a slow /convert/ each poll would start its own
        // re-quote and tie up a PHP worker. Allow one re-quote per order at a
        // time, with the same lock as validate_payment() so it can't race a
        // callback either. '0' = busy: this poll just reads the current state.
        // NULL (no lock function, e.g. a non-MySQL database layer) carries on;
        // claiming the slot early in refresh_value_locked() still stops most
        // of the overlap.
        global $wpdb;
        $lock_name = 'blockbee_order_' . (int)$order->get_id();
        $locked = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock_name, 0));

        if ((string)$locked === '0') {
            return false;
        }

        try {
            return $this->refresh_value_locked($order->get_id(), $value_refresh);
        } finally {
            if ((string)$locked === '1') {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock_name));
            }
        }
    }

    /**
     * The re-quote itself. refresh_value() holds the order lock around it.
     * Returns true when the order may have changed, so the caller reloads it.
     */
    private function refresh_value_locked($order_id, $value_refresh)
    {
        // Re-read under the lock: another request may have just refreshed.
        $order = $this->fresh_order($order_id);

        // It may have been paid or cancelled meanwhile.
        if (!$order || $order->is_paid() || !$order->has_status(['on-hold', 'pending'])) {
            return false;
        }

        $last_price_update = $order->get_meta('blockbee_last_price_update');
        $interval_elapsed = $value_refresh > 0
            && !empty($last_price_update)
            && (int)$last_price_update + $value_refresh < time();

        // Scale first so any price quote after it records the scaled total as
        // the previous price, and a failed quote cannot lose the change.
        $scaled = $this->sync_order_total($order);

        if (!$scaled && !$interval_elapsed) {
            return true;
        }

        if ($interval_elapsed) {
            // Claim the slot before any API call, so polls that arrive during a
            // slow /convert/ don't start their own re-quote. This also resets the
            // on-page countdown, whether or not the quote below succeeds.
            $order->update_meta_data('blockbee_last_price_update', time());
        }
        $order->save_meta_data();

        $min_tx = (float)$order->get_meta('blockbee_min');
        $history = json_decode($order->get_meta('blockbee_history'), true);
        $apikey = $this->api_key;
        $order_total = $order->get_total('edit');
        $stored_total = self::positive_amount($order->get_meta('blockbee_total'));

        $tries = 1;
        $timeout = 10;
        $renew_qr = $scaled;
        $crypto_total = $stored_total;

        if ($interval_elapsed) {
            if ($stored_total === null) {
                // No valid quote stored (1.6.2 and earlier saved "0" after a failed
                // refresh): nothing to protect, so always try to re-quote, even
                // with a payment in flight.
                $requote = true;
            } else {
                // Re-quote only when it is safe to change the amount owed, i.e. no
                // unconfirmed payment is in flight. $remaining counts confirmed txs
                // only; $remaining_pending counts pending ones too, so they differ
                // exactly while a payment is unconfirmed.
                $calc = $this->calc_order($history, $stored_total, $order_total);
                // Never after the time limit or on a held paid order: the last price stands.
                $requote = !$this->deadline_passed($order) && !self::is_held($order)
                    && $calc['remaining'] === $calc['remaining_pending'] && $calc['remaining_pending'] > 0;
            }

            if ($requote) {
                // This runs inside a shopper's request (the status poll or the
                // thank-you page), so each API call gets one 10 s try instead of
                // 3 x 30 s. A failed quote just waits for the next interval.
                // null = the quote failed: keep the previous total and QR code.
                $quoted = $this->requote_total($order, $tries, $timeout);

                if ($quoted !== null) {
                    $crypto_total = $quoted;
                    $renew_qr = true;
                }
            }
        }

        if ($renew_qr && $crypto_total !== null) {
            $calc_new = $this->calc_order($history, $crypto_total, $order_total);
            $remaining_new = $calc_new['remaining_pending'];

            if ($remaining_new > 0) {
                $qr_value = $remaining_new <= $min_tx ? $min_tx : $remaining_new;
                $qr = \BlockBee\Utils\Api::get_static_qrcode($order->get_meta('blockbee_address'), $order->get_meta('blockbee_currency'), number_format($qr_value, 8, '.', ''), $apikey, $this->qrcode_size, $tries, $timeout);

                if (is_array($qr) && !empty($qr['qr_code'])) {
                    $order->update_meta_data('blockbee_qr_code_value', $qr['qr_code']);
                } elseif ($scaled) {
                    // Never keep a QR code with the old amount; fall back to the address-only code.
                    $plain_qr = $order->get_meta('blockbee_qr_code');
                    if (!empty($plain_qr)) {
                        $order->update_meta_data('blockbee_qr_code_value', $plain_qr);
                    }
                }
            }
        }

        $order->save_meta_data();

        // A re-quote or lowered total can put the total below what was already
        // paid, and no callback may come after it: settle the order here.
        $this->settle_if_covered($order);

        return true;
    }
}
