<?php

namespace App\Http\Requests\Activity;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class ReadActivityPrivacyRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() > 0) {
                $validator->errors()->add('query', 'Query parameters are not supported.');
            }
            if ($this->getContent() !== '' || $this->request->count() > 0 || $this->files->count() > 0) {
                $validator->errors()->add('body', 'A request body is not supported.');
            }
        }];
    }
}
