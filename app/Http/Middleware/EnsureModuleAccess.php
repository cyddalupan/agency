<?php

namespace App\Http\Middleware;

use App\Support\ModuleAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enforces the 2026-09-24 access tiers:
 *   - Accounting (`billing`): admin access minus ModuleAccess::ACCOUNTING_DENIED.
 *   - Rest of Account: allowlisted modules only (403 otherwise).
 *   - FRA is read-only for Rest of Account; Reports is Applicant Reports only.
 *   - super_admin/admin keep full access.
 */
class EnsureModuleAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $next($request);
        }

        $type = (string) $user->user_type;

        $route  = $request->route();
        $name   = $route ? (string) $route->getName() : '';
        $module = ModuleAccess::moduleFor($name, $request->path());

        // Gulf-only module (Cyd 2026-11-09): Agents Report is not available to
        // other tenants at all, so the admin shortcut below must not bypass it.
        if ($module === 'agent_report' && ! ModuleAccess::allows($type, $module, $user->agency_id, (int) $user->id)) {
            abort(403, 'Your account does not have access to this module.');
        }

        // WELFARE module is CSDI/FINAS only (card 6af81f6a) — same rule.
        if ($module === 'welfare' && ! ModuleAccess::allows($type, $module, $user->agency_id, (int) $user->id)) {
            abort(403, 'The Welfare module is not available for this agency.');
        }

        // EMPLOYEE module is CSDI/FINAS only (card 6af6fe94): admins of the
        // other tenants are refused too, so this cannot ride the shortcut below.
        if ($module === 'employees' && ! ModuleAccess::allows($type, $module, $user->agency_id, (int) $user->id)) {
            abort(403, 'The Employee module is not available for this agency.');
        }

        // QMS is a single feature switch per agency (card 6afb2e83): with it
        // off, every QMS screen is closed to everyone, admins included.
        if (ModuleAccess::isQmsModule($module) && ! ModuleAccess::qmsEnabled($user->agency_id)) {
            abort(403, 'The QMS module is not available for this agency.');
        }

        // Full-access roles.
        if (in_array($type, ['super_admin', 'admin'], true)) {
            return $next($request);
        }

        if (! ModuleAccess::allows($type, $module, $user->agency_id, (int) $user->id)) {
            abort(403, 'Your account does not have access to this module.');
        }

        // Encoder (FINAS): "Add Applicant function only" — separate link straight
        // to the Add Applicant form. Listing/viewing/editing applicants is denied.
        if ($type === 'encoder' && $module === 'applicants' && ! in_array($name, [
            'applicants.create',
            'applicants.store',
            'applicants.check_duplicates',
        ], true)) {
            abort(403, 'Encoder accounts can only add applicants.');
        }

        // Recruitment / Branch: Case, Welfare & Accounting are view-only
        // (no add transaction). Sub-table writes are blocked here.
        if (in_array($type, ['recruitment', 'branch'], true)
            && in_array($name, ['applicants.sub.store', 'applicants.sub.update', 'applicants.sub.destroy'], true)) {
            $subType = $route ? (string) $route->parameter('type') : '';

            if (in_array($subType, ['cases', 'welfare', 'accounting'], true)) {
                abort(403, 'Your account can view but cannot change this section.');
            }
        }

        // Accounting keeps full FRA/Reports; the read-only limits apply to Rest of Account.
        if (ModuleAccess::isRestOfAccount($type)) {
            if ($module === 'employers' && ! $this->employerViewAllowed($name)) {
                abort(403, 'You can view FRA records but cannot add, edit, or remove them.');
            }

            if ($module === 'reports' && ! $this->applicantReportAllowed($name)) {
                abort(403, 'Your account can only access Applicant Reports.');
            }
        }

        return $next($request);
    }

    /** Read-only FRA: list, view, statement of account, and job-position viewing. */
    private function employerViewAllowed(string $name): bool
    {
        return in_array($name, [
            'employers.index',
            'employers.show',
            'employers.soa',
            'employers.job-positions.index',
            'employers.job-positions.show',
        ], true);
    }

    /** Reports tier: the Reports index + the Applicant Reports + its export only. */
    private function applicantReportAllowed(string $name): bool
    {
        return in_array($name, [
            'reports.index',
            'reports.applicants',
            'reports.applicants.export',
            // Card "GULF: Expense Report" (Cyd 2026-12-04, option A): staff must
            // be able to open the per-applicant Expense Report for applicants
            // they can already see. The route itself re-applies the branch rule
            // in ReportController::expenseReport, so a branch account still
            // cannot pull a report for another branch's applicant.
            'reports.expense-report',
        ], true);
    }
}
