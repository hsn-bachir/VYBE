<?php

namespace App\Http\Requests\Discussions;

use App\Http\Requests\Movies\ShowMovieRequest;
use Illuminate\Validation\Validator;

class JoinDiscussionRoomRequest extends ShowMovieRequest
{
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
