<?php

// SPDX-License-Identifier: GPL-2.0-or-later
declare(strict_types=1);

namespace LibreRFQ;

use Generator;
use InvalidArgumentException;
use OutOfRangeException;

/** Reproducible reference labels, never access tokens. Requires 64-bit PHP. */
final class ReferenceSequence
{
    private const ALPHABET = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
    public readonly int $capacity;

    public function __construct(private int $seed, private int $length = 3, private bool $digits = false)
    {
        if (PHP_INT_SIZE < 8 || $length < 3 || $length > 6) {
            throw new InvalidArgumentException('Use 64-bit PHP and 3 to 6 characters.');
        }
        $this->capacity = ($digits ? 10 : 32) ** $length;
    }

    /** Zero-based index. Each step is invertible within the fixed bit width. */
    public function at(int $index): string
    {
        if ($index < 0 || $index >= $this->capacity) {
            throw new OutOfRangeException('Reference index outside this series.');
        }
        $mask = (1 << (int) ceil(log($this->capacity, 2))) - 1;
        $x = $index;
        // Cycle walking preserves uniqueness for decimal ranges.
        do {
            $x = $this->permute($x, $mask);
        } while ($x >= $this->capacity);
        if ($this->digits) {
            return str_pad((string) $x, $this->length, '0', STR_PAD_LEFT);
        }
        $code = '';
        for ($i = 0; $i < $this->length; ++$i) {
            $code = self::ALPHABET[$x & 31] . $code;
            $x >>= 5;
        }
        return $code;
    }

    private function permute(int $x, int $mask): int
    {
        foreach ([0x45d9f3b, 0x119de1f3, 0x3449f5] as $round => $odd) {
            $offset = crc32($this->seed . ':' . $round) & $mask;
            $x = ($x + $offset) & $mask;
            $x ^= $x >> 7;
            $x = ($x * $odd) & $mask;
            $x ^= $x >> 9;
        }
        return $x;
    }

    public function from(int $start = 0): Generator
    {
        if ($start < 0 || $start > $this->capacity) {
            throw new OutOfRangeException('Invalid starting position.');
        }
        for ($i = $start; $i < $this->capacity; ++$i) {
            yield $i => $this->at($i);
        }
    }
}
