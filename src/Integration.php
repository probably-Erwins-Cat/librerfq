<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

defined('ABSPATH') || exit;

final class Integration
{
    /** A third-party listener must not undo an already saved operation. */
    public static function notify(string $hook, mixed ...$args): void
    {
        try {
            do_action($hook, ...$args);
        } catch (\Throwable $error) {
            error_log('LibreRFQ: integration listener failed for ' . $hook);
        }
    }
}
