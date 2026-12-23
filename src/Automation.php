<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class Automation
{
    public const OPTION = 'librerfq_automation';

    public static function settings(): array
    {
        return array_replace([
            'enabled' => false, 'validity_days' => 14, 'payment_de' => '', 'payment_en' => '',
            'delivery_de' => '', 'delivery_en' => '', 'country_mode' => 'include', 'countries' => WC()->countries->get_base_country(),
        ], (array) get_option(self::OPTION, []));
    }

    public static function defaults(string $locale): array
    {
        $cfg = self::settings();
        $lang = I18n::key($locale);
        $translations = [];
        foreach (array_keys(I18n::languages()) as $key) {
            if ($key !== $lang) {
                $translations[$key] = ['payment' => $cfg['payment_' . $key] ?? '', 'delivery' => $cfg['delivery_' . $key] ?? '', 'special_terms' => ''];
            }
        }
        return ['payment' => $cfg['payment_' . $lang] ?? '', 'delivery' => $cfg['delivery_' . $lang] ?? '', 'translations' => $translations,
            'valid_until' => current_datetime()->modify('+' . max(1, (int) $cfg['validity_days']) . ' days')->format('Y-m-d')];
    }

    public static function eligibleCountries(array $cfg): array
    {
        $allowed = array_keys(WC()->countries->get_shipping_countries());
        $selected = array_map('trim', explode(',', (string) $cfg['countries']));
        return match($cfg['country_mode'] ?? 'include') {
            'all' => $allowed,
            'exclude' => array_values(array_diff($allowed, $selected)),
            default => array_values(array_intersect($allowed, $selected)),
        };
    }

    /** A single attempt per newly submitted request. Exceptions leave manual review possible. */
    public static function process(array $request): bool
    {
        $cfg = self::settings();
        if (!$cfg['enabled'] || $request['status'] !== 'received') {
            return false;
        }
        $snapshot = $request['snapshot'];
        $country = ($snapshot['shipping'] ?? $snapshot['billing'])['country'];
        $countries = self::eligibleCountries($cfg);
        try {
            if (!in_array($country, $countries, true) || trim($snapshot['message'] ?? '') !== '' || !Availability::check($snapshot['items'])['all_available']) {
                return false;
            }
            if (Quotes::latest((int) $request['id'])) {
                return false;
            }
            $data = QuoteCalculation::calculate(Quotes::initial($request));
            if (!Quotes::ready(['snapshot' => $data])) {
                return false;
            }
            if (!Availability::check($data['items'])['all_available']) {
                return false;
            }
            $id = Quotes::draft((int) $request['id']);
            if (!Quotes::save($id, 0, $data, 'Automatic quote') || !Quotes::freeze($id, 1)) {
                return false;
            }
            if (!Availability::check($data['items'])['all_available']) {
                return false;
            }
            $lang = I18n::key($snapshot['locale']);
            return Communication::send($request, Quotes::find($id), [$lang]);
        } catch (\Throwable $error) {
            // No customer data or address in error logs.
            error_log('LibreRFQ: automatic offer requires review / ' . $request['number']);
            return false;
        }
    }
}
