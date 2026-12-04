<?php

namespace App\Http\Controllers;

use App\Models\StatusCode;
use App\Models\StatusTransition;
use App\Services\StatusCodeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class StatusCodeController extends Controller
{
    public function index(): View
    {
        $statuses = StatusCode::orderBy('sort_order')->get();

        return view('status-codes.index', compact('statuses'));
    }

    public function create(): View
    {
        // Suggest next free code (max existing + 1)
        $nextCode = (StatusCode::max('code') ?? -1) + 1;

        return view('status-codes.create', compact('nextCode'));
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'code'        => 'required|integer|min:0|unique:status_codes,code',
            'label'       => 'required|string|max:255',
            'label_saudi' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:255',
            'color'       => 'nullable|string|max:7',
            'sort_order'  => 'nullable|integer|min:0',
        ]);

        StatusCode::create($validated);

        return redirect()->route('status-codes.index')
            ->with('success', 'Status created successfully.');
    }

    public function edit(StatusCode $statusCode): View
    {
        return view('status-codes.edit', compact('statusCode'));
    }

    public function update(Request $request, StatusCode $statusCode): RedirectResponse
    {
        $validated = $request->validate([
            'label'       => 'required|string|max:255',
            'label_saudi' => 'nullable|string|max:255',
            'description' => 'nullable|string|max:255',
            'color'       => 'nullable|string|max:7',
            'sort_order'  => 'nullable|integer|min:0',
        ]);

        $statusCode->update($validated);

        return redirect()->route('status-codes.index')
            ->with('success', 'Status updated successfully.');
    }

    public function destroy(Request $request, StatusCode $statusCode): RedirectResponse
    {
        // Guard rail, kept deliberately narrow: a status that ANY applicant is
        // sitting on can never be deleted. Removing it would leave those rows
        // pointing at a code that no longer exists, and the applicant list would
        // render a blank status with no way to find them again.
        $applicantCount = \App\Models\Applicant::where('status_code', $statusCode->code)->count();

        if ($applicantCount > 0) {
            return redirect()->route('status-codes.index')
                ->with('error', 'Cannot delete: ' . $applicantCount . ' applicant(s) still use this status. Move them to another status first.');
        }

        // Transition rules are NOT a reason to refuse (client decision, Josh
        // 2026-12-04, option 3). Only 16 of 53 statuses are used by anyone, but
        // 240 rules referenced almost every status, so nearly the whole list was
        // undeletable because of rules that only pointed at it. Deleting a status
        // now also removes every rule that mentions it - and it only does that
        // behind an explicit confirmation, because the rules are not trivial to
        // rebuild by hand.
        $ruleCount = StatusTransition::where('from_code', $statusCode->code)
            ->orWhere('to_code', $statusCode->code)
            ->count();

        if ($ruleCount > 0 && ! $request->boolean('confirm_remove_rules')) {
            return redirect()->route('status-codes.index')
                ->with('error', 'This status is used by ' . $ruleCount . ' transition rule(s). Tick the confirmation to delete the status and those rules together.');
        }

        DB::transaction(function () use ($statusCode, &$ruleCount) {
            $ruleCount = StatusTransition::where('from_code', $statusCode->code)
                ->orWhere('to_code', $statusCode->code)
                ->delete();

            $statusCode->delete();
        });

        return redirect()->route('status-codes.index')
            ->with('success', $ruleCount > 0
                ? 'Status deleted. ' . $ruleCount . ' transition rule(s) that mentioned it were removed too.'
                : 'Status deleted successfully.');
    }
}
