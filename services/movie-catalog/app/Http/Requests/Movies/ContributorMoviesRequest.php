<?php

namespace App\Http\Requests\Movies;

use Illuminate\Foundation\Http\FormRequest;

class ContributorMoviesRequest extends FormRequest
{
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'max:120'], 'role' => ['required', 'in:actor,director']];
    }
}
