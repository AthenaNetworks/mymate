<?php

namespace App\Http\Controllers\Api;

use App\Actions\Sites\SiteSuggestions;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Suggested sites (see SiteSuggestions). Admin-only, reads too: a suggestion lists devices
 * across the whole fleet, which a restricted operator mustn't see.
 */
class SiteSuggestionController extends Controller
{
    public function index(Request $request, SiteSuggestions $suggestions): JsonResponse
    {
        abort_unless($request->user()?->isAdmin(), 403);

        return response()->json(['data' => $suggestions->list()]);
    }

    public function apply(Request $request, SiteSuggestions $suggestions): JsonResponse
    {
        $data = $request->validate([
            'sites' => ['required', 'array', 'min:1', 'max:200'],
            'sites.*.name' => ['nullable', 'string', 'max:255'],
            'sites.*.kind' => ['nullable', 'string', Rule::exists('site_kinds', 'key')],
            'sites.*.keys' => ['required', 'array', 'min:1', 'max:50'],
            'sites.*.keys.*' => ['string', 'regex:/^(router|block|site):[0-9A-Za-z.\/]+$/'],
        ]);
        try {
            return response()->json(['data' => $suggestions->apply($data['sites'])]);
        } catch (InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage(), 'errors' => ['sites' => [$e->getMessage()]]], 422);
        }
    }
}
