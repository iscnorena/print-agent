<?php

use App\Enums\OrderFileKind;
use App\Exceptions\MediaRejected;
use App\Jobs\ProcessMercadoPagoOrder;
use App\Models\Business;
use App\Services\Documents\DocumentConverter;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Send the following requests (and route() URLs) to a business's own host.
 */
function onBusiness(Business $business): Business
{
    URL::forceRootUrl($business->url());

    return $business;
}

/**
 * Send the following requests to the bare base domain (superadmin pages).
 */
function onPlatform(): void
{
    URL::forceRootUrl(config('app.url'));
}

/**
 * A webhook body as Meta sends it: messages to one of the business numbers.
 *
 * @param  list<array<string, mixed>>  $messages
 * @return array<string, mixed>
 */
function whatsAppWebhook(string $phoneNumberId, array $messages, string $from = '5217441234567', string $profileName = 'Ana'): array
{
    return [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => 'WABA_ID',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['display_phone_number' => '527440000000', 'phone_number_id' => $phoneNumberId],
                    'contacts' => [['profile' => ['name' => $profileName], 'wa_id' => $from]],
                    'messages' => array_map(fn (array $message): array => [
                        'from' => $from,
                        'id' => 'wamid.'.fake()->unique()->uuid(),
                        'timestamp' => (string) now()->timestamp,
                        ...$message,
                    ], $messages),
                ],
            ]],
        ]],
    ];
}

/**
 * A letter-size PDF, one page per value: the share of the page covered in red
 * (0 = a page with black text only).
 *
 * @param  list<float>  $colorShares
 */
function pdfWithColor(array $colorShares): string
{
    $pdf = new FPDF('P', 'mm', [215.9, 279.4]);
    $pdf->SetAutoPageBreak(false);
    $pdf->SetFont('Arial', '', 14);

    foreach ($colorShares as $share) {
        $pdf->AddPage();
        $pdf->SetFillColor(220, 20, 20);
        if ($share > 0) {
            $pdf->Rect(0, 0, 215.9, 279.4 * $share, 'F');
        }
        $pdf->SetXY(20, 260);
        $pdf->Cell(0, 10, 'Texto en negro');
    }

    return $pdf->Output('S');
}

/**
 * A JPEG photo of one flat color.
 */
function photoJpeg(int $red, int $green, int $blue, int $width = 400, int $height = 300): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, $red, $green, $blue));
    ob_start();
    imagejpeg($image);
    imagedestroy($image);

    return (string) ob_get_clean();
}

/**
 * Stand-in for libheif's heif-convert: writes the given JPEG where it is told to.
 * Returns the folder of the fake, to delete after the test.
 */
function fakeHeifConvert(string $jpeg): string
{
    $dir = storage_path('app/tmp/fake-heif-'.uniqid());
    File::ensureDirectoryExists($dir);
    file_put_contents("{$dir}/photo.jpg", $jpeg);
    $script = "{$dir}/heif-convert";
    file_put_contents($script, "#!/bin/sh\n# heif-convert -q 92 <in> <out>\ncp '{$dir}/photo.jpg' \"\$4\"\n");
    chmod($script, 0755);
    config(['documents.heif_convert' => $script]);

    return $dir;
}

/**
 * LibreOffice stand-in: every document becomes the one-page test PDF, or fails.
 */
function fakeConverter(?string $pdf, ?Closure $check = null): void
{
    app()->instance(DocumentConverter::class, new class($pdf, $check) extends DocumentConverter
    {
        public function __construct(private ?string $pdf, private ?Closure $check) {}

        public function toPdf(string $contents, string $extension, ?int $timeout = null): string
        {
            if ($this->check !== null) {
                ($this->check)($contents, $extension);
            }

            return $this->pdf ?? throw MediaRejected::notConverted(OrderFileKind::documentLabel($extension));
        }
    });
}

/**
 * A real uploaded file: UploadedFile::fake() would report its type from the name.
 */
function uploadOf(string $contents, string $name): UploadedFile
{
    $path = (string) tempnam(sys_get_temp_dir(), 'upload');
    file_put_contents($path, $contents);

    return new UploadedFile($path, $name, null, null, true);
}

/**
 * A PDF with one page per size in millimeters, black text and a red box in its first corner.
 *
 * @param  list<array{float, float}>  $sizes
 */
function pdfOfSizes(array $sizes): string
{
    $pdf = new FPDF('P', 'mm');
    $pdf->SetAutoPageBreak(false);
    $pdf->SetFont('Arial', '', 14);
    $pdf->SetFillColor(220, 20, 20);

    foreach ($sizes as $i => [$width, $height]) {
        $pdf->AddPage($width > $height ? 'L' : 'P', [$width, $height]);
        $pdf->Rect(0, 0, $width / 10, $width / 10, 'F');
        $pdf->Text($width / 3, $height / 2, 'Hoja '.($i + 1));
    }

    return $pdf->Output('S');
}

/**
 * Pixabay answering searches with N images on page 1 (none after), and the images themselves.
 */
function fakePixabay(int $hits = 8, string $type = 'illustration'): void
{
    Http::fake([
        'pixabay.com/api/*' => fn (Request $request) => match (true) {
            (int) $request['page'] > 1 => Http::response('[ERROR 400] "page" is out of valid range.', 400),
            default => Http::response(['total' => $hits, 'totalHits' => $hits, 'hits' => array_map(fn (int $i): array => [
                'id' => 1000 + $i, 'type' => $type, 'pageURL' => "https://pixabay.com/illustrations/x-{$i}/", 'tags' => 'aparato digestivo, cuerpo',
                'webformatURL' => "https://pixabay.com/get/web{$i}.jpg", 'largeImageURL' => "https://pixabay.com/get/large{$i}.jpg",
                'imageWidth' => 1920, 'imageHeight' => 1280, 'user' => 'autor',
            ], range(1, $hits))]),
        },
        'pixabay.com/get/*' => Http::response(photoJpeg(200, 30, 30, 1280, 853)),
    ]);
}

/**
 * Fake Spanish Wikipedia with one article ("Benito Juárez") and its picture on Commons.
 */
function fakeWikipedia(bool $found = true): void
{
    $canvas = imagecreatetruecolor(300, 400);
    imagefill($canvas, 0, 0, (int) imagecolorallocate($canvas, 150, 60, 40));
    ob_start();
    imagejpeg($canvas);
    $picture = (string) ob_get_clean();

    Http::fake([
        'es.wikipedia.org/*' => function (Request $request) use ($found) {
            $data = $request->data();

            return Http::response(match (true) {
                ($data['generator'] ?? null) === 'search' => ['query' => ['pages' => $found ? [
                    ['pageid' => 2, 'title' => 'Benito Juárez', 'index' => 2],
                    ['pageid' => 1, 'title' => 'Benito Juárez (desambiguación)', 'index' => 1, 'pageprops' => ['disambiguation' => '']],
                ] : []]],
                ($data['prop'] ?? null) === 'imageinfo' => ['query' => ['pages' => [['imageinfo' => [['extmetadata' => [
                    'Artist' => ['value' => '<bdi><a href="https://es.wikipedia.org/wiki/Pelegr%C3%ADn_Clav%C3%A9">Pelegrín Clavé</a></bdi>'],
                    'LicenseShortName' => ['value' => 'Public domain'],
                ]]]]]]],
                default => ['query' => ['pages' => [[
                    'title' => 'Benito Juárez',
                    'fullurl' => 'https://es.wikipedia.org/wiki/Benito_Ju%C3%A1rez',
                    'pageimage' => 'Juarez.jpg',
                    'thumbnail' => ['source' => 'https://upload.wikimedia.org/wikipedia/commons/thumb/a/ae/Juarez.jpg/1000px-Juarez.jpg?utm_source=es.wikipedia.org'],
                    'extract' => "Benito Pablo Juárez García fue un abogado y político mexicano de origen zapoteca.\u{200B} Fue presidente de México .\n\n"
                        ."== Primeros años ==\n\nNació el 21 de marzo de 1806 en San Pablo Guelatao, Oaxaca, en una familia zapoteca.\n\n"
                        ."=== Sin texto ===\n\n== Referencias ==\n\nUna referencia larga que nunca debe salir en la hoja impresa.\n",
                ]]]],
            });
        },
        'upload.wikimedia.org/*' => Http::response($picture),
    ]);
}

/**
 * Run the Mercado Pago notices the webhook queued, as the queue would, freeing each one's lock.
 */
function runMercadoPagoNotices(): void
{
    static $ran = new WeakMap;
    // A real (sync) queue already ran them.
    if (! Queue::getFacadeRoot() instanceof QueueFake) {
        return;
    }
    foreach (Queue::pushed(ProcessMercadoPagoOrder::class) as $job) {
        if (isset($ran[$job])) {
            continue;
        }
        $ran[$job] = true;
        app()->call([$job, 'handle']);
        (new UniqueLock(app(Repository::class)))->release($job);
    }
}
