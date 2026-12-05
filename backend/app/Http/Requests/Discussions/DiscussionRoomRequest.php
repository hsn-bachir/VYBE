<?php

namespace App\Http\Requests\Discussions;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class DiscussionRoomRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function validationData(): array
    {
        return ['room' => $this->route('room')];
    }

    public function rules(): array
    {
        return ['room' => ['required', 'regex:/^[1-9][0-9]*$/D', 'integer', 'between:1,2147483647']];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() > 0) {
                $validator->errors()->add('query', 'Query parameters are not allowed.');
            }
            if (($this->isJson() ? $this->json()->all() : $this->request->all()) !== []) {
                $validator->errors()->add('body', 'This request does not accept a body.');
            }
        }];
    }
}
