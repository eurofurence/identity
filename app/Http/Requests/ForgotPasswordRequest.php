<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class ForgotPasswordRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            // No exists rule: the answer must not tell whether an account exists.
            'email' => 'email|required',
        ];
    }
}
