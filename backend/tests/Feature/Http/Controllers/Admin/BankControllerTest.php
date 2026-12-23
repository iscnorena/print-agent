<?php

use App\Enums\Channel;
use App\Models\BankImage;
use App\Models\Business;
use App\Models\ImageSearch;
use App\Models\SavedTopic;
use App\Models\User;
use App\Services\Images\ImageBank;
use App\Services\Topics\TopicBank;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    Storage::fake(config('printing.disk'));
    Http::preventStrayRequests();
    onPlatform();
    $this->actingAs(User::factory()->superadmin()->create());
});

function bankImage(string $tags, array $more = []): BankImage
{
    static $next = 5000;
    $id = ++$next;
    Storage::disk(config('printing.disk'))->put("bank/{$id}.jpg", photoJpeg(10, 90, 200, 800, 600));
    Storage::disk(config('printing.disk'))->put("bank/{$id}-thumb.jpg", photoJpeg(10, 90, 200, 480, 360));

    return BankImage::create([
        'source' => 'pixabay', 'source_id' => (string) $id, 'kind' => 'illustration', 'path' => "bank/{$id}.jpg", 'thumb_path' => "bank/{$id}-thumb.jpg",
        'width' => 800, 'height' => 600, 'tags' => $tags, 'keywords' => ImageBank::keywords($tags), 'author' => 'alguien', 'page_url' => 'https://pixabay.com/x', ...$more,
    ]);
}

function savedTopic(string $title = 'Benito Juárez', string $text = 'Fue presidente de México y nació en Guelatao.'): SavedTopic
{
    $topic = SavedTopic::create([
        'title' => $title, 'source_title' => $title, 'url' => 'https://es.wikipedia.org/wiki/X',
        'blocks' => [['p', $text], ['h2', 'Primeros años'], ['p', 'Creció entre montañas.']],
    ]);
    $topic->queries()->create(['query' => Str::lower(Str::ascii($title))]);

    return $topic;
}

it('is only for the superadmin, outside any shop', function () {
    $this->actingAs(User::factory()->create())->get(route('admin.bank.index'))->assertRedirect();

    onBusiness(Business::factory()->create());
    $this->actingAs(User::factory()->superadmin()->create())->get(route('admin.bank.index'))->assertNotFound();
});

it('finds without accents, by the beginning of a word and inside the text', function () {
    bankImage('volcán, lava');
    bankImage('mariposa, insecto');
    savedTopic();

    $this->get(route('admin.bank.index', ['q' => 'VOLCANES']))->assertOk()->assertSee('volcán, lava')->assertDontSee('mariposa, insecto');
    $this->get(route('admin.bank.index', ['q' => 'marip']))->assertSee('mariposa, insecto')->assertDontSee('volcán, lava');
    $this->get(route('admin.bank.index', ['kind' => 'topics', 'q' => 'guelatao']))->assertSee('Benito Juárez');
    $this->get(route('admin.bank.index', ['q' => '"* OR (']))->assertOk();
    $this->withHeader('X-Results', '1')->get(route('admin.bank.index', ['q' => 'lava']))->assertSee('volcán, lava')->assertDontSee('<html', false);
});

it('puts what the title says before what the text mentions', function () {
    savedTopic('Benito Juárez');
    savedTopic('Maximiliano', 'Lo venció Juárez. Juárez no lo perdonó.');

    $this->get(route('admin.bank.index', ['kind' => 'topics', 'q' => 'juarez']))->assertSeeInOrder(['Benito Juárez', 'Maximiliano']);
});

it('filters by state, type and source', function () {
    bankImage('una foto', ['kind' => 'photo']);
    bankImage('una oculta', ['hidden_at' => now()]);
    bankImage('una revisada', ['reviewed_at' => now(), 'source' => 'own']);
    $seen = fn (array $filters): array => array_values(array_filter(['una foto', 'una oculta', 'una revisada'], fn (string $tags): bool => str_contains($this->get(route('admin.bank.index', $filters))->assertOk()->content(), $tags)));

    expect($seen([]))->toBe(['una foto', 'una revisada'])
        ->and($seen(['status' => 'unreviewed']))->toBe(['una foto'])
        ->and($seen(['status' => 'hidden']))->toBe(['una oculta'])
        ->and($seen(['type' => 'photo', 'sort' => 'used']))->toBe(['una foto'])
        ->and($seen(['source' => 'own', 'sort' => 'name']))->toBe(['una revisada']);
});

it('hides an image from every search, also when Pixabay offers it again', function () {
    config(['services.pixabay.key' => 'test-key']);
    fakePixabay(3);
    $business = Business::factory()->create();
    $image = bankImage('aparato digestivo', ['source_id' => '1002']);
    $keys = fn (): array => array_map(fn ($choice): string => $choice->key, app(ImageBank::class)->search($business, 'aparato digestivo', 'all'));
    expect($keys())->toContain("b{$image->id}");

    $this->patchJson(route('admin.bank.images.mark', $image), ['mark' => 'hidden', 'on' => 1])->assertNoContent();

    expect($keys())->not->toContain("b{$image->id}")->not->toContain('p1002')->not->toBeEmpty();
    $this->patch(route('admin.bank.images.mark', $image), ['mark' => 'hidden', 'on' => 0])->assertSessionHas('status');
    expect($keys())->toContain("b{$image->id}");
});

it('edits the words of an image and replaces its file', function () {
    $image = bankImage('perro');
    $old = $image->path;
    $this->get(route('admin.bank.images.edit', $image))->assertOk()->assertSee('perro');

    $this->put(route('admin.bank.images.update', $image), ['tags' => 'gato, siamés', 'kind' => 'photo', 'file' => uploadOf(photoJpeg(200, 0, 0, 900, 1200), 'gato.jpg')])->assertSessionHas('status', 'Imagen reemplazada.');

    $image->refresh();
    expect($image)->kind->toBe('photo')->width->toBe(900)->height->toBe(1200)->author->toBeNull()->edited_at->not->toBeNull()
        ->and(Storage::disk(config('printing.disk'))->exists($old))->toBeFalse();
    $this->get(route('admin.bank.images.file', [$image, 'full']))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->get(route('admin.bank.index', ['q' => 'siames']))->assertSee('gato, siamés');
    $this->get(route('admin.bank.index', ['q' => 'perro']))->assertDontSee('gato, siamés');

    $this->put(route('admin.bank.images.update', $image), ['tags' => 'gato', 'kind' => 'photo', 'file' => uploadOf('nada', 'x.jpg')])->assertSessionHasErrors('file');
});

it('adds images of its own and reviews a whole page', function () {
    $this->post(route('admin.bank.images.store'), ['files' => [uploadOf(photoJpeg(9, 9, 9, 500, 400), 'a.jpg'), uploadOf(photoJpeg(9, 99, 9, 500, 400), 'b.jpg')], 'tags' => 'Copala, iglesia', 'kind' => 'photo'])
        ->assertRedirect(route('admin.bank.index'));
    expect(BankImage::where('source', 'own')->count())->toBe(2);

    $one = bankImage('uno');
    $this->patch(route('admin.bank.images.review'), ['ids' => [$one->id]])->assertSessionHas('status', '1 imagen marcada como revisada.');
    expect($one->refresh()->reviewed_at)->not->toBeNull();
});

it('edits a biography, and its sheet says the text was adapted', function () {
    $topic = savedTopic();
    $this->get(route('admin.bank.topics.edit', $topic))->assertOk()->assertSee('## Primeros años');

    // Saving it as it is does not count as an edit.
    $this->put(route('admin.bank.topics.update', $topic), ['title' => 'Benito Juárez', 'text' => "Fue presidente de México y nació en Guelatao.\r\n\r\n## Primeros años\r\n\r\nCreció entre montañas."]);
    expect($topic->refresh()->edited_at)->toBeNull();

    $this->put(route('admin.bank.topics.update', $topic), ['title' => 'Benito Juárez García', 'text' => "Texto corregido.\n\n## Su vida\nOtro párrafo.", 'picture' => uploadOf(photoJpeg(9, 9, 9, 400, 500), 'r.jpg'), 'credit' => 'Foto de la papelería'])->assertSessionHas('status');

    $article = app(TopicBank::class)->find('benito juárez')->article();
    expect($article->title)->toBe('Benito Juárez García')
        ->and($article->blocks)->toBe([['p', 'Texto corregido.'], ['h2', 'Su vida'], ['p', 'Otro párrafo.']])
        ->and($article->credits())->toStartWith('Texto adaptado de «')->toEndWith('Imagen: Foto de la papelería.');
    $this->get(route('admin.bank.topics.picture', [$topic, 'thumb']))->assertOk()->assertHeader('Content-Type', 'image/jpeg');

    $this->put(route('admin.bank.topics.update', $topic), ['title' => 'X', 'text' => '## Solo un título'])->assertSessionHasErrors('text');
});

it('shows the sheet before saving it', function () {
    $topic = savedTopic();

    $this->post(route('admin.bank.topics.preview', $topic), ['title' => 'Otro título', 'text' => 'Otro texto.'])->assertOk()->assertHeader('Content-Type', 'image/jpeg');
    $this->postJson(route('admin.bank.topics.preview', $topic), ['title' => 'X', 'text' => 'Y.', 'picture' => uploadOf('nada', 'x.jpg')])->assertUnprocessable()->assertJsonStructure(['message']);
    expect($topic->refresh()->title)->toBe('Benito Juárez');
});

it('hides a biography, and brings back the one of Wikipedia', function () {
    fakeWikipedia();
    $this->post(route('admin.bank.topics.store'), ['name' => 'Benito Juárez'])->assertRedirect();
    $topic = SavedTopic::sole();
    $title = $topic->title;
    $this->put(route('admin.bank.topics.update', $topic), ['title' => 'Mal', 'text' => 'Mal.', 'remove_picture' => 1]);
    expect($topic->refresh())->title->toBe('Mal')->image_path->toBeNull();

    $this->post(route('admin.bank.topics.refetch', $topic))->assertSessionHas('status');
    expect($topic->refresh())->title->toBe($title)->edited_at->toBeNull()->image_path->not->toBeNull();

    $this->patch(route('admin.bank.topics.mark', $topic), ['mark' => 'hidden', 'on' => 1]);
    expect(app(TopicBank::class)->find('Benito Juárez'))->toBeNull()
        ->and(app(TopicBank::class)->find('don Benito'))->toBeNull(); // Another name for the same article.
});

it('chooses the images of a topic, and the bot keeps that choice', function () {
    config(['services.pixabay.key' => null]);
    $business = Business::factory()->create();
    [$a, $b, $c] = [bankImage('río sucio'), bankImage('fábrica con humo'), bankImage('contaminación ambiental')];

    $this->post(route('admin.bank.searches.store'), ['topic' => 'contaminación ambiental'])->assertRedirect();
    $topic = ImageSearch::sole();
    expect($topic->label)->toBe('contaminación ambiental');
    $this->get(route('admin.bank.searches.edit', $topic))->assertOk()->assertSee("data-id=\"{$c->id}\"", false)->assertDontSee("data-id=\"{$a->id}\"", false);
    $this->withHeader('X-Results', '1')->get(route('admin.bank.searches.edit', [$topic, 'q' => 'rio']))->assertSee("data-id=\"{$a->id}\"", false);
    $this->flushHeaders();

    $this->put(route('admin.bank.searches.update', $topic), ['ids' => [$b->id, $a->id]])->assertSessionHas('status');
    app(ImageBank::class)->keepShown('contaminación ambiental', 'all', array_fill(0, 6, "b{$c->id}"));

    $keys = array_map(fn ($choice): string => $choice->key, app(ImageBank::class)->search($business, 'contaminación ambiental', 'all'));
    expect(array_slice($keys, 0, 2))->toBe(["b{$b->id}", "b{$a->id}"]);
    $this->get(route('admin.bank.index', ['kind' => 'searches', 'q' => 'ambiental']))->assertSee('Elegidas por ti');

    $this->put(route('admin.bank.searches.update', $topic), [])->assertSessionHasErrors('ids');
    $this->delete(route('admin.bank.searches.destroy', $topic));
    expect(ImageSearch::count())->toBe(0)->and(BankImage::count())->toBe(3);
});

it('suggests as school sheets the images chosen many times', function () {
    $shop = Business::factory()->create();
    $choose = fn (BankImage $image, int $times, string $query) => collect(range(1, $times))
        ->each(fn () => app(ImageBank::class)->take($shop, "b{$image->id}", Channel::WhatsApp, $query));
    [$cell, $cat, $sheet] = [bankImage('célula, biología'), bankImage('gato'), bankImage('planetas', ['asked_as' => 'sistema solar'])];
    $choose($cell, 1, 'biología');
    $choose($cell, 4, 'imagen de la célula animal');
    $choose($cat, 4, 'gato');
    $choose($sheet, 6, 'sistema solar');

    $this->get(route('admin.bank.index'))->assertSee('Hay 1 imagen que piden mucho.');
    $this->get(route('admin.bank.index', ['status' => 'suggested']))->assertOk()
        ->assertSee('sobre todo como «célula animal»')->assertSee('No es lámina')->assertDontSee('<strong>gato', false)->assertDontSee('<strong>planetas', false);
    $this->get(route('admin.bank.images.edit', [$cell, 'sheet' => 1]))->assertSee('>célula animal</textarea>', false);
    $this->get(route('admin.bank.images.edit', $cell))->assertDontSee('>célula animal</textarea>', false);

    $this->patch(route('admin.bank.images.mark', $cell), ['mark' => 'not_sheet', 'on' => 1])->assertSessionHas('status');
    $this->get(route('admin.bank.index'))->assertDontSee('piden mucho');
});

it('keeps how a school sheet is asked for', function () {
    bankImage('comida');
    $this->post(route('admin.bank.images.store'), ['files' => [uploadOf(photoJpeg(9, 9, 9, 500, 400), 'a.jpg')], 'tags' => 'nutrición', 'kind' => 'illustration', 'asked_as' => " plato del buen comer \r\n\r\nuna imagen\r\nplato del bien comer"])->assertSessionHasNoErrors();
    $image = BankImage::firstWhere('source', 'own');
    expect($image->asked_as)->toBe("plato del buen comer\nplato del bien comer")->and($image->keywords)->toContain(' plato ');

    $this->get(route('admin.bank.index', ['status' => 'sheets']))->assertOk()->assertSee('nutrición')->assertSee('lámina escolar')->assertDontSee('<strong>comida', false);
    $this->get(route('admin.bank.images.edit', $image))->assertOk()->assertSee('plato del bien comer')->assertSee('>nutrición</textarea>', false);

    $this->put(route('admin.bank.images.update', $image), ['tags' => 'nutrición', 'kind' => 'illustration', 'asked_as' => ''])->assertSessionHasNoErrors();
    expect($image->fresh()->asked_as)->toBeNull();
});
