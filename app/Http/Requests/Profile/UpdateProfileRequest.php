<?php

namespace App\Http\Requests\Profile;

use Auth;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateProfileRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => [
                'min:3',
                'max:25',
                'required',
                'alpha_dash',
                'unique:users,name,' . Auth::id(),
            ],
            'email' => [
                'email',
                'required',
                'unique:users,email,' . Auth::id(),
            ],
            // Changing the address hands over the account, so it needs the password again.
            'current_password' => [
                Rule::excludeIf(fn () => $this->user()->email === $this->input('email')),
                'required',
                'current_password',
            ],
        ];
    }
}
