<?php

namespace App\Support;

use App\Http\Controllers\Api\Board\BoardIndexController;
use App\Http\Controllers\Api\Faq\FaqIndexController;
use App\Http\Resources\Api\PrivacyPolicyResource;
use App\Models\AgendaItem;
use App\Models\PrivacyPolicy;
use App\Models\Room;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the views in resources/views/public/html need: texts in the
 * visitor's language, and the data the website's live blocks fetch.
 */
final class PublicHtml
{
    public const LANGUAGES = ['nl', 'en'];

    public function __construct(
        public readonly string $language,
        /** Whether it comes from ?lang=, so links have to pass it on. */
        private readonly bool $inAddress = false,
    ) {}

    /**
     * English falls back to the Dutch text where nothing was translated.
     */
    public function text(mixed $source, string $field): string
    {
        $text = $this->language === 'en' ? data_get($source, "{$field}_en") : null;

        return (string) ($text ?: data_get($source, $field));
    }

    public function link(string $url): string
    {
        if (! $this->inAddress || ! str_starts_with($url, '/') || str_starts_with($url, '/dashboard') || str_contains($url, '#')) {
            return $url;
        }

        return $url.(str_contains($url, '?') ? '&' : '?')."lang={$this->language}";
    }

    /**
     * @return Collection<int, AgendaItem>
     */
    public function activities(?int $agendaId, int $limit): Collection
    {
        return AgendaItem::query()
            ->whereHas('agenda', fn ($query) => $query->where('public', true)->when($agendaId, fn ($query) => $query->whereKey($agendaId)))
            ->where('start_date', '>=', now()->subDay()->toDateString())
            ->where('end_date', '>=', now())
            ->orderBy('start_date')
            ->limit($limit)
            ->get();
    }

    public function date(mixed $date, string $format): string
    {
        return Carbon::parse($date)->timezone(config('app.timezone'))->locale($this->language)->isoFormat($format);
    }

    /**
     * @return Collection<int, Room>
     */
    public function rooms(): Collection
    {
        return Room::query()->limit(15)->get();
    }

    /**
     * Someone with two positions in the same board or commission once, with
     * both.
     *
     * @return Collection<int, array{name: string, titles: list<string>, organisation: ?string}>
     */
    public function board(string $show): Collection
    {
        return collect(app(BoardIndexController::class)()->resolve())
            ->filter(fn (array $member) => $show === 'all' || ($show === 'board') === ($member['organisation'] === null))
            ->map(fn (array $member) => [...$member, 'name' => str($member['name'])->squish()->toString()])
            ->groupBy(fn (array $member) => json_encode([$member['name'], $member['organisation']]))
            ->map(fn (Collection $positions) => [
                'name' => $positions[0]['name'],
                'titles' => $positions->pluck('title')->all(),
                'organisation' => $positions[0]['organisation'],
            ])
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function faq(): Collection
    {
        return collect(app(FaqIndexController::class)(request())->getData(true)['data']);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    public function questions(?int $categoryId, int $limit): Collection
    {
        return $this->faq()
            ->when($categoryId, fn (Collection $categories) => $categories->where('id', $categoryId))
            ->flatMap(fn (array $category) => $category['questions'])
            ->take($limit);
    }

    /**
     * @return array<string, mixed>
     */
    public function privacyPolicy(): array
    {
        return (new PrivacyPolicyResource(PrivacyPolicy::current()))->resolve();
    }
}
