<?php

namespace App\Services\Search;

use App\Models\Artwork;
use App\Models\User;
use App\Services\AiService\AssistantQueryRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class AssistantCatalogSearch
{
    public const FIELDS = ['id', 'title', 'artist', 'curator', 'year', 'tag', 'category', 'collection'];

    private const PERSON = '[\pL\pM][\pL\pM .&’\x27-]{0,99}';

    private const PERSON_KINDS = ['artist', 'curator'];

    private const POOL = 80;

    public function __construct(private AssistantArtworkSearch $search) {}

    public function parse(string $query): ?array
    {
        $text = mb_trim(AssistantQueryRules::content($query), " \t.!?…");
        $roles = '(?<role>автор(?:а|у|ом)?|художник(?:а|у|ом)?|artist|author|creator|by|куратор(?:а|у|ом)?|пользовател(?:ь|я|ю|ем)|curator|user|posted by|published by)';
        if (preg_match('~\A(?:(?<visual>.+?)\s+(?:среди работ|among (?:the )?works(?: of)?)\s+)?(?:работ\pL*\s+|(?:art)?works?\s+(?:of\s+)?)?'.$roles.'\s+(?<name>'.self::PERSON.')\z~iu', $text, $match)) {
            $kind = preg_match('~\A(?:куратор|пользовател|curator|user|posted|published)~iu', $match['role']) ? 'curator' : 'artist';

            return $this->filter($kind, $match['name'], $match['visual'] ?? '');
        }
        if (preg_match('~\A(?<visual>.+?)\s+(?:by|автор[а:]?)\s+[«“"]?(?<name>'.self::PERSON.')[»”"]?\z~iu', $text, $match)
            && ! preg_match('~\A(?:water|the water|the sea|the river|the lake|the shore|the ocean)\z~i', $match['name'])) {
            // An unmarked English "by" can describe either authorship or a spatial relation.
            if (preg_match('~\p{Lu}~u', $match['name']) || preg_match('~\bавтор[а:]?\s~iu', $text)) {
                return $this->filter('artist', $match['name'], $match['visual']);
            }
        }
        // A bare name is an artist filter only if the public attribution directory knows it.
        if (preg_match('~\A(?:работы|работу|works|Works)\s+(\p{Lu}[\pL.\x27-]*(?: +\p{Lu}[\pL.\x27-]*){1,4})\z~u', $text, $match)
            && $this->identities('artist', $match[1]) !== []) {
            return $this->filter('artist', $match[1]);
        }
        $filters = [
            'id' => '(?:(?:работ[ауеы]?\s+(?:с\s+)?|artworks?\s+)?ids?(?: работ[ы]?)?|artwork\s*#|работ[ауеы]?\s*№)'
                .'\s*[:#№]?\s*(?<value>[1-9]\d{0,9}(?:\s*,\s*[1-9]\d{0,9}){0,4})',
            'title' => '(?:(?:работ\pL*|изображени\pL*|works?|images?)\s+)?(?:с названием|под названием|название|title|titled)\s*[: ]\s*(?<value>.{1,160})',
            'year' => '(?:работ\pL*|изображени\pL*|картины|artworks?|works?|images?)[,\s]+(?:создан\pL* в\s+|from\s+|created in\s+)?'
                .'(?<value>[1-2]\d{3})(?:\s+(?:года|году|г\.?))?',
            'tag' => '(?:(?:работ\pL*|изображени\pL*|works?|images?)\s+)?(?:с тегом|по тегу|тег|tagged|with (?:the )?tag|tag)\s*[: ]\s*(?<value>.{1,80})',
            'category' => '(?:(?:работ\pL*|изображени\pL*|works?|images?)\s+)?(?:из категории|в категории|категория|category|in category)\s*[: ]\s*(?<value>.{1,80})',
            'collection' => '(?:работ\pL*\s+из коллекции|из коллекции|works?\s+(?:in|from)\s+(?:the )?collection|collection)\s*[: ]\s*(?<value>.{1,100})',
        ];
        foreach ($filters as $kind => $pattern) {
            if (preg_match('~\A'.$pattern.'\z~iu', $text, $match)) {
                return $this->filter($kind, $match['value']);
            }
        }

        return null;
    }

    private function filter(string $kind, string $value, string $visual = ''): ?array
    {
        $value = mb_trim($value, " \t«»„“”\"");

        return $value === '' ? null : ['kind' => $kind, 'value' => $value, 'visual' => trim($visual)];
    }

    public function contextual(string $query, ?array $previous): ?array
    {
        $text = AssistantQueryRules::content($query);
        if (! preg_match('~\A(?<visual>.+?)\s+(?:среди работ (?:этого|выбранного) (?<ru>автора|куратора)|'
            .'among (?:the )?(?:works (?:by|of) this (?<en>artist|curator)|this (?<with>artist|curator)[\x27’]s works))\z~iu', $text, $match)) {
            return null;
        }
        $kind = in_array(mb_strtolower(($match['ru'] ?? '') ?: (($match['en'] ?? '') ?: ($match['with'] ?? ''))), ['куратора', 'curator'], true)
            ? 'curator' : 'artist';

        return ($previous['kind'] ?? null) === $kind
            ? [...$previous, 'visual' => $match['visual']] : ['unresolved' => true];
    }

    public function candidates(array $filter, User $user, array $excluded): array
    {
        $kind = $filter['kind'];
        $value = $filter['value'];
        if (in_array($kind, self::PERSON_KINDS, true) || $kind === 'collection') {
            $identities = isset($filter['identity']) ? [$filter['identity']] : $this->identities($kind, $value);
            if (count($identities) !== 1) {
                return ['works' => collect(), 'filter' => null, 'ambiguous' => count($identities) > 1];
            }
            $value = $identities[0];
        }
        $key = ['kind' => $kind, 'value' => $value];
        $ids = $this->restrict(self::scope(), $key)->whereNotIn('id', $excluded)->orderBy('id')->limit(self::POOL)->pluck('id');

        return ['works' => $this->search->visible($ids, $user, withMetadata: true)->take(20)->values(),
            'filter' => $key, 'ambiguous' => false];
    }

    private static function scope(): Builder
    {
        return Artwork::publiclyVisible()->useWritePdo()->where('type', 'image')->where('ai_indexing_enabled', true);
    }

    /** Returns only identities linked to the public, opted-in catalog. */
    private function identities(string $kind, string $value): array
    {
        $ids = self::scope()->select('artworks.id');
        if ($kind === 'collection') {
            return \App\Models\Collection::query()->where('is_private', false)->where('name', $value)->whereHas('user')
                ->whereHas('artworks', fn (Builder $q) => $q->whereIn('artworks.id', $ids))->limit(2)->pluck('id')->all();
        }
        if ($kind === 'curator') {
            $people = User::query()->useWritePdo()->whereHas('artworks', fn (Builder $q) => $q->whereIn('artworks.id', $ids))
                ->orderBy('id')->limit(1001)->get(['id', 'name']);
        } else {
            $people = \App\Models\ArtworkImport::query()->useWritePdo()->whereIn('artwork_id', $ids)
                ->whereNotNull('creator_name')->where('creator_name', '<>', '')
                ->select('creator_name as name', 'creator_url')->distinct()->orderBy('creator_name')->limit(1001)->get();
        }
        // The fallback considers a bounded directory. Prefer literal matches within it before comparing variants.
        if ($people->count() > 1000) {
            return [null, null];
        }
        $matches = $people->filter(fn ($person) => self::personKey($person->name) === self::personKey($value));
        if ($matches->isEmpty()) {
            $matches = $people->filter(fn ($person) => self::transliterated($person->name) === self::transliterated($value));
        }
        if ($matches->isEmpty() && preg_match('/\p{Cyrillic}/u', $value)) {
            $matches = $people->filter(fn ($person) => self::personKey($person->name, true) === self::personKey($value, true));
        }
        if ($matches->isEmpty() && $kind === 'artist' && ! str_contains(self::personKey($value), ' ')) {
            // A surname-only match is useful only if it resolves to one catalog identity.
            $matches = $people->filter(function ($person) use ($value) {
                $surname = Str::afterLast(self::personKey($person->name, true), ' ');
                $input = self::personKey($value, true);

                return $surname === $input || str_replace('oi', 'ua', $surname) === $input;
            });
        }
        if ($kind === 'curator') {
            return $matches->pluck('id')->all();
        }
        $names = $matches->pluck('name')->unique()->values()->all();
        if ($matches->pluck('creator_url')->filter()->unique()->count() > 1) {
            return [null, null];
        }

        return $names;
    }

    private static function personKey(string $value, bool $variant = false): string
    {
        $value = Str::lower(Str::squish($value));
        if ($variant) {
            // Compare full names only. A modest ending normalization handles common inflected Russian names.
            $value = preg_replace('~(?<=\p{Cyrillic}{3})(?:овой|евой|ова|ева|ина|иной|ой|ую|ого|ему|у|ы|а|я|е|и)\b~u', '', $value);
            $value = Str::lower(Str::ascii($value, 'ru'));
        }

        return str_replace('ё', 'е', $value);
    }

    private static function transliterated(string $value): string
    {
        return Str::lower(Str::ascii(self::personKey($value), 'ru'));
    }

    private function restrict(Builder $query, array $filter): Builder
    {
        $value = $filter['value'];

        return match ($filter['kind']) {
            'id' => $query->whereKey(array_map('intval', explode(',', $value))),
            'title' => $query->where('title', $value),
            'artist' => $query->whereHas('provenance', fn (Builder $q) => $q->where('creator_name', $value)),
            'curator' => $query->where('user_id', $value)->whereHas('user', fn (Builder $q) => $q->where('is_blocked', false)),
            'year' => $query->whereHas('provenance', fn (Builder $q) => $q->where('original_date', $value)
                ->orWhere('original_date', 'like', $value.'-__-__')),
            'tag' => $query->whereHas('tags', fn (Builder $q) => $q->where('name', $value)),
            'category' => $query->whereHas('provenance', fn (Builder $q) => $q->where('primary_category', $value)),
            'collection' => $query->whereHas('collections', fn (Builder $q) => $q->whereKey($value)->where('is_private', false)->whereHas('user')),
        };
    }

    public function currentIds(array $filter, Collection $ids): Collection
    {
        return $this->restrict(self::scope()->whereKey($ids->all()), $filter)->pluck('id');
    }
}
