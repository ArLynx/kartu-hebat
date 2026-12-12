<?php

namespace App\Http\Requests;

use App\Models\Application;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SelectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('operator_kabupaten') ?? false;
    }

    public function rules(): array
    {
        $application = $this->route('application');
        $application = $application instanceof Application ? $application : null;

        $isEditablePeriod = $application === null
            || $application->periode === config('kartu_hebat.current_period')
            || $application->loadMissing('sanggahan')->hasGrantedSanggahan();

        return [
            'decision' => ['required', Rule::in(['DITERIMA', 'DITOLAK'])],
            'notes' => [
                'nullable',
                'string',
                'max:3000',
                Rule::requiredIf(fn (): bool => $isEditablePeriod
                    && $this->input('decision') === 'DITOLAK'),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'notes.required' => 'Alasan penolakan wajib diisi agar mahasiswa mengetahui penyebabnya.',
        ];
    }
}
