<?php declare(strict_types=1);

namespace Hollywool\KnittingKits\Kit;

/**
 * Yarn roles that the pattern works held together with another role in one strand: one colour
 * of the garment, not a contrast (Resources/kit-held-together.json, each entry with its PDF page).
 * The recipe tables have no such mark, so the page reads it here by pattern key: the role is
 * named "second strand held together" instead of "contrast colour N", and no light-and-dark
 * shade pairs are built for the kit.
 */
final class KitHeldTogether
{
    private const KEY = '/^[a-z0-9][a-z0-9\-]{0,63}$/';
    private const ROLE = '/^[a-z0-9_]{1,64}$/';

    /** @var array<string, list<string>>|null */
    private ?array $roles = null;

    private readonly string $file;

    public function __construct(?string $file = null)
    {
        $this->file = $file ?? \dirname(__DIR__) . '/Resources/kit-held-together.json';
    }

    /** Role keys of this kit worked held together with another role. @return list<string> */
    public function rolesFor(?string $patternKey): array
    {
        if ($patternKey === null || !preg_match(self::KEY, $patternKey)) {
            return [];
        }

        return $this->load()[$patternKey] ?? [];
    }

    /**
     * The kit page view with this kit's held roles: `heldRoles` lists the marked roles the recipe
     * really has, and when there is one, no shade pairs are shown, saved or generated: a pair
     * of a light and a dark shade would offer two colours for a one-colour garment.
     *
     * @param array<string, mixed> $view
     *
     * @return array<string, mixed>
     */
    public function apply(?string $patternKey, array $view): array
    {
        $present = [];
        foreach (\is_array($view['roles'] ?? null) ? $view['roles'] : [] as $role) {
            if (\is_array($role) && \is_string($role['key'] ?? null)) {
                $present[] = $role['key'];
            }
        }
        $held = array_values(array_intersect($this->rolesFor($patternKey), $present));
        $view['heldRoles'] = $held;
        if ($held !== []) {
            $view['presets'] = [];
        }

        return $view;
    }

    /**
     * Colours of one size: one per yarn role, without the held ones it really has. Every entry
     * counts on its own (a role without a known key is a colour, never merged with another).
     *
     * @param list<mixed> $yarnRoleKeys
     */
    public function colourCount(?string $patternKey, array $yarnRoleKeys): int
    {
        $held = $this->rolesFor($patternKey);

        return \count(array_filter($yarnRoleKeys, static fn (mixed $key): bool => !(\is_string($key) && \in_array($key, $held, true))));
    }

    /** @return array<string, list<string>> */
    private function load(): array
    {
        if ($this->roles !== null) {
            return $this->roles;
        }
        $this->roles = [];
        $raw = is_file($this->file) && !is_link($this->file) ? @file_get_contents($this->file) : false;
        $data = \is_string($raw) ? json_decode($raw, true) : null;
        foreach (\is_array($data) ? $data : [] as $key => $entries) {
            if (!\is_string($key) || !preg_match(self::KEY, $key) || !\is_array($entries)) {
                continue;
            }
            foreach ($entries as $role => $entry) {
                if (\is_string($role) && preg_match(self::ROLE, $role) && $role !== 'main'
                    && \is_array($entry) && \is_string($entry['with'] ?? null) && $entry['with'] !== $role) {
                    $this->roles[$key][] = $role;
                }
            }
        }

        return $this->roles;
    }
}
