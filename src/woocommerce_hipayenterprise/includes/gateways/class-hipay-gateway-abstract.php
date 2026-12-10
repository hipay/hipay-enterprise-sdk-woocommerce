<?php
/**
 * HiPay Enterprise SDK WooCommerce
 *
 * 2018 HiPay
 *
 * NOTICE OF LICENSE
 *
 * @author    HiPay <support.tpp@hipay.com>
 * @copyright 2018 HiPay
 * @license   https://github.com/hipay/hipay-enterprise-sdk-woocommerce/blob/master/LICENSE.md
 */

if (!defined('ABSPATH')) {
    exit;
    // Exit if accessed directly
}

/**
 *
 * @author      HiPay <support.tpp@hipay.com>
 * @copyright   Copyright (c) 2018 - HiPay
 * @license     https://github.com/hipay/hipay-enterprise-sdk-woocommerce/blob/master/LICENSE.md
 * @link    https://github.com/hipay/hipay-enterprise-sdk-woocommerce
 */
class Hipay_Gateway_Abstract extends WC_Payment_Gateway
{

    const TEXT_DOMAIN = "hipayenterprise";

    /**
     * @var Hipay_Log
     */
    public $logs;

    /**
     * @var Hipay_Settings_Handler
     */
    public $settingsHandler;

    /**
     * @var Hipay_Config
     */
    public $confHelper;

    /**
     * @var
     */
    public $plugin_version;

    /**
     * @var Hipay_Api_Request_Handler
     */
    protected $apiRequestHandler;

    /**
     * @var
     */
    protected $notifications;

    /**
     * Order of the order-pay page, once it has passed the key and ownership checks.
     *
     * Shared by every gateway instance so the check runs once per request.
     *
     * @var WC_Order|null
     */
    private static $orderPayOrder = null;

    /**
     * Whether the order-pay order has already been resolved for this request.
     *
     * @var bool
     */
    private static $orderPayOrderResolved = false;

    /**
     * @var bool
     */
    private static $commonConfigHooked = false;

    /**
     * @var bool
     */
    private static $commonScriptsHooked = false;

    /**
     * @var bool
     */
    private static $paypalVersionHooked = false;

    /**
     * @var bool
     */
    private static $hostedFieldsDataLocalized = false;

    /**
     * @var
     */
    protected $paymentProduct;

    /**
     * @var
     */
    protected $username;

    /**
     * @var
     */
    protected $password;

    /**
     * @var
     */
    protected $sandbox;

    /**
     * Cache duration in seconds (5 minutes default)
     */
    const CACHE_DURATION = 300;

    /**
     * Hipay_Gateway_Abstract constructor.
     */
    public function __construct()
    {
        if (is_admin() && function_exists('get_plugin_data')) {
            $plugin_data = get_plugin_data(__FILE__);
            $this->plugin_version = $plugin_data['Version'];
        }

        $this->confHelper = new Hipay_Config();

        $this->confHelper->getConfigHipay();

        $this->logs = new Hipay_Log($this);

        $this->apiRequestHandler = new Hipay_Api_Request_Handler($this);

        $this->settingsHandler = new Hipay_Settings_Handler($this);

        if (version_compare(WC()->version, '3.0.0', '<=')) {
            $this->notifications[] = __(
                sprintf(
                    'Your Woocommerce version (%s) is not compatible with HiPay module.Please upgrade to minimum version 3.0.0',
                    WC()->version
                )
            );
        }

        $this->addActions();

        if (!self::$commonScriptsHooked) {
            self::$commonScriptsHooked = true;
            add_action('wp_enqueue_scripts', array($this, 'enqueue_common_scripts'), 5);
        }

        $this->sandbox = $this->confHelper->getAccount()["global"]["sandbox_mode"];
        $this->username = ($this->sandbox) ? $this->confHelper->getAccount()["sandbox"]["api_tokenjs_username_sandbox"]
            : $this->confHelper->getAccount()["production"]["api_tokenjs_username_production"];
        $this->password = ($this->sandbox) ? $this->confHelper->getAccount()["sandbox"]["api_tokenjs_password_publickey_sandbox"]
            : $this->confHelper->getAccount()["production"]["api_tokenjs_password_publickey_production"];

        if (!self::$commonConfigHooked) {
            self::$commonConfigHooked = true;
            add_action('wp_print_scripts', array($this, 'localize_common_config'), 4);
        }

        if ($this->paymentProduct === "paypal" && !self::$paypalVersionHooked) {
            self::$paypalVersionHooked = true;
            add_action('wp_print_scripts', array($this, 'localize_paypal_version'), 4);
        }
    }

    /**
     *
     * @return bool
     */
    protected function needsCommonConfig()
    {
        $needs = $this->isOrderPayPage()
            || ((is_checkout() || is_add_payment_method_page()) && !is_order_received_page());

        return (bool) apply_filters('hipay_needs_common_config', $needs, $this);
    }

    public function enqueue_common_scripts()
    {
        // Blocks checkout uses its own React components
        if ($this->is_blocks_checkout() || !$this->needsCommonConfig()) {
            return;
        }

        Hipay_SRI_Helper_Curl::enqueue_sdk_with_sri(
            $this->confHelper->getPaymentGlobal()["sdk_js_url"],
            'hipay-js-hosted-fields-sdk',
            array(),
            'all',
            true
        );

        wp_enqueue_script(
            'hipay-js-front',
            plugins_url('/assets/js/frontend/hosted-fields.js', WC_HIPAYENTERPRISE_BASE_FILE),
            array(),
            'all',
            true
        );
    }

    protected function localizeHostedFieldsData()
    {
        if (self::$hostedFieldsDataLocalized) {
            return;
        }

        self::$hostedFieldsDataLocalized = true;

        wp_localize_script(
            'hipay-js-front',
            'hipay_hosted_fields_data',
            array(
                "amount" => $this->getCurrentPaymentContext()['total'],
            )
        );
    }

    public function localize_common_config()
    {
        if (!wp_script_is('hipay-js-front', 'enqueued') || !$this->needsCommonConfig()) {
            return;
        }

        $hipay_config_data = array(
            "apiUsernameTokenJs" => $this->username,
            "apiPasswordTokenJs" => $this->password,
            "lang" => substr(apply_filters('hipay_locale', get_locale()), 0, 2),
            "environment" => $this->sandbox ? "stage" : "production",
            "fontFamily" => $this->confHelper->getHostedFieldsStyle()["fontFamily"],
            "color" => $this->confHelper->getHostedFieldsStyle()["color"],
            "fontSize" => $this->confHelper->getHostedFieldsStyle()["fontSize"],
            "fontWeight" => $this->confHelper->getHostedFieldsStyle()["fontWeight"],
            "placeholderColor" => $this->confHelper->getHostedFieldsStyle()["placeholderColor"],
            "caretColor" => $this->confHelper->getHostedFieldsStyle()["caretColor"],
            "iconColor" => $this->confHelper->getHostedFieldsStyle()["iconColor"],
            'useOneClick' => $this->getOneClickOptions(),
            'isOrderPayPage' => $this->isOrderPayPage()
        );

        $orderPayOrder = $this->getOrderPayOrder();

        if ($orderPayOrder) {
            $hipay_config_data["customerFirstName"] = $orderPayOrder->get_billing_first_name();
            $hipay_config_data["customerLastName"] = $orderPayOrder->get_billing_last_name();
        }

        wp_localize_script(
            'hipay-js-front',
            'hipay_config',
            $hipay_config_data
        );
    }

    public function localize_paypal_version()
    {
        if (!wp_script_is('hipay-js-front', 'enqueued') || !$this->needsCommonConfig()) {
            return;
        }

        wp_localize_script(
            'hipay-js-front',
            'paypal_version',
            ['v2' => $this->isPaypalV2()]
        );
    }

    /**
     * @return bool|array
     */
    protected function getOneClickOptions()
    {
        if (!is_user_logged_in() || !$this->confHelper->isOneClick()) {
            return false;
        }

        $options = [];
        $options['card_count'] = $this->confHelper->getPaymentGlobal()['number_saved_cards_displayed'] ?? time();
        $options['switch_color'] = $this->confHelper->getPaymentGlobal()['switch_color_input'] ?? '#02A17B';
        $options['checkbox_color'] = $this->confHelper->getPaymentGlobal()['checkbox_color_input'] ?? '#02A17B';

        return $options;
    }

    /**
     * @return string
     */
    public function getPaymentProduct()
    {
        return $this->paymentProduct;
    }

    /**
     * @return Hipay_Api
     */
    public function getApi()
    {
        return $this->apiRequestHandler->getApi();
    }

    /**
     * Add common action callback
     */
    public function addActions()
    {
        add_filter('woocommerce_available_payment_gateways', array($this, 'available_payment_gateways'));
        add_filter('woocommerce_payment_methods_list_item', array($this, 'custom_payment_methods_list_item'), 10, 2);

        add_action(
            'woocommerce_update_options_payment_gateways_' . $this->id,
            array($this, 'process_admin_options')
        );
        add_action('woocommerce_update_options_payment_gateways_' . $this->id, array($this, 'save_settings'));
    }

    /**
     * @param $available_gateways
     * @return mixed
     */
    public function available_payment_gateways($available_gateways)
    {
        if ($this->is_store_api_request() || $this->is_blocks_checkout()) {
            return $available_gateways;
        }

        if (isset(WC()->cart)) {
            foreach ($available_gateways as $id => $gateway) {
                if ($id == $this->id && !$gateway->isAvailableForCurrentCart()) {
                    unset($available_gateways [$id]);
                }
            }
        }
        return $available_gateways;
    }

    /**
     * @return boolean
     */
    protected function is_store_api_request()
    {
        if (!defined('REST_REQUEST') || !REST_REQUEST) {
            return false;
        }

        $request_uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';

        return false !== strpos($request_uri, '/wc/store');
    }

    /**
     * Hide "Make default" button for specific payment methods
     *
     * @param array $list_item
     * @param WC_Payment_Token $payment_token
     * @return array
     */
    public function custom_payment_methods_list_item($list_item, $payment_token)
    {
        // Check if this is your HiPay payment method
        if ($payment_token->get_gateway_id() === $this->id) {
            $token_data = $payment_token->get_data();

            if (isset($token_data['authorized']) && !$token_data['authorized']) {
                return null;
            }

            if (isset($list_item['actions']['default'])) {
                unset($list_item['actions']['default']);
            }
        }
        return $list_item;
    }

    /**
     * Check if payment method is available for current cart
     *
     * @return boolean
     */
    public function isAvailableForCurrentCart()
    {
        $context = $this->getCurrentPaymentContext();
        $activatedPayments = Hipay_Helper::getActivatedPaymentByCountryAndCurrency(
            $this,
            $this->paymentProduct,
            $context['country'],
            $context['currency'],
            $context['total']
        );

        return !empty($activatedPayments);
    }


    /**
     * Server-side eligibility check on the order itself (billing country, currency, total).
     *
     * @param int $order_id
     * @throws Hipay_Payment_Exception
     */
    protected function assertOrderEligibility($order_id)
    {
        $order = wc_get_order($order_id);

        if (!$order) {
            throw new Hipay_Payment_Exception(
                __("Order not found.", "hipayenterprise"),
                "",
                "fail"
            );
        }

        $activatedPayments = Hipay_Helper::getActivatedPaymentByCountryAndCurrency(
            $this,
            $this->paymentProduct,
            $order->get_billing_country(),
            $order->get_currency(),
            (float) $order->get_total()
        );

        if (empty($activatedPayments)) {
            $this->logs->logInfos(
                "# Payment method " . $this->paymentProduct . " not authorized for order " . $order_id
                . ": country=" . $order->get_billing_country()
                . ", currency=" . $order->get_currency()
                . ", total=" . $order->get_total()
            );

            throw new Hipay_Payment_Exception(
                __("This payment method is not available for your country, currency or order amount.", "hipayenterprise"),
                "",
                "fail"
            );
        }
    }

    /**
     * @param Hipay_Payment_Exception $e
     * @return array
     */
    protected function handlePaymentError(Hipay_Payment_Exception $e)
    {
        wc_add_notice(
            $e->getMessage(),
            'error'
        );

        $this->logs->logException($e);

        return array(
            'result' => $e->getType(),
            'redirect' => $e->getRedirectUrl(),
        );
    }

    /**
     * @param $template
     * @param $type
     * @param array $args
     */
    public function process_template($template, $type, $args = array())
    {
        extract($args);
        $file = WC_HIPAYENTERPRISE_PATH . 'includes/' . $type . '/template/' . $template;
        include $file;
    }

    /**
     * @param int $order_id
     * @param null $amount
     * @param string $reason
     * @return array
     * @throws Exception
     */
    public function process_refund($order_id, $amount = null, $reason = "")
    {
        try {
            $this->logs->logInfos(" # Process Refund for  " . $order_id);

            $redirect = $this->apiRequestHandler->handleMaintenance(
                \HiPay\Fullservice\Enum\Transaction\Operation::REFUND,
                array(
                    "order_id" => $order_id,
                    "amount" => (float)$amount
                )
            );

            return array(
                'result' => 'success',
                'redirect' => $redirect,
            );
        } catch (Hipay_Payment_Exception $e) {
            return $this->handlePaymentError($e);
        }
    }

    /**
     * Manual Capture
     *
     * @param $order_id
     * @param null $amount
     * @param string $reason
     * @return array
     * @throws Exception
     */
    public function process_capture($order_id, $amount = null, $reason = "")
    {
        try {
            $this->logs->logInfos(" # Process Manual Capture for  " . $order_id);

            $redirect = $this->apiRequestHandler->handleMaintenance(
                \HiPay\Fullservice\Enum\Transaction\Operation::CAPTURE,
                array(
                    "order_id" => $order_id,
                    "amount" => (float)$amount
                )
            );

            $this->logs->logInfos(" # End Process Manual Capture for  " . $order_id);
            return array(
                'result' => 'success',
                'redirect' => $redirect,
            );
        } catch (Hipay_Payment_Exception $e) {
            return $this->handlePaymentError($e);
        }
    }

    /**
     * Order cancel
     *
     * @param $order_id
     * @param null $amount
     * @param string $reason
     * @return array
     * @throws Exception
     */
    public function process_cancel($orderId)
    {
        try {
            $this->logs->logInfos(" # Process Cancel for  " . $orderId);

            $order = wc_get_order($orderId);

            $redirect = $this->apiRequestHandler->handleMaintenance(
                \HiPay\Fullservice\Enum\Transaction\Operation::CANCEL,
                array(
                    "order_id" => $orderId,
                    "transaction_reference" => $order->get_transaction_id(),
                )
            );

            $this->logs->logInfos(" # End Process Cancel for  " . $orderId);
            return array(
                'result' => 'success',
                'redirect' => $redirect,
            );
        } catch (Hipay_Payment_Exception $e) {
            return $this->handlePaymentError($e);
        }
    }

    /**
     * Get cached payment products
     *
     * @param string $paymentProduct Payment product code
     * @return array
     */
    protected function getCachedPaymentProducts($paymentProduct)
    {
        $cacheKey = sprintf(
            'hipay_payment_products_%s_%s',
            $paymentProduct,
            $this->sandbox ? 'sandbox' : 'production'
        );

        $cachedData = get_transient($cacheKey);

        if (!empty($cachedData) && is_array($cachedData)) {
            $this->logs->logInfos("Retrieved payment products from cache for: " . $paymentProduct);
            return $cachedData;
        }

        try {
            $products = $this->apiRequestHandler->getApi()->requestAvailablePayment([
                'payment_product' => $paymentProduct,
                'with_options' => true
            ]);

            $productsArray = [];
            foreach ($products as $product) {
                if ($product->getCode() === $paymentProduct && !empty($product->getOptions())) {
                    $productsArray[] = [
                        'code' => $product->getCode(),
                        'options' => $product->getOptions()
                    ];
                }
            }

            if (!empty($productsArray)) {
                set_transient($cacheKey, $productsArray, self::CACHE_DURATION);
                $this->logs->logInfos("Cached payment products for: " . $paymentProduct);
            }

            return $productsArray;
        } catch (Exception $e) {
            $this->logs->logException($e);
            return [];
        }
    }

    /**
     * Get PayPal options (now using unified caching)
     */
    public function getCachedPaypalOptions()
    {
        $products = $this->getCachedPaymentProducts('paypal');

        if (!empty($products)) {
            foreach ($products as $product) {
                if ($product['code'] === 'paypal') {
                    return $product['options'];
                }
            }
        }

        return [];
    }

    /**
     * Check if we're on the order-pay endpoint
     */
    protected function isOrderPayPage() {
        global $wp;
        return isset($wp->query_vars['order-pay']) && !empty($wp->query_vars['order-pay']);
    }

    /**
     * Order of the order-pay page, only when the caller is allowed to see it.
     *
     * WooCommerce refuses a missing or wrong key in the page content, after the scripts
     * have already been printed, so the gateways must check it themselves before putting
     * any order data in the page. Resolved once per request and reused by every caller,
     * so nothing reads the query var again after the check.
     *
     * @return WC_Order|null
     */
    protected function getOrderPayOrder()
    {
        if (!self::$orderPayOrderResolved) {
            self::$orderPayOrderResolved = true;
            self::$orderPayOrder = $this->resolveOrderPayOrder();
        }

        return self::$orderPayOrder;
    }

    /**
     * @return WC_Order|null
     */
    private function resolveOrderPayOrder()
    {
        if (!$this->isOrderPayPage()) {
            return null;
        }

        global $wp;
        $order = wc_get_order(absint($wp->query_vars['order-pay']));

        if (!$order instanceof WC_Order) {
            return null;
        }

        if (!isset($_GET['key']) || !is_string($_GET['key'])) {
            return null;
        }

        $orderKey = $order->get_order_key();
        if (!is_string($orderKey) || '' === $orderKey) {
            return null;
        }

        if (!hash_equals($orderKey, sanitize_text_field(wp_unslash($_GET['key'])))) {
            return null;
        }

        // A guest order is identified by its key alone; an order attached to a customer
        // is only visible to that customer.
        $customerId = (int) $order->get_customer_id();
        if (0 !== $customerId && $customerId !== get_current_user_id()) {
            return null;
        }

        return $order;
    }

    protected function getCurrentPaymentContext()
    {
        $order = $this->getOrderPayOrder();

        if ($order) {
            return array(
                'country' => $order->get_billing_country(),
                'currency' => $order->get_currency(),
                'total' => (float) $order->get_total()
            );
        }

        return array(
            'country' => WC()->customer->get_billing_country(),
            'currency' => get_woocommerce_currency(),
            'total' => (float) WC()->cart->get_totals()['total']
        );
    }
    
    /**
     * Check if current page is using blocks checkout
     * 
     * @return bool
     */
    protected function is_blocks_checkout()
    {
        if ($this->isOrderPayPage()) {
            return false;
        }

        // Check if we're on a checkout page with blocks
        if (function_exists('has_block') && is_checkout()) {
            global $post;
            if ($post && has_block('woocommerce/checkout', $post)) {
                return true;
            }
        }
        
        return false;
    }
}