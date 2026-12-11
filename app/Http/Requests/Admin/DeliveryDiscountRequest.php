<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/** POST and PATCH /admin/delivery-discounts — PATCH sends only what changed. */
class DeliveryDiscountRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('promos.manage');
    }

    protected function prepareForValidation(): void
    {
        // An empty place list means every place and is stored as nothing, as promo codes do.
        if ($this->has('restaurant_ids')) {
            $ids = $this->input('restaurant_ids');
            $this->merge(['restaurant_ids' => is_array($ids) && $ids !== []
                ? array_values(array_unique(array_map(fn ($id) => is_numeric($id) ? (int) $id : $id, $ids)))
                : null]);
        }

        foreach (['is_active' => true, 'captain_full_pay' => true] as $key => $default) {
            if ($this->has($key) && $this->input($key) === null) {
                $this->merge([$key => $default]);
            }
        }

        if ($this->has('title_ar') && is_string($this->input('title_ar'))) {
            $this->merge(['title_ar' => trim($this->input('title_ar')) ?: null]);
        }
    }

    public function rules(): array
    {
        $create = $this->isMethod('POST');

        return [
            'title_ar' => ['sometimes', 'nullable', 'string', 'max:120'],
            'percent' => [$create ? 'required' : 'sometimes', 'integer', 'min:1', 'max:100'],
            'restaurant_ids' => ['sometimes', 'nullable', 'array', 'max:500'],
            'restaurant_ids.*' => ['integer', 'distinct', 'exists:restaurants,id'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'boolean'],
            'captain_full_pay' => ['sometimes', 'boolean'],
        ];
    }

    /** The window must close after it opens — against the stored start on a PATCH. */
    public function after(): array
    {
        return [function (Validator $validator) {
            $current = $this->route('deliveryDiscount');
            $starts = $this->has('starts_at') ? $this->input('starts_at') : $current?->starts_at;
            $ends = $this->has('ends_at') ? $this->input('ends_at') : $current?->ends_at;

            if ($starts !== null && $ends !== null && strtotime((string) $ends) <= strtotime((string) $starts)) {
                $validator->errors()->add('ends_at', 'النهاية لازم تكون بعد البداية');
            }
        }];
    }

    public function messages(): array
    {
        return [
            'percent.required' => 'اكتب نسبة الخصم',
            'percent.min' => 'النسبة من 1 إلى 100',
            'percent.max' => 'النسبة من 1 إلى 100',
            'restaurant_ids.*.exists' => 'مكان غير موجود',
        ];
    }
}
