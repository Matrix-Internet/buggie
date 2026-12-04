<?php

namespace App\Http\Controllers;

use App\Models\Issue;
use App\Support\Issues\IssueBrief;
use App\Support\Tenancy\Tenancy;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * One issue as text, for the "Copy for agent" button.
 *
 * Fetched rather than assembled in the browser so the page does not carry a second
 * copy of what a reader may see: the issue page's props are already shaped for the
 * viewer, but they are shaped for rendering, and this is shaped for pasting.
 */
class IssueBriefController extends Controller
{
    public function __invoke(Request $request, Issue $issue, Tenancy $tenancy): Response
    {
        $this->authorize('view', $issue);

        $workspace = $tenancy->currentOrFail();
        $staff = $request->user()->membershipIn($workspace)?->isStaff() ?? false;

        $brief = new IssueBrief($workspace, $staff);
        $issue->load($brief->relations());

        return response($brief->toMarkdown($issue), 200, [
            'Content-Type' => 'text/markdown; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
