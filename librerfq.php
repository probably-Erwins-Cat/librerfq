<?php

/**
 * Plugin Name: LibreRFQ
 * Description: Manage quotation requests, PDF offers, revisions and WooCommerce order handoff.
 * Version: 1.0.0-rc.1
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * WC tested up to: 11.4
 * License: GPL-2.0-or-later
 * Copyright (C) 2026 LibreRFQ contributors
 * Text Domain: librerfq
 * Domain Path: /languages
 */

namespace LibreRFQ;

defined('ABSPATH') || exit;
add_action('before_woocommerce_init', static function () {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});
require_once __DIR__ . '/src/ReferenceSequence.php';
require_once __DIR__ . '/src/Integration.php';
require_once __DIR__ . '/src/I18n.php';
add_action('init', static function () {
    load_plugin_textdomain('librerfq', false, dirname(plugin_basename(__FILE__)) . '/languages');
}, 0);
require_once __DIR__ . '/src/Numbers.php';
require_once __DIR__ . '/src/Requests.php';
require_once __DIR__ . '/src/Quotes.php';
require_once __DIR__ . '/src/Availability.php';
require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/PdfSettings.php';
require_once __DIR__ . '/src/QuotePdf.php';
require_once __DIR__ . '/src/QuoteArchive.php';
require_once __DIR__ . '/src/QuoteCalculation.php';
require_once __DIR__ . '/src/Communication.php';
require_once __DIR__ . '/src/MailTemplates.php';
require_once __DIR__ . '/src/ProductRules.php';
require_once __DIR__ . '/src/ButtonSettings.php';
require_once __DIR__ . '/src/CustomerAccount.php';
require_once __DIR__ . '/src/QuoteDecision.php';
require_once __DIR__ . '/src/Reminders.php';
require_once __DIR__ . '/src/Automation.php';
require_once __DIR__ . '/src/Privacy.php';
require_once __DIR__ . '/src/SpamProtection.php';
Privacy::register();
CustomerAccount::register();
QuoteDecision::register();
Reminders::register();
add_action('librerfq_rate_cleanup', [SpamProtection::class, 'cleanup']);
register_deactivation_hook(__FILE__, static function () {
    wp_clear_scheduled_hook('librerfq_rate_cleanup');
    Reminders::stop();
    delete_option('librerfq_account_rewrite');
});
add_action('plugins_loaded', static function (): void {
    if (get_option('librerfq_schema') !== Numbers::VERSION) {
        Requests::install();
    }
});
if (is_admin()) {
    require_once __DIR__ . '/src/Transfer.php';
    require_once __DIR__ . '/src/QuoteTransfer.php';
    require_once __DIR__ . '/src/HistoryTransfer.php';
    require_once __DIR__ . '/src/Admin.php';
    require_once __DIR__ . '/src/QuoteEditor.php';
    require_once __DIR__ . '/src/OrderTransfer.php';
    require_once __DIR__ . '/src/ManualRequest.php';
    ManualRequest::register();
    OrderTransfer::register();
    Communication::register();
    QuotePdf::register();
    QuoteEditor::register();
    Settings::register();
    Admin::register();
    ProductRules::register();
}
require_once __DIR__ . '/src/Mail.php';
require_once __DIR__ . '/src/Frontend.php';
add_shortcode('librerfq_request', [Frontend::class, 'shortcode']);
add_action('wp', static function (): void {
    if (function_exists('WC') && WC()->cart && (is_cart() || is_checkout() || is_product())) {
        Frontend::register();
    }
    if (function_exists('WC') && WC()->session && is_singular() &&
        has_shortcode((string) get_post_field('post_content', get_queried_object_id()), 'librerfq_request')) {
        add_action('template_redirect', static function () {
            if (!WC()->session->has_session()) {
                WC()->session->set_customer_session_cookie(true);
            }
        }, 1);
        add_action('wp_enqueue_scripts', static function () {
            wp_enqueue_style('librerfq', plugins_url('form.css', __FILE__), [], '1.0.0-rc.1');
        });
    }
});

register_activation_hook(__FILE__, static function (bool $network): void {
    if ($network) {
        wp_die(esc_html__('Activate LibreRFQ on individual sites.', 'librerfq'));
    }
    Requests::install();
});
