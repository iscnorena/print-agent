<?php

namespace App\Http\Requests\Operator;

use App\Enums\Paper;
use App\Enums\ReprintReason;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * "Reimprimir": why, for the waste report.
 */
class ReprintOrderRequest extends FormRequest
{
    /**
     * @var string
     */
    protected $errorBag = 'queue';

    /**
     * The route already requires an operator of this business.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', Rule::enum(ReprintReason::class)],
            'paper_loaded' => $this->printsOnOficio() ? ['accepted'] : ['nullable'],
        ];
    }

    /**
     * Reprints use the same paper, so oficio has to be loaded again.
     */
    private function printsOnOficio(): bool
    {
        return $this->route('printJob')?->paper === Paper::Oficio || (bool) $this->route('order')?->printsOnOficio();
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'reason.*' => 'Elige por qué se reimprime.',
            'paper_loaded.accepted' => 'Pon papel oficio en la impresora y marca la casilla antes de imprimir.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('operator.print-jobs.index');
    }
}
