<?php

namespace App\Support;

class AmountInWords
{
    private const DIGITS = ['không', 'một', 'hai', 'ba', 'bốn', 'năm', 'sáu', 'bảy', 'tám', 'chín'];

    public static function vnd(int $amount): string
    {
        if ($amount === 0) {
            return 'Không đồng';
        }

        $negative = $amount < 0;
        $amount = abs($amount);

        $billion = intdiv($amount, 1_000_000_000);
        $million = intdiv($amount % 1_000_000_000, 1_000_000);
        $thousand = intdiv($amount % 1_000_000, 1_000);
        $unit = $amount % 1_000;

        $parts = [];
        if ($billion > 0) {
            $parts[] = self::readGroup($billion).' tỷ';
        }
        if ($million > 0) {
            $parts[] = self::readGroup($million, $billion > 0).' triệu';
        }
        if ($thousand > 0) {
            $parts[] = self::readGroup($thousand, ($billion > 0 || $million > 0)).' nghìn';
        }
        if ($unit > 0) {
            $parts[] = self::readGroup($unit, ($billion > 0 || $million > 0 || $thousand > 0));
        }

        $words = trim(implode(' ', $parts));
        if ($negative) {
            $words = 'Âm '.$words;
        } else {
            $words = mb_strtoupper(mb_substr($words, 0, 1)).mb_substr($words, 1);
        }

        return $words.' đồng chẵn';
    }

    private static function readGroup(int $n, bool $forceHundred = false): string
    {
        $hundred = intdiv($n, 100);
        $tens = intdiv($n % 100, 10);
        $ones = $n % 10;

        $words = '';

        if ($hundred > 0) {
            $words .= self::DIGITS[$hundred].' trăm';
        } elseif ($forceHundred && ($tens > 0 || $ones > 0)) {
            $words .= 'không trăm';
        }

        if ($tens === 0 && $ones > 0) {
            if ($words !== '') {
                $words .= ' lẻ';
            }
            $words .= ' '.self::DIGITS[$ones];
        } elseif ($tens === 1) {
            $words .= ($words !== '' ? ' ' : '').'mười';
            if ($ones === 5) {
                $words .= ' lăm';
            } elseif ($ones > 0) {
                $words .= ' '.self::DIGITS[$ones];
            }
        } elseif ($tens >= 2) {
            $words .= ($words !== '' ? ' ' : '').self::DIGITS[$tens].' mươi';
            if ($ones === 1) {
                $words .= ' mốt';
            } elseif ($ones === 5) {
                $words .= ' lăm';
            } elseif ($ones > 0) {
                $words .= ' '.self::DIGITS[$ones];
            }
        }

        return trim($words);
    }
}
