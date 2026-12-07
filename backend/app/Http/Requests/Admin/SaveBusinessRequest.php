<?php

namespace App\Http\Requests\Admin;

use App\Models\Business;
use App\Models\Customer;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Create or edit a business from the superadmin panel.
 */
class SaveBusinessRequest extends FormRequest
{
    /**
     * The route already requires a superadmin.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'subdomain' => strtolower(trim((string) $this->input('subdomain'))),
            'custom_domain' => strtolower(trim((string) $this->input('custom_domain'))) ?: null,
            'whatsapp_phone_number_id' => preg_replace('/\s+/', '', (string) $this->input('whatsapp_phone_number_id')) ?: null,
            'human_whatsapp' => self::tenDigits((string) $this->input('human_whatsapp')),
            'watermark_text' => trim((string) $this->input('watermark_text')) ?: null,
            'primary_color' => strtoupper(trim((string) $this->input('primary_color'))),
            'is_active' => $this->boolean('is_active'),
        ]);
    }

    /**
     * "+52 1 741 137 0495", "741-137-0495"... become the 10 digits; anything
     * else stays as typed so the rule can complain about it.
     */
    private static function tenDigits(string $phone): ?string
    {
        if (trim($phone) === '') {
            return null;
        }

        return Customer::normalizePhone($phone) ?? trim($phone);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        /** @var Business|null $business */
        $business = $this->route('business');

        return Business::rules($business);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Escribe el nombre del negocio.',
            'subdomain.required' => 'Escribe el subdominio.',
            'subdomain.regex' => 'Usa solo minúsculas, números y guiones (sin espacios ni acentos).',
            'subdomain.not_in' => 'Ese subdominio está reservado; elige otro.',
            'subdomain.unique' => 'Ese subdominio ya lo usa otro negocio.',
            'custom_domain.regex' => 'Escribe solo el dominio, sin https:// ni rutas. Ej. papeleria.com.mx',
            'custom_domain.unique' => 'Ese dominio ya lo usa otro negocio.',
            'whatsapp_phone_number_id.regex' => 'Es un número largo, solo dígitos (no el teléfono). Cópialo de Meta → WhatsApp → Configuración de la API.',
            'whatsapp_phone_number_id.unique' => 'Ese número de WhatsApp ya está en otro negocio.',
            'human_whatsapp.regex' => 'Escribe el WhatsApp a 10 dígitos, por ejemplo 741 137 0495.',
            'primary_color.regex' => 'El color debe tener el formato #RRGGBB.',
            'watermark_text.max' => 'La marca de agua puede tener máximo 40 caracteres.',
            'file_retention_days.*' => 'Escribe los días para borrar los archivos, de 1 a 365.',
        ];
    }
}
