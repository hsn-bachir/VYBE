<?php

namespace App\Http\Requests\MovieNights;

use Illuminate\Validation\Validator;

class GroupMatchConsentRequest extends ShowMovieNightRequest
{
    public function validationData(): array
    {
        return ['night' => $this->route('night'), 'enabled' => $this->input('enabled')];
    }

    public function rules(): array
    {
        return parent::rules() + ['enabled' => ['required', 'boolean']];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->all()), ['enabled']) as $field) {
                $validator->errors()->add($field, 'This field is not allowed.');
            }
        }];
    }
}
