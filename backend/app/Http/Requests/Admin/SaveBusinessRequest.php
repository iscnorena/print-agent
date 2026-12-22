<?php

namespace App\Http\Requests\Admin;

use App\Enums\ModuleLevel;
use App\Models\Business;
use App\Models\Customer;
use App\Support\OpeningHours;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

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
            'bot_whatsapp' => self::tenDigits((string) $this->input('bot_whatsapp')),
            'human_whatsapp' => self::tenDigits((string) $this->input('human_whatsapp')),
            'bot_name' => trim((string) $this->input('bot_name')) ?: null,
            'watermark_text' => trim((string) $this->input('watermark_text')) ?: null,
            'primary_color' => strtoupper(trim((string) $this->input('primary_color'))),
            'is_active' => $this->boolean('is_active'),
            'plan' => $this->input('plan') ?: 'package',
            'host_business_id' => $this->input('host_business_id') ?: null,
            'address' => trim((string) $this->input('address')) ?: null,
        ]);

        // A shop another bot serves talks through that bot's number.
        if ($this->input('host_business_id') !== null) {
            $this->merge(['whatsapp_phone_number_id' => null, 'bot_whatsapp' => null]);
        }

        if ($this->has('bot_access')) {
            $this->merge(['guests_only' => $this->input('bot_access') === 'guests']);
        }

        if ($this->has('transfer_clabe')) {
            $this->merge([
                'transfer_bank' => Str::squish((string) $this->input('transfer_bank')) ?: null,
                'transfer_clabe' => preg_replace('/[\s-]+/', '', (string) $this->input('transfer_clabe')) ?: null,
                'transfer_holder' => Str::squish((string) $this->input('transfer_holder')) ?: null,
            ]);
        }

        // The form sends who gets each module: nobody, beta testers or everybody.
        if (is_array($this->input('modules'))) {
            $levels = $this->input('modules');
            $with = fn (ModuleLevel $level, array $modules): array => array_values(array_filter(
                array_keys($modules),
                fn (string $module): bool => ($levels[$module] ?? null) === $level->value,
            ));
            $this->merge([
                'disabled_activities' => $with(ModuleLevel::Off, Business::ACTIVITIES),
                'offers_translation' => ($levels[Business::MODULE_TRANSLATION] ?? null) !== ModuleLevel::Off->value,
                'offers_logo' => ($levels[Business::MODULE_LOGO] ?? null) !== ModuleLevel::Off->value,
                'beta_modules' => $with(ModuleLevel::Beta, Business::MODULES),
            ]);
        }

        // The form's hours[mon][open|close|closed] become opening_hours[mon] = [open, close] or null.
        if (is_array($this->input('hours'))) {
            $hours = [];
            foreach (OpeningHours::DAYS as $day) {
                $hours[$day] = $this->boolean("hours.{$day}.closed")
                    ? null
                    : [trim((string) $this->input("hours.{$day}.open")), trim((string) $this->input("hours.{$day}.close"))];
            }
            $this->merge(['opening_hours' => $hours]);
        }
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [function ($validator): void {
            /** @var Business|null $business */
            $business = $this->route('business');
            if ($this->input('host_business_id') !== null && $business?->hostedShops()->exists()) {
                $validator->errors()->add('host_business_id', 'Este negocio atiende a otras papelerías con su bot; no puede atenderlo otro.');
            }
            foreach ((array) $this->input('opening_hours', []) as $day => $hours) {
                if (is_array($hours) && OpeningHours::isTime($hours[0] ?? null) && OpeningHours::isTime($hours[1] ?? null) && $hours[0] >= $hours[1]) {
                    $validator->errors()->add("opening_hours.{$day}", 'El '.(OpeningHours::DAY_NAMES[$day] ?? $day).' cierra antes de abrir. Revisa las horas.');
                }
            }
        }];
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

        // Every module or none, so that one missing never opens by accident.
        return Business::rules($business) + ($this->has('modules')
            ? ['modules' => ['array:'.implode(',', array_keys(Business::MODULES)), 'required_array_keys:'.implode(',', array_keys(Business::MODULES))], 'modules.*' => [Rule::enum(ModuleLevel::class)]]
            : []);
    }

    /**
     * The modules are saved as the columns prepareForValidation() made of them.
     */
    public function validated($key = null, $default = null): mixed
    {
        return data_get(Arr::except(parent::validated(), 'modules'), $key, $default);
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
            'bot_whatsapp.regex' => 'Escribe el WhatsApp del bot a 10 dígitos, por ejemplo 741 137 0495.',
            'human_whatsapp.regex' => 'Escribe el WhatsApp a 10 dígitos, por ejemplo 741 137 0495.',
            'host_business_id.required' => 'En Apoyo, elige qué bot atiende a sus clientes.',
            'host_business_id.exists' => 'Ese negocio no tiene un bot propio para atender a otros.',
            'host_business_id.not_in' => 'Un negocio no se puede atender a sí mismo.',
            'address.max' => 'La dirección puede tener máximo 160 caracteres.',
            'primary_color.regex' => 'El color debe tener el formato #RRGGBB.',
            'bot_name.max' => 'El nombre del bot puede tener máximo 30 caracteres.',
            'watermark_text.max' => 'La marca de agua puede tener máximo 40 caracteres.',
            'file_retention_days.*' => 'Escribe los días para borrar los archivos, de 1 a 365.',
            'modules.*' => 'Elige quién lo ve: nadie, solo betatesters o todos.',
            'price_translation.*' => 'Escribe el precio por página, de 0.50 a 1000 pesos.',
            'price_logo.*' => 'Escribe el precio por logo, de 10 a 10000 pesos.',
            'transfer_bank.required_with' => 'Escribe el banco, o deja vacíos los tres datos.',
            'transfer_clabe.required_with' => 'Escribe la CLABE, o deja vacíos los tres datos.',
            'transfer_holder.required_with' => 'Escribe a nombre de quién está la cuenta, o deja vacíos los tres datos.',
            'transfer_bank.max' => 'El banco puede tener máximo 40 caracteres.',
            'transfer_holder.max' => 'El nombre puede tener máximo 80 caracteres.',
            'opening_hours.*.*.required' => 'Escribe la hora de apertura y la de cierre, o marca el día como cerrado.',
            'opening_hours.*.*.date_format' => 'Escribe las horas así: 09:00.',
        ];
    }
}
