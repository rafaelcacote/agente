<?php

namespace App\Http\Requests\Admin;

use App\Support\CatalogApis;
use Illuminate\Validation\Validator;

trait ValidatesCatalogApis
{
    protected function prepareForValidation(): void
    {
        $token = $this->input('catalog_token');

        if (is_string($token)) {
            $this->merge(['catalog_token' => trim($token)]);
        }
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $parsed = CatalogApis::inspect($this->input('catalog_apis'), $this->input('catalog_base_url'));

            foreach ($parsed['errors'] as $field => $message) {
                $validator->errors()->add($field, $message);
            }

            $this->merge(['catalog_apis_normalized' => $parsed['apis']]);
        });
    }
}
