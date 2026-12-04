<?php

namespace App\Http\Requests\Activity;

use Closure;
use Illuminate\Validation\Validator;
use stdClass;

class UpdateActivityPrivacyRequest extends ReadActivityPrivacyRequest
{
    public function validationData(): array
    {
        $body = json_decode($this->getContent());

        return $body instanceof stdClass ? (array) $body : [];
    }

    public function rules(): array
    {
        $boolean = function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_bool($value)) {
                $fail('The :attribute field must be a JSON boolean.');
            }
        };

        return array_fill_keys(['share_reviews', 'share_ratings', 'share_collections', 'share_watched'], ['sometimes', 'required', $boolean]);
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($this->query->count() > 0) {
                $validator->errors()->add('query', 'Query parameters are not supported.');
            }
            $body = json_decode($this->getContent());
            if (! $this->isJson() || ! $body instanceof stdClass || (array) $body === [] || $this->files->count() > 0) {
                $validator->errors()->add('body', 'Provide a nonempty JSON object of sharing preferences.');
            }
            foreach (array_diff(array_keys($this->validationData()), array_keys($this->rules())) as $field) {
                $validator->errors()->add($field, 'This field is not supported.');
            }
        }];
    }
}
