<?php

namespace App\Http\Controllers;

use App\Models\SpeciesPackage;
use App\Services\FormativeKnowledgeCheck;
use App\Services\SpeciesCatalog;
use App\Services\SpeciesPackageContent;
use App\Services\SpeciesPackageImporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use ZipArchive;

class KnowledgeCheckRevisionController extends Controller
{
    public function store(Request $request, SpeciesPackage $package, SpeciesPackageContent $content, SpeciesPackageImporter $importer, SpeciesCatalog $catalog): JsonResponse
    {
        $content->authorize($request->user(), $package);
        $input = $request->validate([
            'version' => ['required', 'string', 'max:40', 'regex:/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-[a-zA-Z0-9.-]+)?$/D'],
            'questions' => 'required|array|list|min:1|max:100',
            'questions.*' => 'required|array:id,question,options,answer',
        ]);
        FormativeKnowledgeCheck::validate($input, true);
        $manifest = $package->manifest;
        if ($package->status === SpeciesPackage::STATUS_ARCHIVED || ! isset($manifest['files'], $manifest['content']['quiz'], $manifest['content']['lesson'])) {
            throw ValidationException::withMessages(['package' => 'Choose a current or reviewable lesson version with its complete source files.']);
        }
        $source = $content->manifest($package)['contentData'];
        if (! in_array('quiz', array_column($source['lesson']['steps'], 'kind'), true)) {
            throw ValidationException::withMessages(['package' => 'This lesson version has no knowledge-check step.']);
        }

        $quiz = $source['quiz'];
        $indexed = array_filter($quiz['questions'], fn ($q) => is_array($q) && (is_string($q['id'] ?? null) || is_int($q['id'] ?? null)));
        $original = array_column($indexed, null, 'id');
        $quiz['questions'] = array_map(fn ($item) => array_replace($original[$item['id']] ?? [], $item), $input['questions']);
        $quizPath = $manifest['content']['quiz'];
        $bytes = json_encode($quiz, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        $manifest['files'][$quizPath] = hash('sha256', $bytes);
        $manifest['revisionOf'] = ['packageId' => $package->id, 'version' => $package->version];
        $manifest['packageVersion'] = $input['version'];
        $manifest['draftNotice'] = 'The revised formative knowledge check requires independent faculty review before publication.';

        $path = tempnam(storage_path('app/private'), 'quiz-revision-');
        $zip = new ZipArchive;
        try {
            abort_unless($zip->open($path, ZipArchive::OVERWRITE) === true, 500, 'The draft archive could not be opened.');
            try {
                foreach (array_keys($manifest['files']) as $file) {
                    if ($file === $quizPath) {
                        $zip->addFromString($file, $bytes);
                    } else {
                        $zip->addFile($content->absolutePath($package, $file), $file);
                    }
                }
                $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
            } finally {
                $zip->close();
            }
            $revision = $importer->import(new UploadedFile($path, 'knowledge-check.aqpack', 'application/zip', null, true), $request->user(), $package);
        } finally {
            unlink($path);
        }

        return response()->json(['package' => $catalog->packagePayload($revision, $request->user())], 201);
    }
}
