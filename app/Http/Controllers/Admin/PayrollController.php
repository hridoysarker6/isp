<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domain\Accounting\Payroll;
use App\Domain\Billing\BusinessClock;
use App\Domain\Permissions\PermissionResolver;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class PayrollController extends Controller
{
    use ResolvesActor;

    public function __construct(private readonly Payroll $payroll, private readonly BusinessClock $clock, private readonly PermissionResolver $resolver) {}

    public function index(Request $request): Response
    {
        $actor = $this->actor($request);
        $emp = $this->payroll->employees($actor);
        $runId = (int) $request->query('run', 0);
        $canView = $this->resolver->check($actor, 'hr.salary.view', readOnly: true)->allowed();
        $db = DB::connection('tenant');

        return Inertia::render('admin/Payroll', [
            'employees' => $emp['employees'],
            'canSeePay' => $emp['can_see_pay'],
            'runs' => $canView ? $this->payroll->runs($actor)['runs'] : [],
            'sheet' => $canView && $runId > 0 ? $this->payroll->sheet($actor, $runId) : null,
            'accounts' => $db->table('money_accounts')->where('is_active', true)->orderBy('code')->get(['id', 'code', 'name'])->map(fn ($r): array => (array) $r)->all(),
            'users' => $db->table('users')->where('status', 'active')->orderBy('name')->get(['id', 'name'])->map(fn ($r): array => (array) $r)->all(),
            'today' => $this->clock->today()->toDateString(),
            'thisMonth' => $this->clock->today()->format('Y-m'),
        ]);
    }

    public function employeeStore(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'name' => ['required', 'string', 'max:120'], 'phone' => ['nullable', 'string', 'max:20'], 'designation' => ['nullable', 'string', 'max:80'], 'user_id' => ['nullable', 'integer'],
            'base' => ['required', 'numeric', 'min:0'], 'allowance' => ['nullable', 'numeric', 'min:0'], 'deduction' => ['nullable', 'numeric', 'min:0'], 'joined_on' => ['required', 'date_format:Y-m-d'],
        ]);
        $this->payroll->addEmployee($this->actor($request), ['name' => $d['name'], 'phone' => $d['phone'] ?? null, 'designation' => $d['designation'] ?? null, 'user_id' => isset($d['user_id']) ? (int) $d['user_id'] : null,
            'base_minor' => $this->minor($d['base']), 'allowance_minor' => $this->minor($d['allowance'] ?? 0), 'deduction_minor' => $this->minor($d['deduction'] ?? 0), 'joined_on' => $d['joined_on']]);

        return back()->with('status', 'The employee is added.');
    }

    public function employeePay(Request $request, int $employee): RedirectResponse
    {
        $d = $request->validate(['base' => ['required', 'numeric', 'min:0'], 'allowance' => ['nullable', 'numeric', 'min:0'], 'deduction' => ['nullable', 'numeric', 'min:0']]);
        $this->payroll->changePay($this->actor($request), $employee, $this->minor($d['base']), $this->minor($d['allowance'] ?? 0), $this->minor($d['deduction'] ?? 0));

        return back()->with('status', 'The pay is changed. It counts from the next sheet.');
    }

    public function employeeLeft(Request $request, int $employee): RedirectResponse
    {
        $d = $request->validate(['left_on' => ['required', 'date_format:Y-m-d']]);
        $this->payroll->markLeft($this->actor($request), $employee, $d['left_on']);

        return back()->with('status', 'Marked as left.');
    }

    public function advance(Request $request, int $employee): RedirectResponse
    {
        $d = $request->validate(['amount' => ['required', 'numeric', 'min:0.01'], 'installment' => ['required', 'numeric', 'min:0.01'], 'money_account_id' => ['required', 'integer'], 'given_on' => ['required', 'date_format:Y-m-d'], 'note' => ['nullable', 'string', 'max:255']]);
        $this->payroll->giveAdvance($this->actor($request), $employee, $this->minor($d['amount']), $this->minor($d['installment']), (int) $d['money_account_id'], $d['given_on'], $d['note'] ?? null);

        return back()->with('status', 'The advance is recorded.');
    }

    public function generate(Request $request): RedirectResponse
    {
        $d = $request->validate(['month' => ['required', 'regex:/^\d{4}-\d{2}$/']]);
        $id = $this->payroll->generate($this->actor($request), $d['month']);

        return redirect()->route('admin.payroll', ['run' => $id])->with('status', 'The sheet is ready. Check each line, then pay.');
    }

    public function adjust(Request $request, int $run, int $employee): RedirectResponse
    {
        $d = $request->validate(['bonus' => ['required', 'numeric', 'min:0'], 'deduction' => ['required', 'numeric', 'min:0'], 'recovery' => ['required', 'numeric', 'min:0'], 'note' => ['nullable', 'string', 'max:255']]);
        $this->payroll->adjust($this->actor($request), $run, $employee, $this->minor($d['bonus']), $this->minor($d['deduction']), $this->minor($d['recovery']), $d['note'] ?? null);

        return back();
    }

    public function discard(Request $request, int $run): RedirectResponse
    {
        $this->payroll->discard($this->actor($request), $run);

        return redirect()->route('admin.payroll')->with('status', 'The draft sheet was removed.');
    }

    public function pay(Request $request, int $run): RedirectResponse
    {
        $d = $request->validate(['money_account_id' => ['required', 'integer'], 'paid_on' => ['required', 'date_format:Y-m-d']]);
        $this->payroll->pay($this->actor($request), $run, (int) $d['money_account_id'], $d['paid_on']);

        return back()->with('status', 'Salary paid and recorded.');
    }

    public function payslip(Request $request, int $run, int $employee): Response
    {
        return Inertia::render('admin/Payslip', ['slip' => $this->payroll->payslip($this->actor($request), $run, $employee)]);
    }

    public function csv(Request $request, int $run): StreamedResponse
    {
        $sheet = $this->payroll->sheet($this->actor($request), $run);

        return response()->streamDownload(function () use ($sheet): void {
            $out = fopen('php://output', 'w') ?: throw new RuntimeException('No output stream.');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['name', 'designation', 'base', 'allowance', 'bonus', 'deduction', 'advance_recovery', 'net']);
            foreach ($sheet['lines'] as $l) {
                $name = preg_match('/^[=+\-@]/', $l['name']) === 1 ? "'".$l['name'] : $l['name'];
                fputcsv($out, [$name, $l['designation'], $l['base_minor'] / 100, $l['allowance_minor'] / 100, $l['bonus_minor'] / 100, $l['deduction_minor'] / 100, $l['advance_recovery_minor'] / 100, $l['net_minor'] / 100]);
            }
            fclose($out);
        }, 'salary-'.$sheet['run']['month'].'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    private function minor(mixed $taka): int
    {
        return (int) round(((float) $taka) * 100);
    }
}
