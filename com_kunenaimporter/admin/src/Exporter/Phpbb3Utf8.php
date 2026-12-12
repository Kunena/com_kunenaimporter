<?php

/**
 * Kunena Importer component
 *
 * @package     Kunena.com_kunenaimporter
 * @copyright   (C) 2008 - 2026 Kunena Team. All rights reserved.
 * @license     GNU General Public License version 3 or later
 * @link        https://www.kunena.org
 */

namespace Kunena\Component\Importer\Administrator\Exporter;

\defined('_JEXEC') or die;

/**
 * The "clean" form of a phpBB username (the column username_clean), to find the phpBB user of a Joomla user.
 *
 * phpBB folds the case, normalizes to NFKC and maps the homographs (confusables) of a character to one character.
 * Its tables of case folding and homographs are read from the phpBB folder when it has them; without them PHP does
 * the case folding and the normalization, which gives the same result for the usual names.
 *
 * @since  8.0.0
 */
final class Phpbb3Utf8
{
    /** FC_NFKC_Closure of phpBB, http://www.unicode.org/Public/5.0.0/ucd/DerivedNormalizationProps.txt (the part which matters for names). */
    private const array FC_NFKC_CLOSURE = [
        "\xCD\xBA" => "\x20\xCE\xB9",
        "\xCF\x92" => "\xCF\x85",
        "\xCF\x93" => "\xCF\x8D",
        "\xCF\x94" => "\xCF\x8B",
    ];

    /** @var array<string, array<string, string>> The tables of phpBB by path. */
    private static array $tables = [];

    public static function cleanString(string $text, string $phpbbPath = ''): string
    {
        $text = self::caseFold($text, $phpbbPath);

        if (class_exists(\Normalizer::class)) {
            $text = (string) \Normalizer::normalize($text, \Normalizer::FORM_KC);
        }

        $text = strtr($text, self::FC_NFKC_CLOSURE);
        $text = strtr($text, self::table($phpbbPath, 'confusables'));

        // Other control characters.
        $text = (string) preg_replace('#(?:[\x00-\x1F\x7F]+|(?:\xC2[\x80-\x9F])+)#', '', $text);

        return trim($text);
    }

    private static function caseFold(string $text, string $phpbbPath): string
    {
        $common = self::table($phpbbPath, 'case_fold_c');
        $full   = self::table($phpbbPath, 'case_fold_f');

        if (!$common) {
            return mb_convert_case($text, MB_CASE_FOLD, 'UTF-8');
        }

        return strtr(strtr($text, $common), $full);
    }

    /**
     * A table of phpBB (includes/utf/data/<name>.php), or an empty table.
     *
     * @return  array<string, string>
     */
    private static function table(string $phpbbPath, string $name): array
    {
        $key = $phpbbPath . '|' . $name;

        if (!isset(self::$tables[$key])) {
            $file               = rtrim($phpbbPath, '/\\') . '/includes/utf/data/' . $name . '.php';
            $table              = $phpbbPath !== '' && is_file($file) ? include $file : [];
            self::$tables[$key] = \is_array($table) ? $table : [];
        }

        return self::$tables[$key];
    }
}
