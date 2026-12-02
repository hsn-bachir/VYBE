<?php

namespace App\Http\Requests\Activity;

use App\Http\Requests\Collections\ShowCollectionRequest;

class PublicActivityRequest extends FeedRequest
{
    public function validationData(): array
    {
        return ['id' => $this->route('id')] + parent::validationData();
    }

    public function rules(): array
    {
        return ['id' => ShowCollectionRequest::ID_RULES] + parent::rules();
    }
}
