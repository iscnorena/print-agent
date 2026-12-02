<?php

namespace App\Http\Requests\Operator;

use App\Enums\PaperSize;
use App\Http\Requests\PrintOptionsRequest;
use App\Models\Printer;
use App\Models\PrintJob;
use Illuminate\Validation\Validator;

/**
 * The operator's "Imprimir" button on a job waiting in "ready". The customer's
 * options come prefilled and the operator may adjust them before printing.
 */
class QueuePrintJobRequest extends PrintOptionsRequest
{
    use ChoosesPaper;

    /**
     * Errors are shown above the jobs table, apart from the upload form's.
     *
     * @var string
     */
    protected $errorBag = 'queue';

    /**
     * Any logged-in operator may print; the route requires auth.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...parent::rules(), ...$this->paperRules()];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [...parent::messages(), ...$this->paperMessages()];
    }

    /**
     * @return array<int, callable(Validator): void>
     */
    public function after(): array
    {
        return [...parent::after(), function (Validator $validator): void {
            $this->checkOficio($validator, $this->route('printJob')->page_size === PaperSize::Oficio, $this->targetPrinter());
        }];
    }

    protected function supportsColor(): bool
    {
        return $this->targetPrinter()?->supports_color ?? false;
    }

    protected function supportsDuplex(): bool
    {
        return $this->targetPrinter()?->supports_duplex ?? false;
    }

    private function targetPrinter(): ?Printer
    {
        /** @var PrintJob $job */
        $job = $this->route('printJob');

        return $job->printer ?? $job->location->defaultPrinter();
    }
}
