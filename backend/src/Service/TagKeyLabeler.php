<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Translation\LocaleSwitcher;
use Symfony\Contracts\Service\ResetInterface;

/** Resolves both OSM and user-created tags from the same XLIFF catalogs. */
final class TagKeyLabeler implements ResetInterface
{
    public const SUPPORTED_LOCALES = ['en', 'de'];

    /** @var array<string, array{labels: array<string, string>, values: array<string, string>}> */
    private array $catalogs = [];

    /** @var list<string>|null */
    private ?array $wholeWayTypes = null;

    public function __construct(
        private readonly TagTranslationCatalog $catalog,
        private readonly AspectCatalog $aspects,
        #[Autowire(service: 'translation.locale_switcher')]
        private readonly LocaleSwitcher $localeSwitcher,
    ) {
    }

    /**
     * The catalog types whose keys carry no side segment (`incline.gradient`);
     * an unreadable aspect catalog degrades to none, so labels keep
     * resolving for every other key.
     *
     * @return list<string>
     */
    public function wholeWayTypes(): array
    {
        if ($this->wholeWayTypes === null) {
            $this->wholeWayTypes = [];
            try {
                foreach ($this->aspects->read()['types'] as $type) {
                    if (($type['sides'] ?? true) === false) {
                        $this->wholeWayTypes[] = $type['name'];
                    }
                }
            } catch (\Throwable) {
                $this->wholeWayTypes = [];
            }
        }

        return $this->wholeWayTypes;
    }

    public function label(string $key, ?string $locale = null): string
    {
        $labels = $this->translationsForLocale($locale ?? $this->localeSwitcher->getLocale())['labels'];
        // Structured keys (`kerb.left.height`, whole-way `incline.gradient`)
        // have no whole-key unit; their label composes from the reusable
        // part entries (kerb, left, height — a whole-way key has no side).
        if (($parts = TagTranslationCatalog::structuredKeyParts($key, $this->wholeWayTypes())) !== null) {
            return implode(' ', array_map(
                static fn (string $part): string => $labels[$part] ?? self::prettify($part),
                // A dotted aspect path (kerb.height) composes per segment.
                array_filter([$parts['type'], $parts['side'], ...explode('.', $parts['aspect'])]),
            ));
        }

        return $labels[$key] ?? self::prettify($key);
    }

    public function valueLabel(string $key, string $value, ?string $locale = null): string
    {
        $id = substr(TagTranslationCatalog::valueId($key, $value, $this->wholeWayTypes()), 6);

        // Unknown values, including names, URLs and free text, stay verbatim.
        return $this->translationsForLocale($locale ?? $this->localeSwitcher->getLocale())['values'][$id] ?? $value;
    }

    /** @return array<string, string> */
    public function labelsForLocale(string $locale): array
    {
        return $this->translationsForLocale($locale)['labels'];
    }

    /** @return array{labels: array<string, string>, values: array<string, string>} */
    public function translationsForLocale(string $locale): array
    {
        return $this->catalogs[$locale] ??= $this->catalog->labels($locale);
    }

    /** Symfony workers discard request-local maps before serving another request. */
    public function reset(): void
    {
        $this->catalogs = [];
        $this->wholeWayTypes = null;
    }

    public static function prettify(string $key): string
    {
        return str_replace('_', ' ', $key);
    }
}
