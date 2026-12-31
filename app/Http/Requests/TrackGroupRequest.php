<?php

namespace App\Http\Requests;

use App\Models\Track;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Several songs ticked in the Library. All of them must be the current band's, or none is touched. */
class TrackGroupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'track_ids' => ['required', 'array', 'list'],
            'track_ids.*' => ['integer', 'distinct', Rule::exists('tracks', 'id')->where('band_id', $this->user()->currentBand()->id)],
        ];
    }

    public function messages(): array
    {
        return ['track_ids.*.exists' => 'Some of these songs aren\'t in this band anymore. Reload the page and try again.'];
    }

    /** @return Collection<int, Track> */
    public function tracks(): Collection
    {
        return Track::findMany($this->validated('track_ids'));
    }
}
