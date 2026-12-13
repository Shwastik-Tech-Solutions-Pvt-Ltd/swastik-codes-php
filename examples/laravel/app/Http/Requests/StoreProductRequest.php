<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreProductRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => 'required|string|max:120',
            'price' => ['required', 'numeric', 'min:0'],
            'status' => 'in:draft,live',
            'tags' => 'array',
            'tags.*' => 'string',
        ];
    }
}
