<?php

namespace App\Http\Controllers;

use App\Enums\ModuleLevel;
use App\Models\Business;
use App\Services\Bot\ImageSearchConversation;
use Illuminate\View\View;

/**
 * The public page that presents a shop's bot and opens its chat. Each bot has its own
 * character, so each has its own view: bots/<subdomain>. A shop without one has no page.
 */
class BotPageController extends Controller
{
    /** What each extra is called on the page, what it does, and what a customer can write to get it. */
    private const EXTRAS = [
        Business::ACTIVITY_TOPICS => ['Monografías y biografías', 'Una hoja con texto e imagen del tema que te dejaron.', 'monografía de Benito Juárez'],
        Business::ACTIVITY_IMAGES => ['Imágenes para recortar', 'Busco dibujos, eliges los que te gusten y salen en tu hoja.', 'imágenes de animales'],
        Business::ACTIVITY_WORD_SEARCH => ['Sopas de letras', 'Con el tema y las palabras que quieras.', 'sopa de letras de los planetas'],
        Business::ACTIVITY_CROSSWORD => ['Crucigramas', 'Con sus pistas, del más fácil al más difícil.', 'crucigrama de animales'],
        Business::ACTIVITY_RAFFLE => ['Listas de rifa', 'Con tu premio, el precio del boleto y los números.', 'lista de rifa'],
        Business::MODULE_TRANSLATION => ['Traducciones', 'Tus documentos del inglés al español. Te digo cuánto tarda antes de empezar.', 'quiero traducir un documento'],
        Business::MODULE_LOGO => ['Logos animados', 'Convierto tu logo en un video corto.', 'animar mi logo'],
    ];

    public function __invoke(Business $business, ImageSearchConversation $images): View
    {
        $view = "bots.{$business->subdomain}";
        abort_unless($business->botChatLink() !== null && view()->exists($view), 404);

        // Only what everybody gets: an extra still with beta testers is not announced.
        $extras = array_filter(
            self::EXTRAS,
            fn (string $key): bool => $business->moduleLevel($key) === ModuleLevel::On && ($key !== Business::ACTIVITY_IMAGES || $images->available()),
            ARRAY_FILTER_USE_KEY,
        );

        // A bot that serves other shops is told the page's own, also by who picked up at another before.
        $first = $business->servesOtherShops() ? $business->pickupMessage() : 'Hola';

        return view($view, ['chat' => $business->botChatLink().'?text='.rawurlencode($first), 'extras' => array_values($extras)]);
    }
}
