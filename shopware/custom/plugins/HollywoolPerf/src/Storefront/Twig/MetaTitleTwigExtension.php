<?php declare(strict_types=1);

namespace Hollywool\Perf\Storefront\Twig;

use Hollywool\Perf\Storefront\YarnSubstitute\YarnGuideSlug;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/** Plain text only: Twig must still escape the result at the output boundary. */
class MetaTitleTwigExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('hw_meta_title', [$this, 'title']),
            new TwigFilter('hw_yarn_name_trim', [YarnGuideSlug::class, 'trimBoundarySeparators']),
        ];
    }

    public function title(?string $value, ?string $name = '', ?string $number = '', ?string $requestPath = ''): string
    {
        // Decode once, never recursively, and never mark decoded markup safe.
        $title = html_entity_decode(trim($value ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $name = html_entity_decode(trim($name ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $number = trim($number ?? '');
        $importNumber = preg_match('/^(?:HW-.+-)?\d{3}-\d{7}-\d{6}$/', $number) === 1;

        // Recognize only an actual proper prefix of our suffix, not "Holly" in prose.
        $pipe = mb_strrpos($title, '|');
        $tail = $pipe === false ? '' : trim(mb_substr($title, $pipe + 1));
        if ($tail !== '' && $tail !== 'Hollywool' && str_starts_with('Hollywool', $tail)) {
            $base = trim(mb_substr($title, 0, $pipe));
            if ($this->hasNumber($base, $number)) {
                return $this->rebuildWithoutNumber($title, $base, $name, $number, (string) $requestPath);
            }
            return $this->orStoreName($this->identityTitle($base, $number));
        }

        // Import-generated identity titles, not editorial descriptions.
        $notion = preg_match('/ [-–—] notion$/u', $title) === 1;
        // A family URL may serve a numeric child entity. Its manually authored
        // family title must not be mistaken for a flat import identity.
        $flatRoute = $requestPath === '' || $requestPath === null
            || preg_match('~/(?:HW-.+-)?\d{3}-\d{7}-\d{6}/?$~', $requestPath) === 1;
        if ($name !== '' && (($importNumber && $flatRoute) || ($notion && $number !== ''))) {
            $base = preg_replace('/(?: \| Hollywool| [-–—] notion)$/u', '', $title);
            $generic = $notion || ($base !== $title && ($base === $name
                || str_starts_with($name, $base . ' – ') || str_starts_with($name, $base . ' - ')));
            if ($generic) {
                if ($this->replacementRisk($title, $name, $requestPath) === '') {
                    return $this->orStoreName($this->identityTitle($name, $number));
                }
                // The name is not trusted: keep the stored words, the number check below still applies.
            }
        }

        // A title that carries an article number is import residue, never copy an
        // author wrote: rebuild it without the number. Titles without one stay as is.
        if ($this->hasNumber($title, $number)) {
            $base = trim((string) preg_replace('/\s*\|\s*Hollywool$/u', '', $title));
            return $this->rebuildWithoutNumber($title, $base, $name, $number, (string) $requestPath);
        }

        return $title;
    }

    /** One repair for full and cut brand suffixes: drop the number, restore the name when little is left. */
    private function rebuildWithoutNumber(string $title, string $base, string $name, string $number, string $requestPath): string
    {
        $clean = self::stripNumber($base, $number);
        // The name may itself be only the number: it then gives no title either.
        $named = $name !== '' ? $this->identityTitle($name, $number) : '';
        if ($clean === '') {
            // Nothing but the number was stored: the name is the only meaning there is.
            return $this->orStoreName($named);
        }
        if ($named !== '' && mb_strlen($clean) < 10 && $this->replacementRisk($clean . ' | Hollywool', $name, $requestPath) === '') {
            return $named;
        }
        return $this->orStoreName($this->identityTitle($clean, $number));
    }

    /** A repaired title is never empty and never an article number: the store name is the floor. */
    private function orStoreName(string $title): string
    {
        return $title !== '' ? $title : 'Hollywool';
    }

    private function hasNumber(string $text, string $number): bool
    {
        $token = '(?:HW-[^\s|]+-)?\d{3}-\d{7}-\d{6}';
        if (trim($number) !== '') {
            $token = '(?:' . preg_quote(trim($number), '/') . '|' . $token . ')';
        }
        return preg_match('/(?<![\p{L}\p{N}])' . $token . '(?![\p{L}\p{N}])/u', $text) === 1;
    }

    /**
     * Remove the article pattern and the passed productNumber (as a standalone token,
     * also glued by a hyphen: "031010353-deutsch" -> "deutsch"), then tidy separators.
     * Unicode-safe: every mask is a /u class, never a byte list.
     */
    public static function stripNumber(string $text, string $number = ''): string
    {
        $token = '(?:HW-[^\s|]+-)?\d{3}-\d{7}-\d{6}';
        $number = trim($number);
        if ($number !== '') {
            $token = '(?:' . preg_quote($number, '/') . '|' . $token . ')';
        }
        $edge = '(?<![\p{L}\p{N}])';
        $text = (string) preg_replace([
            '/' . $edge . $token . '[-–—](?=[\p{L}\p{N}])/u',
            '/(?<=[\p{L}\p{N}])[-–—]' . $token . '(?![\p{L}\p{N}])/u',
            '/' . $edge . $token . '(?![\p{L}\p{N}])/u',
        ], '', $text);
        $text = (string) preg_replace('/\s+/u', ' ', $text);
        $text = (string) preg_replace('/(\s[-–—])(?:\s[-–—])+/u', '$1', $text);
        return trim((string) preg_replace('/^[\s\-–—;,|]+|[\s\-–—;,|]+$/u', '', $text));
    }

    /** Fail closed on corrupt translations; source catalog repair is separate. */
    public function replacementRisk(string $title, string $name, string $requestPath): string
    {
        $locale = explode('/', trim($requestPath, '/'))[0];
        $foreign = ['de' => 'for with and the pattern booklet crochet knitting piece',
            'fr' => 'for with and the pattern booklet knitting piece',
            'ru' => 'for with and the pattern booklet crochet knitting piece'];
        if (isset($foreign[$locale])) {
            foreach (explode(' ', $foreign[$locale]) as $word) {
                $pattern = '/\b' . $word . '\b/iu';
                if (preg_match($pattern, $name) && !preg_match($pattern, $title)) {
                    return 'испорченный перевод имени';
                }
            }
        }
        $base = preg_replace('/ \| Hollywool$/u', '', $title);
        preg_match_all('/[\p{L}\p{N}]+/u', (string) $base, $words);
        foreach ($words[0] as $word) {
            if (mb_strlen($word) > 3 && !preg_match('/\b' . preg_quote($word, '/') . '\b/iu', $name)) {
                return 'потеря слов старого title';
            }
        }
        return '';
    }

    public function identityTitle(string $name, string $number = ''): string
    {
        $name = self::stripNumber($name, $number);
        // Collapse the overlap at a supplier separator, without losing the model.
        $name = preg_replace('/\b((?:[\p{L}\p{N}]+\s+)*[\p{L}\p{N}]+)\s+[-–—]\s+\1\b/iu', '$1', $name);
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) $name));
        // Keep edition markers when peer-edition inventory is unavailable here.
        // A discarded model/edition word is reason to use the 70-character budget.
        $base = self::atWord($name, mb_strlen($name) > 60 ? 70 : 60);
        return $this->withBrand($base);
    }

    private function withBrand(string $base): string
    {
        if ($base === '') {
            return '';
        }
        $suffix = ' | Hollywool';
        // The brand is never doubled: "Hollywool | Hollywool".
        if (preg_match('/(?:^|\|\s*)Hollywool$/iu', $base) === 1) {
            return $base;
        }
        return mb_strlen($base . $suffix) <= 60 ? $base . $suffix : $base;
    }

    public static function atWord(string $text, int $max): string
    {
        $text = trim($text);
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        // Never turn a single long token into a different (partial) word.
        preg_match_all('/\d+\s+(?:St|pcs?|pieces?|pièces?|шт)\b|\S+/u', $text, $matches);
        $words = $matches[0];
        $result = array_shift($words) ?? '';
        foreach ($words as $word) {
            if (mb_strlen($result . ' ' . $word) > $max) {
                break;
            }
            $result .= ' ' . $word;
        }
        // /u class, not rtrim(): a byte mask would eat the tail byte of letters like "р".
        return (string) preg_replace('/[\s;,\-\x{2013}]+$/u', '', $result);
    }
}
