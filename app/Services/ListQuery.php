<?php
namespace App\Services;

use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class ListQuery
{
    public static function apply(Builder $query, Request $request, array $search, array $sorts, string $dateColumn = 'created_at', string $idColumn = 'id', ?\Closure $relatedSearch = null): int
    {
        $data = $request->validate([
            'page' => 'sometimes|integer|min:1', 'per_page' => 'sometimes|integer|min:1|max:100',
            'q' => 'sometimes|nullable|string|max:150', 'sort' => ['sometimes', Rule::in(array_keys($sorts))],
            'direction' => 'sometimes|in:asc,desc', 'from' => 'sometimes|date', 'until' => $request->filled('from') ? 'sometimes|date|after:from' : 'sometimes|date',
        ]);
        $term = trim($data['q'] ?? '');
        if ($term !== '') {
            // Literal substring, not a user-defined SQL pattern.
            $pattern = '%'.strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']).'%';
            $query->where(function (Builder $group) use ($search, $pattern, $relatedSearch) {
                foreach ($search as $column) {
                    $group->orWhereRaw("CAST($column AS text) ILIKE ? ESCAPE '!'", [$pattern]);
                }
                if ($relatedSearch) $relatedSearch($group, $pattern);
            });
        }
        if (isset($data['from'])) $query->where($dateColumn, '>=', $data['from']);
        if (isset($data['until'])) $query->where($dateColumn, '<', $data['until']);
        $query->orderBy($sorts[$data['sort'] ?? 'created_at'], $data['direction'] ?? 'desc')->orderByDesc($idColumn);
        return (int) ($data['per_page'] ?? 25);
    }
}
