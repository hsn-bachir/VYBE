<?php

namespace App\Http\Requests\Activity;

use App\Support\ActivityCursor;
use Closure;
use Illuminate\Validation\Validator;

class FeedRequest extends ReadActivityPrivacyRequest
{
    public function validationData(): array
    {
        return $this->query();
    }

    public function rules(): array
    {
        return ['kind' => ['sometimes', 'required', 'string', 'in:review,rating,collection'],
            'per_page' => ['sometimes', 'required', 'integer', 'between:1,50'],
            'cursor' => ['sometimes', 'required', 'string', 'max:31', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || ActivityCursor::decode($value, $this->routeIs('activity.everyone')) === null) {
                    $fail('The cursor is invalid.');
                }
            }]];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->query()), ['kind', 'per_page', 'cursor']) as $field) {
                $validator->errors()->add($field, 'This query field is not allowed.');
            }
            if ($this->getContent() !== '' || $this->request->count() > 0 || $this->allFiles() !== []) {
                $validator->errors()->add('body', 'A request body is not allowed.');
            }
        }];
    }

    public function boundary(): ?string
    {
        return $this->has('cursor') ? ActivityCursor::decode($this->validated('cursor'), $this->routeIs('activity.everyone')) : null;
    }
}
