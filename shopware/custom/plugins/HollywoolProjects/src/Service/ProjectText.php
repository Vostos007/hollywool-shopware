<?php declare(strict_types=1);

namespace Hollywool\Projects\Service;

/**
 * Plain text only: no markup, no links, no control characters. Output is still escaped by
 * Twig; this keeps stored text free of arbitrary HTML (LOYALTY-PROJECTS §3).
 */
final class ProjectText
{
    public const STAGES = ['sample', 'start', 'before_blocking', 'done'];
    public const PROGRESS = ['planned', 'in_progress', 'done'];
    private const CYRILLIC = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'e', 'ж' => 'zh', 'з' => 'z', 'и' => 'i',
        'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
        'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '',
        'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];

    public static function clean(mixed $value, int $max): string
    {
        $text = \is_scalar($value) ? (string) $value : '';
        $text = strip_tags($text);
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        $text = str_replace("\r\n", "\n", $text);
        $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);
        $text = trim($text);

        return mb_substr($text, 0, $max);
    }

    public static function line(mixed $value, int $max): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', self::clean($value, $max)));
    }

    public static function stage(mixed $value): ?string
    {
        $stage = \is_string($value) ? $value : '';

        return \in_array($stage, self::STAGES, true) ? $stage : null;
    }

    public static function progress(mixed $value): ?string
    {
        $state = \is_string($value) ? $value : '';

        return \in_array($state, self::PROGRESS, true) ? $state : null;
    }

    /** Stable public address: readable stem plus the first hex digits of the id. */
    public static function slug(string $title, string $idHex): string
    {
        // Same result with or without ext-intl: Cyrillic through a fixed table, then Latin
        // letters with accents folded (ä -> a, ß -> ss, é -> e).
        $stem = mb_strtolower($title);
        $stem = strtr($stem, self::CYRILLIC);
        $stem = strtr($stem, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss', 'æ' => 'ae', 'œ' => 'oe', '№' => ' ']);
        if (\function_exists('iconv')) {
            $folded = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $stem);
            $stem = $folded === false ? $stem : $folded;
        }
        $stem = strtolower($stem);
        $stem = trim((string) preg_replace('/[^a-z0-9]+/', '-', $stem), '-');
        $stem = substr($stem, 0, 60);
        $tail = substr($idHex, 0, 8);

        return $stem === '' ? 'work-' . $tail : $stem . '-' . $tail;
    }
}
