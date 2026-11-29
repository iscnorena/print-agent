<?php

namespace App\Http\Requests\Operator;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * "Cobrar e imprimir": the amount charged, which the operator may adjust.
 */
class ChargeOrderRequest extends FormRequest
{
    /**
     * The route already requires an operator of this business.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge(['amount' => str_replace([',', '$', ' '], '', (string) $this->input('amount'))]);
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return ['amount' => ['required', 'numeric', 'min:0', 'max:100000']];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['amount.*' => 'Escribe el total a cobrar en pesos, por ejemplo 24 o 24.50.'];
    }

    public function amount(): float
    {
        return round((float) $this->validated('amount'), 2);
    }

    /**
     * Errors go back to the counter's dialog area.
     */
    protected function getRedirectUrl(): string
    {
        return route('operator.print-jobs.index');
    }

    /**
     * @var string
     */
    protected $errorBag = 'queue';
}
