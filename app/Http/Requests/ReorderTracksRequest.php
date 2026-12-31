<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReorderTracksRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('event')) ?? false;
    }

    public function rules(): array
    {
        return [
            'track_ids' => ['required', 'array', 'list'],
            'track_ids.*' => ['integer', 'distinct', Rule::exists('tracks', 'id')->where('event_id', $this->route('event')->id)],
        ];
    }
}
