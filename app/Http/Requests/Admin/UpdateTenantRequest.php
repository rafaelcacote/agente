<?php

namespace App\Http\Requests\Admin;

use App\Support\CatalogBaseUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateTenantRequest extends FormRequest
{
    use ValidatesCatalogApis;

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $tenantId = $this->route('tenant')?->id;

        return [
            'name' => ['required', 'string', 'max:150'],
            'slug' => ['required', 'string', 'max:100', 'alpha_dash', Rule::unique('tenants', 'slug')->ignore($tenantId)],
            'is_active' => ['sometimes', 'boolean'],
            'system_prompt' => ['nullable', 'string', 'max:20000'],
            'allowed_origins' => ['nullable', 'string', 'max:5000'],
            'widget_primary_color' => ['nullable', 'string', 'max:20', 'regex:/^#[0-9A-Fa-f]{3,8}$/'],
            'widget_greeting' => ['nullable', 'string', 'max:500'],
            'widget_accent_color' => ['nullable', 'string', 'max:20', 'regex:/^#[0-9A-Fa-f]{3,8}$/'],
            'widget_name' => ['nullable', 'string', 'max:60'],
            'widget_teaser' => ['nullable', 'string', 'max:200'],
            'widget_cancel_enabled' => ['sometimes', 'boolean'],
            'monthly_token_quota' => ['nullable', 'integer', 'min:1', 'max:100000000'],
            'catalog_base_url' => CatalogBaseUrl::rule(),
            'catalog_token' => ['nullable', 'string', 'max:500', 'regex:/^[\x21-\x7E]*$/'],
            'catalog_apis_present' => ['sometimes', 'boolean'],
            'catalog_apis' => ['nullable', 'array', 'max:30'],
            'catalog_apis.*.name' => ['nullable', 'string', 'max:64'],
            'catalog_apis.*.description' => ['nullable', 'string', 'max:300'],
            'catalog_apis.*.path' => ['nullable', 'string', 'max:200'],
            'catalog_apis.*.query' => ['nullable', 'string', 'max:500'],
        ];
    }
}
