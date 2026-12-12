<?php

namespace App\Http\Controllers\Admin;

use App\Enums\QrSource;
use App\Exceptions\MediaRejected;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\SavedTopic;
use App\Services\Bank\BankCurator;
use App\Services\Documents\PdfTools;
use App\Services\Documents\ShopLegend;
use App\Services\Topics\TopicArticle;
use App\Services\Topics\TopicBank;
use App\Services\Topics\TopicSheet;
use App\Services\Topics\TopicText;
use App\Services\Topics\WikipediaUnavailable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Superadmin: the saved biographies and monographs, their text and picture.
 */
class BankTopicController extends Controller
{
    private const BUSY = 'Wikipedia está ocupada. Intenta otra vez en unos minutos.';

    public function __construct(private TopicBank $bank, private BankCurator $curator) {}

    /**
     * Bring a new one from Wikipedia.
     */
    public function store(Request $request): RedirectResponse
    {
        $name = $request->validate(['name' => ['required', 'string', 'min:3', 'max:100']], attributes: ['name' => 'nombre'])['name'];
        try {
            $topic = $this->bank->find($name);
        } catch (WikipediaUnavailable) {
            throw ValidationException::withMessages(['name' => self::BUSY]);
        }
        if ($topic === null) {
            throw ValidationException::withMessages(['name' => "Wikipedia no tiene «{$name}», o está oculta en el banco."]);
        }

        return redirect()->route('admin.bank.topics.edit', $topic)->with('status', "«{$topic->title}» está en el banco.");
    }

    public function edit(SavedTopic $savedTopic): View
    {
        return view('admin.bank.topic', [
            'topic' => $savedTopic->load('queries'),
            'text' => TopicText::from($savedTopic->blocks),
            'shop' => $this->shop(),
            'next' => SavedTopic::query()->whereNull('hidden_at')->whereNull('reviewed_at')->where('id', '<', $savedTopic->id)->orderByDesc('id')->first(),
        ]);
    }

    public function update(Request $request, SavedTopic $savedTopic): RedirectResponse
    {
        $validated = $this->validated($request);
        $file = $request->file('picture');
        if ($file !== null) {
            try {
                $this->curator->replacePicture($savedTopic, (string) $file->getContent(), $validated['credit'] ?? null);
            } catch (MediaRejected) {
                throw ValidationException::withMessages(['picture' => 'No se pudo abrir esa imagen. Prueba con una JPG o PNG.']);
            }
        } elseif ($request->boolean('remove_picture')) {
            $this->curator->removePicture($savedTopic);
        }
        $this->curator->editTopic($savedTopic, $validated['title'], $validated['text']);

        return back()->with('status', 'Cambios guardados. Así sale desde ahora en todas las papelerías.');
    }

    /**
     * The sheet as it would come out with what is in the form, without saving it.
     */
    public function preview(Request $request, SavedTopic $savedTopic, TopicSheet $sheet, PdfTools $pdf): Response|JsonResponse
    {
        $validated = $this->validated($request);
        $file = $request->file('picture');
        try {
            $picture = match (true) {
                $file !== null => $this->curator->jpeg((string) $file->getContent()),
                $request->boolean('remove_picture') => null,
                default => $savedTopic->picture(),
            };
        } catch (MediaRejected) {
            return response()->json(['message' => 'No se pudo abrir esa imagen. Prueba con una JPG o PNG.'], 422);
        }

        $edited = $savedTopic->edited_at !== null || $file !== null || $validated['title'] !== $savedTopic->title
            || TopicText::plain($validated['text']) !== TopicText::plain(TopicText::from($savedTopic->blocks));
        $article = new TopicArticle(
            $validated['title'], $savedTopic->url, TopicText::blocks($validated['text']),
            $file === null && $picture !== null ? $savedTopic->image_url : null,
            match (true) {
                $picture === null => null,
                $file !== null => $validated['credit'] ?? null,
                default => $savedTopic->image_credit,
            },
            $edited,
        );

        $shop = $this->shop();
        $path = (string) tempnam(sys_get_temp_dir(), 'sheet-');
        try {
            file_put_contents($path, $sheet->render($article, $picture, $shop !== null ? ShopLegend::for($shop, QrSource::Monograph) : null));

            return response($pdf->renderPage($path, 1, 110), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'no-store']);
        } finally {
            @unlink($path);
        }
    }

    public function refetch(SavedTopic $savedTopic): RedirectResponse
    {
        try {
            $found = $this->bank->refetch($savedTopic);
        } catch (WikipediaUnavailable) {
            return back()->withErrors(['refetch' => self::BUSY]);
        }

        return $found
            ? back()->with('status', 'Texto y retrato traídos de Wikipedia otra vez.')
            : back()->withErrors(['refetch' => 'Wikipedia ya no tiene ese artículo. Se queda como estaba.']);
    }

    public function picture(SavedTopic $savedTopic, string $size): Response
    {
        abort_if($savedTopic->image_path === null, 404);
        $disk = Storage::disk(config('printing.disk'));
        $thumb = "{$savedTopic->image_path}-thumb.jpg";
        $contents = (string) $disk->get($size === 'thumb' && $disk->exists($thumb) ? $thumb : $savedTopic->image_path);

        return response($contents, 200, [
            'Content-Type' => getimagesizefromstring($contents)['mime'] ?? 'image/jpeg',
            'Cache-Control' => 'private, max-age=604800',
        ]);
    }

    /**
     * @return array{title: string, text: string, credit?: string|null}
     */
    private function validated(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:150'],
            'text' => ['required', 'string', 'max:200000', function (string $attribute, mixed $value, callable $fail): void {
                if (! in_array('p', array_column(TopicText::blocks((string) $value), 0), true)) {
                    $fail('Escribe por lo menos un párrafo.');
                }
            }],
            'picture' => ['nullable', 'file', 'max:'.config('printing.max_upload_kb')],
            'credit' => ['nullable', 'string', 'max:150'],
        ], attributes: ['title' => 'título', 'text' => 'texto', 'picture' => 'retrato', 'credit' => 'crédito']);
    }

    /** The preview carries the legend of one of the shops. */
    private function shop(): ?Business
    {
        return Business::query()->where('is_active', true)->whereNotNull('bot_whatsapp')->orderBy('id')->first();
    }
}
