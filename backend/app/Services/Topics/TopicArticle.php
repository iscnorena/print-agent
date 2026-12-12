<?php

namespace App\Services\Topics;

/**
 * A Wikipedia article ready to lay out on a sheet: its title, its text in
 * paragraphs and headings, and its main image with who made it.
 */
final readonly class TopicArticle
{
    /**
     * @param  list<array{0: 'p'|'h2'|'h3', 1: string}>  $blocks
     */
    public function __construct(
        public string $title,
        public string $url,
        public array $blocks,
        public ?string $imageUrl = null,
        public ?string $imageCredit = null,
        public bool $edited = false,
    ) {}

    /**
     * The credit line printed at the foot of the sheet (Wikipedia's license asks for it).
     */
    public function credits(): string
    {
        $credits = ($this->edited ? 'Texto adaptado de' : 'Texto:')." «{$this->title}», Wikipedia en español, licencia CC BY-SA 4.0 (".rawurldecode($this->url).').';
        if ($this->imageUrl !== null) {
            $credits .= ' Imagen: '.($this->imageCredit !== null && $this->imageCredit !== '' ? $this->imageCredit.', ' : '').'vía Wikimedia Commons.';
        } elseif ($this->imageCredit !== null && $this->imageCredit !== '') {
            $credits .= " Imagen: {$this->imageCredit}.";
        }

        return $credits;
    }
}
