<?php

namespace App\Http\Requests\Operator;

use App\Enums\Paper;
use App\Enums\ReprintReason;
use App\Models\PrintJob;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * "Reimprimir": why, for the waste report, and everything or only some pages.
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
            'what' => ['nullable', 'in:all,pages'],
            'pages' => ['nullable', 'array'],
            'pages.*' => ['nullable', 'string', 'max:100', 'regex:/^\s*\d+(\s*-\s*\d+)?(\s*,\s*\d+(\s*-\s*\d+)?)*\s*$/'],
        ];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                if ($this->input('what') === 'pages' && $validator->errors()->isEmpty() && $this->pages() === []) {
                    $validator->errors()->add('pages', 'Escribe qué páginas se reimprimen.');
                }
            },
        ];
    }

    /**
     * The pages to reprint of each document (by its place in the dialog), or
     * null to reprint everything. Documents left empty are not reprinted.
     *
     * @return array<int, list<int>>|null
     */
    public function pages(): ?array
    {
        if ($this->input('what') !== 'pages') {
            return null;
        }

        $pages = [];
        foreach ((array) $this->input('pages', []) as $index => $range) {
            $range = preg_replace('/\s+/', '', (string) $range);
            if ($range !== '') {
                $pages[(int) $index] = PrintJob::pagesInRange($range, 9999);
            }
        }

        return $pages;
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
            'pages.*.regex' => 'Escribe las páginas así: 3 o 3-4, 7',
            'paper_loaded.accepted' => 'Pon papel oficio en la impresora y marca la casilla antes de imprimir.',
        ];
    }

    protected function getRedirectUrl(): string
    {
        return route('operator.print-jobs.index');
    }
}
