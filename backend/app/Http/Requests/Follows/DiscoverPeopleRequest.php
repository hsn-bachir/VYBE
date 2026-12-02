<?php

namespace App\Http\Requests\Follows;

use App\Http\Requests\Library\ListLibraryRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

class DiscoverPeopleRequest extends ListLibraryRequest
{
    protected function prepareForValidation(): void
    {
        if (is_string($this->query('q'))) {
            $this->query->set('q', Str::lower(trim($this->query('q'))));
        }
    }

    public function validationData(): array
    {
        return $this->query();
    }

    public function rules(): array
    {
        return parent::rules() + ['q' => ['sometimes', 'required', 'string', 'min:2', 'max:30', 'regex:/^[a-z0-9_]+$/D']];
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->query()), ['q', 'page', 'per_page']) as $field) {
                $validator->errors()->add($field, 'This query field is not allowed.');
            }
            if ($this->getContent() !== '' || $this->request->count() > 0 || $this->allFiles() !== []) {
                $validator->errors()->add('body', 'A request body is not allowed.');
            }
        }];
    }
}
