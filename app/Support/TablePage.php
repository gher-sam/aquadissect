<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

class TablePage
{
    /** Paginate an authorized, possibly calculated set of display rows. */
    public static function from(Request $request, iterable $records, callable $cells): JsonResponse
    {
        $input = self::options($request);
        $rows = collect($records);
        $term = mb_strtolower(trim($input['q'] ?? ''));
        if ($term !== '') {
            $rows = $rows->filter(fn ($row) => str_contains(mb_strtolower(implode(' ', $cells($row))), $term));
        }
        if (isset($input['sortColumn'])) {
            $column = (int) $input['sortColumn'];
            $rows = $rows->sortBy(fn ($row) => $cells($row)[$column] ?? '', SORT_NATURAL | SORT_FLAG_CASE, ($input['direction'] ?? 'asc') === 'desc');
        }

        return self::result($rows, (int) ($input['perPage'] ?? 10), (int) ($input['page'] ?? 1));
    }

    /** Filter and sort the indexed records before fetching a page and its related data. */
    public static function database(Request $request, Builder $query, array $orderColumns, callable $match, callable $present): JsonResponse
    {
        $input = self::options($request);
        $words = preg_split('/\s+/u', trim($input['q'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        foreach ($words as $word) {
            $query->where(fn ($scope) => $match($scope, '%'.$word.'%'));
        }
        foreach ($orderColumns[$input['sortColumn'] ?? -1] ?? [] as $column) {
            $query->orderBy($column, $input['direction'] ?? 'asc');
        }
        $query->orderBy($query->getModel()->getQualifiedKeyName());
        $size = (int) ($input['perPage'] ?? 10);
        $page = (int) ($input['page'] ?? 1);
        $paginator = (clone $query)->paginate($size, ['*'], 'page', $page);
        if ($page > $paginator->lastPage()) {
            $paginator = $query->paginate($size, ['*'], 'page', $paginator->lastPage());
        }

        return self::response($paginator->through($present));
    }

    private static function options(Request $request): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:160'],
            'sortColumn' => ['nullable', 'integer', 'between:0,20'],
            'direction' => ['sometimes', Rule::in(['asc', 'desc'])],
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'perPage' => ['sometimes', 'integer', Rule::in([10, 20, 25, 50, 100])],
        ]);
    }

    public static function result(Collection $rows, int $size, int $requestedPage): JsonResponse
    {
        return response()->json(self::collectionData($rows, $size, $requestedPage))->header('Cache-Control', 'private, no-store');
    }

    public static function collectionData(Collection $rows, int $size, int $requestedPage): array
    {
        $total = $rows->count();
        $page = min($requestedPage, max(1, (int) ceil($total / $size)));
        $paginator = new LengthAwarePaginator($rows->forPage($page, $size)->values(), $total, $size, $page);

        return self::data($paginator);
    }

    private static function response(LengthAwarePaginator $paginator): JsonResponse
    {
        return response()->json(self::data($paginator))->header('Cache-Control', 'private, no-store');
    }

    private static function data(LengthAwarePaginator $paginator): array
    {
        return [
            'rows' => $paginator->items(), 'total' => $paginator->total(),
            'page' => $paginator->currentPage(), 'lastPage' => $paginator->lastPage(), 'perPage' => $paginator->perPage(),
        ];
    }
}
