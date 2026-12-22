<?php

namespace Lvntr\StarterKit\Http\Controllers\Admin;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Lvntr\StarterKit\Domain\GlobalSearch\GlobalSearchRegistry;
use Lvntr\StarterKit\Http\Responses\ApiResponse;

/**
 * Cmd+K record search. Authorization is per provider, inside the registry.
 */
class GlobalSearchController extends Controller
{
    public function __invoke(Request $request, GlobalSearchRegistry $registry): ApiResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:100']]);

        return to_api($registry->search((string) $request->query('q', ''), $request->user()));
    }
}
