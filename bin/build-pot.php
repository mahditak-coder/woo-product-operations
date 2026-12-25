<?php
declare(strict_types=1);

/**
 * Builds the gettext template (languages/woo-product-operations.pot) from
 * runtime gettext calls using the woo-product-operations text domain.
 *
 * Usage:
 *   php bin/build-pot.php           # write the POT file
 *   php bin/build-pot.php --check   # verify the committed POT is current
 */

$root = dirname(__DIR__);
$pluginDir = $root;
$mainFile = $pluginDir . '/woo-product-operations.php';
$potFile = $pluginDir . '/languages/woo-product-operations.pot';
$check = in_array('--check', $argv ?? [], true);

$mainSource = (string) file_get_contents($mainFile);
if (!preg_match('/^\s*\*\s*Version:\s*(\S+)/m', $mainSource, $versionMatch)) {
    fwrite(STDERR, "Could not read plugin version from woo-product-operations.php.\n");
    exit(2);
}
$version = $versionMatch[1];
$domain = 'woo-product-operations';

$files = [$mainFile, $pluginDir . '/uninstall.php'];
$includes = glob($pluginDir . '/includes/*.php') ?: [];
sort($includes, SORT_STRING);
$files = array_merge($files, $includes);

$functions = ['__', '_e', 'esc_html__', 'esc_attr__', 'esc_html_e', 'esc_attr_e'];
$entries = [];

$skipTokens = [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT];

$decode = static function (string $raw): string {
    $quote = $raw[0] ?? '';
    $inner = substr($raw, 1, -1);
    if ($quote === "'") {
        return str_replace(["\\\\", "\\'"], ["\\", "'"], $inner);
    }
    if ($quote === '"') {
        return stripcslashes($inner);
    }
    return $inner;
};

$poEscape = static function (string $value): string {
    return str_replace(
        ["\\", '"', "\n", "\r", "\t"],
        ["\\\\", '\\"', "\\n", "\\r", "\\t"],
        $value
    );
};

foreach ($files as $file) {
    if (!is_readable($file)) {
        continue;
    }
    $relative = ltrim(substr($file, strlen($pluginDir)), '/');
    $tokens = token_get_all((string) file_get_contents($file));
    $count = count($tokens);
    $line = 1;

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];
        if (is_array($token)) {
            $line = $token[2];
        }
        if (!is_array($token) || $token[0] !== T_STRING || !in_array($token[1], $functions, true)) {
            continue;
        }

        $prev = $i - 1;
        while ($prev >= 0 && is_array($tokens[$prev]) && in_array($tokens[$prev][0], $skipTokens, true)) {
            $prev--;
        }
        if ($prev >= 0 && is_array($tokens[$prev]) && in_array($tokens[$prev][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true)) {
            continue;
        }

        $j = $i + 1;
        while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], $skipTokens, true)) {
            $j++;
        }
        if ($j >= $count || $tokens[$j] !== '(') {
            continue;
        }
        $j++;

        while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], $skipTokens, true)) {
            $j++;
        }
        if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }
        $msgid = $decode($tokens[$j][1]);
        $j++;

        while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], $skipTokens, true)) {
            $j++;
        }
        if ($j >= $count || $tokens[$j] !== ',') {
            continue;
        }
        $j++;

        while ($j < $count && is_array($tokens[$j]) && in_array($tokens[$j][0], $skipTokens, true)) {
            $j++;
        }
        if ($j >= $count || !is_array($tokens[$j]) || $tokens[$j][0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }
        $callDomain = $decode($tokens[$j][1]);
        if ($callDomain !== $domain) {
            continue;
        }

        if (!isset($entries[$msgid])) {
            $entries[$msgid] = [];
        }
        $reference = $relative . ':' . $line;
        if (!in_array($reference, $entries[$msgid], true)) {
            $entries[$msgid][] = $reference;
        }
    }
}

if (!$entries) {
    fwrite(STDERR, "No translatable strings were found for domain '{$domain}'.\n");
    exit(2);
}

$lines = [
    '# Copyright (C) 2026 AI Product Company',
    '# This file is distributed under the same license as the WooCommerce Product Operations Manager plugin (GPL-2.0-or-later).',
    'msgid ""',
    'msgstr ""',
    '"Project-Id-Version: WooCommerce Product Operations Manager ' . $version . '\\n"',
    '"Report-Msgid-Bugs-To: https://github.com/mahditak-coder/woo-product-operations/issues\\n"',
    '"POT-Creation-Date: 2026-12-25 00:00+0000\\n"',
    '"PO-Revision-Date: YEAR-MO-DA HO:MI+ZONE\\n"',
    '"Last-Translator: FULL NAME <EMAIL@ADDRESS>\\n"',
    '"Language-Team: LANGUAGE <LL@li.org>\\n"',
    '"Language: fa_IR\\n"',
    '"MIME-Version: 1.0\\n"',
    '"Content-Type: text/plain; charset=UTF-8\\n"',
    '"Content-Transfer-Encoding: 8bit\\n"',
    '"Plural-Forms: nplurals=2; plural=(n > 1);\\n"',
    '"X-Domain: ' . $domain . '\\n"',
];

foreach ($entries as $msgid => $references) {
    $lines[] = '';
    foreach ($references as $reference) {
        $lines[] = '#: ' . $reference;
    }
    $lines[] = 'msgid "' . $poEscape((string) $msgid) . '"';
    $lines[] = 'msgstr ""';
}

$content = implode("\n", $lines) . "\n";

if ($check) {
    $existing = is_readable($potFile) ? (string) file_get_contents($potFile) : '';
    if ($existing !== $content) {
        fwrite(STDERR, "languages/woo-product-operations.pot is out of date. Run `composer pot`.\n");
        exit(1);
    }
    echo "POT file is up to date (" . count($entries) . " strings).\n";
    exit(0);
}

if (!is_dir(dirname($potFile))) {
    mkdir(dirname($potFile), 0755, true);
}
file_put_contents($potFile, $content);
echo "Wrote languages/woo-product-operations.pot (" . count($entries) . " strings).\n";
