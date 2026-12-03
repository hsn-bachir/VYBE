<?php

namespace App\Http\Requests\Notifications;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;
use stdClass;

class NotificationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function validationData(): array
    {
        return match ($this->route()->getActionMethod()) {
            'index' => $this->query(),
            'read' => ['id' => $this->route('id')],
            'readAll' => ($body = json_decode($this->getContent())) instanceof stdClass ? (array) $body : [],
            default => [],
        };
    }

    private function identifier(): array
    {
        return ['required', 'string', function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || ! preg_match('/^[1-9][0-9]{0,18}$/D', $value)
                || strlen($value) === 19 && strcmp($value, '9223372036854775807') > 0) {
                $fail('The identifier is invalid.');
            }
        }];
    }

    public function rules(): array
    {
        return match ($this->route()->getActionMethod()) {
            'index' => ['category' => ['sometimes', 'required', 'string', 'in:all,social,system'], 'per_page' => ['sometimes', 'required', 'integer', 'between:1,50'], 'before_id' => ['sometimes', ...$this->identifier()]],
            'read' => ['id' => $this->identifier()],
            'readAll' => ['through_id' => $this->identifier()],
            default => [],
        };
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            $action = $this->route()->getActionMethod();
            foreach (array_diff(array_keys($this->query()), $action === 'index' ? ['per_page', 'before_id', 'category'] : []) as $field) {
                $validator->errors()->add($field, 'This query field is not allowed.');
            }
            if ($action === 'readAll') {
                if (! $this->isJson() || ! json_decode($this->getContent()) instanceof stdClass) {
                    $validator->errors()->add('body', 'Provide a JSON object.');
                }
                foreach (array_diff(array_keys($this->validationData()), ['through_id']) as $field) {
                    $validator->errors()->add($field, 'This field is not allowed.');
                }
            } elseif ($this->getContent() !== '' || $this->request->count() > 0) {
                $validator->errors()->add('body', 'A request body is not allowed.');
            }
            if ($this->allFiles() !== []) {
                $validator->errors()->add('body', 'Files are not allowed.');
            }
        }];
    }
}
