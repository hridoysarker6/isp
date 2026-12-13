<?php

declare(strict_types=1);

namespace App\Http\Requests\Settings;

use App\Domain\Auth\TenantUser;
use App\Domain\Core\PhoneNumber;
use App\Rules\BangladeshMobile;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ProfileUpdateRequest extends FormRequest
{
    /** Compare and store the number in one shape, whatever way it was typed. */
    protected function prepareForValidation(): void
    {
        $phone = $this->input('phone');
        if (is_string($phone) && ($clean = PhoneNumber::normalize($phone)) !== null) {
            $this->merge(['phone' => $clean]);
        }
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', new BangladeshMobile, Rule::unique(TenantUser::class)->ignore($this->user()?->id)],
            'email' => [
                'nullable',
                'string',
                'lowercase',
                'email',
                'max:255',
                Rule::unique(TenantUser::class)->ignore($this->user()?->id),
            ],
        ];
    }
}
