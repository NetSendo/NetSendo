<?php

namespace App\Http\Requests;

use App\Models\User;
use App\Services\Phone\PhoneCountry;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(User::class)->ignore($this->user()->id),
            ],
            'timezone' => ['nullable', 'string', 'max:255'],
            'default_currency' => ['nullable', 'string', 'size:3', Rule::in(array_keys(\App\Services\CurrencyExchangeService::CURRENCIES))],
            // The country of phone numbers written without a country code: an ISO 3166-1 alpha-2 code
            'default_phone_country' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                if (PhoneCountry::normalize($value) === null) {
                    $fail(__('validation.in', ['attribute' => $attribute]));
                }
            }],
        ];
    }

}
