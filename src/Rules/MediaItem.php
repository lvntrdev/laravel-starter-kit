<?php

namespace Lvntr\StarterKit\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;

/**
 * One item of the array `HasMediaCollections::syncMediaCollection()` takes:
 * the id of an attached file to keep, or a new upload.
 *
 *   'gallery' => ['nullable', 'array', 'max:20'],
 *   'gallery.*' => [new MediaItem(['jpg', 'png', 'pdf'], 10240)],
 *
 * An id is only checked for its form: syncMediaCollection() ignores the id of a
 * file that is not in the record's own collection.
 */
class MediaItem implements ValidationRule
{
    /**
     * @param  list<string>  $extensions  Allowed file types, e.g. ['jpg', 'pdf'].
     * @param  int  $maxKilobytes  Largest size of one file.
     */
    public function __construct(
        private readonly array $extensions,
        private readonly int $maxKilobytes,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        // A multipart form sends the ids as strings.
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            return;
        }

        if (! $value instanceof UploadedFile) {
            $fail('validation.file')->translate();

            return;
        }

        $types = implode(',', $this->extensions);

        // `mimes` reads the content, `extensions` the client's name. Both, because the
        // file is stored under the client's extension: an image named x.html would be served as HTML.
        $validator = Validator::make(
            ['file' => $value],
            ['file' => ['file', "mimes:{$types}", "extensions:{$types}", "max:{$this->maxKilobytes}"]],
            attributes: ['file' => $value->getClientOriginalName()],
        );

        if ($validator->fails()) {
            $fail($validator->errors()->first('file'));
        }
    }
}
