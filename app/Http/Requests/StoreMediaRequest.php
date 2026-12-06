<?php

namespace App\Http\Requests;

use App\Models\Media;
use App\Support\UploadKey;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMediaRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        $band = $this->user()->currentBand();

        return [
            's3_key' => ['required', 'string', 'regex:'.UploadKey::media($band->id)],
            'original_name' => ['required', 'string', 'max:255'],
            'mime' => ['required', 'string', Rule::in(Media::ALLOWED_MIMES)],
            'size' => ['required', 'integer', 'min:1'],
            // Optional: drop the upload straight into one of the band's events.
            'event_id' => ['nullable', 'integer', Rule::exists('events', 'id')->where('band_id', $band->id)],
        ];
    }
}
