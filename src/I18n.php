<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class I18n
{
    /** Keep the original DE/EN keys for persisted templates and archived PDFs. */
    public static function languages(): array
    {
        $languages = ['de' => 'de_DE', 'en' => 'en_US'];
        foreach (get_available_languages() as $locale) {
            $key = self::key($locale);
            if (!isset($languages[$key])) {
                $languages[$key] = $locale;
            }
        }
        $catalogs = array_merge(glob(dirname(__DIR__) . '/languages/librerfq-*.mo') ?: [], glob(WP_LANG_DIR . '/plugins/librerfq-*.mo') ?: []);
        foreach ($catalogs as $file) {
            $locale = substr(basename($file, '.mo'), strlen('librerfq-'));
            if (preg_match('/^[a-z]{2,3}(?:_[A-Za-z0-9]+)*$/D', $locale)) {
                $languages[self::key($locale)] ??= $locale;
            }
        }
        $extra = apply_filters('librerfq_supported_languages', $languages);
        foreach ((array) $extra as $key => $locale) {
            if (is_string($key) && is_string($locale) && self::key($locale) === $key && preg_match('/^[a-z]{2,3}(?:_[A-Za-z0-9]+)*$/D', $locale)) {
                $languages[$key] ??= $locale;
            }
        }
        return $languages;
    }

    public static function key(string $locale): string
    {
        $locale = strtolower(str_replace('-', '_', $locale));
        if (preg_match('/^de(?:_|$)/', $locale)) {
            return 'de';
        }
        if (preg_match('/^en(?:_|$)/', $locale)) {
            return 'en';
        }
        return preg_match('/^[a-z]{2,3}(?:_[a-z0-9]+)*$/D', $locale) ? $locale : 'en';
    }

    public static function locale(string $language): string
    {
        return self::languages()[self::key($language)] ?? 'en_US';
    }

    public static function label(string $key): string
    {
        if ($key === 'de') {
            return 'Deutsch';
        }
        if ($key === 'en') {
            return 'English';
        }
        $locale = self::languages()[$key] ?? $key;
        $all = get_site_transient('available_translations') ?: [];
        return $all[$locale]['native_name'] ?? $locale;
    }

    public static function withLocale(string $language, callable $callback): mixed
    {
        $locale = self::locale($language);
        $switched = switch_to_locale($locale);
        // PDFs must also work in DE when a shop has only the English core installed.
        $fallback = null;
        if (!$switched && determine_locale() !== $locale) {
            require_once ABSPATH . WPINC . '/pomo/mo.php';
            $fallback = new \MO();
            $external = WP_LANG_DIR . '/plugins/librerfq-' . $locale . '.mo';
            $bundled = dirname(__DIR__) . '/languages/librerfq-' . $locale . '.mo';
            foreach ([$external, $bundled] as $file) {
                if (is_readable($file) && $fallback->import_from_file($file)) {
                    break;
                }
            }
            $gettext = static fn ($translation, $text) => $fallback->translate($text);
            $withContext = static fn ($translation, $text, $context) => $fallback->translate($text, $context);
            add_filter('gettext_librerfq', $gettext, PHP_INT_MAX, 2);
            add_filter('gettext_with_context_librerfq', $withContext, PHP_INT_MAX, 3);
        }
        try {
            return $callback();
        } finally {
            if ($fallback) {
                remove_filter('gettext_librerfq', $gettext, PHP_INT_MAX);
                remove_filter('gettext_with_context_librerfq', $withContext, PHP_INT_MAX);
            }
            if ($switched) {
                restore_previous_locale();
            }
        }
    }
}
