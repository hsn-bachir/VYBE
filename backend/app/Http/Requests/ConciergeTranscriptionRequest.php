<?php

namespace App\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class ConciergeTranscriptionRequest extends FormRequest
{
    public function rules(): array
    {
        return ['audio' => ['bail', 'required', 'file', 'min:0.1', 'max:1024',
            function (string $attribute, UploadedFile $file, Closure $fail): void {
                if ($this->extension($file) === null) {
                    $fail('Upload a supported audio recording.');
                }
            }]];
    }

    public function extension(UploadedFile $file): ?string
    {
        // The size rule runs first. Both the detected MIME and the container must agree.
        $mime = $file->getMimeType();
        $bytes = file_get_contents($file->getPathname());
        if ($bytes === false) {
            return null;
        }

        return match (true) {
            in_array($mime, ['audio/webm', 'video/webm'], true)
                && str_starts_with($bytes, "\x1a\x45\xdf\xa3")
                && preg_match('/A_(?:OPUS|VORBIS)/', substr($bytes, 0, 16384)) === 1 => 'webm',
            in_array($mime, ['audio/mp4', 'audio/x-m4a', 'video/mp4', 'application/mp4'], true)
                && substr($bytes, 4, 4) === 'ftyp' && preg_match('/hdlr.{8}soun/s', $bytes) === 1 => 'm4a',
            in_array($mime, ['audio/ogg', 'application/ogg'], true)
                && str_starts_with($bytes, 'OggS')
                && preg_match('/OpusHead|vorbis/', substr($bytes, 0, 256)) === 1 => 'ogg',
            in_array($mime, ['audio/wav', 'audio/x-wav', 'audio/vnd.wave'], true)
                && str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WAVE' => 'wav',
            default => null,
        };
    }
}
