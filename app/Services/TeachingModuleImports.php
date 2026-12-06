<?php

namespace App\Services;

use App\Models\User;
use App\Services\ModuleFiles\ModuleDocumentFiles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TeachingModuleImports
{
    public function preview(UploadedFile $file, User $owner, ModuleDocumentFiles $files): array
    {
        $result = $files->inspect($file);
        $token = (string) Str::uuid();
        $format = $result['format'];
        abort_unless(in_array($format, ['docx', 'pptx', 'pdf'], true), 422);
        $original = ['path' => 'teaching-modules/originals/'.$token.'.'.$format, 'format' => $format,
            'sha256' => hash_file('sha256', $file->getRealPath()), 'bytes' => $file->getSize()];
        $disk = Storage::disk('local');
        $stream = fopen($file->getRealPath(), 'rb');
        try {
            abort_unless($disk->put($original['path'], $stream), 503, 'Unable to retain the private original. Try again.');
            DB::table('teaching_module_imports')->insert(['token' => $token, 'owner_id' => $owner->id,
                'original' => json_encode($original, JSON_THROW_ON_ERROR), 'expires_at' => now()->addDay()]);
        } catch (\Throwable $exception) {
            $disk->delete($original['path']);
            throw $exception;
        } finally {
            fclose($stream);
        }

        return ['importToken' => $token, 'format' => $format, 'content' => [
            'title' => $result['title'], 'sections' => $result['sections'], 'objectives' => [], 'activities' => [],
            'references' => [], 'teacherNotes' => '', 'teacherVerdict' => '', 'simulation' => null, 'aiAssisted' => [],
        ], 'warnings' => $result['warnings'], 'manualTranscription' => $result['manualTranscription']];
    }

    /** Caller owns the transaction. The first saved version takes ownership of the immutable file. */
    public function take(string $token, User $owner): array
    {
        $row = DB::table('teaching_module_imports')->where('token', $token)
            ->where('owner_id', $owner->id)->where('expires_at', '>', now())->lockForUpdate()->first();
        if (! $row) {
            throw ValidationException::withMessages(['importToken' => 'This preview is unavailable. Upload the file again.']);
        }
        $original = json_decode($row->original, true, flags: JSON_THROW_ON_ERROR);
        $this->verifiedPath($original);
        DB::table('teaching_module_imports')->where('token', $token)->delete();

        return $original;
    }

    public function verifiedPath(array $original): string
    {
        $path = Storage::disk('local')->path($original['path']);
        abort_unless(is_file($path) && hash_equals($original['sha256'], hash_file('sha256', $path)), 503, 'The original file is unavailable or failed its integrity check.');

        return $path;
    }

    public function expire(): void
    {
        $tokens = DB::table('teaching_module_imports')->where('expires_at', '<=', now())->limit(500)->pluck('token');
        foreach ($tokens as $token) {
            DB::transaction(function () use ($token) {
                $row = DB::table('teaching_module_imports')->where('token', $token)->where('expires_at', '<=', now())->lockForUpdate()->first();
                if ($row) {
                    $path = json_decode($row->original, true, flags: JSON_THROW_ON_ERROR)['path'];
                    $disk = Storage::disk('local');
                    if ($disk->exists($path) && ! $disk->delete($path)) {
                        return;
                    }
                    DB::table('teaching_module_imports')->where('token', $token)->delete();
                }
            });
        }
    }
}
