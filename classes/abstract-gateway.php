<?php
/**
 * MIT License
 *
 * Copyright (c) 2023 OnPay.io
 *
 * Permission is hereby granted, free of charge, to any person obtaining a copy
 * of this software and associated documentation files (the "Software"), to deal
 * in the Software without restriction, including without limitation the rights
 * to use, copy, modify, merge, publish, distribute, sublicense, and/or sell
 * copies of the Software, and to permit persons to whom the Software is
 * furnished to do so, subject to the following conditions:
 *
 * The above copyright notice and this permission notice shall be included in all
 * copies or substantial portions of the Software.
 *
 * THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR
 * IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY,
 * FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE
 * AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER
 * LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM,
 * OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE
 * SOFTWARE.
 */

abstract class wc_onpay_gateway_abstract extends WC_Payment_Gateway {
    public function admin_options() {
        // Redirect to general plugin settings page
        wp_redirect(wc_onpay_query_helper::generate_url(['page' => 'wc-settings','tab' => WC_OnPay::WC_ONPAY_ID, 'section' => 'methods']));
        exit;
    }

    public function __construct() {}

    public function getMethodTitle() {
        if (is_admin()) {
            if (function_exists('get_current_screen')) {
                $currentScreen = get_current_screen();
                if (null !== $currentScreen && $currentScreen->base === 'woocommerce_page_wc-settings') {
                    return __('OnPay.io', 'wc-onpay');
                }
            }
            return $this->method_title . ' - ' . __('OnPay.io', 'wc-onpay');
        }
        return $this->method_title;
    }

    /**
     * Gets payment link and redirects browser to newly created payment
     */
    public function process_payment($order_id) {
        $order = new WC_Order($order_id);
        $updateMethod = class_exists('WC_Subscriptions_Change_Payment_Gateway') && WC_Subscriptions_Change_Payment_Gateway::$is_request_to_change_payment;
        $error = '';

        try {
            $paymentWindow = self::get_payment_window($order, $updateMethod);

            $redirect = self::getPaymentLink($paymentWindow);

            if ($updateMethod) {
                // If we're doing an update of method, do a manual redirect.
                wp_redirect($redirect);
                exit;
            }

            return [
                'result' => 'success',
                'redirect' => $redirect
            ];
        } catch (InvalidArgumentException $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error('OnPay invalid argument: ' . $e->getMessage(), ['source' => 'wc-onpay']);
            }
            $error = __('Invalid data provided. Unable to create OnPay payment', 'wc-onpay');
        } catch (WoocommerceOnpay\OnPay\API\Exception\TokenException $e) {
            // Log detailed token error information
            wc_onpay_logger_helper::logTokenProblem('OnPay payment processing failed due to token error', [
                'order_id' => $order_id,
                'exception_message' => $e->getMessage(),
                'exception_code' => $e->getCode(),
                'location' => 'process_payment'
            ]);
            $error = __('Authorized connection to OnPay failed', 'wc-onpay');
        }

        if ($updateMethod) {
            // If we're doing an update of method, manually echo error.
            echo esc_html($error);
            exit;
        }
    
        wc_add_notice($error, 'error');
        return [];
    }

    /**
     * Returns a payment link provided by the OnPay API
     */
    protected function getPaymentLink($paymentWindow) {
        $onpayApi = $this->getOnPayClient();
        $payment = $onpayApi->payment()->createNewPayment($paymentWindow);
        return $payment->getPaymentWindowLink();
    }

    /**
     * Returns an instantiated OnPay API client
     *
     * @return \OnPay\OnPayAPI
     */
    private function getOnPayClient() {
        $tokenStorage = new wc_onpay_token_storage();
        $url = wc_onpay_query_helper::generate_url([]);
        $onPayAPI = new \OnPay\OnPayAPI($tokenStorage, [
            'client_id' => 'Onpay WooCommerce',
            'redirect_uri' => $url,
            'platform' => WC_OnPay::WC_ONPAY_PLATFORM_STRING,
        ]);
        return $onPayAPI;
    }

    /**
     * Returns instance of PaymentWindow based on WC_Order
     */
    protected function get_payment_window($order, $updateMethod = false) {
        if (!$order instanceof WC_Order) {
            throw new InvalidArgumentException('WC_Order');
        }
        $orderHelper = new wc_onpay_order_helper();
        $currencyHelper = new wc_onpay_currency_helper();
        $countryHelper = new wc_onpay_country_helper();
        $orderData = $order->get_data();

        // Check for subscription presence
        $isSubscription = false;
        $isSubscriptionRenewal = false;
        if ($this->supports('subscriptions')) { // No need to perform subscription related checks, if methods does not support it.
            $isSubscription = $orderHelper->isOrderSubscription($order);
            $isSubscriptionRenewal = $orderHelper->isOrderSubscriptionEarlyRenewal($order) || $orderHelper->isOrderSubscriptionRenewal($order);
        }

        // We'll need to find out details about the currency, and format the order total amount accordingly
        
        $isoCurrency = $currencyHelper->fromAlpha3($orderData['currency']);
        $paymentWindow = new \OnPay\API\PaymentWindow();

        // Check if we're dealing with a subscription order
        if ($isSubscription) {
            $paymentWindow->setType("subscription");
            // If we're not updating method
            if (!$updateMethod) {
                // Create an initial transaction alongside the subscription so the payment window
                // displays the amount. The callback from OnPay will include the created transaction.
                $paymentWindow->setSubscriptionWithTransaction(true);
            }

            $recurring = $this->getRecurringTerms($order, $isoCurrency->exp);
            if (null !== $recurring) {
                $paymentWindow->setRecurringIntervalDays($recurring['interval_days']);
                $paymentWindow->setRecurringAmount($recurring['amount']);
            }
            
        } else {
            $paymentWindow->setType("transaction");
        }

        // Calculate amounts
        $orderTotal = number_format($this->get_order_total(), $isoCurrency->exp, '', '');
        $paymentWindow->setAmount($orderTotal);
        $shippingTax = $order->get_shipping_tax();
        $shippingTotal = $shippingTax + $order->get_shipping_total();
        $discountTotal = $order->get_discount_total() + $order->get_discount_tax();

        // Construct cart object that we're going to send to OnPay
        $cart = new \OnPay\API\PaymentWindow\Cart();
        $cart->setShipping(
            intval(number_format($shippingTotal, $isoCurrency->exp, '', '')),
            intval(number_format($shippingTax, $isoCurrency->exp, '', ''))
        );
        $cart->setDiscount(intval(number_format($discountTotal, $isoCurrency->exp, '', '')));
        // Loop through cart items, adding them to the cart object.
        foreach($order->get_items() as $item) {
            $itemTax = $item->get_total_tax() / $item->get_quantity(); // Tax is taxTotal divided by quantity
            $itemTotal = $itemTax + ($item->get_total() / $item->get_quantity()); // Total is total divided by quantity plus tax total from above
            $cartItem = new \OnPay\API\PaymentWindow\CartItem(
                $item->get_name(),
                intval(number_format($itemTotal, $isoCurrency->exp, '', '')),
                $item->get_quantity(),
                intval(number_format($itemTax, $isoCurrency->exp, '', ''))
            );
            $cart->addItem($cartItem);
        }

        // Try to add the cart object to payment window
        try {
            $cart->throwOnInvalid($orderTotal); // First we check if the cart calculation will fail, if it does, an InvalidCartException will be thrown.
            $paymentWindow->setCart($cart);
        } catch (\OnPay\API\Exception\InvalidCartException $e) {
            // The cart object failed calculation. In this case we will simply not add the cart object to the paymentWindow then.
        }

        // Get reference to be used with OnPay
        $reference = $orderHelper->getOrderReference($order);

        // Sanitize reference field
        if (!preg_match("/^[a-zA-Z0-9\-\.]{1,36}$/", $reference)) {
            throw new InvalidArgumentException('reference/order number');
        }
        $reference = $this->sanitizeFieldValue($reference);
    
        // Generate decline URL
        $declineUrl = get_permalink(wc_get_page_id('checkout'));
        $declineUrl = add_query_arg('declined_from_onpay', '1', $declineUrl);
        $declineUrl = add_query_arg('order_key', $order->get_order_key(), $declineUrl);

        // Add parameters to callback URL
        $callbackUrl = WC()->api_request_url('wc_onpay' . '_callback');
        $callbackUrl = add_query_arg('order_key', $order->get_order_key(), $callbackUrl);
        // Instruct callback to update payment method on subscription, when changing method or paying a renewal order
        if ($updateMethod || $isSubscriptionRenewal) {
            $callbackUrl = add_query_arg('update_method', true, $callbackUrl);
        }

        $paymentWindow->setGatewayId((string) $this->get_option(WC_OnPay::SETTING_ONPAY_GATEWAY_ID));
        $paymentWindow->setSecret((string) $this->get_option(WC_OnPay::SETTING_ONPAY_SECRET));
        $paymentWindow->setCurrency($isoCurrency->alpha3);
        $paymentWindow->setReference($reference);
        $paymentWindow->setAcceptUrl($order->get_checkout_order_received_url());
        $paymentWindow->setDeclineUrl($declineUrl);
        $paymentWindow->setCallbackUrl($callbackUrl);
        $paymentWindow->setWebsite(get_site_url());
        $paymentWindow->setPlatform('woocommerce', WC_OnPay::PLUGIN_VERSION, WC_VERSION . '/' . PHP_VERSION);

        if($order->get_payment_method() === 'onpay_card') {
            $paymentWindow->setMethod(\OnPay\API\Enum\PaymentMethod::CARD);
        } else if($order->get_payment_method() === 'onpay_mobilepay') {
            $paymentWindow->setMethod(\OnPay\API\Enum\PaymentMethod::MOBILEPAY);
        } else if($order->get_payment_method() === 'onpay_applepay') {
            $paymentWindow->setMethod(\OnPay\API\Enum\PaymentMethod::APPLE_PAY);
        } else if($order->get_payment_method() === 'onpay_googlepay') {
            $paymentWindow->setMethod(\OnPay\API\Enum\PaymentMethod::GOOGLE_PAY);
        } else if($order->get_payment_method() === 'onpay_viabill') {
            $paymentWindow->setMethod(\OnPay\API\Enum\PaymentMethod::VIABILL);
        } else if($order->get_payment_method() === 'onpay_anyday') {
            $paymentWindow->setMethod(\OnPay\API\Enum\PaymentMethod::ANYDAY);
        } else if($order->get_payment_method() === 'onpay_vipps') {
            $paymentWindow->setMethod(\OnPay\API\Enum\PaymentMethod::VIPPS);
        } else if($order->get_payment_method() === 'onpay_swish') {
            $paymentWindow->setMethod(\OnPay\API\Enum\PaymentMethod::SWISH);
        } else if($order->get_payment_method() === 'onpay_paypal') {
            $paymentWindow->setMethod(\OnPay\API\Enum\PaymentMethod::PAYPAL);
        } else if($order->get_payment_method() === 'onpay_klarna') {
            $paymentWindow->setMethod(\OnPay\API\Enum\PaymentMethod::KLARNA);
        }

        if($this->get_option(WC_OnPay::SETTING_ONPAY_PAYMENTWINDOW_DESIGN) && $this->get_option(WC_OnPay::SETTING_ONPAY_PAYMENTWINDOW_DESIGN) !== 'ONPAY_DEFAULT_WINDOW') {
            $paymentWindow->setDesign($this->get_option(WC_OnPay::SETTING_ONPAY_PAYMENTWINDOW_DESIGN));
        }

        $language = $this->getLanguage();
        if(null !== $language) {
            $paymentWindow->setLanguage($language);
        }

        // Setting is stored in minutes for consistency with WooCommerce's "Hold stock (minutes)" option,
        // but the OnPay SDK expects the value in seconds.
        $expiration = $this->get_option(WC_OnPay::SETTING_ONPAY_PAYMENTWINDOW_EXPIRATION);
        if (is_numeric($expiration) && intval($expiration) > 0) {
            $paymentWindow->setExpiration(intval($expiration) * 60);
        }

        // Load the customer, if there is one. On guest checkouts customer_id is 0 and the WC_Customer
        // object will be empty, so we rely on the order data for the fields below.
        $customer = new WC_Customer($orderData['customer_id']);

        // Adding available info fields
        $paymentInfo = new \OnPay\API\PaymentWindow\PaymentInfo();

        if ($customer->get_id()) {
            $this->setPaymentInfoParameter($paymentInfo, 'AccountId', $this->sanitizeFieldValue($customer->get_id()));
            $this->setPaymentInfoParameter($paymentInfo, 'AccountDateCreated',  wc_format_datetime($customer->get_date_created(), 'Y-m-d'));
            $this->setPaymentInfoParameter($paymentInfo, 'AccountDateChange', wc_format_datetime($customer->get_date_modified(), 'Y-m-d'));
        }

        $billingName = $order->get_billing_first_name() . ' ' . $order->get_billing_last_name();
        $shippingName = $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name();

        if ($billingName === $shippingName) {
            $this->setPaymentInfoParameter($paymentInfo, 'AccountShippingIdenticalName', 'Y');
        } else {
            $this->setPaymentInfoParameter($paymentInfo, 'AccountShippingIdenticalName', 'N');
        }

        if ($this->isAddressesIdentical($order->get_address('billing'), $order->get_address('shipping'))) {
            $this->setPaymentInfoParameter($paymentInfo, 'AddressIdenticalShipping', 'Y');
        } else {
            $this->setPaymentInfoParameter($paymentInfo, 'AddressIdenticalShipping', 'N');
        }

        $this->setPaymentInfoParameter($paymentInfo, 'BillingAddressCity', $this->sanitizeFieldValue($order->get_billing_city()));
        $this->setPaymentInfoParameter($paymentInfo, 'BillingAddressCountry', $this->sanitizeFieldValue($countryHelper->alpha2toNumeric($order->get_billing_country())));
        $this->setPaymentInfoParameter($paymentInfo, 'BillingAddressLine1', $this->sanitizeFieldValue($order->get_billing_address_1()));
        $this->setPaymentInfoParameter($paymentInfo, 'BillingAddressLine2', $this->sanitizeFieldValue($order->get_billing_address_2()));
        $this->setPaymentInfoParameter($paymentInfo, 'BillingAddressPostalCode', $this->sanitizeFieldValue($order->get_billing_postcode()));
        $this->setPaymentInfoParameter($paymentInfo, 'BillingAddressState', $this->sanitizeFieldValue($order->get_billing_state()));

        $this->setPaymentInfoParameter($paymentInfo, 'ShippingAddressCity', $this->sanitizeFieldValue($order->get_shipping_city()));
        $this->setPaymentInfoParameter($paymentInfo, 'ShippingAddressCountry', $this->sanitizeFieldValue($countryHelper->alpha2toNumeric($order->get_shipping_country())));
        $this->setPaymentInfoParameter($paymentInfo, 'ShippingAddressLine1', $this->sanitizeFieldValue($order->get_shipping_address_1()));
        $this->setPaymentInfoParameter($paymentInfo, 'ShippingAddressLine2', $this->sanitizeFieldValue($order->get_shipping_address_2()));
        $this->setPaymentInfoParameter($paymentInfo, 'ShippingAddressPostalCode', $this->sanitizeFieldValue($order->get_shipping_postcode()));
        $this->setPaymentInfoParameter($paymentInfo, 'ShippingAddressState', $this->sanitizeFieldValue($order->get_shipping_state()));

        $this->setPaymentInfoParameter($paymentInfo, 'Name', $this->sanitizeFieldValue($billingName));
        $this->setPaymentInfoParameter($paymentInfo, 'Email', $this->sanitizeFieldValue($order->get_billing_email()));
        $this->setPaymentInfoParameter($paymentInfo, 'PhoneHome',  [null, $this->sanitizeFieldValue($order->get_billing_phone())]);
        $this->setPaymentInfoParameter($paymentInfo, 'DeliveryEmail', $this->sanitizeFieldValue($order->get_billing_email()));

        $paymentWindow->setInfo($paymentInfo);

        // Add surcharge fee if enabled
        if($this->get_option(WC_OnPay::SETTING_ONPAY_SURCHARGE_ENABLE) === 'yes') {
            $paymentWindow->setSurchargeEnabled(true);

            // Time to get rate
            $surchargeVatRateOption = $this->get_option(WC_OnPay::SETTING_ONPAY_SURCHARGE_VAT_RATE);
            $rate = wc_onpay_surcharge_helper::getSurchargeVatRate($surchargeVatRateOption, $order);
            $formattedRate = wc_onpay_surcharge_helper::formatSurchargeRate($rate);
            if (null !== $rate && 0 < $rate) {
                $paymentWindow->setSurchargeVatRate($formattedRate);
                wc_onpay_surcharge_helper::saveOrderTaxClass($order, $surchargeVatRateOption); // Save rate to order meta for later use
            }
        }        
        
        // Enable testmode
        $paymentWindow->setTestModeEnabled($this->get_option(WC_OnPay::SETTING_ONPAY_TESTMODE) === 'yes');
        return $paymentWindow;
    }

    /**
     * @param WC_Order $order
     * @param int $currencyExp
     * @return array{interval_days: int, amount: int}|null
     */
    protected function getRecurringTerms($order, $currencyExp) {
        if (!function_exists('wcs_get_subscriptions_for_order')) {
            return null;
        }

        if (wcs_is_subscription($order->get_id())) {
            $subscription = wcs_get_subscription($order->get_id());
        } else {
            $subscriptions = wcs_get_subscriptions_for_order($order, ['order_type' => 'any']);
            $subscription = reset($subscriptions);
        }

        $periodDays = ['day' => 1, 'week' => 7, 'month' => 30, 'year' => 365];
        if (!$subscription instanceof WC_Subscription || !array_key_exists($subscription->get_billing_period(), $periodDays)) {
            return null;
        }

        $intervalDays = $periodDays[$subscription->get_billing_period()] * max(1, intval($subscription->get_billing_interval()));
        return [
            'interval_days' => min(365, $intervalDays),
            'amount' => intval(number_format($subscription->get_total(), $currencyExp, '', '')),
        ];
    }

    public function getMethodLogos() {
        return [];
    }

    /**
     * Method used for setting a payment info parameter. The value is attempted set, if this fails we'll ignore the value and do nothing.
     * $value can be a single value or an array of values passed on as arguments.
     * Validation of value happens directly in the SDK.
     *
     * @param $paymentInfo
     * @param $parameter
     * @param $value
     */
    protected function setPaymentInfoParameter($paymentInfo, $parameter, $value) {
        if ($paymentInfo instanceof \OnPay\API\PaymentWindow\PaymentInfo) {
            $method = 'set'.$parameter;
            if (method_exists($paymentInfo, $method)) {
                try {
                    if (is_array($value)) {
                        call_user_func_array([$paymentInfo, $method], $value);
                    } else {
                        call_user_func([$paymentInfo, $method], $value);
                    }
                } catch (\OnPay\API\Exception\InvalidFormatException $e) {
                    // No need to do anything. If the value fails, we'll simply ignore the value.
                }
            }
        }
    }

    /**
     * Compares fields of two woocommerce addresses, and determines whether they are the same.
     *
     * @param $address1
     * @param $address2
     * @return bool
     */
    protected function isAddressesIdentical($address1, $address2) {
        $comparisonFields = [
            'first_name',
            'last_name',
            'company',
            'address_1',
            'address_2',
            'city',
            'postcode',
            'country',
            'state'
        ];
        foreach ($comparisonFields as $field) {
            if ($address1[$field] !== $address2[$field]) {
                return false;
            }
        }
        return true;
    }

    // Get language based on configuration or frontoffice language
    protected function getLanguage() {
        if ($this->get_option(WC_OnPay::SETTING_ONPAY_PAYMENTWINDOW_LANGUAGE_AUTO) === 'yes') {
            $languageIso = substr(get_locale(), 0, 2);
            $languageRelations = [
                'en' => 'en',
                'es' => 'es',
                'da' => 'da',
                'de' => 'de',
                'fo' => 'fo',
                'fr' => 'fr',
                'is' => 'is',
                'it' => 'it',
                'nl' => 'nl',
                'no' => 'no',
                'pl' => 'pl',
                'sv' => 'sv',
            ];
            if (array_key_exists($languageIso, $languageRelations)) {
                return $languageRelations[$languageIso];
            }
        } else if ($this->get_option(WC_OnPay::SETTING_ONPAY_PAYMENTWINDOW_LANGUAGE)) {
            return $this->get_option(WC_OnPay::SETTING_ONPAY_PAYMENTWINDOW_LANGUAGE);
        }
        return 'en';
    }

    // WooCommerce function indicating available state of method.
    public function is_available() {
        if ($this->enabled === 'yes') {
            return true;
        }
        return false;
    }

    /**
     * @return string
     */
    protected function getDescriptionString() {
        if (isset($this->method_settings_key)) {
            $key = $this->method_settings_key . WC_OnPay::SETTING_ONPAY_EXTRA_PAYMENTS_DESCRIPTION_POSTFIX;
            $overwrite = $this->get_option($key);
            if (null !== $overwrite && '' !== $overwrite) {
                return $overwrite;
            }
        }
        return $this->method_description;
    }

    private function sanitizeFieldValue($value) {
        $value = strval($value);
        $value = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML401, 'UTF-8');
        $value = htmlentities($value);
        return $value;
    }
}