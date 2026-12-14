<?php

namespace App\Http\Controllers;

use App\Services\InitialSpeciesPackage;
use App\Services\SpeciesCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CreateSpeciesController extends Controller
{
    public function __invoke(Request $request, InitialSpeciesPackage $builder, SpeciesCatalog $catalog): JsonResponse
    {
        $uploads = $request->validate([
            'draft' => 'required|string|json|max:2000000',
            'natural' => 'required|image|mimes:png,jpg,jpeg,webp|max:20480',
            'external' => 'required|image|mimes:png,jpg,jpeg,webp|max:20480',
            'internal' => 'required|image|mimes:png,jpg,jpeg,webp|max:20480',
        ]);
        $data = json_decode($uploads['draft'], true, flags: JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw ValidationException::withMessages(['draft' => 'Supply the species and lesson details.']);
        }
        array_walk_recursive($data, static function (&$value) {
            if (is_string($value)) {
                $value = trim($value);
            }
        });
        $draft = Validator::make($data, [
            'commonName' => 'required|string|max:150',
            'scientificName' => 'required|string|max:120',
            'taxonomicGroup' => 'required|string|max:80',
            'description' => 'required|string|max:3000',
            'safety' => 'required|string|max:2000',
            'title' => 'required|string|max:200',
            'duration' => 'required|integer|between:1,600',
            'objective' => 'required|string|max:1000',
            'credits' => 'required|array:natural,external,internal|required_array_keys:natural,external,internal',
            'credits.*' => 'required|array:source,method,license',
            'credits.*.source' => 'required|string|max:1000',
            'credits.*.license' => 'required|string|max:500',
            'credits.*.method' => ['required', Rule::in(['Specimen photograph', 'Hand-drawn or digital illustration', 'AI-assisted or AI-generated illustration'])],
            'references' => 'required|array|list|min:1|max:8',
            'references.*' => 'required|array:title,url',
            'references.*.title' => 'required|string|max:200',
            'references.*.url' => 'required|string|url:https|max:2000',
            'structures' => 'required|array|list|min:1|max:150',
            'structures.*' => 'required|array:name,layer,system,summary,detail,task,points,reason',
            'structures.*.name' => 'required|string|max:200',
            'structures.*.layer' => 'required|in:external,internal',
            'structures.*.system' => 'required|string|max:150',
            'structures.*.summary' => 'required|string|max:1000',
            'structures.*.detail' => 'required|string|max:3000',
            'structures.*.task' => 'required|string|max:1000',
            'structures.*.points' => 'present|array|list|max:200',
            'structures.*.reason' => 'nullable|string|max:1000',
            'questions' => 'required|array|list|min:1|max:100',
            'questions.*' => 'required|array:id,question,options,answer',
        ])->validate();

        $package = $builder->create($request->user(), $draft, $uploads);

        return response()->json(['package' => $catalog->packagePayload($package, $request->user())], 201);
    }
}
