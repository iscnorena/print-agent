<?php

namespace App\Console\Commands;

use App\Services\Topics\TopicBank;
use App\Services\Topics\WikipediaUnavailable;
use Illuminate\Console\Command;
use Illuminate\Support\Sleep;

/**
 * Saves the figures schools ask for the most, slowly: Wikipedia limits how much it answers.
 */
class PreloadTopics extends Command
{
    private const FIGURES = [
        'Miguel Hidalgo',
        'José María Morelos',
        'Josefa Ortiz de Domínguez',
        'Ignacio Allende',
        'Leona Vicario',
        'Vicente Guerrero',
        'Agustín de Iturbide',
        'Guadalupe Victoria',
        'Juan Aldama',
        'Mariano Matamoros',
        'Nicolás Bravo',
        'Hermenegildo Galeana',
        'Benito Juárez',
        'Ignacio Manuel Altamirano',
        'Ignacio Zaragoza',
        'Melchor Ocampo',
        'Margarita Maza',
        'Antonio López de Santa Anna',
        'Maximiliano de Habsburgo',
        'Porfirio Díaz',
        'Francisco I. Madero',
        'Emiliano Zapata',
        'Francisco Villa',
        'Venustiano Carranza',
        'Álvaro Obregón',
        'Ricardo Flores Magón',
        'Carmen Serdán',
        'Lázaro Cárdenas',
        'Moctezuma Xocoyotzin',
        'Cuauhtémoc',
        'Nezahualcóyotl',
        'Hernán Cortés',
        'La Malinche',
        'Cristóbal Colón',
        'Sor Juana Inés de la Cruz',
        'Octavio Paz',
        'Juan Rulfo',
        'Rosario Castellanos',
        'Jaime Sabines',
        'Amado Nervo',
        'Gabriel García Márquez',
        'Pablo Neruda',
        'Gabriela Mistral',
        'Miguel de Cervantes',
        'William Shakespeare',
        'Frida Kahlo',
        'Diego Rivera',
        'José Clemente Orozco',
        'David Alfaro Siqueiros',
        'Leonardo da Vinci',
        'Vincent van Gogh',
        'Pablo Picasso',
        'Albert Einstein',
        'Isaac Newton',
        'Marie Curie',
        'Galileo Galilei',
        'Charles Darwin',
        'Nikola Tesla',
        'Thomas Alva Edison',
        'Mario Molina',
        'Simón Bolívar',
        'Martin Luther King',
    ];

    protected $signature = 'topics:preload {--pause=20 : Seconds between figures}';

    protected $description = 'Save the biographies schools ask for the most';

    public function handle(TopicBank $bank): int
    {
        $missing = 0;
        foreach (self::FIGURES as $name) {
            if ($bank->has($name)) {
                continue;
            }
            try {
                $topic = $bank->find($name);
                $result = $topic === null ? 'NOT FOUND' : $topic->title.($topic->image_path === null ? ' (no picture)' : '');
            } catch (WikipediaUnavailable) {
                $result = 'NO ANSWER';
                $topic = null;
            }
            $missing += $topic?->image_path === null ? 1 : 0;
            $this->line("{$name} => {$result}");
            Sleep::for((int) $this->option('pause'))->seconds();
        }
        $this->info($missing === 0 ? 'All saved.' : "{$missing} incomplete: run it again later.");

        return self::SUCCESS;
    }
}
