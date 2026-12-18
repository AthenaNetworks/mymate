<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Site;
use App\Models\SiteKind;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Site kinds, defined by admins in Settings. Read is open to any operator (the Sites page needs
 * the labels); writes are admin-only through RestrictWritesToAdmins. A kind's key never changes,
 * so renaming one relabels every site of that kind.
 */
class SiteKindController extends Controller
{
    public function index(): JsonResponse
    {
        $counts = Site::query()->selectRaw('kind, count(*) as n')->groupBy('kind')->pluck('n', 'kind');

        return response()->json(['data' => SiteKind::query()->orderBy('sort')->orderBy('id')->get()
            ->map(fn (SiteKind $k) => $this->row($k, (int) ($counts[$k->key] ?? 0)))]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'max:40', $this->uniqueLabel()]]);
        $kind = SiteKind::query()->create([
            'key' => SiteKind::keyFor($data['label']),
            'label' => trim($data['label']),
            'sort' => (int) SiteKind::query()->max('sort') + 10,
        ]);

        return response()->json(['data' => $this->row($kind, 0)], 201);
    }

    public function update(Request $request, SiteKind $siteKind): JsonResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'max:40', $this->uniqueLabel($siteKind->id)]]);
        $siteKind->update(['label' => trim($data['label'])]);

        return response()->json(['data' => $this->row($siteKind, Site::query()->where('kind', $siteKind->key)->count())]);
    }

    /** Set the order the kinds are listed in: the keys given come first, the rest keep their order after them. */
    public function order(Request $request): Response
    {
        $data = $request->validate(['keys' => ['required', 'array', 'min:1'], 'keys.*' => ['string', 'distinct', Rule::exists('site_kinds', 'key')]]);
        $rest = SiteKind::query()->whereNotIn('key', $data['keys'])->orderBy('sort')->orderBy('id')->pluck('key')->all();
        DB::transaction(function () use ($data, $rest) {
            foreach ([...$data['keys'], ...$rest] as $i => $key) {
                SiteKind::query()->where('key', $key)->update(['sort' => ($i + 1) * 10]);
            }
        });

        return response()->noContent();
    }

    /** Other is the fallback, and a kind in use can't go until its sites have another kind. */
    public function destroy(SiteKind $siteKind): Response|JsonResponse
    {
        if ($siteKind->key === SiteKind::OTHER) {
            return response()->json(['message' => 'Other is the kind a site falls back to, so it can\'t be removed.'], 422);
        }
        $used = Site::query()->where('kind', $siteKind->key)->count();
        if ($used > 0) {
            return response()->json(['message' => "{$used} ".($used === 1 ? 'site is' : 'sites are').' this kind. Give them another kind first.'], 422);
        }
        $siteKind->delete();

        return response()->noContent();
    }

    /** Labels are unique ignoring case: "Office" and "office" would read as one kind. */
    private function uniqueLabel(?int $ignore = null): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($ignore) {
            $taken = SiteKind::query()->whereRaw('lower(label) = ?', [mb_strtolower(trim((string) $value))])
                ->when($ignore !== null, fn ($q) => $q->whereKeyNot($ignore))->exists();
            if ($taken) {
                $fail('There is already a kind with that name.');
            }
        };
    }

    /** @return array{id:int, key:string, label:string, sort:int, site_count:int} */
    private function row(SiteKind $k, int $sites): array
    {
        return ['id' => $k->id, 'key' => $k->key, 'label' => $k->label, 'sort' => $k->sort, 'site_count' => $sites];
    }
}
