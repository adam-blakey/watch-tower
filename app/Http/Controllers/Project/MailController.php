<?php

namespace App\Http\Controllers\Project;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Watch\Stats\EnvironmentFilter;
use App\Watch\Stats\MailStats;
use App\Watch\Stats\StatsCache;
use App\Watch\Stats\TimeRange;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class MailController extends Controller
{
    public function index(Project $project, Request $request, MailStats $stats): Response
    {
        $range = TimeRange::fromLabel($request->string('range', '24h')->toString());
        $environments = EnvironmentFilter::fromRequest($request, $project);
        $search = trim($request->string('search')->toString()) ?: null;
        $sort = $request->string('sort')->toString() ?: null;
        $dir = $request->string('dir')->toString() ?: null;
        $page = max(1, (int) $request->integer('page', 1));

        return Inertia::render('projects/mail/index', [
            'summary' => StatsCache::remember('mail.summary', $project, $range, $environments, [], fn () => $stats->summary($project, $range, $environments)),
            'mails' => StatsCache::remember('mail.list', $project, $range, $environments, [$search, $sort, $dir, $page], fn () => $stats->paginatedMails($project, $range, $environments, $search, $sort, $dir, $page, 25)),
            'selectedRange' => $range->label,
            'filters' => [
                'search' => $search,
                'sort' => $sort ?? 'mailable_class',
                'dir' => $dir ?? 'asc',
            ],
        ]);
    }

    public function show(Project $project, Request $request, MailStats $stats, string $mail): Response
    {
        $range = TimeRange::fromLabel($request->string('range', '7d')->toString());
        $environments = EnvironmentFilter::fromRequest($request, $project);

        $detail = $stats->mailDetail($project, $range, $environments, $mail);

        abort_if($detail === null, 404);

        return Inertia::render('projects/mail/show', [
            'detail' => $detail,
            'selectedRange' => $range->label,
        ]);
    }
}
