<?php
/**
 * Pure pricing rule engine: validation, computation and value comparison.
 *
 * This class has no WordPress or WooCommerce dependency so it can be fully
 * unit-tested in isolation.
 *
 * @package WCPM
 */

declare(strict_types=1);

namespace WCPM;

if (!defined('ABSPATH')) {
    exit;
}

final class Pricing
{
    public const FIELDS = ['regular_price', 'sale_price'];
    public const MODES = ['percent_increase', 'percent_decrease', 'fixed_increase', 'fixed_decrease', 'set'];
    public const MAX_PERCENT = 10000.0;
    public const MAX_AMOUNT = 1000000000000.0;

    /**
     * @param mixed $input
     * @return array{ok:bool, rule?:array{field:string, mode:string, amount:float}, error?:string}
     */
    public static function normalizeRule($input): array
    {
        if (!is_array($input)) {
            return ['ok' => false, 'error' => __('قاعده قیمت‌گذاری نامعتبر است.', 'woo-product-operations')];
        }
        $field = isset($input['field']) && is_scalar($input['field']) ? (string) $input['field'] : '';
        $mode = isset($input['mode']) && is_scalar($input['mode']) ? (string) $input['mode'] : '';
        $amountRaw = $input['amount'] ?? null;

        if (!in_array($field, self::FIELDS, true)) {
            return ['ok' => false, 'error' => __('نوع قیمت (عادی یا فروش) معتبر نیست.', 'woo-product-operations')];
        }
        if (!in_array($mode, self::MODES, true)) {
            return ['ok' => false, 'error' => __('روش قیمت‌گذاری معتبر نیست.', 'woo-product-operations')];
        }
        if (is_array($amountRaw) || is_object($amountRaw) || $amountRaw === null || !is_scalar($amountRaw)) {
            return ['ok' => false, 'error' => __('مقدار قیمت‌گذاری را وارد کنید.', 'woo-product-operations')];
        }
        $amountText = trim((string) $amountRaw);
        if ($amountText === '' || !is_numeric($amountText)) {
            return ['ok' => false, 'error' => __('مقدار قیمت‌گذاری باید عدد معتبر باشد.', 'woo-product-operations')];
        }
        $amount = (float) $amountText;
        if (!is_finite($amount) || $amount < 0) {
            return ['ok' => false, 'error' => __('مقدار قیمت‌گذاری نمی‌تواند منفی یا نامحدود باشد.', 'woo-product-operations')];
        }
        $isPercent = str_starts_with($mode, 'percent_');
        if ($isPercent && $amount > self::MAX_PERCENT) {
            return ['ok' => false, 'error' => __('درصد واردشده بیش از حد مجاز است.', 'woo-product-operations')];
        }
        if (!$isPercent && $amount > self::MAX_AMOUNT) {
            return ['ok' => false, 'error' => __('مبلغ واردشده بیش از حد مجاز است.', 'woo-product-operations')];
        }
        return [
            'ok' => true,
            'rule' => [
                'field' => $field,
                'mode' => $mode,
                'amount' => round($amount, 4, PHP_ROUND_HALF_UP),
            ],
        ];
    }

    public static function fieldLabel(string $field): string
    {
        return $field === 'sale_price'
            ? __('قیمت فروش', 'woo-product-operations')
            : __('قیمت عادی', 'woo-product-operations');
    }

    public static function modeLabel(string $mode): string
    {
        $map = [
            'percent_increase' => __('افزایش درصدی', 'woo-product-operations'),
            'percent_decrease' => __('کاهش درصدی', 'woo-product-operations'),
            'fixed_increase' => __('افزایش مبلغ ثابت', 'woo-product-operations'),
            'fixed_decrease' => __('کاهش مبلغ ثابت', 'woo-product-operations'),
            'set' => __('تنظیم مقدار ثابت', 'woo-product-operations'),
        ];
        return $map[$mode] ?? $mode;
    }

    public static function ruleSummary(array $rule): string
    {
        $normalized = self::normalizeRule($rule);
        if (empty($normalized['ok'])) {
            return __('قاعده نامعتبر', 'woo-product-operations');
        }
        $clean = $normalized['rule'];
        $amount = rtrim(rtrim(number_format((float) $clean['amount'], 4, '.', ''), '0'), '.');
        if ($amount === '') {
            $amount = '0';
        }
        if ($clean['mode'] === 'set') {
            /* translators: 1: price field, 2: amount. */
            return sprintf(__('%1$s ← مقدار ثابت %2$s', 'woo-product-operations'), self::fieldLabel($clean['field']), $amount);
        }
        $suffix = str_starts_with($clean['mode'], 'percent_') ? '%' : '';
        /* translators: 1: price field, 2: operation mode, 3: amount with optional percent sign. */
        return sprintf(__('%1$s: %2$s (%3$s)', 'woo-product-operations'), self::fieldLabel($clean['field']), self::modeLabel($clean['mode']), $amount . $suffix);
    }

    public static function normalizePrice($value, int $decimals = 2): string
    {
        $decimals = max(0, min(8, $decimals));
        if ($value === null) {
            return '';
        }
        if (is_bool($value) || is_array($value) || is_object($value)) {
            return '';
        }
        $text = trim((string) $value);
        if ($text === '' || !is_numeric($text)) {
            return '';
        }
        $number = (float) $text;
        if (!is_finite($number) || $number < 0) {
            return '';
        }
        $rounded = round($number, $decimals, PHP_ROUND_HALF_UP);
        if ($rounded == 0.0) {
            $rounded = 0.0;
        }
        return number_format($rounded, $decimals, '.', '');
    }

    public static function sameValue($a, $b, int $decimals = 2): bool
    {
        $left = self::normalizePrice($a, $decimals);
        $right = self::normalizePrice($b, $decimals);
        if ($left === '' || $right === '') {
            return $left === $right;
        }
        return abs((float) $left - (float) $right) < 0.0000001;
    }

    /**
     * Computes the new value for a single price field.
     *
     * @param mixed $current
     * @param array<string, mixed> $rule
     * @return array{ok:bool, value?:string, changed?:bool, clamped?:bool, error?:string}
     */
    public static function compute($current, array $rule, int $decimals = 2): array
    {
        $cleanResult = self::normalizeRule($rule);
        if (empty($cleanResult['ok'])) {
            return ['ok' => false, 'error' => (string) ($cleanResult['error'] ?? __('قاعده قیمت‌گذاری نامعتبر است.', 'woo-product-operations'))];
        }
        $clean = $cleanResult['rule'];
        $decimals = max(0, min(8, $decimals));
        $mode = $clean['mode'];
        $amount = (float) $clean['amount'];

        if ($mode === 'set') {
            $target = round($amount, $decimals, PHP_ROUND_HALF_UP);
            $newValue = self::normalizePrice(number_format($target, max($decimals, 4), '.', ''), $decimals);
            $before = self::normalizePrice($current, $decimals);
            return [
                'ok' => true,
                'value' => $newValue,
                'changed' => !self::sameValue($before, $newValue, $decimals),
                'clamped' => false,
            ];
        }

        $base = self::normalizePrice($current, $decimals);
        if ($base === '') {
            return ['ok' => false, 'error' => __('برای این نوع عملیات، قیمت فعلی محصول باید ثبت شده باشد.', 'woo-product-operations')];
        }
        $baseNumber = (float) $base;
        $computed = match ($mode) {
            'percent_increase' => $baseNumber * (1 + ($amount / 100)),
            'percent_decrease' => $baseNumber * (1 - ($amount / 100)),
            'fixed_increase' => $baseNumber + $amount,
            'fixed_decrease' => $baseNumber - $amount,
            default => $baseNumber,
        };
        $clamped = false;
        if ($computed < 0) {
            $computed = 0.0;
            $clamped = true;
        }
        if (!is_finite($computed) || $computed > self::MAX_AMOUNT * 100) {
            return ['ok' => false, 'error' => __('نتیجه محاسبه قیمت معتبر نیست.', 'woo-product-operations')];
        }
        $newValue = self::normalizePrice($computed, $decimals);
        if ($newValue === '') {
            return ['ok' => false, 'error' => __('نتیجه محاسبه قیمت معتبر نیست.', 'woo-product-operations')];
        }
        return [
            'ok' => true,
            'value' => $newValue,
            'changed' => !self::sameValue($base, $newValue, $decimals),
            'clamped' => $clamped,
        ];
    }

    /**
     * Computes a rule against a normalized product price snapshot.
     *
     * @param array<string, mixed> $snapshot
     * @param array<string, mixed> $rule
     * @return array{ok:bool, field?:string, from?:string, to?:string, changed?:bool, clamped?:bool, error?:string}
     */
    public static function computeForSnapshot(array $snapshot, array $rule, int $decimals = 2): array
    {
        $cleanResult = self::normalizeRule($rule);
        if (empty($cleanResult['ok'])) {
            return ['ok' => false, 'error' => (string) ($cleanResult['error'] ?? __('قاعده قیمت‌گذاری نامعتبر است.', 'woo-product-operations'))];
        }
        $clean = $cleanResult['rule'];
        $field = $clean['field'];
        $from = self::normalizePrice($snapshot[$field] ?? '', $decimals);
        $result = self::compute($from, $clean, $decimals);
        if (empty($result['ok'])) {
            return ['ok' => false, 'error' => (string) ($result['error'] ?? __('محاسبه قیمت ناموفق بود.', 'woo-product-operations'))];
        }
        $to = (string) $result['value'];
        if ($field === 'sale_price') {
            $regular = self::normalizePrice($snapshot['regular_price'] ?? '', $decimals);
            if ($to !== '' && $regular !== '' && (float) $regular > 0 && (float) $to > 0 && (float) $to >= (float) $regular) {
                return ['ok' => false, 'error' => __('قیمت فروش باید کمتر از قیمت عادی باشد.', 'woo-product-operations')];
            }
        }
        return [
            'ok' => true,
            'field' => $field,
            'from' => $from,
            'to' => $to,
            'changed' => !self::sameValue($from, $to, $decimals),
            'clamped' => (bool) ($result['clamped'] ?? false),
        ];
    }

    /**
     * @param array<string, mixed> $rule
     */
    public static function ruleHash(array $rule): string
    {
        $cleanResult = self::normalizeRule($rule);
        $clean = !empty($cleanResult['ok']) ? $cleanResult['rule'] : $rule;
        $normalized = [
            'field' => (string) ($clean['field'] ?? ''),
            'mode' => (string) ($clean['mode'] ?? ''),
            'amount' => number_format((float) ($clean['amount'] ?? 0), 4, '.', ''),
        ];
        return hash('sha256', (string) json_encode($normalized));
    }
}
