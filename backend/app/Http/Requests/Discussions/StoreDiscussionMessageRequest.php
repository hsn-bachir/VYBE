<?php

namespace App\Http\Requests\Discussions;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreDiscussionMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $body = $this->isJson() ? $this->json('body') : null;
        if (is_string($body) && mb_check_encoding($body, 'UTF-8')) {
            $body = str_replace(["\r\n", "\r"], "\n", $body);
            $trimmed = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $body);
            if (is_string($trimmed)) {
                $this->merge(['body' => $trimmed]);
            }
        }
    }

    public function validationData(): array
    {
        return array_merge($this->isJson() ? $this->json()->all() : $this->request->all(), [
            'room' => $this->route('room'),
        ]);
    }

    public function rules(): array
    {
        return [
            'room' => ['required', 'regex:/^[1-9][0-9]*$/D', 'integer', 'between:1,2147483647'],
            'body' => ['required', 'string', 'min:1', 'max:1000', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ! mb_check_encoding($value, 'UTF-8')) {
                    $fail('The message must be valid UTF-8 text.');

                    return;
                }
                if (preg_match('/[\x{0000}-\x{0009}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}]/u', $value)) {
                    $fail('The message contains unsupported control characters.');
                }
            }],
            'client_nonce' => ['required', 'uuid'],
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if (! $this->isJson()) {
                $validator->errors()->add('body', 'Send a JSON request body.');
            }
            foreach (array_diff(array_keys($this->isJson() ? $this->json()->all() : $this->request->all()), ['body', 'client_nonce']) as $field) {
                $validator->errors()->add($field, 'This field is not allowed.');
            }
            foreach (array_keys($this->query->all()) as $field) {
                $validator->errors()->add($field, 'This query field is not allowed.');
            }
        }];
    }
}
