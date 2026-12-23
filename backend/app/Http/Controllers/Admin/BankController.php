<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BankImage;
use App\Models\ImageSearch;
use App\Models\SavedTopic;
use App\Services\Bank\BankIndex;
use App\Services\Images\ImageBank;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Superadmin: everything the bot has saved to answer with, for every shop.
 */
class BankController extends Controller
{
    public const KINDS = ['images' => 'Imágenes', 'topics' => 'Biografías', 'searches' => 'Temas'];

    private const PER_PAGE = ['images' => 36, 'topics' => 24, 'searches' => 24];

    public function index(Request $request, BankIndex $index): View|Response
    {
        $filters = $request->validate([
            'kind' => ['nullable', Rule::in(array_keys(self::KINDS))],
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', 'in:photo,illustration'],
            'source' => ['nullable', 'in:pixabay,wikimedia,own'],
            'status' => ['nullable', 'in:unreviewed,edited,hidden,no_picture,sheets,suggested'],
            'sort' => ['nullable', 'in:recent,used,name'],
        ]);
        $kind = $filters['kind'] ?? 'images';
        $search = trim((string) ($filters['q'] ?? ''));

        $queries = [
            'images' => $this->images($index, $search, $filters),
            'topics' => $this->topics($index, $search, $filters),
            'searches' => $this->searches($search),
        ];
        $data = [
            'kind' => $kind,
            'search' => $search,
            'filters' => $filters,
            'suggested' => $kind === 'images' ? BankImage::query()->suggestedAsSheet()->count() : 0,
            'counts' => array_map(fn (Builder $query): int => $query->toBase()->getCountForPagination(), $queries),
        ];

        $query = $queries[$kind];
        if ($kind !== 'searches') {
            $this->sort($query, $kind, $search, $filters['sort'] ?? null);
        }
        $data['items'] = $query->paginate(self::PER_PAGE[$kind], total: $data['counts'][$kind])->withQueryString();
        if ($kind === 'searches') {
            $data['images'] = BankImage::query()->findMany($data['items']->pluck('bank_image_ids')->flatten()->unique())->keyBy('id');
        }

        // Typing only brings the results again.
        return $request->header('X-Results') !== null
            ? response()->view('admin.bank.results', $data)->header('Vary', 'X-Results')->header('Cache-Control', 'no-store')
            : view('admin.bank.index', $data);
    }

    /**
     * Reviewed or hidden, yes or no.
     */
    public function image(Request $request, BankImage $bankImage): RedirectResponse|Response
    {
        return $this->mark($request, $bankImage);
    }

    public function topic(Request $request, SavedTopic $savedTopic): RedirectResponse|Response
    {
        return $this->mark($request, $savedTopic);
    }

    /**
     * A whole page of images reviewed at once.
     */
    public function reviewImages(Request $request): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'max:100'], 'ids.*' => ['integer']])['ids'];
        $count = BankImage::query()->whereIn('id', $ids)->whereNull('reviewed_at')->update(['reviewed_at' => now()]);

        return back()->with('status', $count === 1 ? '1 imagen marcada como revisada.' : "{$count} imágenes marcadas como revisadas.");
    }

    private function mark(Request $request, BankImage|SavedTopic $item): RedirectResponse|Response
    {
        $validated = $request->validate(['mark' => ['required', $item instanceof BankImage ? 'in:reviewed,hidden,not_sheet' : 'in:reviewed,hidden'], 'on' => ['required', 'boolean']]);
        $on = $request->boolean('on');
        $item->timestamps = false; // Looking at it is not a change.
        $item->update([
            "{$validated['mark']}_at" => $on ? now() : null,
            // Deciding to hide it is having reviewed it.
            ...($validated['mark'] === 'hidden' && $on ? ['reviewed_at' => $item->reviewed_at ?? now()] : []),
        ]);

        if ($request->expectsJson()) {
            return response()->noContent();
        }

        return back()->with('status', match (true) {
            $validated['mark'] === 'reviewed' => $on ? 'Marcada como revisada.' : 'Quedó como pendiente de revisar.',
            $validated['mark'] === 'not_sheet' => $on ? 'Listo, ya no se sugiere como lámina escolar.' : 'Se puede volver a sugerir como lámina escolar.',
            default => $on ? 'Oculta: ya no sale en ninguna papelería.' : 'Visible otra vez en todas las papelerías.',
        });
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return Builder<BankImage>
     */
    private function images(BankIndex $index, string $search, array $filters): Builder
    {
        $query = BankImage::query()->select('bank_images.*')->withCount('uses')
            ->when($filters['type'] ?? null, fn (Builder $query, string $type) => $query->where('kind', $type))
            ->when($filters['source'] ?? null, fn (Builder $query, string $source) => $query->where('source', $source));
        $index->apply($query, BankIndex::IMAGE, $search);

        return $this->status($query, $filters['status'] ?? null);
    }

    /**
     * @param  array<string, string|null>  $filters
     * @return Builder<SavedTopic>
     */
    private function topics(BankIndex $index, string $search, array $filters): Builder
    {
        $query = SavedTopic::query()->select('saved_topics.*');
        $index->apply($query, BankIndex::TOPIC, $search);

        return $this->status($query, $filters['status'] ?? null);
    }

    /**
     * @return Builder<ImageSearch>
     */
    private function searches(string $search): Builder
    {
        $query = ImageSearch::query()->latest('updated_at')->latest('id');
        foreach (ImageBank::words($search) as $word) {
            $query->where('words', 'like', "%{$word}%");
        }

        return $query;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    private function status(Builder $query, ?string $status): Builder
    {
        $isTopic = $query->getModel() instanceof SavedTopic;

        return match ($status) {
            'hidden' => $query->whereNotNull('hidden_at'),
            'unreviewed' => $query->whereNull('hidden_at')->whereNull('reviewed_at'),
            'sheets' => $isTopic ? $query->whereRaw('1 = 0') : $query->whereNull('hidden_at')->whereNotNull('asked_as'),
            'suggested' => $isTopic ? $query->whereRaw('1 = 0') : $query->suggestedAsSheet(),
            'edited' => $query->whereNull('hidden_at')->whereNotNull('edited_at'),
            'no_picture' => $isTopic ? $query->whereNull('hidden_at')->whereNull('image_path') : $query->whereRaw('1 = 0'),
            default => $query->whereNull('hidden_at'),
        };
    }

    /**
     * @param  Builder<BankImage>|Builder<SavedTopic>  $query
     */
    private function sort(Builder $query, string $kind, string $search, ?string $sort): void
    {
        match (true) {
            $sort === 'used' => $query->orderByDesc($kind === 'images' ? 'uses_count' : 'times_used'),
            $sort === 'name' => $query->orderBy($kind === 'images' ? 'tags' : 'title'),
            $sort === null && $search !== '' && collect($query->getQuery()->joins)->isNotEmpty() => $query->orderBy('found.score'),
            default => null,
        };
        $query->orderByDesc($query->getModel()->getQualifiedKeyName());
    }
}
