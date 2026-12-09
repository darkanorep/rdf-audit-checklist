<?php

namespace App\Services;

use AllowDynamicProperties;
use App\Models\Finding;
use App\Models\Response;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use App\Models\Copy;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

#[AllowDynamicProperties]
class CopyService
{
    public function __construct(ReferenceNumberService $referenceNumberService) {
        $this->referenceNumberService = $referenceNumberService;
    }

    public function publish(array $validated)
    {
        $location = $validated['information']['location'] ?? null;
        $maxAttempts = 5;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                return DB::transaction(function () use ($validated, $location) {
                    $referenceNo = $this->referenceNumberService->generate($location);

                    // keep it in sync inside the JSON payload too, if the frontend reads it from there
                    $validated['information']['reference_no'] = $referenceNo;

                    return Copy::create([
                        'checklist_id' => $validated['checklist_id'],
                        'title' => $validated['title'],
                        'information'  => $validated['information'],
                        'checklist' => $validated['checklist'],
                        'reference_number' => $referenceNo,   // top-level, indexed, unique
                    ]);
                });
            } catch (QueryException $e) {
                if (! $this->isDuplicateReferenceNo($e) || $attempt === $maxAttempts) {
                    throw $e;
                }
                // Someone else won the race for this reference_no (first-of-year edge case).
                // Small jittered backoff, then loop and regenerate against the now-committed row.
                usleep(random_int(10, 50) * 1000);
            }
        }

        throw new RuntimeException('Failed to publish checklist: could not generate a unique reference number.');
    }

    /**
     * Paginated checklist listing.
     *
     * - Pass $userId to scope results to a single user (copies assigned to
     *   them, their own responses, sections owned by them).
     * - Pass $userId = null for the admin view: all copies, all users'
     *   responses, every section regardless of owner.
     */
    public function getChecklist(
        ?int $userId = null,
        int $perPage = 15,
        ?int $isAnswered = null,
        ?string $location = null,
        ?bool $is_closed = null
    ) {
        $perPage = max(1, $perPage);
        $page = LengthAwarePaginator::resolveCurrentPage();

        $copies = Copy::query()
            ->withTrashed()
            ->when($is_closed !== null, fn ($q) => $q->closed($is_closed))
            ->when(
                $userId !== null,
                fn ($q) => $q->whereJsonContains('checklist_user_ids', $userId)
            )
            ->when(
                $location !== null,
                fn ($q) => $q->where('information->location', $location)
            )
            ->get();

        $copyIds = $copies->pluck('id');

        $answersByCopy = Response::query()
            ->whereIn('copy_id', $copyIds)
            ->when($userId !== null, function ($query) use ($userId) {
                $query->where('user_id', $userId);
            })
            ->with('images')
            ->orderByDesc('created_at')
            ->get()
            ->groupBy(['copy_id', 'user_id'])
            ->map(function ($byUser) {
                return $byUser->map(
                    fn ($responses) => $this->buildAnswerIndex($responses)
                );
            });

        $matchingCopies = $copies
            ->map(function (Copy $copy) use ($userId, $answersByCopy) {
                $answersByUser = $answersByCopy->get($copy->id, collect());

                $copy->setAttribute(
                    'checklist',
                    $this->applySectionsAndAnswers(
                        $copy->checklist,
                        $userId,
                        $answersByUser
                    )
                );

                return $copy;
            })
            ->reject(fn (Copy $copy) => empty($copy->checklist))
            ->when($isAnswered !== null, function ($copies) use ($isAnswered) {
                return $copies->filter(
                    fn (Copy $copy) =>
                        $this->isChecklistFullyAnswered($copy->checklist)
                        === (bool) $isAnswered
                );
            })
            ->values();

        return new LengthAwarePaginator(
            $matchingCopies->sortByDesc('updated_at')->forPage($page, $perPage)->values(),
            $matchingCopies->count(),
            $perPage,
            $page,
            [
                'path'     => LengthAwarePaginator::resolveCurrentPath(),
                'pageName' => 'page',
                'query'    => request()->query(),
            ]
        );
    }

    /**
     * Runs the SAME authorization + aggregate-answered logic against every
     * Copy matching the base filters (not just the current page), to get an
     * accurate total for pagination metadata when $isAnswered narrows results.
     *
     * No Response/answer lookups needed here — is_answered is a flag already
     * stored per-section, so this only needs id + checklist, chunked to avoid
     * loading full models.
     */
    protected function countMatchingChecklists(Builder $query, ?int $userId, int $isAnswered): int
    {
        $count = 0;

        $query->select(['id', 'checklist'])
            ->chunkById(200, function ($copies) use (&$count, $userId, $isAnswered) {
                foreach ($copies as $copy) {
                    $sections = collect($copy->checklist)
                        ->filter(fn (array $section) => $userId === null
                            || (int) ($section['user_id'] ?? -1) === $userId
                        )
                        ->all();

                    if ($this->isChecklistFullyAnswered($sections) === (bool) $isAnswered) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    /**
     * A checklist counts as "answered" only if every section within it
     * (already scoped to the relevant user, if any) is answered.
     * A single unanswered section — or no sections at all — makes the
     * whole checklist "not answered".
     */
    protected function isChecklistFullyAnswered(array $sections): bool
    {
        if (empty($sections)) {
            return false;
        }

        return collect($sections)->every(
            fn (array $section) => (int) ($section['is_answered'] ?? 0) === 1
        );
    }




    /**
     * Fetch a single copy's checklist by copy_id.
     *
     * - Pass $userId to scope to one user's sections/answers within this copy.
     * - Pass $userId = null to return every user's sections/answers (admin view).
     *
     * Returns null if the copy doesn't exist, or (in user mode) doesn't
     * belong to $userId — callers should treat both cases as a 404.
     */
    public function getChecklistById(int $copyId, ?int $userId = null, ?int $isAnswered = null): ?Copy
    {
        $copy = Copy::withTrashed()
            ->when($userId !== null, function ($query) use ($userId) {
                $query->whereJsonContains('checklist_user_ids', $userId);
            })
            ->with([
                'findings' => function ($query) {
                    $query->with(['observers' => function ($query) {
                        $query->select('users.id', DB::raw("CONCAT(first_name, ' ', last_name) as full_name"));
                    }]);
                }
            ])
            ->find($copyId);

        if (!$copy) {
            return null;
        }

        $answersByUser = Response::query()
            ->where('copy_id', $copyId)
            ->when($userId !== null, function ($query) use ($userId) {
                $query->where('user_id', $userId);
            })
            ->with('images')
            ->orderByDesc('created_at')
            ->get()
            ->groupBy('user_id')
            ->map(fn ($responses) => $this->buildAnswerIndex($responses));

        $sections = $this->applySectionsAndAnswers($copy->checklist, $userId, $answersByUser);

        // Same aggregate rule as the collection endpoint. Treat a mismatch as
        // "not found" so callers keep returning 404, not an empty-checklist 200.
        if ($isAnswered !== null && $this->isChecklistFullyAnswered($sections) !== (bool) $isAnswered) {
            return null;
        }

        $sections = $this->attachSectionAverages($sections);
        $sections = collect($sections)
            ->map(function (array $section) {
                $breakdown = $section['rating_breakdown'] ?? [];
                $totalScore = (float) ($breakdown['sum'] ?? 0);
                $itemCount = (int) ($breakdown['total_count'] ?? 0);
                $weight = (float) ($section['percentage'] ?? 0);

                $maxRating = 5;
                $maxPossibleScore = $itemCount * $maxRating;

                $scorePercentage = $maxPossibleScore > 0
                    ? ($totalScore / $maxPossibleScore) * 100
                    : 0;

                $section['total_count_score'] = $maxPossibleScore;
                $section['total_score'] = $totalScore;
                $section['score_percentage'] = round($scorePercentage, 2);
                $section['weighted_score'] = round(
                    ($scorePercentage / 100) * $weight,
                    2
                );

                return $section;
            })
            ->all();

        $totalRawScore = round(collect($sections)->sum('total_score'), 2);
        $totalWeightedScore = round(collect($sections)->sum('weighted_score'), 2);

        $sections = $this->attachAssignedUsers($sections);

        $copy->setAttribute('checklist', $sections);
        $copy->setAttribute('total_raw_score', $totalRawScore);
        $copy->setAttribute('total_weighted_score', $totalWeightedScore);
        $copy->setAttribute('is_closed', $copy->trashed());

        return $copy;
    }

    /**
     * Attach the assigned user's { id, name } to every section, keyed off
     * each section's own user_id. Fetches all needed users in a single
     * query (not per-section) to avoid N+1.
     */
    protected function attachAssignedUsers(array $sections): array
    {
        $userIds = collect($sections)
            ->pluck('user_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();

        if ($userIds->isEmpty()) {
            return collect($sections)
                ->map(function (array $section) {
                    $section['assigned_user'] = null;

                    return $section;
                })
                ->all();
        }

        $usersById = User::query()
            ->whereIn('id', $userIds)
            ->get(['id', 'first_name', 'last_name'])
            ->keyBy('id');

        return collect($sections)
            ->map(function (array $section) use ($usersById) {
                $sectionUserId = isset($section['user_id']) ? (int) $section['user_id'] : null;
                $user = $sectionUserId !== null ? $usersById->get($sectionUserId) : null;

                $section['assigned_user'] = $user
                    ? ['id' => $user->id, 'name' => $user->first_name . ' ' . $user->last_name]
                    : null;

                return $section;
            })
            ->all();
    }

    protected function attachSectionAverages(array $sections): array
    {
        return collect($sections)
            ->map(function (array $section) {
                $breakdown = $this->calculateSectionBreakdown($section);

                $section['average_rating'] = $breakdown['average'];
                $section['rating_breakdown'] = $breakdown;

                return $section;
            })
            ->all();
    }

    /**
     * Build the rating breakdown for a section: which sub-items contributed,
     * how many were rated vs. total, the sum, and the resulting average.
     * Unrated sub-items are listed (rating: null) but excluded from sum/average.
     */
    protected function calculateSectionBreakdown(array $section): array
    {
        $items = [];

        if (!empty($section['sub-sections'])) {
            foreach ($section['sub-sections'] as $subSection) {
                foreach ($subSection['sub-items'] ?? [] as $subItem) {
                    $items[] = $subItem;
                }
            }
        } else {
            $items = $section['item'] ?? [];
        }

        $breakdownItems = collect($items)->map(function (array $item) {
            $rating = $item['answer']['rating'] ?? null;
            $isNumeric = $rating !== null && is_numeric($rating);

            return [
                'name'   => $item['name'] ?? null,
                'rating' => $isNumeric ? (float) $rating : null,
                'remarks' => $item['remarks'] ?? null,
            ];
        });

        $ratedItems = $breakdownItems->filter(fn ($i) => $i['rating'] !== null);
        $sum = $ratedItems->sum('rating');
        $ratedCount = $ratedItems->count();

        return [
            'items'       => $breakdownItems->values()->all(),
            'total_count' => $breakdownItems->count(),
            'rated_count' => $ratedCount,
            'sum'         => $ratedCount > 0 ? round($sum, 2) : 0.0,
            'average'     => $ratedCount > 0 ? round($sum / $ratedCount, 2) : null,
        ];
    }

    /**
     * Reduce a set of responses (already scoped to one copy + one user) into
     * a lookup keyed by subItemKey(), keeping the latest submission per key.
     */
    protected function buildAnswerIndex($responses): array
    {
        return $responses->reduce(function (array $carry, Response $response) {
            $content = $response->content;

            if (!isset($content['name'])) {
                return $carry;
            }

            $key = $this->subItemKey($content['name'], $content['category'] ?? null);

            // Keep the first (i.e. latest, due to orderByDesc upstream) match per key.
            if (!isset($carry[$key])) {
                $carry[$key] = [
                    'batch_no'     => $response->batch_no,
                    'rating'       => $content['rating'] ?? null,
                    'remarks'      => $content['remarks'] ?? null,
                    'images'       => $response->images->pluck('url')->values(),
                    'is_completed' => (bool) $response->is_completed, // draft vs. final
                    'answered_at'  => $response->created_at,
                ];
            }

            return $carry;
        }, []);
    }

    /**
     * Filter a copy's checklist sections by owner, then attach each section's
     * resolved answer from the per-user answer index. No longer filters by
     * is_answered — that's now a whole-checklist decision made by the caller
     * via isChecklistFullyAnswered().
     */
    protected function applySectionsAndAnswers(
        array $checklist,
        ?int $userId,
              $answersByUser
    ): array {
        return collect($checklist)
            ->filter(function (array $section) use ($userId) {
                // User mode: only keep sections owned by this user. Admin mode: keep all.
                return $userId === null || (int) ($section['user_id'] ?? -1) === $userId;
            })
            ->map(function (array $section) use ($userId, $answersByUser) {
                $lookupUserId = $userId ?? (isset($section['user_id']) ? (int) $section['user_id'] : null);
                $answersByKey = $answersByUser->get($lookupUserId, collect());

                if (!empty($section['sub-sections'])) {
                    $section['sub-sections'] = collect($section['sub-sections'])
                        ->map(function (array $subSection) use ($answersByKey) {
                            $subSection['sub-items'] = collect($subSection['sub-items'] ?? [])
                                ->map(function (array $subItem) use ($answersByKey) {
                                    $key = $this->subItemKey($subItem['name'], $subItem['category'] ?? null);
                                    $subItem['answer'] = $answersByKey[$key] ?? null;

                                    return $subItem;
                                })
                                ->all();

                            return $subSection;
                        })
                        ->all();

                    return $section;
                }

                // Flat shape: section.item[]
                $section['item'] = collect($section['item'] ?? [])
                    ->map(function (array $item) use ($answersByKey) {
                        $key = $this->subItemKey($item['name'], $item['category'] ?? null);
                        $item['answer'] = $answersByKey[$key] ?? null;

                        return $item;
                    })
                    ->all();

                return $section;
            })
            ->values()
            ->all();
    }

    protected function subItemKey(string $name, ?string $category): string
    {
        return Str::lower(trim($name)) . '|' . Str::lower(trim((string) $category));
    }

    private function isDuplicateReferenceNo(QueryException $e): bool
    {
        return (string) $e->getCode() === '23000'
            && str_contains($e->getMessage(), 'reference_no');
    }

    public function countChecklist(): array
    {
        $userId = auth()->id();

        $responsesTable = (new Response())->getTable();
        $copiesTable    = (new Copy())->getTable();

        $supplierExpr = "JSON_UNQUOTE(JSON_EXTRACT(information, '$.supplier'))";

        $result = Copy::query()
            ->whereJsonContains('checklist_user_ids', $userId)
            ->selectRaw("
        COUNT(*) as total_checklists,
        COUNT(DISTINCT CASE WHEN {$supplierExpr} IS NOT NULL THEN {$supplierExpr} END) as total_suppliers,
        SUM(CASE WHEN EXISTS (
            SELECT 1 FROM {$responsesTable}
            WHERE {$responsesTable}.copy_id = {$copiesTable}.id
              AND {$responsesTable}.user_id = ?
              AND {$responsesTable}.is_completed = 1
        ) THEN 1 ELSE 0 END) as total_responded
    ", [$userId])
            ->first();

        [$totalCompleted, $totalPending] = $this->countCompletedAndPending($userId);

        $totalClosed = Copy::query()
            ->withTrashed()
            ->closed(true)
            ->whereJsonContains('checklist_user_ids', $userId)
            ->count();

        return [
            'total_checklists' => (int) $result->total_checklists,
            'total_suppliers'  => (int) $result->total_suppliers,
            'total_responded'  => (int) $result->total_responded,
            'total_completed'  => $totalCompleted,
            'total_pending'    => $totalPending,
            'badge' => [
                'pending'     => $totalPending,
                'consolidate' => $totalCompleted,
                'closed'      => $totalClosed,
            ],
        ];
    }

    /**
     * Buckets every checklist (scoped to $userId) into completed vs. pending
     * using the same whole-checklist aggregate rule as getChecklist()'s
     * is_answered filter: every user-scoped section answered => completed;
     * a single unanswered section (or none at all) => pending.
     *
     * Chunked and column-limited (id, checklist only) for the same reason as
     * countMatchingChecklists() — this rule can't be pushed into a single SQL
     * aggregate without JSON_TABLE-style constructs that tie the query to a
     * specific MySQL version, so we pay the cost of iterating in PHP instead.
     *
     * @return array{0: int, 1: int} [totalCompleted, totalPending]
     */
    protected function countCompletedAndPending(?int $userId): array
    {
        $completed = 0;
        $pending   = 0;

        Copy::query()
            ->when($userId !== null, function ($query) use ($userId) {
                $query->whereJsonContains('checklist_user_ids', $userId);
            })
            ->select(['id', 'checklist'])
            ->chunkById(200, function ($copies) use (&$completed, &$pending, $userId) {
                foreach ($copies as $copy) {
                    $sections = collect($copy->checklist)
                        ->filter(fn (array $section) => $userId === null
                            || (int) ($section['user_id'] ?? -1) === $userId
                        )
                        ->all();

                    $this->isChecklistFullyAnswered($sections)
                        ? $completed++
                        : $pending++;
                }
            });

        return [$completed, $pending];
    }

    public function closedChecklist(int $checklistId) {
        return Copy::where('id', $checklistId)->delete();
    }
}
