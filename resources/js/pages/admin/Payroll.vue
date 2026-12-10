<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/AppLayout.vue';
import { useI18n } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, reactive } from 'vue';

interface Emp { id: number; name: string; phone: string | null; designation: string | null; status: string; joined_on: string; left_on: string | null; base_minor: number | null; allowance_minor: number | null; deduction_minor: number | null; advance_owed_minor: number | null }
interface Run { id: number; month: string; status: string; total_net_minor: number; total_recovered_minor: number; paid_on: string | null }
interface Line { employee_id: number; name: string; designation: string | null; base_minor: number; allowance_minor: number; bonus_minor: number; deduction_minor: number; advance_recovery_minor: number; net_minor: number; note: string | null }
const props = defineProps<{
    employees: Emp[]; canSeePay: boolean; runs: Run[]; sheet: { run: Run; lines: Line[] } | null;
    accounts: { id: number; code: string; name: string }[]; users: { id: number; name: string }[]; today: string; thisMonth: string;
}>();

const { t, n } = useI18n();
const page = usePage();
const errors = computed(() => page.props.errors as Record<string, string>);
const flash = computed(() => page.props.flash as string | null);
const perms = computed(() => (page.props.permissions as string[]) ?? []);
const canManage = computed(() => perms.value.includes('hr.employees.manage'));
const canProcess = computed(() => perms.value.includes('hr.salary.process'));
const breadcrumbs: BreadcrumbItem[] = [{ title: t('Payroll'), href: '/admin/payroll' }];
const money = (minor: number | null) => (minor === null ? '—' : '৳' + n(minor / 100));
const taka = (minor: number | null) => (minor === null ? '' : minor / 100);
const first = props.accounts[0]?.id ?? '';

const emp = useForm({ name: '', phone: '', designation: '', user_id: '' as number | '', base: '' as number | '', allowance: 0, deduction: 0, joined_on: props.today });
const addEmp = () => emp.post(route('admin.payroll.employees.store'), { preserveScroll: true, onSuccess: () => emp.reset('name', 'phone', 'designation', 'user_id', 'base') });
const gen = useForm({ month: props.thisMonth });
const generate = () => gen.post(route('admin.payroll.generate'));
const payForm = useForm({ money_account_id: first as number | '', paid_on: props.today });
const pay = () => { if (props.sheet && confirm(t('Pay this salary sheet now? It cannot be changed afterwards.'))) payForm.post(route('admin.payroll.pay', { run: props.sheet.run.id }), { preserveScroll: true }); };
const discard = () => { if (props.sheet && confirm(t('Remove this draft sheet?'))) router.delete(route('admin.payroll.discard', { run: props.sheet.run.id })); };

// per-line edit boxes (taka)
const edits = reactive<Record<number, { bonus: number; deduction: number; recovery: number }>>({});
const edit = (l: Line) => (edits[l.employee_id] ??= { bonus: l.bonus_minor / 100, deduction: l.deduction_minor / 100, recovery: l.advance_recovery_minor / 100 });
const saveLine = (l: Line) => props.sheet && router.put(route('admin.payroll.adjust', { run: props.sheet.run.id, employee: l.employee_id }), { ...edit(l) }, { preserveScroll: true });

const adv = reactive<Record<number, { amount: number | ''; installment: number | ''; money_account_id: number | ''; given_on: string; note: string }>>({});
const advOf = (id: number) => (adv[id] ??= { amount: '', installment: '', money_account_id: first, given_on: props.today, note: '' });
const giveAdvance = (id: number) => router.post(route('admin.payroll.advance', { employee: id }), { ...advOf(id) }, { preserveScroll: true, onSuccess: () => { adv[id].amount = ''; adv[id].installment = ''; } });
const left = (id: number) => { const d = prompt(t('Last working day (YYYY-MM-DD)'), props.today); if (d) router.post(route('admin.payroll.employees.left', { employee: id }), { left_on: d }, { preserveScroll: true }); };
const newPay = reactive<Record<number, { base: number; allowance: number; deduction: number }>>({});
const payOf = (e: Emp) => (newPay[e.id] ??= { base: taka(e.base_minor) as number, allowance: taka(e.allowance_minor) as number, deduction: taka(e.deduction_minor) as number });
const savePay = (e: Emp) => router.put(route('admin.payroll.employees.pay', { employee: e.id }), { ...payOf(e) }, { preserveScroll: true });
const csvUrl = computed(() => (props.sheet ? route('admin.payroll.csv', { run: props.sheet.run.id }) : '#'));
</script>

<template>
    <AppLayout :breadcrumbs="breadcrumbs">
        <Head :title="t('Payroll')" />
        <div class="space-y-6 p-4">
            <p v-if="flash" class="rounded-md border p-3 text-sm">{{ flash }}</p>
            <InputError :message="errors.user" />

            <Card v-if="canSeePay">
                <CardHeader><CardTitle class="text-base">{{ t('Salary sheets') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <form v-if="canProcess" class="flex flex-wrap items-end gap-2" @submit.prevent="generate">
                        <Input v-model="gen.month" type="month" class="w-44" required /><Button type="submit" :disabled="gen.processing">{{ t('Make the sheet') }}</Button>
                    </form>
                    <div class="flex flex-wrap gap-2">
                        <Button v-for="r in runs" :key="r.id" size="sm" :variant="sheet?.run.id === r.id ? 'default' : 'outline'" @click="router.get(route('admin.payroll', { run: r.id }))">
                            {{ r.month }} · {{ t(r.status) }} · {{ money(r.total_net_minor) }}
                        </Button>
                    </div>
                    <template v-if="sheet">
                        <div class="flex flex-wrap items-center gap-3">
                            <Badge :variant="sheet.run.status === 'paid' ? 'secondary' : 'outline'">{{ t(sheet.run.status) }}</Badge>
                            <span>{{ t('To pay') }}: <b>{{ money(sheet.run.total_net_minor) }}</b></span>
                            <span v-if="sheet.run.total_recovered_minor">{{ t('Advance taken back') }}: {{ money(sheet.run.total_recovered_minor) }}</span>
                            <a :href="csvUrl" class="text-primary underline">CSV</a>
                        </div>
                        <table class="w-full">
                            <thead class="text-left text-muted-foreground"><tr><th class="py-1">{{ t('Name') }}</th><th class="text-right">{{ t('Base') }}</th><th class="text-right">{{ t('Allowance') }}</th><th class="text-right">{{ t('Bonus') }}</th><th class="text-right">{{ t('Deduction') }}</th><th class="text-right">{{ t('Advance back') }}</th><th class="text-right">{{ t('Net') }}</th><th /></tr></thead>
                            <tbody>
                                <tr v-for="l in sheet.lines" :key="l.employee_id" class="border-t align-top">
                                    <td class="py-1">{{ l.name }}<div v-if="l.designation" class="text-xs text-muted-foreground">{{ l.designation }}</div></td>
                                    <td class="text-right">{{ money(l.base_minor) }}</td><td class="text-right">{{ money(l.allowance_minor) }}</td>
                                    <template v-if="sheet.run.status === 'draft' && canProcess">
                                        <td><Input v-model="edit(l).bonus" type="number" min="0" step="0.01" class="ml-auto w-24 text-right" /></td>
                                        <td><Input v-model="edit(l).deduction" type="number" min="0" step="0.01" class="ml-auto w-24 text-right" /></td>
                                        <td><Input v-model="edit(l).recovery" type="number" min="0" step="0.01" class="ml-auto w-24 text-right" /></td>
                                    </template>
                                    <template v-else><td class="text-right">{{ money(l.bonus_minor) }}</td><td class="text-right">{{ money(l.deduction_minor) }}</td><td class="text-right">{{ money(l.advance_recovery_minor) }}</td></template>
                                    <td class="text-right font-medium">{{ money(l.net_minor) }}</td>
                                    <td class="whitespace-nowrap text-right">
                                        <Button v-if="sheet.run.status === 'draft' && canProcess" size="sm" variant="outline" @click="saveLine(l)">{{ t('Save') }}</Button>
                                        <a v-if="sheet.run.status === 'paid'" :href="route('admin.payroll.slip', { run: sheet.run.id, employee: l.employee_id })" class="text-primary underline">{{ t('Pay slip') }}</a>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                        <form v-if="sheet.run.status === 'draft' && canProcess" class="flex flex-wrap items-end gap-2" @submit.prevent="pay">
                            <select v-model="payForm.money_account_id" class="rounded-md border bg-background px-2 py-2"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select>
                            <Input v-model="payForm.paid_on" type="date" :max="today" class="w-44" />
                            <Button type="submit" :disabled="payForm.processing">{{ t('Pay salary') }}</Button>
                            <Button type="button" variant="outline" @click="discard">{{ t('Remove draft') }}</Button>
                        </form>
                    </template>
                </CardContent>
            </Card>

            <Card>
                <CardHeader><CardTitle class="text-base">{{ t('Employees') }}</CardTitle></CardHeader>
                <CardContent class="space-y-3 text-sm">
                    <p v-if="!employees.length" class="text-muted-foreground">{{ t('No employees yet.') }}</p>
                    <div v-for="e in employees" :key="e.id" class="rounded-md border p-3" :class="e.status === 'left' ? 'opacity-60' : ''">
                        <div class="flex flex-wrap items-center gap-3">
                            <b>{{ e.name }}</b><span class="text-muted-foreground">{{ e.designation }}</span><span class="text-muted-foreground">{{ e.phone }}</span>
                            <Badge v-if="e.status === 'left'" variant="outline">{{ t('left') }} {{ e.left_on }}</Badge>
                            <span v-if="canSeePay">{{ t('Base') }} {{ money(e.base_minor) }} + {{ money(e.allowance_minor) }} − {{ money(e.deduction_minor) }}</span>
                            <span v-if="canSeePay && e.advance_owed_minor" class="text-amber-600">{{ t('Owes advance') }}: {{ money(e.advance_owed_minor) }}</span>
                        </div>
                        <div v-if="e.status === 'active'" class="mt-2 flex flex-wrap items-end gap-4">
                            <form v-if="canManage && canSeePay" class="flex items-end gap-1" @submit.prevent="savePay(e)">
                                <Input v-model="payOf(e).base" type="number" min="0" step="0.01" class="w-24" :title="t('Base')" /><Input v-model="payOf(e).allowance" type="number" min="0" step="0.01" class="w-20" :title="t('Allowance')" /><Input v-model="payOf(e).deduction" type="number" min="0" step="0.01" class="w-20" :title="t('Deduction')" />
                                <Button type="submit" size="sm" variant="outline">{{ t('Change pay') }}</Button>
                            </form>
                            <form v-if="canProcess" class="flex flex-wrap items-end gap-1" @submit.prevent="giveAdvance(e.id)">
                                <Input v-model="advOf(e.id).amount" type="number" min="0.01" step="0.01" class="w-24" :placeholder="t('Advance')" required /><Input v-model="advOf(e.id).installment" type="number" min="0.01" step="0.01" class="w-24" :placeholder="t('Per month')" required />
                                <select v-model="advOf(e.id).money_account_id" class="rounded-md border bg-background px-2 py-2"><option v-for="a in accounts" :key="a.id" :value="a.id">{{ a.name }}</option></select>
                                <Button type="submit" size="sm" variant="outline">{{ t('Give advance') }}</Button>
                            </form>
                            <Button v-if="canManage" size="sm" variant="outline" @click="left(e.id)">{{ t('Mark as left') }}</Button>
                        </div>
                    </div>

                    <form v-if="canManage" class="grid gap-2 border-t pt-3 sm:grid-cols-3 lg:grid-cols-4" @submit.prevent="addEmp">
                        <Input v-model="emp.name" :placeholder="t('Name')" required /><Input v-model="emp.designation" :placeholder="t('Designation')" /><Input v-model="emp.phone" :placeholder="t('Phone')" />
                        <select v-model="emp.user_id" class="rounded-md border bg-background px-2 py-2"><option value="">{{ t('Not a system user') }}</option><option v-for="u in users" :key="u.id" :value="u.id">{{ u.name }}</option></select>
                        <Input v-model="emp.base" type="number" min="0" step="0.01" :placeholder="t('Base salary') + ' (৳)'" required /><Input v-model="emp.allowance" type="number" min="0" step="0.01" :placeholder="t('Allowance')" /><Input v-model="emp.deduction" type="number" min="0" step="0.01" :placeholder="t('Deduction')" />
                        <Input v-model="emp.joined_on" type="date" :max="today" required />
                        <Button type="submit" :disabled="emp.processing">{{ t('Add employee') }}</Button>
                        <InputError :message="errors.name || errors.base" />
                    </form>
                </CardContent>
            </Card>
        </div>
    </AppLayout>
</template>
