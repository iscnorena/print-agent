<?php

namespace App\Http\Requests\Operator;

use App\Enums\Paper;
use App\Models\Printer;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * "Imprimir" on an oficio file: which paper, and that the operator already
 * loaded it, so an oficio never prints on the letter sheets left in the tray.
 */
trait ChoosesPaper
{
    /**
     * @return array<string, array<int, mixed>>
     */
    protected function paperRules(): array
    {
        return [
            'paper' => ['nullable', Rule::enum(Paper::class)],
            'paper_loaded' => ['exclude_unless:paper,'.Paper::Oficio->value, 'accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function paperMessages(): array
    {
        return ['paper_loaded.accepted' => 'Pon papel oficio en la impresora y marca la casilla antes de imprimir.'];
    }

    public function paper(): Paper
    {
        return $this->enum('paper', Paper::class) ?? Paper::Letter;
    }

    protected function checkOficio(Validator $validator, bool $isOficio, ?Printer $printer): void
    {
        if ($validator->errors()->has('paper') || $this->paper() !== Paper::Oficio) {
            return;
        }

        if (! $isOficio) {
            $validator->errors()->add('paper', 'Solo los archivos tamaño oficio se imprimen en papel oficio.');
        } elseif (! $printer?->supportsOficio()) {
            $validator->errors()->add('paper', 'El agente de esta impresora todavía no cambia a papel oficio; hay que actualizarlo.');
        }
    }
}
