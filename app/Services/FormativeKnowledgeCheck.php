<?php

namespace App\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class FormativeKnowledgeCheck
{
    public static function validate(array $quiz, bool $required): void
    {
        Validator::make($quiz, [
            'questions' => ['present', 'array', 'list', $required ? 'min:1' : 'min:0', 'max:100'],
            'questions.*' => 'required|array',
            'questions.*.id' => ['required', 'string', 'max:80', 'distinct:strict', 'not_in:__proto__,constructor,prototype', 'regex:/^[A-Za-z0-9_-]+$/D'],
            'questions.*.question' => 'required|string|max:2000',
            'questions.*.options' => 'required|array|list|min:2|max:10',
            'questions.*.options.*' => 'required|string|max:500',
            'questions.*.answer' => 'required|string|max:500',
        ])->validate();

        foreach ($quiz['questions'] as $i => $item) {
            if (count(array_unique(array_map('trim', $item['options']))) !== count($item['options'])) {
                throw ValidationException::withMessages(["questions.$i.options" => 'Use distinct choices for question '.($i + 1).'.']);
            }
            if (! in_array($item['answer'], $item['options'], true)) {
                throw ValidationException::withMessages(["questions.$i.answer" => 'Select an offered choice as the correct answer for question '.($i + 1).'.']);
            }
        }
    }

    public static function score(array $quiz, array $answers): int
    {
        // Older immutable versions can predate the current authoring limits.
        $items = $quiz['questions'] ?? null;
        if (! is_array($items) || $items === []) {
            throw ValidationException::withMessages(['questions' => 'This lesson version has no gradable knowledge check. Ask your instructor to review it.']);
        }
        $seen = [];
        $score = 0;
        foreach ($items as $item) {
            $id = $item['id'] ?? null;
            $options = $item['options'] ?? null;
            $key = $item['answer'] ?? null;
            if ((! is_string($id) && ! is_int($id)) || isset($seen[$id]) || ! is_array($options) || ! is_string($key) || ! in_array($key, $options, true)) {
                throw ValidationException::withMessages(['questions' => 'This lesson version has an invalid answer key. Ask your instructor to review it.']);
            }
            $seen[$id] = true;
            $answer = $answers[$id] ?? null;
            // Requests trim strings. Older imported choices may contain surrounding spaces.
            $matches = array_values(array_filter($options, fn ($choice) => is_string($choice) && trim($choice) === $answer));
            if (count($matches) !== 1) {
                throw ValidationException::withMessages(['answers' => 'Choose one of the offered answers for every question in this lesson version.']);
            }
            if ($key === $matches[0]) {
                $score++;
            }
        }
        if (count($answers) !== count($seen)) {
            throw ValidationException::withMessages(['answers' => 'The submitted questions do not match this lesson version.']);
        }

        return $score;
    }
}
