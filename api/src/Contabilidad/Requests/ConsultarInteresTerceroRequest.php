<?php

namespace App\Contabilidad\Requests;

use App\Contabilidad\Repositories\InteresTerceroRepository;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ConsultarInteresTerceroRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'anio' => ['required', 'integer', 'between:2000,2100'],
            'cuenta_id' => [
                'nullable', 'integer',
                Rule::exists('plan_cuentas', 'id')
                    ->where('empresa_id', $this->user()->empresa_id)
                    ->where(fn ($consulta) => $consulta->where('codigo', 'like', InteresTerceroRepository::PREFIJO_CUENTA.'%')),
            ],
        ];
    }

    public function anio(): int
    {
        return (int) $this->validated('anio');
    }

    public function cuentaId(): ?int
    {
        $cuentaId = $this->validated('cuenta_id');

        return $cuentaId === null ? null : (int) $cuentaId;
    }
}
