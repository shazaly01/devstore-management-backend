<?php

namespace App\Http\Requests\Category;

use App\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        $categoryId = $this->route('category') ? $this->route('category')->id : $this->route('category');

        return [
            'parent_id' => [
                'nullable',
                'integer',
                'exists:categories,id',
                'not_in:' . $categoryId
            ],
            'name'      => ['required', 'string', 'max:191', 'unique:categories,name,' . $categoryId],
        ];
    }

    /**
     * منع نقل التصنيف تحت أحد فروعه حتى لا تتكون حلقة مغلقة في الشجرة
     */
    public function after(): array
    {
        return [
            function (Validator $validator) {
                $category = $this->route('category');
                if ($validator->errors()->has('parent_id') || !$this->filled('parent_id') || !$category instanceof Category) {
                    return;
                }

                if (in_array((int) $this->input('parent_id'), $category->getSelfAndDescendantIds(), true)) {
                    $validator->errors()->add('parent_id', 'لا يمكن نقل التصنيف ليكون تابعاً لأحد فروعه.');
                }
            },
        ];
    }

    public function messages(): array
    {
        return [
            'name.required'     => 'اسم التصنيف مطلوب ولا يمكن تركه فارغاً.',
            'name.unique'       => 'اسم التصنيف هذا مسجل مسبقاً في النظام.',
            'parent_id.exists'  => 'التصنيف الأب المختار غير موجود.',
            'parent_id.not_in'  => 'خطأ هندسي: لا يمكن تعيين التصنيف ليكون أباً لنفسه.',
        ];
    }
}
