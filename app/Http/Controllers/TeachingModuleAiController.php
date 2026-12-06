<?php

namespace App\Http\Controllers;

use App\Services\TeachingModuleSuggestions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class TeachingModuleAiController extends Controller
{
    public function suggest(Request $request, TeachingModuleSuggestions $ai): JsonResponse
    {
        $headers = ['Cache-Control' => 'private, no-store'];
        $validator = Validator::make($request->all(), [
            'action' => ['required', Rule::in(TeachingModuleSuggestions::ACTIONS)],
            'objective' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:6000'],
            'sourceText' => ['required_if:action,assist', 'nullable', 'string', 'max:12000'],
        ]);
        if ($validator->fails()) {
            return response()->json(['message' => $validator->errors()->first()], 422, $headers);
        }
        $data = $validator->validated();
        $material = [
            'objective' => trim($data['objective'] ?? ''), 'notes' => trim($data['notes'] ?? ''),
            'sourceText' => trim($data['sourceText'] ?? ''),
        ];
        if (! array_filter($material, fn ($text) => $text !== '')) {
            return response()->json(['message' => 'Enter a learning objective, teaching notes or a selected excerpt.'], 422, $headers);
        }
        $result = $ai->generate($data['action'], $material);
        if ($result === null) {
            return response()->json(['message' => 'AI suggestions are unavailable. You can continue writing in the module editor.'], 503, $headers);
        }
        if ($result['suggestion'] === null) {
            return response()->json(['message' => 'The supplied material was insufficient. Add more specific teaching notes.'], 422, $headers);
        }
        return response()->json($result, 200, $headers);
    }
}
