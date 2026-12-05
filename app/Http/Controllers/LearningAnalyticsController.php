<?php

namespace App\Http\Controllers;

use App\Support\TablePage;

use App\Http\Requests\LearningReportRequest;
use App\Services\Reports\LearningReport;
use App\Services\Reports\ReportExports;
use Illuminate\Http\JsonResponse;

class LearningAnalyticsController extends Controller
{
    public function analytics(LearningReportRequest $request, LearningReport $reports): JsonResponse
    {
        $report = $reports->build($request->user(), $request->validated());
        unset($report['rows']);

        return response()->json($report)->header('Cache-Control', 'private, no-store');
    }

    public function records(LearningReportRequest $request, LearningReport $reports): JsonResponse
    {
        $data = $request->validated();
        $report = $reports->build($request->user(), $data);
        if ($request->input('table') === 'support') {
            return TablePage::from($request, $report['support'], fn ($row) => [
                $row['learner'].' '.$row['studentId'], $row['section'].' '.$row['activity'], implode(' ', $row['reasons']), $row['latestScore'] ?? $row['status'],
            ]);
        }
        if ($request->input('table') === 'assessments') {
            return TablePage::from($request, $report['assessments'], fn ($row) => [
                $row['title'].' '.$row['instrumentVersion'], $row['matchedPairs'], $row['preMean'], $row['postMean'], $row['difference'], $row['unpairedLearners'].' / '.$row['voidedAttempts'],
            ]);
        }
        $size = (int) ($data['perPage'] ?? 25);
        $page = (int) ($data['page'] ?? 1);
        if ($request->input('table') === 'trend') {
            return TablePage::result(collect($report['charts']['trend']['points']), $size, $page);
        }

        $rows = collect($report['rows']);
        if ($request->filled('search')) {
            $search = mb_strtolower($data['search']);
            $rows = $rows->filter(fn ($r) => str_contains(mb_strtolower(implode(' ', [$r['learner'], $r['studentId'], $r['section'], $r['activity'], $r['status']])), $search));
        }
        $rows = match ($data['sort'] ?? 'date_desc') {
            'date_asc' => $rows->sortBy('date'), 'learner' => $rows->sortBy('learner'), default => $rows,
        };
        return TablePage::result($rows, $size, $page);
    }

    public function export(LearningReportRequest $request, LearningReport $reports, ReportExports $exports)
    {
        $request->validate(['format' => 'required|in:pdf,xlsx,csv,docx,xml']);

        return $exports->download($reports->build($request->user(), $request->validated()), $request->input('format'), $request->input('layout', 'summary'));
    }
}
