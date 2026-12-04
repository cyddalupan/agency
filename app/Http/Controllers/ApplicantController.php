<?php

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Agent;
use App\Models\Applicant;
use App\Models\Bill;
use App\Models\Branch;
use App\Models\CivilStatus;
use App\Models\Country;
use App\Models\Employer;
use App\Models\Language;
use App\Models\Nationality;
use App\Models\Position;
use App\Models\Religion;
use App\Models\Skill;
use App\Models\StatusCode;
use App\Services\JobSlotService;
use App\Services\SensitiveActionLogger;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Support\ApplicantDuplicateChecker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class ApplicantController extends Controller
{
    public function index(Request $request)
    {
        // Withdrawn & Repat statuses (35 Repatriated, 38 Cancel, 50 Backout)
        // live ONLY on the Withdrawn & Repat tab — never the main applicants
        // page. (Toybits report 2026-08-10.)
        $withdrawnStatuses = [35, 38, 50];

        $query = Applicant::with(['statusCode', 'position', 'agent', 'branch', 'country', 'contractRecords'])
            ->forBranchUser()
            ->whereNotIn('status_code', $withdrawnStatuses);

        // All filters live in applyApplicantFilters() so the list, the
        // withdrawn tab and both CSV exports can never drift apart.
        $type = $this->applyApplicantFilters($query, $request, 'list');

        // Chips/dropdown exclude withdrawn statuses too (they have their own tab).
        $statusCodes = StatusCode::whereNotIn('code', $withdrawnStatuses)
            ->orderBy('sort_order')
            ->get();

        // Get status counts for the active type tab, excluding the withdrawn &
        // repat statuses. Counts must be scoped by type: the chip says how many
        // rows you get when you click it, so counting every type made
        // "For Passporting 694" open a SKILLED tab with 4 rows.
        // (Toybits filtering fix, 2026-10-22.)
        $statusCountQuery = Applicant::query()
            ->forBranchUser()
            ->selectRaw('status_code, count(*) as total')
            ->whereNotNull('status_code')
            ->whereNotIn('status_code', $withdrawnStatuses);
        if ($type !== 'all') {
            $statusCountQuery->ofType($type);
        }
        $statusCounts = $statusCountQuery->groupBy('status_code')->pluck('total', 'status_code');

        $employers = Employer::orderBy('name')->get(['id', 'name']);
        $countries = Country::orderBy('name')->get(['id', 'name']);
        // Branch filter options (card "LANDAS: Applicant Branch filter",
        // 2026-10-22). Branch-locked accounts only ever see their own branch,
        // matching the forBranchUser() scope on the list itself.
        $branchQuery = Branch::where('agency_id', resolve_agency_id())->orderBy('name');
        if (auth()->user()->isBranchLocked()) {
            $branchQuery->where('id', auth()->user()->branch_id);
        }
        $branches = $branchQuery->get(['id', 'name']);

        // Per-agency table column selection (see app_applicant_table_columns).
        $tableColumns = app_applicant_table_columns();

        // withQueryString(): keep ?type / ?search / ?status / filters on the
        // pagination links. Without it, changing page dropped every query
        // param and fell back to the default SKILLED tab -> blank list when
        // that tab had fewer pages. (Toybits report 2026-10-09.)
        //
        // 50/page (was 15) per Cyd request on the APPLICANTS MODULE card
        // (2026-10-13) — the pipeline is long, 15 rows forced too much paging.
        // id is the tiebreaker, and it has to be here, not just in the feed:
        // offset pagination over rows that share a created_at can otherwise
        // repeat or skip a row at a page boundary (caught in QA 2026-11-26 —
        // one applicant appeared on both page 1 and page 2).
        $applicants = $query->orderBy('created_at', 'desc')->orderBy('id', 'desc')
            ->paginate(print_per_page(50))->withQueryString();

        // Tab counters (ignoring the funnel filters, but never the withdrawn ones).
        $base = Applicant::query()->forBranchUser()->whereNotIn('status_code', $withdrawnStatuses);
        $typeCounts = [
            Applicant::TYPE_SKILLED => (clone $base)->ofType(Applicant::TYPE_SKILLED)->count(),
            Applicant::TYPE_HOUSEHOLD => (clone $base)->ofType(Applicant::TYPE_HOUSEHOLD)->count(),
            'all' => (clone $base)->count(),
        ];

        // Card 6af82438: PROFESSIONAL tab, FINAS and CSDI only.
        if (Applicant::hasProfessionalTab(auth()->user()->agency_id ?? null)) {
            $typeCounts[Applicant::TYPE_PROFESSIONAL] = (clone $base)->ofType(Applicant::TYPE_PROFESSIONAL)->count();
        }

        $positions = Position::orderBy('name')->get(['id', 'name']);

        // Drives the "Clear" links and the "N filters" badge on the advanced
        // panel, so both stay honest about what is actually applied.
        $filtersActive = $this->hasActiveApplicantFilters($request);
        $activeFilterCount = $this->countActiveApplicantFilters($request);

        return view('applicants.index', compact('applicants', 'statusCodes', 'statusCounts', 'employers', 'countries', 'branches', 'positions', 'tableColumns', 'type', 'typeCounts', 'filtersActive', 'activeFilterCount'));
    }

    /**
     * Withdrawn & Repat tab — applicants whose status is Cancel (38),
     * Backout (50), or Repatriated (35). Same list/filters as index()
     * but restricted to those three statuses.
     */
    public function withdrawn(Request $request)
    {
        // (Mjolnir "Backout, Repat Module" 2026-10-06) Restricted to Admin and
        // Accounting users only.
        abort_unless(auth()->user()->canViewBackoutRepat(), 403, 'This folder is restricted to Admin and Accounting.');

        $withdrawnStatuses = [35, 38, 50]; // Repatriated, Cancel, Backout

        $query = Applicant::with(['statusCode', 'position', 'agent', 'branch', 'contractRecords'])
            ->forBranchUser()
            ->whereIn('status_code', $withdrawnStatuses);

        // All filters live in applyApplicantFilters() (card 6b07df0b).
        $type = $this->applyApplicantFilters($query, $request, 'list');

        $statusCodes = StatusCode::whereIn('code', $withdrawnStatuses)->orderBy('sort_order')->get();

        // Get status counts for the three statuses, scoped to the active type
        // tab so chip counts match the rows they open.
        $statusCountQuery = Applicant::query()
            ->forBranchUser()
            ->selectRaw('status_code, count(*) as total')
            ->whereIn('status_code', $withdrawnStatuses)
            ->whereNotNull('status_code');
        if ($type !== 'all') {
            $statusCountQuery->ofType($type);
        }
        $statusCounts = $statusCountQuery->groupBy('status_code')->pluck('total', 'status_code');

        $employers = Employer::orderBy('name')->get(['id', 'name']);
        $countries = Country::orderBy('name')->get(['id', 'name']);
        $branchQuery = Branch::where('agency_id', resolve_agency_id())->orderBy('name');
        if (auth()->user()->isBranchLocked()) {
            $branchQuery->where('id', auth()->user()->branch_id);
        }
        $branches = $branchQuery->get(['id', 'name']);

        // withQueryString(): see index() — keep the active tab/filters when
        // changing page (Toybits report 2026-10-09). 50/page per the
        // APPLICANTS MODULE card (2026-10-13).
        // id is the tiebreaker, and it has to be here, not just in the feed:
        // offset pagination over rows that share a created_at can otherwise
        // repeat or skip a row at a page boundary (caught in QA 2026-11-26 —
        // one applicant appeared on both page 1 and page 2).
        $applicants = $query->orderBy('created_at', 'desc')->orderBy('id', 'desc')
            ->paginate(print_per_page(50))->withQueryString();

        $base = Applicant::query()->forBranchUser()->whereIn('status_code', $withdrawnStatuses);
        $typeCounts = [
            Applicant::TYPE_SKILLED => (clone $base)->ofType(Applicant::TYPE_SKILLED)->count(),
            Applicant::TYPE_HOUSEHOLD => (clone $base)->ofType(Applicant::TYPE_HOUSEHOLD)->count(),
            'all' => (clone $base)->count(),
        ];

        // Card 6af82438: PROFESSIONAL tab, FINAS and CSDI only.
        if (Applicant::hasProfessionalTab(auth()->user()->agency_id ?? null)) {
            $typeCounts[Applicant::TYPE_PROFESSIONAL] = (clone $base)->ofType(Applicant::TYPE_PROFESSIONAL)->count();
        }

        $positions = Position::orderBy('name')->get(['id', 'name']);

        $filtersActive = $this->hasActiveApplicantFilters($request);
        $activeFilterCount = $this->countActiveApplicantFilters($request);

        return view('applicants.withdrawn', compact('applicants', 'statusCodes', 'statusCounts', 'employers', 'countries', 'branches', 'positions', 'type', 'typeCounts', 'filtersActive', 'activeFilterCount'));
    }

    /**
     * Live duplicate check for the Add Applicant form (AJAX).
     * Mirrors the store() guard so the warning can appear as the user types.
     */
    public function checkDuplicates(Request $request): JsonResponse
    {
        $agencyId = $this->resolveAgencyId();
        if (! $agencyId) {
            return response()->json(['count' => 0, 'duplicates' => []]);
        }

        $duplicates = ApplicantDuplicateChecker::find(
            $agencyId,
            $request->all(),
            $request->integer('exclude_id') ?: null
        );

        return response()->json([
            'count' => $duplicates->count(),
            'duplicates' => $this->duplicatePayload($duplicates),
        ]);
    }

    /** Shape duplicate matches for views / JSON. */
    private function duplicatePayload($duplicates): array
    {
        $fraOptions = app_fra_options();

        return $duplicates->map(function ($m) use ($fraOptions) {
            $a = $m['applicant'];
            $fra = $a->fra;
            $fraLabel = $fra ? ($fraOptions[$fra] ?? ucfirst((string) $fra)) : '—';

            // What the client asked to see in the warning (LANDAS card
            // 6af02dd56cff0b42b7c91ee3): Name, Contact#, Gender, Age, Branch,
            // Agent, Position, Country, FRA Status.
            return [
                'id' => $a->id,
                'applicant_no' => $a->applicant_no,
                'name' => $a->full_name ?: trim($a->first_name.' '.$a->last_name),
                'contact' => $a->contact ?: '—',
                'gender' => $a->gender ?: '—',
                'age' => $a->age !== null ? (string) $a->age : '—',
                'branch' => optional($a->branch)->name ?: '—',
                'agent' => optional($a->agent)->name ?: '—',
                'position' => optional($a->position)->name ?: '—',
                'country' => optional($a->country)->name ?: '—',
                'fra' => $fraLabel,
                'status' => optional($a->statusCode)->label ?? ($a->status ?: '—'),
                'created_at' => optional($a->created_at)->format('M d, Y'),
                'url' => route('applicants.show', $a),
                'reasons' => $m['reasons'],
            ];
        })->values()->all();
    }

    public function create()
    {
        $defaults = app_applicant_form_defaults();
        $agencyId = resolve_agency_id();

        // Positions and statuses always show the FULL list on the Add Applicant form.
        // (Per Mjolnir "For Fixing" card: restricting to only the agency's newly-added
        // options caused "Data Missing" — users expected all options available.)
        $positions = Position::orderBy('name')->get();
        $statusCodes = StatusCode::orderBy('sort_order')->get();

        $nationalities = Nationality::orderBy('name')->get();
        $religions = Religion::orderBy('name')->get();
        $civilStatuses = CivilStatus::orderBy('name')->get();

        // Canonical sources + any the agency added in Settings ("Add source").
        $sources = $this->configuredSources($defaults);
        $branches = $this->assignableBranches();
        $agents = $this->assignableAgents();

        // (PI card) Skills & Languages restricted to the Settings-configured lists.
        $skills = Skill::orderBy('name')->get();
        $languages = Language::orderBy('name')->get();

        // (Branch feature) Branch dropdown default: the logged-in branch user's
        // own branch; null for agency admins (they pick freely).
        $defaultBranchId = $this->defaultBranchId();

        return view('applicants.create', compact(
            'positions', 'statusCodes', 'nationalities', 'religions', 'civilStatuses',
            'sources', 'branches', 'agents', 'defaults', 'skills', 'languages', 'defaultBranchId'
        ));
    }

    public function store(Request $request)
    {
        $this->validateCustomFields($request, 'Applicant');

        $validated = $request->validate([
            // U+FFFD is the replacement character left when a Windows-1252
            // file is read as UTF-8 — every Ñ becomes it. It is invisible in a
            // list but breaks exact-name matching in the Previous Payment
            // importer, so refuse it at the door. (Card 404, 2026-12-02.)
            'first_name' => ['required','string','max:255', new \App\Rules\NoBrokenCharacter('First Name')],
            'last_name' => ['required','string','max:255', new \App\Rules\NoBrokenCharacter('Last Name')],
            'middle_name' => ['nullable','string','max:255', new \App\Rules\NoBrokenCharacter('Middle Name')],
            'suffix' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'contact' => 'nullable|string|max:50',
            'gender' => 'nullable|string|max:20',
            'has_passport' => 'nullable|string|in:with,without',
            'education_level' => 'nullable|string|in:high_school,vocational,bachelor,master',
            'passport_no' => 'nullable|string|max:50',
            'passport_issue_date' => 'nullable|date',
            'passport_expiry_date' => 'nullable|date|after:passport_issue_date',
            'passport_place_of_issue' => 'nullable|string|max:255',
            'civil_status_id' => ['nullable', 'integer', 'exists:civil_statuses,id'],
            'nationality_id' => ['nullable', 'integer', 'exists:nationalities,id'],
            'religion_id' => ['nullable', 'integer', 'exists:religions,id'],
            'mother_name' => 'nullable|string|max:255',
            'mother_occupation' => 'nullable|string|max:255',
            'father_name' => 'nullable|string|max:255',
            'father_occupation' => 'nullable|string|max:255',
            'skills' => 'nullable|array',
            'skills.*' => 'nullable|string|max:255|exists:skills,name',
            'languages' => 'nullable|array',
            'languages.*' => 'nullable|string|max:255|exists:languages,name',
            'birthdate' => 'nullable|date',
            'address' => 'nullable|string',
            'remarks' => 'nullable|string',
            'source' => 'nullable|string|max:255',
            'firstimer_type' => ['nullable', 'string', Rule::in(['firstimer', 'ex-abroad'])],
            'applicant_type' => ['nullable', 'string', Rule::in(Applicant::types())],
            'country_id' => 'nullable|integer|exists:countries,id',
            'position_id' => 'nullable|integer|exists:positions,id',
            'expected_salary' => 'nullable|numeric|min:0',
            'expected_salary_currency' => ['nullable', 'string', Rule::in(\App\Support\Currencies::codes())],
            'employer_id' => 'nullable|integer|exists:employers,id',
            'agent_id' => ['nullable', 'integer', 'exists:agents,id', function ($attribute, $value, $fail) use ($request) {
                if (blank($value)) {
                    return;
                }
                // When Source = Branch and an agent is selected, the agent must
                // belong to the selected branch (prevents cross-branch assignment).
                if ($request->input('source') === 'Branch' && $request->filled('branch_id')) {
                    $agent = Agent::find($value);
                    if (! $agent || (int) $agent->branch_id !== (int) $request->input('branch_id')) {
                        $fail('The selected agent does not belong to the selected branch.');
                    }
                }
            }],
            'branch_id' => 'nullable|integer|exists:branches,id',
            'branch' => 'nullable|string|max:255',
            'encoder' => 'nullable|string|max:255',
            'contract' => 'nullable|file|mimes:pdf,doc,docx,jpg,jpeg,png',
            'contract_received_date' => 'nullable|date',
            'status_code' => 'nullable|integer|exists:status_codes,code',
            'photo' => 'nullable|mimes:jpg,jpeg,png,JPG,JPEG,PNG',
            'full_body_photo' => 'nullable|mimes:jpg,jpeg,png,JPG,JPEG,PNG',
        ]);

        $validated['status_code'] = $validated['status_code'] ?? 0; // Default: Pending if not provided
        $validated['applicant_type'] = $validated['applicant_type'] ?? Applicant::TYPE_SKILLED;

        // (Branch feature) Enforce branch ownership on create: a branch account
        // may only create applicants in its own branch. If omitted, default to
        // the logged-in branch user's branch.
        $this->applyBranchDefaults($validated);

        // Handle photo upload
        if ($request->hasFile('photo')) {
            $validated['photo'] = resize_and_save_photo($request->file('photo'));
        }
        if ($request->hasFile('full_body_photo')) {
            $validated['full_body_photo'] = resize_and_save_photo($request->file('full_body_photo'), 'applicant-full-body-photos', 1024);
        }

        if ($request->hasFile('contract')) {
            $validated['contract'] = $request->file('contract')->store('contracts', 'public');
        }

        $validated['agency_id'] = $this->resolveAgencyId();
        if (! $validated['agency_id']) {
            return back()->withErrors(['agency' => 'No agency context. Please log in with an agency account to add applicants.'])->withInput();
        }

        // Encoder is auto-derived (stored in DB, not editable by users) and
        // created_by uses Laravel's default convention (auth user id).
        // Name only — no date/time suffix (Cyd 2026-08-16).
        $validated['encoder'] = $validated['encoder'] ?? auth()->user()->name;
        $validated['created_by'] = auth()->id();

        // Duplicate guard (Cyd 2026-09-26): if this applicant looks like one we
        // already have, bounce back with the matches and let the user confirm.
        // The form resubmits with confirm_duplicate=1 to proceed.
        if (! $request->boolean('confirm_duplicate')) {
            $duplicates = ApplicantDuplicateChecker::find($validated['agency_id'], array_merge($request->all(), [
                'birthdate'  => $request->input('birthdate', $validated['birthdate'] ?? null),
                'passport_no' => $request->input('passport_no'),
            ]));

            if ($duplicates->isNotEmpty()) {
                return back()
                    ->withInput()
                    ->with('duplicate_applicants', $this->duplicatePayload($duplicates))
                    ->withErrors([
                        'duplicate' => 'Possible duplicate applicant found. Review the existing record(s), then click "Create anyway" if this is a different person.',
                    ]);
            }
        }

        $applicant = Applicant::create($validated);

        $this->syncPassport($request, $applicant);

        $applicant->syncCustomFields($request->all());
        $this->syncSkillsLanguages($applicant);

        return redirect()->route('applicants.index')
            ->with('success', 'Applicant created successfully.');
    }

    // ---------------------------------------------------------------------
    // Bulk CSV upload (page, template download, import)
    // ---------------------------------------------------------------------

    /**
     * Bulk upload page: explains the flow, offers the template download and
     * the CSV upload form.
     */
    public function bulkUpload()
    {
        $agencyId = resolve_agency_id();

        // Reference lists so staff can type exact names and avoid row errors.
        $statusCodes = StatusCode::orderBy('sort_order')->get();
        $agents = $this->assignableAgents();
        $branches = $this->assignableBranches();
        $employers = Employer::where('agency_id', $agencyId)->orderBy('name')->get(['id', 'name']);
        $positions = Position::orderBy('name')->get(['id', 'name']);
        $nationalities = Nationality::orderBy('name')->get(['id', 'name']);
        $religions = Religion::orderBy('name')->get(['id', 'name']);
        $civilStatuses = CivilStatus::orderBy('name')->get(['id', 'name']);
        $countries = Country::orderBy('name')->get(['id', 'name']);

        return view('applicants.bulk', compact(
            'statusCodes', 'agents', 'branches', 'employers', 'positions',
            'nationalities', 'religions', 'civilStatuses', 'countries'
        ));
    }

    /**
     * Download the bulk import CSV template. Includes two SAMPLE rows (with
     * different statuses) so users can follow the exact format.
     */
    public function bulkTemplate()
    {
        $statusLabels = StatusCode::orderBy('sort_order')->pluck('label')->take(2);
        $sampleStatus1 = $statusLabels[0] ?? 'Pending';
        $sampleStatus2 = $statusLabels[1] ?? 'For Interview';

        // Toybits 2026-10-14 (Cyd/Gulf) — added Age + Experience
        // (Firstimer / Ex-Abroad) to the template, alongside Date Applied.
        $headers = [
            'First Name', 'Middle Name', 'Last Name', 'Suffix', 'Gender', 'Birthdate', 'Age',
            'Contact', 'Email', 'Address', 'Nationality', 'Religion', 'Civil Status',
            'Experience (Firstimer / Ex-Abroad)',
            'Country', 'Position', 'Employer', agent_header('Agent'), 'Branch', 'Source', 'Status', 'Remarks',
            'Date Applied', 'Passport #', 'Date Issued', 'Place Issued', 'Expiration',
        ];

        $sampleRows = [
            [
                'Juan', 'P.', 'Dela Cruz', '', 'Male', '1995-03-14', '31', '09171234567',
                'juan.sample@email.com', '123 Sample St, Manila', 'Filipino', 'Christian', 'Single',
                'Firstimer',
                'Saudi Arabia', 'Caregiver', '', '', '', 'Walk-in', $sampleStatus1,
                'SAMPLE ROW - replace with real data then delete',
                '2026-09-15', 'P1234567A', '2021-05-10', 'DFA Manila', '2031-05-09',
            ],
            [
                'Maria', 'S.', 'Santos', '', 'Female', '1990-07-22', '36', '09179876543',
                'maria.sample@email.com', '456 Another St, Cebu City', 'Filipino', 'Christian', 'Married',
                'Ex-Abroad',
                'UAE', 'Chef', '', '', '', 'Facebook', $sampleStatus2,
                'SAMPLE ROW - replace with real data then delete',
                '2026-09-20', '', '', '', '',
            ],
        ];

        $callback = function () use ($headers, $sampleRows) {
            $file = fopen('php://output', 'w');

            // UTF-8 BOM for Excel compatibility
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($file, $headers);

            foreach ($sampleRows as $row) {
                fputcsv($file, $row);
            }

            fclose($file);
        };

        return Response::stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename=applicants_bulk_template.csv',
        ]);
    }

    /**
     * Parse the uploaded CSV, validate EVERY row first, and only then insert.
     * Any row error aborts the whole import and reports each bad row (with its
     * CSV line number) so the file can be fixed and re-uploaded.
     *
     * Matching is deliberately case/space-insensitive: lookups (agent, branch,
     * employer, status, etc.) are resolved on a trimmed + lowercased key, so
     * "PENDING" or "For  Interview " never fail because of casing/spacing.
     */
    public function bulkImport(Request $request)
    {
        $agencyId = $this->resolveAgencyId();
        if (! $agencyId) {
            return back()->withErrors(['csv_file' => 'No agency context. Please log in with an agency account to import applicants.']);
        }

        $request->validate([
            'csv_file' => ['required', 'file', 'mimes:csv,txt', 'max:5120'],
        ]);

        $file = $request->file('csv_file');
        $rows = $this->parseBulkCsv($file->getRealPath());
        if (is_string($rows)) {
            // parse error (bad file / missing required headers / too many rows)
            return back()->withErrors(['csv_file' => $rows]);
        }

        $user = auth()->user();
        $branchLocked = $user && $user->isBranchLocked();
        $lastBranchRaw = '';
        $inheritedBranchRows = 0;
        $norm = fn ($v) => mb_strtolower(preg_replace('/\s+/', ' ', trim((string) $v)));

        // ---- Preload lookup maps (name-key => id), scoped for this user ----
        $agentOptions = $this->assignableAgents()->load('branch:id,name');
        $branchOptions = $this->assignableBranches();
        $employerOptions = Employer::where('agency_id', $agencyId)->get();

        $nameMap = function ($collection) use ($norm) {
            $map = [];
            foreach ($collection as $item) {
                $key = $norm($item->name);
                if ($key !== '' && ! array_key_exists($key, $map)) {
                    $map[$key] = $item;
                }
            }

            return $map;
        };

        $agentMap = $nameMap($agentOptions);
        $branchMap = $nameMap($branchOptions);
        $employerMap = $nameMap($employerOptions);
        $nationalityMap = $nameMap(Nationality::all());
        $religionMap = $nameMap(Religion::all());
        $civilStatusMap = $nameMap(CivilStatus::all());
        $countryMap = $nameMap(Country::all());
        $positionMap = $nameMap(Position::all());
        // Type is captured at upload time (same rule as the create form), so
        // bulk rows no longer land with applicant_type = NULL and drift
        // between tabs when a position is re-categorised.
        // (Toybits filtering fix, 2026-10-22.)
        $householdPositionIds = Position::household()->pluck('id')->all();
        $professionalPositionIds = Position::professional()->pluck('id')->all();

        $statusByLabel = [];
        $statusByCode = [];
        foreach (StatusCode::all() as $sc) {
            $statusByLabel[$norm($sc->label)] = (int) $sc->code;
            $statusByCode[$norm((string) $sc->code)] = (int) $sc->code;
        }

        $errors = [];
        $validatedRows = [];
        $seenInFile = []; // normalised name+birthdate => CSV line number
        $maxRows = 2000;

        foreach ($rows as $row) {
            $line = $row['line'];
            $d = $row['data'];
            $rowErrors = [];

            $first = trim((string) ($d['first_name'] ?? ''));
            $last = trim((string) ($d['last_name'] ?? ''));
            if ($first === '' && $last === '') {
                // Fully blank CSV lines are already dropped by the parser, so a
                // row reaching here that still has NO name is a broken data row
                // (e.g. shifted columns), not a blank line. Flag it instead of
                // skipping silently — otherwise a file with junk rows still
                // reports success and imports the rest. (Toybits 2026-10-15, Cyd/Gulf.)
                $errors[] = [
                    'line' => $line,
                    'errors' => ['Row has no name — First Name and Last Name are both empty. Fix the row or delete it, then upload again.'],
                ];
                continue;
            }

            // ---- Plain fields ----
            if ($first === '') {
                $rowErrors[] = 'First Name is required.';
            } elseif (mb_strlen($first) > 255) {
                $rowErrors[] = 'First Name is too long (max 255).';
            }
            if ($last === '') {
                $rowErrors[] = 'Last Name is required.';
            } elseif (mb_strlen($last) > 255) {
                $rowErrors[] = 'Last Name is too long (max 255).';
            }

            $middle = trim((string) ($d['middle_name'] ?? ''));
            $suffix = trim((string) ($d['suffix'] ?? ''));
            // Measured 2026-12-02: 119 applicant names carried U+FFFD where a
            // "Ñ" belongs — a Windows-1252 file read as UTF-8 turns every Ñ
            // into the replacement character. The damage is silent: the name
            // looks plausible in a list, but the Previous Payment importer
            // matches names by exact string and lowercases without folding
            // accents, so "PARRE\u{FFFD}AS" can never match a CSV row reading
            // "PARREÑAS". Reject the row and name the field and the fix.
            foreach (['First Name' => $first, 'Middle Name' => $middle, 'Last Name' => $last] as $fieldLabel => $fieldValue) {
                if ($fieldValue !== '' && preg_match('/\x{FFFD}/u', $fieldValue)) {
                    $rowErrors[] = "{$fieldLabel} '{$fieldValue}' contains a broken character (U+FFFD). "
                        . 'Re-save the file as UTF-8; a lost Ñ should be typed as Ñ.';
                }
            }
            $gender = trim((string) ($d['gender'] ?? ''));
            $email = mb_strtolower(trim((string) ($d['email'] ?? '')));
            $contact = trim((string) ($d['contact'] ?? ''));
            $address = trim((string) ($d['address'] ?? ''));
            $remarks = trim((string) ($d['remarks'] ?? ''));
            $source = trim((string) ($d['source'] ?? ''));

            // ---- Experience (Firstimer / Ex-Abroad) — maps to firstimer_type
            // (Toybits 2026-10-14, Cyd/Gulf). Case/space/punctuation-insensitive. ----
            $firstimerType = null;
            $expRaw = trim((string) ($d['firstimer_type'] ?? ''));
            if ($expRaw !== '') {
                $expKey = preg_replace('/[^a-z0-9]+/', '', mb_strtolower($expRaw));
                $firstimerType = match ($expKey) {
                    'firstimer', 'firsttimer', '1sttimer', 'firstime', 'firsttime', 'new', 'newbie', 'firstimerapplicant' => 'firstimer',
                    'exabroad', 'ex', 'formerofw', 'ofw', 'exabroadofw', 'exabroadworker' => 'ex-abroad',
                    default => null,
                };
                if ($firstimerType === null) {
                    $rowErrors[] = "Experience '{$expRaw}' not recognized. Use \"Firstimer\" or \"Ex-Abroad\".";
                }
            }

            if (mb_strlen($middle) > 255) {
                $rowErrors[] = 'Middle Name is too long (max 255).';
            }
            if (mb_strlen($suffix) > 50) {
                $rowErrors[] = 'Suffix is too long (max 50).';
            }
            if (mb_strlen($gender) > 20) {
                $rowErrors[] = 'Gender is too long (max 20).';
            } elseif ($gender !== '') {
                $gender = ucfirst(mb_strtolower($gender)); // Male / Female / etc.
            }
            if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $rowErrors[] = "Email '{$email}' is not a valid email address.";
            }
            if (mb_strlen($contact) > 50) {
                $rowErrors[] = 'Contact is too long (max 50).';
            }

            // ---- Birthdate (flexible formats; stored as Y-m-d) ----
            $birthdate = null;
            $birthRaw = trim((string) ($d['birthdate'] ?? ''));
            if ($birthRaw !== '') {
                try {
                    $birthdate = Carbon::parse($birthRaw)->format('Y-m-d');
                } catch (\Throwable $e) {
                    $rowErrors[] = "Birthdate '{$birthRaw}' is not a valid date.";
                }
            }

            // ---- Age (optional). The applicants table has no age column —
            // Age is always derived from Birthdate (Browse Applicants). When the
            // file supplies only Age (no Birthdate), we approximate the birthdate
            // so the Age column still shows. (Toybits 2026-10-14, Cyd/Gulf) ----
            $age = null;
            $ageRaw = trim((string) ($d['age'] ?? ''));
            if ($ageRaw !== '') {
                if (! preg_match('/^\d{1,3}$/', $ageRaw)) {
                    $rowErrors[] = "Age '{$ageRaw}' is not a valid number.";
                } elseif ((int) $ageRaw < 1 || (int) $ageRaw > 120) {
                    $rowErrors[] = "Age '{$ageRaw}' is out of range (1-120).";
                } else {
                    $age = (int) $ageRaw;
                }
            }
            if ($birthRaw === '' && $age !== null) {
                // Birthday unknown — anchor to today, age years back.
                $birthdate = Carbon::now()->subYears($age)->format('Y-m-d');
            }

            // ---- Date Applied (optional; maps to the applicant's "Date Applied",
            // i.e. created_at shown in Browse Applicants) — Toybits 2026-10-06 ----
            $dateApplied = null;
            $dateAppliedRaw = trim((string) ($d['date_applied'] ?? ''));
            if ($dateAppliedRaw !== '') {
                try {
                    $dateApplied = Carbon::parse($dateAppliedRaw)->format('Y-m-d');
                } catch (\Throwable $e) {
                    $rowErrors[] = "Date Applied '{$dateAppliedRaw}' is not a valid date.";
                }
            }

            // ---- Passport details (optional) — Toybits 2026-10-06 ----
            $passportNo = trim((string) ($d['passport_no'] ?? ''));
            $passportIssue = null;
            $passportIssueRaw = trim((string) ($d['passport_issue_date'] ?? ''));
            if ($passportIssueRaw !== '') {
                try {
                    $passportIssue = Carbon::parse($passportIssueRaw)->format('Y-m-d');
                } catch (\Throwable $e) {
                    $rowErrors[] = "Date Issued '{$passportIssueRaw}' is not a valid date.";
                }
            }
            $passportExpiry = null;
            $passportExpiryRaw = trim((string) ($d['passport_expiry_date'] ?? ''));
            if ($passportExpiryRaw !== '') {
                try {
                    $passportExpiry = Carbon::parse($passportExpiryRaw)->format('Y-m-d');
                } catch (\Throwable $e) {
                    $rowErrors[] = "Expiration '{$passportExpiryRaw}' is not a valid date.";
                }
            }
            $passportPlace = trim((string) ($d['passport_place_of_issue'] ?? ''));
            if (mb_strlen($passportNo) > 50) {
                $rowErrors[] = 'Passport # is too long (max 50).';
            }
            if (mb_strlen($passportPlace) > 255) {
                $rowErrors[] = 'Place Issued is too long (max 255).';
            }
            if ($passportIssue && $passportExpiry && $passportExpiry <= $passportIssue) {
                $rowErrors[] = 'Expiration must be after Date Issued.';
            }

            // ---- Lookup-by-name columns ----
            $resolve = function ($raw, $map, string $label) use ($norm, &$rowErrors) {
                $raw = trim((string) $raw);
                if ($raw === '') {
                    return null;
                }
                $item = $map[$norm($raw)] ?? null;
                if (! $item) {
                    $available = collect(array_keys($map))->take(6)->map(fn ($k) => ucwords($k))->implode(', ');
                    $rowErrors[] = "{$label} '{$raw}' not found.".($available !== '' ? " Available: {$available}" : '');

                    return null;
                }

                return $item->id;
            };

            $nationalityId = $resolve($d['nationality'] ?? '', $nationalityMap, 'Nationality');
            $religionId = $resolve($d['religion'] ?? '', $religionMap, 'Religion');
            $civilStatusId = $resolve($d['civil_status'] ?? '', $civilStatusMap, 'Civil Status');
            $countryId = $resolve($d['country'] ?? '', $countryMap, 'Country');
            $positionId = $resolve($d['position'] ?? '', $positionMap, 'Position');
            $employerId = $resolve($d['employer'] ?? '', $employerMap, 'Employer');
            $agentId = $resolve($d['agent'] ?? '', $agentMap, 'Agent');

            // ---- Branch (respects branch-locked accounts) ----
            // Excel merged cells export the branch only on the first row of the
            // group, leaving the rest blank. Carry the last non-blank Branch
            // value down so those rows keep their branch instead of silently
            // importing with none. (Cyd 2026-11-02)
            $branchId = null;
            $branchRaw = trim((string) ($d['branch'] ?? ''));
            if ($branchRaw === '' && $lastBranchRaw !== '') {
                $branchRaw = $lastBranchRaw;
                $inheritedBranchRows++;
            } elseif ($branchRaw !== '') {
                $lastBranchRaw = $branchRaw;
            }
            if ($branchRaw !== '') {
                $branch = $branchMap[$norm($branchRaw)] ?? null;
                if (! $branch) {
                    $available = collect(array_keys($branchMap))->take(6)->map(fn ($k) => ucwords($k))->implode(', ');
                    $rowErrors[] = "Branch '{$branchRaw}' not found.".($available !== '' ? " Available: {$available}" : '');
                } else {
                    $branchId = $branch->id;
                    if ($branchLocked && (int) $branchId !== (int) $user->branch_id) {
                        $rowErrors[] = 'You can only assign applicants to your own branch.';
                    }
                }
            } elseif ($branchLocked) {
                $branchId = $user->branch_id; // default to own branch
            }

            // Mirror the create-form rule: Source = Branch requires the agent
            // to belong to the chosen branch.
            if ($norm($source) === 'branch' && $agentId && $branchId) {
                $agent = $agentMap[$norm(trim((string) ($d['agent'] ?? '')))] ?? null;
                if ($agent && $agent->branch_id && (int) $agent->branch_id !== (int) $branchId) {
                    $rowErrors[] = 'The selected agent does not belong to the selected branch.';
                }
            }

            // ---- Status (label OR code; case/space-insensitive) ----
            $statusCode = 0; // default Pending, mirrors single-create
            $statusRaw = trim((string) ($d['status'] ?? ''));
            if ($statusRaw !== '') {
                $key = $norm($statusRaw);
                if (isset($statusByCode[$key])) {
                    $statusCode = $statusByCode[$key];
                } elseif (isset($statusByLabel[$key])) {
                    $statusCode = $statusByLabel[$key];
                } else {
                    $rowErrors[] = "Status '{$statusRaw}' not found. Use a status label (e.g. Pending, For Interview) or its code number.";
                }
            }

            // ---- Duplicate detection (Cyd 2026-09-26) ----
            // Flag rows that look like an applicant we already have. Only run
            // once the row is otherwise valid so the message is useful.
            // (Toybits 2026-11-07) Rows used to be compared only against the
            // database, never against each other — a Gulf file that listed the
            // same applicant 9 times imported all 9 copies (671 rows for 286
            // people, 07-11 07:02). Catch repeats inside the same upload.
            if (empty($rowErrors)) {
                // Key on the full identity so repeat listings of the same person
                // are caught (middle name and suffix were previously ignored,
                // so the same name with/without a middle name slipped through).
                $fileKey = $norm($first).'|'.$norm($middle).'|'.$norm($last).'|'.$norm($suffix).'|'.($birthdate ?: '');
                if (isset($seenInFile[$fileKey])) {
                    $rowErrors[] = "Duplicate of line {$seenInFile[$fileKey]} in this same file — this applicant is listed more than once. Delete the extra row(s) and upload again.";
                } else {
                    $seenInFile[$fileKey] = $line;
                }
            }

            if (empty($rowErrors)) {
                $dupes = ApplicantDuplicateChecker::find($agencyId, [
                    'first_name' => $first,
                    'middle_name' => $middle,
                    'last_name' => $last,
                    'email' => $email,
                    'contact' => $contact,
                    'birthdate' => $birthdate,
                ]);
                if ($dupes->isNotEmpty()) {
                    $names = $dupes->take(3)->map(fn ($m) => trim($m['applicant']->first_name.' '.$m['applicant']->last_name).' (#'.$m['applicant']->applicant_no.')')->implode('; ');
                    $reasons = $dupes->take(3)->pluck('reasons')->flatten()->unique()->take(3)->implode('; ');
                    $rowErrors[] = "Possible duplicate of existing applicant: {$names}".($reasons !== '' ? " ({$reasons})" : '').'. Remove this row, or confirm it is a different person (create it manually instead of uploading).';
                }
            }

            if (! empty($rowErrors)) {
                $errors[] = ['line' => $line, 'errors' => $rowErrors];
                continue;
            }

            $validatedRows[] = [
                'first_name' => $first,
                'middle_name' => $middle !== '' ? $middle : null,
                'last_name' => $last,
                'suffix' => $suffix !== '' ? $suffix : null,
                'gender' => $gender !== '' ? $gender : null,
                'birthdate' => $birthdate,
                'contact' => $contact !== '' ? $contact : null,
                'email' => $email !== '' ? $email : null,
                'address' => $address !== '' ? $address : null,
                'remarks' => $remarks !== '' ? $remarks : null,
                'source' => $source !== '' ? $source : null,
                'firstimer_type' => $firstimerType,
                'nationality_id' => $nationalityId,
                'religion_id' => $religionId,
                'civil_status_id' => $civilStatusId,
                'country_id' => $countryId,
                'position_id' => $positionId,
                'applicant_type' => ($positionId && in_array((int) $positionId, $householdPositionIds, true))
                    ? Applicant::TYPE_HOUSEHOLD
                    : (($positionId && in_array((int) $positionId, $professionalPositionIds, true))
                        ? Applicant::TYPE_PROFESSIONAL
                        : Applicant::TYPE_SKILLED),
                'employer_id' => $employerId,
                'agent_id' => $agentId,
                'branch_id' => $branchId,
                'status_code' => $statusCode,
                'has_passport' => $passportNo !== '' ? 'with' : null,
                // Non-column payloads handled after Applicant::create().
                '_date_applied' => $dateApplied,
                '_passport' => ($passportNo !== '' || $passportIssue || $passportExpiry || $passportPlace !== '')
                    ? [
                        'passport_no' => $passportNo !== '' ? $passportNo : null,
                        'issue_date' => $passportIssue,
                        'expiry_date' => $passportExpiry,
                        'place_of_issue' => $passportPlace !== '' ? $passportPlace : null,
                    ]
                    : null,
            ];
        }

        if (count($validatedRows) > $maxRows) {
            return back()->withErrors(['csv_file' => "Too many rows: the file has more than {$maxRows} applicant rows. Split it into smaller files."]);
        }

        if (! empty($errors)) {
            return back()->with('bulk_errors', $errors)->withInput();
        }

        // ---- All rows valid: insert in one transaction ----
        $count = count($validatedRows);
        DB::transaction(function () use ($validatedRows, $agencyId) {
            foreach ($validatedRows as $data) {
                $passport = $data['_passport'] ?? null;
                $dateApplied = $data['_date_applied'] ?? null;
                unset($data['_passport'], $data['_date_applied']);

                $data['agency_id'] = $agencyId;
                $data['encoder'] = auth()->user()->name; // name only, no date suffix (matches store())
                $data['created_by'] = auth()->id();

                $applicant = Applicant::create($data);

                // Date Applied is the applicant's created_at (Browse Applicants column).
                if ($dateApplied) {
                    $applicant->created_at = Carbon::parse($dateApplied)->startOfDay();
                    $applicant->saveQuietly();
                }

                // Passport sub-record (mirrors syncPassport() on the create form).
                if ($passport) {
                    $applicant->passport()->create(array_merge($passport, [
                        'agency_id' => $agencyId,
                    ]));
                }
            }
        });

        SensitiveActionLogger::log(
            'bulk_applicant_import',
            subject: null,
            description: auth()->user()->name." bulk-imported {$count} applicants via CSV.",
            metadata: ['count' => $count],
            agencyId: $agencyId,
        );

        return redirect()->route('applicants.index')
            ->with('success', "Bulk upload complete: {$count} applicant(s) imported from CSV."
                .($inheritedBranchRows > 0 ? " {$inheritedBranchRows} row(s) had a blank Branch cell and inherited the branch from the row above." : ''));
    }

    /**
     * Read a CSV file into rows keyed by canonical field name.
     *
     * Tolerant parser aimed at real-world Excel round-trips:
     *  - strips UTF-8 BOM, decodes UTF-16 (LE/BE), falls back to Windows-1252
     *  - auto-detects delimiter (comma / semicolon / tab)
     *  - does NOT assume the header is the very first line: leading blank lines
     *    or a stray title row are skipped until a row containing the required
     *    "First Name" / "Last Name" headers is found
     *  - unknown extra columns are ignored
     *
     * @return array|string array of ['line' => int, 'data' => [field => value]] or an error message
     */
    private function parseBulkCsv(string $path)
    {
        $raw = @file_get_contents($path);
        if ($raw === false) {
            return 'Could not read the uploaded file.';
        }

        // ---- Encoding normalization (Excel writes all of these) ----
        if (str_starts_with($raw, "\xFF\xFE")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16LE');
        } elseif (str_starts_with($raw, "\xFE\xFF")) {
            $raw = mb_convert_encoding(substr($raw, 2), 'UTF-8', 'UTF-16BE');
        } elseif (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3); // UTF-8 BOM
        }
        if ($raw !== '' && ! mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        if (trim($raw) === '') {
            return 'The file is empty.';
        }

        // Normalize line endings — Excel for Mac / some exports use a lone CR,
        // which fgetcsv would otherwise read as a single giant row (so the
        // header row is never seen). (Fixed 2026-10-07)
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        // ---- Try each plausible delimiter; the first one that yields a valid
        // header row wins. (Fully re-parsing 2-3 times is fine: files are
        // capped at 2,000 data rows and 5 MB.) ----
        $lastError = null;
        $headerFoundError = null;
        foreach ([',', ';', "\t"] as $delimiter) {
            $result = $this->parseBulkCsvWithDelimiter($raw, $delimiter);
            if (is_array($result)) {
                return $result;
            }

            // A delimiter that *did* recognize the header row but then failed
            // for a concrete reason (no data rows / too many rows) is far more
            // useful than the generic "no header row" from a wrong delimiter —
            // don't let the wrong delimiter's message win. (Fixed 2026-10-07)
            if (! str_starts_with($result, 'No header row found')) {
                $headerFoundError ??= $result;
            }

            $lastError = $result;
        }

        return $headerFoundError ?? $lastError;
    }

    /**
     * @return array|string parsed rows, or an error message for this delimiter
     */
    private function parseBulkCsvWithDelimiter(string $raw, string $delimiter)
    {
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, $raw);
        rewind($handle);

        $parsedRows = [];
        while (($cells = fgetcsv($handle, 0, $delimiter)) !== false) {
            $parsedRows[] = $cells;
        }
        fclose($handle);

        if (empty($parsedRows)) {
            return 'The file has no readable rows.';
        }

        $aliases = $this->bulkHeaderAliases();

        // ---- Find the header row: skip blank lines and stray title lines ----
        $headerIndex = null;
        $fieldByIndex = [];
        $scanLimit = min(count($parsedRows), 30);
        for ($i = 0; $i < $scanLimit; $i++) {
            $cells = $parsedRows[$i];
            if (empty(array_filter(array_map('trim', $cells), fn ($c) => $c !== ''))) {
                continue; // blank line
            }
            $candidate = [];
            foreach ($cells as $idx => $header) {
                $field = $aliases[$this->normKey($header)] ?? null;
                if ($field && ! in_array($field, $candidate, true)) {
                    $candidate[$idx] = $field;
                }
            }
            $fields = array_values($candidate);
            // A row only counts as the header when it names BOTH required columns.
            if (in_array('first_name', $fields, true) && in_array('last_name', $fields, true)) {
                $headerIndex = $i;
                $fieldByIndex = $candidate;
                break;
            }
        }

        if ($headerIndex === null) {
            $firstNonBlank = null;
            foreach (array_slice($parsedRows, 0, 5) as $cells) {
                if (! empty(array_filter(array_map('trim', $cells), fn ($c) => $c !== ''))) {
                    $firstNonBlank = implode(' | ', array_map(fn ($c) => trim((string) $c), $cells));
                    break;
                }
            }
            $preview = mb_substr($firstNonBlank ?? '(empty file)', 0, 160);

            return 'No header row found. The file must have a header row containing "First Name" and "Last Name" columns (use the downloaded template and keep its first row unchanged). What the parser saw first: "'.$preview.'". If you added a title or blank line above the header, remove it, or just re-download the template and fill it in.';
        }

        // ---- Data rows = everything after the header row ----
        $rows = [];
        $line = $headerIndex + 1; // physical CSV line of the header
        $dataLines = 0;
        for ($i = $headerIndex + 1; $i < count($parsedRows); $i++) {
            $line++;
            $cells = $parsedRows[$i];
            $data = [];
            foreach ($fieldByIndex as $idx => $field) {
                $data[$field] = trim((string) ($cells[$idx] ?? ''));
            }
            if (implode('', array_values($data)) === '') {
                continue; // skip blank lines
            }
            $dataLines++;
            if ($dataLines > 2000) {
                return 'Too many rows: the file exceeds 2,000 applicant rows. Split it into smaller files.';
            }
            $rows[] = ['line' => $line, 'data' => $data];
        }

        if (empty($rows)) {
            return 'The file has no data rows below the header.';
        }

        return $rows;
    }

    /**
     * Map normalized header labels to canonical applicant fields.
     *
     * @return array<string, string>
     */
    private function bulkHeaderAliases(): array
    {
        return [
            'firstname' => 'first_name',
            'first' => 'first_name',
            'middlename' => 'middle_name',
            'middle' => 'middle_name',
            'lastname' => 'last_name',
            'last' => 'last_name',
            'suffix' => 'suffix',
            'gender' => 'gender',
            'sex' => 'gender',
            'birthdate' => 'birthdate',
            'dateofbirth' => 'birthdate',
            'dob' => 'birthdate',
            'birthday' => 'birthdate',
            'age' => 'age',
            'yearsold' => 'age',
            'contact' => 'contact',
            'contactno' => 'contact',
            'contactnumber' => 'contact',
            'phone' => 'contact',
            'phonenumber' => 'contact',
            'mobile' => 'contact',
            'cellphone' => 'contact',
            'email' => 'email',
            'emailaddress' => 'email',
            'address' => 'address',
            'homeaddress' => 'address',
            'nationality' => 'nationality',
            'religion' => 'religion',
            'civilstatus' => 'civil_status',
            'maritalstatus' => 'civil_status',
            'country' => 'country',
            'position' => 'position',
            'positionapplied' => 'position',
            'preferredposition' => 'position',
            'employer' => 'employer',
            'company' => 'employer',
            'agent' => 'agent',
            'branch' => 'branch',
            'branchname' => 'branch',
            'source' => 'source',
            'status' => 'status',
            'statuscode' => 'status',
            'remarks' => 'remarks',
            'notes' => 'remarks',
            // Toybits 2026-10-06 — passport + date-applied columns on the template.
            'dateapplied' => 'date_applied',
            'dateofapplication' => 'date_applied',
            'applied' => 'date_applied',
            // Toybits 2026-10-14 (Cyd/Gulf) — Experience = Firstimer / Ex-Abroad,
            // stored on the existing applicants.firstimer_type column.
            'experience' => 'firstimer_type',
            'firstimer' => 'firstimer_type',
            'firsttimer' => 'firstimer_type',
            'firstimerexabroad' => 'firstimer_type',
            'firsttimerorexabroad' => 'firstimer_type',
            'firstimerexabroadtype' => 'firstimer_type',
            'experiencefirstimerexabroad' => 'firstimer_type',
            'experiencefirsttimerorexabroad' => 'firstimer_type',
            'exabroad' => 'firstimer_type',
            'passport' => 'passport_no',
            'passportno' => 'passport_no',
            'passportnumber' => 'passport_no',
            'dateissued' => 'passport_issue_date',
            'issueddate' => 'passport_issue_date',
            'issuedate' => 'passport_issue_date',
            'passportissuedate' => 'passport_issue_date',
            'placeissued' => 'passport_place_of_issue',
            'placeofissue' => 'passport_place_of_issue',
            'passportplaceofissue' => 'passport_place_of_issue',
            'expiration' => 'passport_expiry_date',
            'expirationdate' => 'passport_expiry_date',
            'expiry' => 'passport_expiry_date',
            'expirydate' => 'passport_expiry_date',
            'passportexpiry' => 'passport_expiry_date',
            'passportexpirydate' => 'passport_expiry_date',
            'validuntil' => 'passport_expiry_date',
        ];
    }

    /**
     * Normalize a header label: lowercase, strip non-alphanumerics.
     */
    private function normKey($value): string
    {
        return mb_strtolower(preg_replace('/[^a-z0-9]+/i', '', (string) $value));
    }

    public function show(Applicant $applicant)
    {
        // (Branch feature) A branch account may only view applicants of its own branch.
        $this->authorizeBranchAccess($applicant);

        $applicant->load([
            'statusCode',
            'country',
            'position',
            'passport',
            'education',
            'certificates',
            'requirements',
            'workExperiences',
            'skills',
            'references',
            'salaryRecords',
        ]);

        // Status-tab dropdown: the FULL status list, matching Add/Edit.
        // (Toybits report 2026-08-10: filtering by the agency-configured
        // status_codes hid statuses like Repatriated — the dropdown must be
        // identical to the Add/Edit form, same as positions/statuses there.)
        $allStatuses = StatusCode::orderBy('sort_order')->get();
        $statusCodes = $allStatuses;

        // Status-tab FRA/Employer dropdown: the agency's FRA list (the employers
        // table — FRA portal users are employer-type), same as the edit page.
        // (Toybits report 2026-08-15: the old static No FRA / For FRA / FRA
        // Completed options were wrong — it must list the FRA like Edit.)
        $employers = Employer::where('agency_id', resolve_agency_id())
            ->orderBy('name')
            ->get(['id', 'name']);

        // Settings-sourced dropdowns for the Skills & Language tabs (PI items 4 & 5).
        $skills = Skill::orderBy('name')->get();
        $languages = Language::orderBy('name')->get();

        // Status history for the Status tab (PI item 8): past status_changed
        // activity with the encoder name + timestamp.
        $statusHistory = ActivityLog::with('user')
            ->where('subject_type', Applicant::class)
            ->where('subject_id', $applicant->id)
            ->where('action', 'status_changed')
            ->orderByDesc('id')
            ->get();

        // Status code map (code => model) for the colored Status History tabs.
        $statusCodeMap = $statusCodes->keyBy('code');

        return view('applicants.show', compact(
            'applicant', 'statusCodes', 'employers', 'skills', 'languages', 'statusHistory', 'statusCodeMap'
        ));
    }

    public function edit(Applicant $applicant)
    {
        // (Branch feature) A branch account may only edit applicants of its own branch.
        $this->authorizeBranchAccess($applicant);

        $defaults = app_applicant_form_defaults();
        $agencyId = resolve_agency_id();
        $statusCodes = StatusCode::orderBy('sort_order')->get();

        // Same configurable source list as the Add Applicant form — never a
        // hardcoded list. This keeps Add and Edit in sync so sources like
        // "Branch" (and any agency-enabled source) render and stay selected.
        $sources = $this->configuredSources($defaults);
        $branches = $this->assignableBranches();
        $agents = $this->assignableAgents();

        // (PI card) Same Settings-backed dropdowns as Add Applicant, so Edit is in sync.
        $nationalities = Nationality::orderBy('name')->get();
        $religions = Religion::orderBy('name')->get();
        $civilStatuses = CivilStatus::orderBy('name')->get();

        // (PI card) Skills & Languages restricted to the Settings-configured lists.
        $applicant->load(['skills', 'languages']);
        $skills = Skill::orderBy('name')->get();
        $languages = Language::orderBy('name')->get();

        // (Branch feature) Branch dropdown default: logged-in branch user's
        // branch; for agency admins fall back to the applicant's current branch.
        $defaultBranchId = $this->defaultBranchId() ?? $applicant->branch_id;

        return view('applicants.edit', compact(
            'applicant', 'statusCodes', 'sources', 'branches', 'agents',
            'nationalities', 'religions', 'civilStatuses', 'skills', 'languages', 'defaultBranchId'
        ));
    }

    public function update(Request $request, Applicant $applicant)
    {
        // (Branch feature) A branch account may only update its own branch's applicants.
        $this->authorizeBranchAccess($applicant);

        $this->validateCustomFields($request, 'Applicant');

        $validated = $request->validate([
            // U+FFFD is the replacement character left when a Windows-1252
            // file is read as UTF-8 — every Ñ becomes it. It is invisible in a
            // list but breaks exact-name matching in the Previous Payment
            // importer, so refuse it at the door. (Card 404, 2026-12-02.)
            'first_name' => ['required','string','max:255', new \App\Rules\NoBrokenCharacter('First Name')],
            'last_name' => ['required','string','max:255', new \App\Rules\NoBrokenCharacter('Last Name')],
            'middle_name' => ['nullable','string','max:255', new \App\Rules\NoBrokenCharacter('Middle Name')],
            'suffix' => 'nullable|string|max:50',
            'email' => 'nullable|email|max:255',
            'contact' => 'nullable|string|max:50',
            'gender' => 'nullable|string|max:20',
            'has_passport' => 'nullable|string|in:with,without',
            'education_level' => 'nullable|string|in:high_school,vocational,bachelor,master',
            'passport_no' => 'nullable|string|max:50',
            'passport_issue_date' => 'nullable|date',
            'passport_expiry_date' => 'nullable|date|after:passport_issue_date',
            'passport_place_of_issue' => 'nullable|string|max:255',
            'civil_status_id' => ['nullable', 'integer', 'exists:civil_statuses,id'],
            'nationality_id' => ['nullable', 'integer', 'exists:nationalities,id'],
            'religion_id' => ['nullable', 'integer', 'exists:religions,id'],
            'mother_name' => 'nullable|string|max:255',
            'mother_occupation' => 'nullable|string|max:255',
            'father_name' => 'nullable|string|max:255',
            'father_occupation' => 'nullable|string|max:255',
            'skills' => 'nullable|array',
            'skills.*' => 'nullable|string|max:255|exists:skills,name',
            'languages' => 'nullable|array',
            'languages.*' => 'nullable|string|max:255|exists:languages,name',
            'birthdate' => 'nullable|date',
            'address' => 'nullable|string',
            'remarks' => 'nullable|string',
            'source' => 'nullable|string|max:255',
            'applicant_type' => ['nullable', 'string', Rule::in(Applicant::types())],
            'country_id' => 'nullable|integer|exists:countries,id',
            'position_id' => 'nullable|integer|exists:positions,id',
            'expected_salary' => 'nullable|numeric|min:0',
            'expected_salary_currency' => ['nullable', 'string', Rule::in(\App\Support\Currencies::codes())],
            'agent_id' => 'nullable|integer|exists:agents,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'branch' => 'nullable|string|max:255',
            'encoder' => 'nullable|string|max:255',
            'contract' => 'nullable|file|mimes:pdf,doc,docx,jpg,jpeg,png',
            'contract_received_date' => 'nullable|date',
            'status_code' => 'nullable|integer|exists:status_codes,code',
            'photo' => 'nullable|mimes:jpg,jpeg,png,JPG,JPEG,PNG',
            'full_body_photo' => 'nullable|mimes:jpg,jpeg,png,JPG,JPEG,PNG',
            'employer_id' => 'nullable|integer|exists:employers,id',
        ]);

        // Handle photo upload — delete old photo if replaced
        if ($request->hasFile('photo')) {
            if ($applicant->photo) {
                Storage::disk('public')->delete($applicant->photo);
            }
            $validated['photo'] = resize_and_save_photo($request->file('photo'));
        }
        // Handle full body photo upload
        if ($request->hasFile('full_body_photo')) {
            if ($applicant->full_body_photo) {
                Storage::disk('public')->delete($applicant->full_body_photo);
            }
            $validated['full_body_photo'] = resize_and_save_photo($request->file('full_body_photo'), 'applicant-full-body-photos', 1024);
        }

        // Handle contract file upload — delete old contract if replaced
        if ($request->hasFile('contract')) {
            if ($applicant->contract && Storage::disk('public')->exists($applicant->contract)) {
                Storage::disk('public')->delete($applicant->contract);
            }
            $validated['contract'] = $request->file('contract')->store('contracts', 'public');
        }

        // (Branch feature) On update, enforce the same branch rules as create.
        $this->applyBranchDefaults($validated);

        $oldStatusCode = $applicant->status_code;
        $previousJobId = $applicant->job_id;

        // A partial save must never move the status. status_code is nullable in
        // this validation so forms that do not carry the field stay valid, but
        // an empty value used to pass validation and then overwrite the stored
        // status (card 6b114a52). Drop it unless a real, present value was sent;
        // changing the status stays the Status tab's job.
        if (! $request->filled('status_code')) {
            unset($validated['status_code']);
        }

        $applicant->update($validated);

        $this->syncPassport($request, $applicant);

        // Total Slot: the same rule as updateStatus(). The Edit Applicant form
        // can also set status_code to 8 (Deployed), and this path did not
        // resync the job order, so a deployment recorded here never deducted a
        // slot. Card 6af822bc fixed the calculation and wired updateStatus and
        // the FRA dashboard; this was the remaining door into the same field.
        // Passing the previous job id releases the OLD job's slot when the
        // applicant was moved, which is why it is read before the update.
        JobSlotService::syncForApplicant($applicant->id, $previousJobId);

        // Status changes made via the Edit Applicant form must also appear in
        // the Status tab history (Cyd report 2026-08-09). Only record when the
        // status actually changed.
        if ((int) $applicant->status_code !== (int) $oldStatusCode) {
            SensitiveActionLogger::log(
                'status_changed',
                subject: $applicant,
                description: auth()->user()->name." changed applicant {$applicant->full_name} status from {$oldStatusCode} to {$applicant->status_code}.",
                metadata: $this->statusChangeMetadata($oldStatusCode, $applicant->status_code, $applicant),
            );
        }

        $applicant->syncCustomFields($request->all());
        $this->syncSkillsLanguages($applicant);

        return redirect()->route('applicants.index')
            ->with('success', 'Applicant updated successfully.');
    }

    /**
     * (PI card) Sync the Skills & Languages selections from the Add/Edit form
     * with the Settings-configured lists. Clears existing rows, then re-creates
     * them from the submitted skill/language names.
     */
    private function syncSkillsLanguages(Applicant $applicant): void
    {
        $agencyId = $applicant->agency_id ?: $this->resolveAgencyId();

        $applicant->skills()->delete();
        $applicant->languages()->delete();

        foreach (request('skills', []) as $skillName) {
            if (is_string($skillName) && trim($skillName) !== '') {
                $applicant->skills()->create([
                    'agency_id' => $agencyId,
                    'skill_name' => trim($skillName),
                ]);
            }
        }

        foreach (request('languages', []) as $langName) {
            if (is_string($langName) && trim($langName) !== '') {
                $applicant->languages()->create([
                    'agency_id' => $agencyId,
                    'name' => trim($langName),
                ]);
            }
        }
    }

    /**
     * (Cyd 2026-08-31) Passport fields on the Add/Edit form are stored in the
     * applicant_passports sub-table. Creates the record when none exists,
     * updates it when it does, and removes it when the applicant is marked
     * without a passport.
     */
    private function syncPassport(Request $request, Applicant $applicant): void
    {
        $hasPassport = $request->input('has_passport');
        $passportNo  = trim((string) $request->input('passport_no', ''));

        // Marked without a passport (or cleared) → drop the passport record.
        if ($hasPassport === 'without' || $passportNo === '') {
            if ($applicant->passport) {
                $applicant->passport()->delete();
            }

            return;
        }

        $data = [
            'agency_id'       => $applicant->agency_id ?: $this->resolveAgencyId(),
            'passport_no'     => $passportNo,
            'issue_date'      => $request->input('passport_issue_date'),
            'expiry_date'     => $request->input('passport_expiry_date'),
            'place_of_issue'  => $request->input('passport_place_of_issue'),
        ];

        if ($applicant->passport) {
            $applicant->passport()->update($data);
        } else {
            $applicant->passport()->create($data);
        }
    }

    /**
     * Branch dropdown default: the logged-in branch user's branch_id, or null
     * for agency admins / non-branch users (they pick freely).
     */
    private function defaultBranchId(): ?int
    {
        $user = auth()->user();

        return ($user && (int) $user->branch_id > 0) ? (int) $user->branch_id : null;
    }

    /**
     * (Branch feature) Agents a branch user may assign an applicant to. A
     * branch account (any user with a branch_id, admins included — rule changed
     * in c0125113) only sees agents of its OWN branch (plus unassigned
     * main-office agents). Only super_admin and branch-less accounts see every
     * active agent in the agency.
     */
    private function assignableAgents()
    {
        $agencyId = resolve_agency_id();
        $query = Agent::where('agency_id', $agencyId)->where('status', 'active');

        $user = auth()->user();
        if ($user && $user->isBranchLocked()) {
            $query->where(function ($q) use ($user) {
                $q->where('branch_id', $user->branch_id)->orWhereNull('branch_id');
            });
        }

        return $query->orderBy('name')->get();
    }

    /**
     * Sources shown on Add/Edit Applicant: the agency's ticked sources (canonical
     * plus any it added in Settings), in the order they were configured.
     */
    private function configuredSources(array $defaults): array
    {
        $allowed = app_agency_source_options();
        $picked  = (array) ($defaults['sources'] ?? []);

        if (! $picked) {
            return array_values($allowed);
        }

        $sources = array_values(array_filter(
            $picked,
            fn ($src) => is_string($src) && in_array($src, $allowed, true)
        ));

        return $sources ?: array_values($allowed);
    }

    /**
     * (Branch feature) Branches a user may actually assign an applicant to.
     * A branch account (any user with a branch_id, admins included — rule
     * changed in c0125113) only sees its OWN branch in the Add/Edit dropdown
     * (assigning elsewhere is forbidden). Only super_admin and branch-less
     * accounts see all branches.
     */
    private function assignableBranches()
    {
        $agencyId = resolve_agency_id();
        $query = Branch::where('agency_id', $agencyId)->orderBy('name');

        $user = auth()->user();
        if ($user && $user->isBranchLocked()) {
            $query->where('id', $user->branch_id);
        }

        return $query->get();
    }

    /**
     * (Branch feature) Enforce branch ownership rules when persisting an
     * applicant. A branch account — any user with a branch_id, admins
     * included (rule changed in c0125113) — is locked to its own branch: if
     * omitted it defaults to their branch; if set to some other branch it is
     * rejected. Only super_admin and branch-less (main office) accounts assign
     * freely.
     */
    private function applyBranchDefaults(array &$validated): void
    {
        $user = auth()->user();
        if (! $user || ! $user->isBranchLocked()) {
            return;
        }

        $submitted = $validated['branch_id'] ?? null;

        if (blank($submitted)) {
            $validated['branch_id'] = $user->branch_id;

            return;
        }

        if ((int) $submitted !== (int) $user->branch_id) {
            abort(403, 'You can only assign applicants to your own branch.');
        }
    }

    /**
     * (Branch feature) Authorize that a branch account may view/edit an
     * applicant only when it belongs to their branch. A branch account is any
     * user with a branch_id, admins included (rule changed in c0125113). Only
     * super_admin and branch-less (main office) accounts pass regardless of
     * the applicant's branch.
     */
    private function authorizeBranchAccess(Applicant $applicant): void
    {
        $user = auth()->user();
        if (! $user || ! $user->isBranchLocked()) {
            return;
        }

        if ((int) $applicant->branch_id !== (int) $user->branch_id) {
            abort(403, 'This applicant belongs to another branch.');
        }
    }

    public function destroy(Applicant $applicant)
    {
        // (Branch feature) A branch account may only delete its own branch's applicants.
        $this->authorizeBranchAccess($applicant);

        SensitiveActionLogger::deletion($applicant);

        // Delete photo file if exists
        if ($applicant->photo) {
            Storage::disk('public')->delete($applicant->photo);
        }
        if ($applicant->full_body_photo) {
            Storage::disk('public')->delete($applicant->full_body_photo);
        }

        $applicant->delete();

        return redirect()->route('applicants.index')
            ->with('success', 'Applicant deleted successfully.');
    }

    /**
     * Batched JSON feed for the infinite-scroll applicant lists
     * (card 6b07e35d8d2e571a7ac9ca6b, Part B).
     *
     * Deliberately thin: it applies exactly the same filter method the
     * server-rendered list uses, so batch 2 onwards can never disagree with
     * the first page. The row markup comes from the same Blade partials too,
     * which is what makes appended rows identical to rendered ones.
     *
     * $context is 'list' or 'withdrawn', matching the two tabs.
     */
    public function feed(Request $request): JsonResponse
    {
        $context = $request->input('context') === 'withdrawn' ? 'withdrawn' : 'list';

        if ($context === 'withdrawn') {
            abort_unless(auth()->user()->canViewBackoutRepat(), 403, 'This folder is restricted to Admin and Accounting.');
        }

        // Batch size is decided here and nowhere else. A client-supplied
        // per_page is ignored outright rather than clamped, so nobody can
        // walk a large slice out of the endpoint by guessing a big number.
        $perPage = 50;
        $page = max(1, (int) $request->input('page', 1));

        $withdrawnStatuses = [35, 38, 50];

        $query = Applicant::with(['statusCode', 'position', 'agent', 'branch', 'country', 'contractRecords'])
            ->forBranchUser()
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');

        if ($context === 'withdrawn') {
            $query->whereIn('status_code', $withdrawnStatuses);
        } else {
            $query->whereNotIn('status_code', $withdrawnStatuses);
        }

        // Same filters as the list. This is the only query path.
        $this->applyApplicantFilters($query, $request, 'list');

        $rows = $query->paginate($perPage, ['*'], 'page', $page);

        $partial = $context === 'withdrawn'
            ? 'applicants.partials.withdrawn-rows'
            : 'applicants.partials.rows';

        $html = view($partial, [
            'applicants' => $rows->getCollection(),
            'tableColumns' => $context === 'withdrawn' ? null : app_applicant_table_columns(),
        ])->render();

        return response()->json([
            'html' => $html,
            'page' => $rows->currentPage(),
            'per_page' => $perPage,
            'total' => $rows->total(),
            'has_more' => $rows->hasMorePages(),
            'count' => $rows->count(),
        ]);
    }

    /**
     * Shared applicant filter block (card 6b07df0b6c4bfa6d2fd57f68).
     *
     * Before this, the identical filter stack was hand-copied into index(),
     * withdrawn(), export() and withdrawnExport(). On 2026-10-22 the exports
     * had already drifted from the list once, so the copies are gone: every
     * caller now gets the same filters from here. If you add a criterion,
     * add it here and nowhere else.
     *
     * $context is 'list' or 'export'. The only difference is eager loading,
     * because the export renders columns the list does not.
     */
    private function applyApplicantFilters($query, Request $request, string $context = 'list')
    {
        // Type tab. HOUSEHOLD is shown first but SKILLED stays the default
        // landing tab; 'all' means no type filter at all. (Mjolnir
        // "Skilled Applicants" 2026-10-08, Toybits filtering fix 2026-10-22.)
        //
        // (Toybits 2026-12-03, card "Display All Types") The landing tab is now
        // ALL TYPES. Gulf asked to stop having to click it on every visit.
        // An absent or unrecognised type means 'all'; an explicit type still
        // filters, so a bookmarked or reloaded SKILLED view keeps working.
        // Note this is `! in_array(...)`, not a truthiness test: 'all' is a
        // non-empty string so it would survive either way, but the guard now
        // lands on 'all' rather than silently falling back to SKILLED.
        $type = $request->input('type');
        if (! in_array($type, [Applicant::TYPE_SKILLED, Applicant::TYPE_HOUSEHOLD, Applicant::TYPE_PROFESSIONAL, 'all'], true)) {
            $type = 'all';
        }
        if ($type !== 'all') {
            $query->ofType($type);
        }

        // Search by name, email or contact — multi-word aware, so "Sofia
        // Reyes" matches a row whose names live in separate columns.
        // (Toybits 2026-10-14.)
        if ($request->filled('search')) {
            $query->searchName($request->input('search'));
        }

        // Status. Multi-select now: one value keeps the old behaviour, a
        // comma-separated list means "any of these".
        $statuses = $this->filterStatusCodes($request);
        if ($statuses !== []) {
            $query->whereIn('status_code', $statuses);
        }

        if ($request->filled('gender')) {
            $query->where('gender', $request->input('gender'));
        }

        if ($request->filled('employer')) {
            $query->where('employer_id', $request->integer('employer'));
        }

        if ($request->filled('country')) {
            $query->where('country_id', $request->integer('country'));
        }

        if ($request->filled('position')) {
            $query->where('position_id', $request->integer('position'));
        }

        // Branch filter (card "LANDAS: Applicant Branch filter", 2026-10-22).
        // This narrows within the forBranchUser() scope; it can never widen
        // it, so a branch-locked user still cannot see another branch.
        if ($request->filled('branch')) {
            $query->where('branch_id', $request->integer('branch'));
        }

        // Applicant number — exact or prefix. The name search does not cover
        // applicant_no, so this is a separate box.
        if ($request->filled('applicant_no')) {
            $query->where('applicant_no', 'like', $request->input('applicant_no').'%');
        }

        // Age range. There is no age column; age is derived from birthdate.
        // Filtering on birthdate keeps it index-friendly and avoids SQL date
        // math on every row. A 25-30 year old on 2026-11-26 was born between
        // 1995-11-27 and 2001-11-26, so the bounds run one day inside.
        $ageMin = $request->integer('age_min');
        $ageMax = $request->integer('age_max');
        if ($ageMin > 0 || $ageMax > 0) {
            $today = now();
            if ($ageMax > 0) {
                // Oldest allowed age => earliest birthdate. Age <= max means
                // born on or after (today - (max+1) years + 1 day).
                $query->where('birthdate', '>=', $today->copy()->subYears($ageMax + 1)->addDay()->toDateString());
            }
            if ($ageMin > 0) {
                // Youngest allowed age => latest birthdate. Age >= min means
                // born on or before (today - min years).
                $query->where('birthdate', '<=', $today->copy()->subYears($ageMin)->toDateString());
            }
            $query->whereNotNull('birthdate');
        }

        // Registered between. Bounds are inclusive whole days.
        if ($request->filled('created_from')) {
            $query->where('created_at', '>=', $request->input('created_from').' 00:00:00');
        }
        if ($request->filled('created_to')) {
            $query->where('created_at', '<=', $request->input('created_to').' 23:59:59');
        }

        // Missing documents. These flags are not uniform, so each is handled
        // by its real type:
        //   e_reg, peos, info_sheet, birth_certificate, marriage_certificate
        //     are tinyint(1) — 1 means present.
        //   has_passport is a tri-state string: 'with' / 'without' / NULL.
        //     NULL means nobody recorded it, not "no passport".
        //   contract is a varchar that is NULL on every current row, so it is
        //     deliberately excluded — filtering on it would either match all
        //     4,962 rows or none, and either way it would be a lie.
        $missing = array_values(array_intersect(
            (array) $request->input('missing_docs', []),
            ['passport', 'e_reg', 'peos', 'info_sheet', 'birth_certificate', 'marriage_certificate']
        ));
        foreach ($missing as $doc) {
            if ($doc === 'passport') {
                $query->where(function ($q) {
                    $q->where('has_passport', 'without')->orWhereNull('has_passport');
                });
            } else {
                $query->where(function ($q) use ($doc) {
                    $q->where($doc, 0)->orWhereNull($doc);
                });
            }
        }

        if ($context === 'export') {
            $query->with(['statusCode', 'country', 'position', 'agent', 'employer', 'branch', 'creator']);
        }

        return $type;
    }

    /**
     * Status filter as a list of ints. Accepts the old single value and the
     * new multi-select array / comma list.
     */
    private function filterStatusCodes(Request $request): array
    {
        $raw = $request->input('status', []);
        if (is_string($raw)) {
            $raw = $raw === '' ? [] : explode(',', $raw);
        }
        if (! is_array($raw)) {
            return [];
        }
        $codes = [];
        foreach ($raw as $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            $codes[] = (int) $value;
        }

        return array_values(array_unique($codes));
    }

    /**
     * True when any filter is active. Drives the "Clear" links and the
     * "matching" badge, so it must list every criterion the form can set.
     */
    private function hasActiveApplicantFilters(Request $request): bool
    {
        foreach (['search', 'gender', 'employer', 'country', 'position', 'branch', 'applicant_no', 'age_min', 'age_max', 'created_from', 'created_to'] as $key) {
            if ($request->filled($key)) {
                return true;
            }
        }

        return $this->filterStatusCodes($request) !== [] || (array) $request->input('missing_docs', []) !== [];
    }

    /**
     * How many distinct filters are applied, for the badge on the panel.
     * An age range counts once, a multi-select counts once per group.
     */
    private function countActiveApplicantFilters(Request $request): int
    {
        $count = 0;
        foreach (['search', 'gender', 'employer', 'country', 'position', 'branch', 'applicant_no', 'created_from', 'created_to'] as $key) {
            if ($request->filled($key)) {
                $count++;
            }
        }
        if ($request->integer('age_min') > 0 || $request->integer('age_max') > 0) {
            $count++;
        }
        if ($this->filterStatusCodes($request) !== []) {
            $count++;
        }
        if ((array) $request->input('missing_docs', []) !== []) {
            $count++;
        }

        return $count;
    }

    /**
     * The one export query (card 6b07df1aeec6c1056c38abad).
     *
     * CSV and PDF must return the same rows for the same filters, so they
     * build the query here and nowhere else. If this ever grows a second
     * copy, the exports will drift — that already happened once on
     * 2026-10-22 and is the reason applyApplicantFilters() exists.
     */
    private function applicantExportQuery(Request $request, bool $withdrawn = false)
    {
        // Same rule as the lists: withdrawn & repat statuses belong to their
        // own tab and never appear in the main applicants export.
        $withdrawnStatuses = [35, 38, 50];

        $query = Applicant::with(['statusCode', 'country', 'position', 'agent', 'employer', 'branch', 'creator'])
            ->forBranchUser()
            ->orderBy('created_at', 'desc')
            ->orderBy('id', 'desc');

        if ($withdrawn) {
            $query->whereIn('status_code', $withdrawnStatuses);
        } else {
            $query->whereNotIn('status_code', $withdrawnStatuses);
        }

        $this->applyApplicantFilters($query, $request, 'export');

        return $query;
    }

    /**
     * Applicant tables as PDF (card 6b07df1aeec6c1056c38abad).
     *
     * Rows and columns come from applicantExportQuery(),
     * applicantCsvHeaders() and applicantCsvRow() — the same three used by
     * the CSV — so a PDF can never disagree with the CSV it sits beside.
     */
    /**
     * Row ceiling for a single PDF.
     *
     * DomPDF builds the whole document in memory before it emits a byte, so
     * a wide applicant table costs roughly 220MB per 1,000 rows. Production
     * runs mod_php at a 256M memory_limit, which means an unrestricted export
     * of Gulf's full applicant set (about 4,800 rows) cannot complete — it
     * dies with a 500 rather than returning anything. Measured 2026-11-26 at
     * a 256M limit: 300 rows = 88MB, 500 = 142MB, 700 = 194MB, and 900 rows
     * already fails. The cap is 500 to keep real headroom under concurrent
     * workers rather than sitting right at the wall.
     *
     * So PDF is capped and says so. CSV remains the unlimited export: it
     * streams row by row and has no such ceiling. A PDF that silently omits
     * rows would be worse than one that tells you to narrow the filters.
     */
    private const PDF_ROW_LIMIT = 500;

    public function exportPdf(Request $request)
    {
        return $this->renderApplicantPdf($request, false);
    }

    public function withdrawnExportPdf(Request $request)
    {
        abort_unless(auth()->user()->canViewBackoutRepat(), 403, 'This folder is restricted to Admin and Accounting.');

        return $this->renderApplicantPdf($request, true);
    }

    private function renderApplicantPdf(Request $request, bool $withdrawn)
    {
        $total = $this->applicantExportQuery($request, $withdrawn)->count();

        if ($total > self::PDF_ROW_LIMIT) {
            return response()->view('applicants.pdf.too-many', [
                'total' => $total,
                'limit' => self::PDF_ROW_LIMIT,
                'csvUrl' => route($withdrawn ? 'applicants.withdrawn.export' : 'applicants.export', $request->except(['page', 'print'])),
            ], 200);
        }

        $applicants = $this->applicantExportQuery($request, $withdrawn)->get();

        SensitiveActionLogger::dataExport(
            'applicant',
            auth()->user()->name.' exported applicant data as PDF.'
        );

        $rows = $applicants->map(fn ($applicant) => $this->applicantCsvRow($applicant));

        $pdf = Pdf::loadView('applicants.pdf.export', [
            'headers' => $this->applicantCsvHeaders(),
            'rows' => $rows,
            'agency' => auth()->user()->agency,
            'title' => $withdrawn ? 'Backout, Cancelled & Repat' : 'Applicants',
            'filters' => $this->describeApplicantFilters($request),
            'generatedAt' => now(),
        ])->setPaper('a4', 'landscape');

        // A large filtered set can take a while; give it room rather than
        // shipping a request that dies at the default timeout.
        if (method_exists($pdf, 'set_timeout')) {
            $pdf->set_timeout(60);
        }

        $filename = ($withdrawn ? 'withdrawn-repat-applicants' : 'applicants').'.pdf';

        return response($pdf->output(), 200)
            ->header('Content-Type', 'application/pdf')
            ->header('Content-Disposition', 'inline; filename="'.$filename.'"');
    }

    /**
     * Human-readable list of the filters in play, printed on the PDF so an
     * exported sheet always says what subset it represents.
     */
    private function describeApplicantFilters(Request $request): array
    {
        $parts = [];

        if ($request->filled('search')) {
            $parts[] = 'Search: "'.$request->input('search').'"';
        }
        $statuses = $this->filterStatusCodes($request);
        if ($statuses !== []) {
            $labels = StatusCode::whereIn('code', $statuses)->pluck('label')->all();
            $parts[] = 'Status: '.(count($labels) ? implode(', ', $labels) : implode(', ', $statuses));
        }
        if ($request->filled('gender')) {
            $parts[] = 'Gender: '.ucfirst($request->input('gender'));
        }
        if ($request->filled('employer')) {
            $name = Employer::whereKey($request->integer('employer'))->value('name');
            if ($name) {
                $parts[] = 'Employer: '.$name;
            }
        }
        if ($request->filled('country')) {
            $name = Country::whereKey($request->integer('country'))->value('name');
            if ($name) {
                $parts[] = 'Country: '.$name;
            }
        }
        if ($request->filled('position')) {
            $name = Position::whereKey($request->integer('position'))->value('name');
            if ($name) {
                $parts[] = 'Position: '.$name;
            }
        }
        if ($request->filled('branch')) {
            $name = Branch::whereKey($request->integer('branch'))->value('name');
            if ($name) {
                $parts[] = 'Branch: '.$name;
            }
        }
        if ($request->filled('applicant_no')) {
            $parts[] = 'Applicant No: '.$request->input('applicant_no');
        }
        if ($request->integer('age_min') > 0) {
            $parts[] = 'Age from: '.$request->integer('age_min');
        }
        if ($request->integer('age_max') > 0) {
            $parts[] = 'Age to: '.$request->integer('age_max');
        }
        if ($request->filled('created_from')) {
            $parts[] = 'Registered from: '.$request->input('created_from');
        }
        if ($request->filled('created_to')) {
            $parts[] = 'Registered to: '.$request->input('created_to');
        }
        $missing = (array) $request->input('missing_docs', []);
        if ($missing !== []) {
            $parts[] = 'Missing documents: '.implode(', ', $missing);
        }

        return $parts;
    }

    /**
     * Canonical Applicant Module CSV layout (CYD card 2026-11-06):
     * Name, Contact#, Gender, Age, Branch, Agent, Position, Country, FRA,
     * Status, Created At, Encoder.
     */
    private function applicantCsvHeaders(): array
    {
        return [
            'Name', 'Contact#', 'Gender', 'Age', 'Branch', agent_header('Agent'),
            'Position', 'Country', 'FRA', 'Status', 'Created At', 'Encoder',
        ];
    }

    private function applicantCsvRow(Applicant $applicant): array
    {
        $fraOptions = app_fra_options();

        return [
            trim($applicant->first_name . ' ' . $applicant->last_name),
            $applicant->contact ?? '',
            $applicant->gender ? ucfirst($applicant->gender) : '',
            $applicant->age ?? '',
            $applicant->branch_label,
            $applicant->agent?->name ?? '',
            $applicant->position?->name ?? '',
            $applicant->country?->name ?? '',
            $applicant->fra ? ($fraOptions[$applicant->fra] ?? ucfirst($applicant->fra)) : '',
            $applicant->statusCode?->label ?? 'Pending',
            $applicant->created_at?->format('Y-m-d H:i:s') ?? '',
            $applicant->encoder ?? $applicant->creator?->name ?? '',
        ];
    }

    public function export(Request $request)
    {
        $applicants = $this->applicantExportQuery($request)->get();

        // Log the export
        SensitiveActionLogger::dataExport('applicant', auth()->user()->name.' exported applicant data.');

        $headers = $this->applicantCsvHeaders();

        $callback = function () use ($applicants, $headers) {
            $file = fopen('php://output', 'w');

            // UTF-8 BOM for Excel compatibility
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($file, $headers);

            foreach ($applicants as $applicant) {
                fputcsv($file, $this->applicantCsvRow($applicant));
            }

            fclose($file);
        };

        return Response::stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename=applicants.csv',
        ]);
    }

    /**
     * CSV export for the Withdrawn & Repat tab — same columns as export()
     * but restricted to Cancel (38), Backout (50), Repatriated (35).
     */
    public function withdrawnExport(Request $request)
    {
        abort_unless(auth()->user()->canViewBackoutRepat(), 403, 'This folder is restricted to Admin and Accounting.');

        $applicants = $this->applicantExportQuery($request, true)->get();

        // Log the export
        SensitiveActionLogger::dataExport('applicant', auth()->user()->name.' exported withdrawn & repat applicant data.');

        $headers = $this->applicantCsvHeaders();

        $callback = function () use ($applicants, $headers) {
            $file = fopen('php://output', 'w');

            // UTF-8 BOM for Excel compatibility
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
            fputcsv($file, $headers);

            foreach ($applicants as $applicant) {
                fputcsv($file, $this->applicantCsvRow($applicant));
            }

            fclose($file);
        };

        return Response::stream($callback, 200, [
            'Content-Type' => 'text/csv; charset=utf-8',
            'Content-Disposition' => 'attachment; filename=withdrawn-repat-applicants.csv',
        ]);
    }

    public function updateStatus(Request $request, Applicant $applicant)
    {
        $validated = $request->validate([
            'status_code' => ['required', 'integer', function ($attribute, $value, $fail) {
                // Only validate existence when status_codes table has data
                if (StatusCode::count() > 0 && ! StatusCode::where('code', $value)->exists()) {
                    $fail('The selected status code is invalid.');
                }
            }],
            // PI: 6 Status tab fields
            'applicant_no' => ['nullable', 'string', 'max:255'],
            'employer_id' => ['nullable', 'integer', \Illuminate\Validation\Rule::exists('employers', 'id')->where('agency_id', resolve_agency_id())],
            'status_date' => ['nullable', 'date'],
            'remarks' => ['nullable', 'string', 'max:2000'],
        ]);

        $fromCode = $applicant->status_code;
        $toCode = (int) $validated['status_code'];
        $previousJobId = $applicant->job_id;

        // NOTE: pipeline transition rules deliberately do NOT block the Status tab.
        // The dropdown lists every Settings status and users must be able to move
        // an applicant to any of them (e.g. applicants on statuses with no defined
        // transitions, like 51 For Passporting, could never save otherwise).
        // StatusTransitionService remains available for other flows that opt in.

        // Re-saving the Status tab with the same status used to rewrite every
        // field and log "from 35 to 35" (33 such rows on production). A write
        // that changes nothing should not touch updated_at or the history.
        if ($fromCode === $toCode) {
            return redirect()->back()
                ->with('success', 'Applicant status unchanged.');
        }

        $applicant->update([
            'status_code' => $toCode,
            'applicant_no' => $validated['applicant_no'] ?? null,
            'employer_id' => $validated['employer_id'] ?? null,
            'status_date' => $validated['status_date'] ?? null,
            'remarks' => isset($validated['remarks']) && $validated['remarks'] !== '' ? $validated['remarks'] : null,
        ]);

        // Total Slot: a slot is consumed/released by the DEPLOYED status, so the
        // job order's occupied count has to follow every status change.
        JobSlotService::syncForApplicant($applicant->id, $previousJobId);

        SensitiveActionLogger::log(
            'status_changed',
            subject: $applicant,
            description: auth()->user()->name." changed applicant {$applicant->full_name} status from {$fromCode} to {$toCode}.",
            metadata: $this->statusChangeMetadata($fromCode, $toCode, $applicant),
        );

        return redirect()->back()
            ->with('success', 'Applicant status updated successfully.');
    }

    /**
     * Snapshot the context shown in the Status History table at the moment of
     * the change (sub status, agency/employer, country, remarks, status date).
     * Older entries without snapshots fall back to the applicant's current
     * values in the view.
     */
    private function statusChangeMetadata(int $oldStatus, int $newStatus, Applicant $applicant): array
    {
        return [
            'old_status' => $oldStatus,
            'new_status' => $newStatus,
            'sub_status' => $applicant->fra,
            'agency' => $applicant->agency?->name,
            'employer' => $applicant->employer?->name,
            'country' => $applicant->country?->name,
            'remarks' => $applicant->remarks,
            'status_date' => $applicant->status_date?->toDateString(),
        ];
    }

    /**
     * The FRA values allowed for this agency's Status tab (PI: 8 item 3).
     * Falls back to the full canonical list when the agency hasn't configured
     * any fra_options.
     */
    public function soa(Applicant $applicant)
    {
        if ($applicant->agency_id !== auth()->user()->agency_id) {
            abort(404);
        }

        $bills = Bill::with('payments')
            ->where('applicant_id', $applicant->id)
            ->latest()
            ->get();

        $totalCost = $bills->sum('applicant_cost');
        $totalPaid = $bills->flatMap->payments->sum('amount');
        $balance = $totalCost - $totalPaid;

        return view('applicants.soa', compact('applicant', 'bills', 'totalCost', 'totalPaid', 'balance'));
    }
}
