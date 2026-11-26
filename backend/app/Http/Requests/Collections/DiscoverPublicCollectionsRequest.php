<?php

namespace App\Http\Requests\Collections;

use App\Http\Requests\Library\ListLibraryRequest;
use Illuminate\Validation\Validator;

class DiscoverPublicCollectionsRequest extends ListLibraryRequest
{
    public function validationData(): array
    {
        return $this->query();
    }

    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_diff(array_keys($this->query()), ['page', 'per_page']) as $field) {
                $validator->errors()->add($field, 'This query field is not allowed.');
            }
            if ($this->getContent() !== '' || $this->request->count() > 0 || $this->allFiles() !== []) {
                $validator->errors()->add('body', 'A request body is not allowed.');
            }
        }];
    }
}
