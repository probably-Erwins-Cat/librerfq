<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class Mail
{
    /** Explicit resends go only to the selected recipient. */
    public static function notify(array $request, ?string $only = null): array
    {
        $snapshot = $request['snapshot'];
        $customer = $snapshot['contact']['email'];
        $shop = get_option('librerfq_shop_email') ?: (string) get_option('admin_email');
        $siteLocale = (string) get_option('WPLANG') ?: 'en_US';
        $result = [];
        foreach (['customer' => $customer, 'shop' => $shop] as $role => $recipient) {
            if ($only !== null && $role !== $only) {
                continue;
            }
            $result[$role] = false;
            try {
                $internal = $role === 'shop';
                $locale = $internal ? $siteLocale : $snapshot['locale'];
                [$subject, $body] = I18n::withLocale($locale, static fn () => self::compose($request, $internal, $locale));
                $headers = ['Content-Type: text/plain; charset=UTF-8'];
                $reply = $internal ? $customer : $shop;
                if (is_email($reply)) {
                    $headers[] = 'Reply-To: ' . $reply;
                }
                if (is_email($recipient)) {
                    $result[$role] = (bool) wp_mail($recipient, $subject, $body, $headers);
                }
            } catch (\Throwable $failure) {
                // Do not log addresses, message bodies, or transport credentials.
                $result[$role] = false;
            }
            if (!$result[$role]) {
                error_log('LibreRFQ: mail failed for ' . $role . ' / ' . $request['number']);
            }
        }
        return $result;
    }

    private static function address(array $address): string
    {
        return implode("\n", array_filter([
            $address['company'],
            trim($address['first_name'] . ' ' . $address['last_name']),
            $address['address_1'], $address['address_2'],
            trim($address['postcode'] . ' ' . $address['city']),
            $address['state'], $address['country'],
        ], 'strlen'));
    }

    private static function compose(array $request, bool $internal, string $locale): array
    {
        $s = $request['snapshot'];
        $contact = $s['contact'];
        $name = trim($contact['first_name'] . ' ' . $contact['last_name']);
        $site = wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES);
        $number = $request['number'];
        [$subject, $intro] = MailTemplates::render($internal ? 'shop' : 'customer', $locale, [
            'name' => $name, 'shop' => $site, 'reference' => $number,
        ]);
        $parts = [$intro, (__('Request number: ', 'librerfq')) . $number];
        $items = [_x('Requested items', "Mail", 'librerfq')];
        foreach ($s['items'] as $item) {
            $quantity = $item['requested_quantity'] ?? $item['quantity'];
            $sku = $item['sku'] === '' ? '' : ' [' . $item['sku'] . ']';
            $items[] = $quantity . ' × ' . wp_specialchars_decode(wp_strip_all_tags($item['name']), ENT_QUOTES) . $sku;
        }
        $parts[] = implode("\n", $items);
        $parts[] = (__("Contact\n", 'librerfq')) . $name . "\n" . $contact['email'] .
            ($contact['phone'] !== '' ? "\n" . $contact['phone'] : '');
        if ($contact['reference'] !== '') {
            $parts[] = (__('Reference: ', 'librerfq')) . $contact['reference'];
        }
        $parts[] = (__("Billing address\n", 'librerfq')) . self::address($s['billing']);
        if ($s['shipping'] !== null) {
            $parts[] = (__("Shipping address\n", 'librerfq')) . self::address($s['shipping']);
        }
        if ($s['message'] !== '') {
            $parts[] = (__("Message\n", 'librerfq')) . $s['message'];
        }
        $parts[] = $site;
        return [$subject, implode("\n\n", $parts)];
    }
}
