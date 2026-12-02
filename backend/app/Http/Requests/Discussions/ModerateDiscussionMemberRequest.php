<?php

namespace App\Http\Requests\Discussions;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ModerateDiscussionMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        if ($this->isJson() && is_string($this->json('reason'))) {
            $this->merge(['reason' => Str::trim($this->json('reason')) ?: null]);
        }
    }

    public function validationData(): array
    {
        return array_merge($this->isJson() ? $this->json()->all() : $this->request->all(), [
            'room' => $this->route('room'), 'user' => $this->route('user'),
        ]);
    }

    public function rules(): array
    {
        $id = ['required', 'regex:/^[1-9][0-9]*$/D', 'integer', 'between:1,2147483647'];

        return [
            'room' => $id,
            'user' => $id,
            'status' => ['required', Rule::in(['active', 'muted', 'banned'])],
            'reason' => ['nullable', Rule::requiredIf(in_array($this->input('status'), ['muted', 'banned'], true)), 'string', 'min:1', 'max:1000'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->isJson()) {
                $validator->errors()->add('body', 'Send a JSON request body.');
            }
            foreach (array_diff(array_keys($this->isJson() ? $this->json()->all() : $this->request->all()), ['status', 'reason']) as $field) {
                $validator->errors()->add($field, 'This field is not allowed.');
            }
            foreach (array_keys($this->query->all()) as $field) {
                $validator->errors()->add($field, 'This query field is not allowed.');
            }
        }];
    }
}
