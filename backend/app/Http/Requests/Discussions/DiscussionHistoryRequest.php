<?php

namespace App\Http\Requests\Discussions;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class DiscussionHistoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function validationData(): array
    {
        return array_merge($this->query->all(), ['room' => $this->route('room')]);
    }

    public function rules(): array
    {
        $cursor = ['sometimes', 'required', 'integer', 'between:1,2147483647'];

        return [
            'room' => ['required', 'regex:/^[1-9][0-9]*$/D', 'integer', 'between:1,2147483647'],
            'before_id' => $cursor,
            'after_id' => $cursor,
            'limit' => ['sometimes', 'required', 'integer', 'between:1,50'],
            'ids' => ['sometimes', 'required', 'array', 'list', 'max:50', 'prohibits:before_id,after_id,limit'],
            'ids.*' => ['required', 'integer', 'distinct', 'between:1,2147483647'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->filled('before_id') && $this->filled('after_id')) {
                $validator->errors()->add('after_id', 'The after_id field cannot be used with before_id.');
            }
            foreach (array_diff(array_keys($this->query->all()), ['before_id', 'after_id', 'limit', 'ids']) as $field) {
                $validator->errors()->add($field, 'This query field is not allowed.');
            }
        }];
    }
}
