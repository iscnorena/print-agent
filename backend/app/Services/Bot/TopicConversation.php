<?php

namespace App\Services\Bot;

use App\Enums\QrSource;
use App\Exceptions\MediaRejected;
use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerSearch;
use App\Services\Documents\ShopLegend;
use App\Services\Images\ImageBank;
use App\Services\Images\WikimediaClient;
use App\Services\Orders\OrderCollector;
use App\Services\Topics\TopicSheet;
use App\Services\Topics\WikipediaClient;
use App\Services\Topics\WikipediaUnavailable;
use App\Services\WhatsApp\WhatsAppClient;
use Illuminate\Support\Str;

/**
 * "Monografía de Benito Juárez": the bot lays out a letter sheet with the
 * Wikipedia article's text and main image, and adds it to the customer's
 * order as a PDF, so it is quoted and previewed like any other file.
 */
class TopicConversation
{
    public function __construct(
        private WikipediaClient $wikipedia,
        private WikimediaClient $wikimedia,
        private TopicSheet $sheet,
        private OrderCollector $collector,
        private WhatsAppClient $whatsApp,
    ) {}

    /**
     * The topic of someone asking for a monograph ("biografía de Hidalgo", "información sobre los volcanes"). Null when it is not that.
     */
    public static function asksForTopic(string $input): ?string
    {
        $pattern = '/\b(monograf[ií]as?|biograf[ií]as?|resumen|informaci[oó]n|investigaci[oó]n|ficha|hoja con texto)\b'
            .'(\s+(con|y)\s+(texto|im[aá]gen(es)?|dibujos?|texto e im[aá]gen(es)?))*'
            .'\s+(de\s+la|de\s+los|de\s+las|del|de|sobre\s+(el|la|los|las)|sobre|acerca\s+de)\s+(?<topic>.+)$/iu';
        // "monografía Benito Juárez": the two clear words may skip the "de".
        $bare = '/\b(monograf[ií]as?|biograf[ií]as?)\s+(?!(de|del|con|y|sobre|acerca|para|por)\b)(?<topic>.+)$/iu';
        if (preg_match($pattern, Str::squish($input), $match) !== 1 && preg_match($bare, Str::squish($input), $match) !== 1) {
            return null;
        }
        $topic = trim(ImageBank::topic($match['topic']), " \t.,;:!?¿¡");

        return mb_strlen($topic) >= 3 ? $topic : null;
    }

    public function make(Business $business, Customer $customer, string $topic): void
    {
        CustomerSearch::record($business, $customer, CustomerSearch::TOPIC, $topic);
        try {
            $article = $this->wikipedia->article($topic);
        } catch (WikipediaUnavailable) {
            $this->whatsApp->sendText($business, $customer, "Ahorita no pude buscar «{$topic}». Vuelve a escribírmelo en unos minutos, por favor.");

            return;
        }
        if ($article === null) {
            $this->whatsApp->sendText($business, $customer, "No encontré información de «{$topic}». Escribe el tema de otra forma, por ejemplo: monografía de Benito Juárez.");

            return;
        }

        $image = null;
        if ($article->imageUrl !== null) {
            try {
                $image = $this->wikimedia->fetch($article->imageUrl);
            } catch (MediaRejected) {
                // The sheet goes with text only.
            }
        }

        $name = Str::of($article->title)->replaceMatches('/[\\\\\/:*?"<>|]/', '')->limit(80, '')->toString();
        try {
            $this->collector->addDocument($business, $customer, $this->sheet->render($article, $image, ShopLegend::for($business, QrSource::Monograph)), "Monografía {$name}.pdf");
        } catch (MediaRejected $e) {
            $this->whatsApp->sendText($business, $customer, $e->getMessage());

            return;
        }

        $this->whatsApp->sendText($business, $customer, "Te armé una hoja de «{$article->title}» con texto de Wikipedia".($image !== null ? ' y su imagen' : '').'. Enseguida te mando cómo queda y cuánto cuesta.');
    }
}
