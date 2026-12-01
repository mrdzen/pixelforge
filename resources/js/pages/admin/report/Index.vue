<script setup lang="ts">
import { Head, useForm, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import InputError from '@/components/InputError.vue';
import { Badge } from '@/components/ui/badge';
import type { BadgeVariants } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { index } from '@/routes/admin/report';
import type {
    ReconciliationDay,
    ReconciliationStatus,
    ReportDay,
    ReportFigures,
    ReportFilters,
} from '@/types';

defineOptions({
    layout: {
        breadcrumbs: [{ title: 'Report', href: index() }],
    },
});

const props = defineProps<{
    filters: ReportFilters;
    days: ReportDay[];
    total: ReportFigures;
    reconciliation: ReconciliationDay[];
    usageSyncedAt: string | null;
}>();

const form = useForm({
    start_date: props.filters.startDate,
    end_date: props.filters.endDate,
});

// A rejected range typed into the address bar arrives on a full page load, where
// the errors are only in the page props, not in the form.
const page = usePage();
const errors = computed(() => ({ ...page.props.errors, ...form.errors }));

// preserveState keeps the typed dates and their errors when validation fails
// (the server redirects back to the range shown before).
const show = () =>
    form.submit(index(), { preserveScroll: true, preserveState: true });

// Every date on this page is UTC, so the sync time is shown in UTC too.
const syncedAt = computed(() =>
    props.usageSyncedAt
        ? new Date(props.usageSyncedAt).toLocaleString(undefined, {
              timeZone: 'UTC',
              timeZoneName: 'short',
          })
        : null,
);

// The three money columns, in the order the totals, rows, and footers show them.
const moneyColumns = [
    { key: 'spend', label: 'Credit spend' },
    { key: 'providerCost', label: 'Pixelforge cost' },
    { key: 'profit', label: 'Profit' },
] as const satisfies ReadonlyArray<{
    key: keyof ReportFigures;
    label: string;
}>;

const statusLabels: Record<ReconciliationStatus, string> = {
    match: 'Match',
    mismatch: 'Mismatch',
    awaiting_sync: 'Awaiting sync',
    not_synced: 'Not synced yet',
};

const statusVariants: Record<ReconciliationStatus, BadgeVariants['variant']> = {
    match: 'secondary',
    mismatch: 'destructive',
    awaiting_sync: 'outline',
    not_synced: 'outline',
};

const count = (value: number | null) =>
    value === null ? '—' : value.toLocaleString();
</script>

<template>
    <Head title="Report" />

    <div class="flex flex-1 flex-col gap-8 p-4">
        <Heading
            title="Report"
            description="Spend, Pixelforge cost, and profit per UTC day and user, counting succeeded generations on the day they completed"
        />

        <form class="flex flex-wrap items-end gap-4" @submit.prevent="show">
            <div class="grid gap-2">
                <Label for="start_date">From (UTC)</Label>
                <Input
                    id="start_date"
                    v-model="form.start_date"
                    type="date"
                    required
                />
                <InputError :message="errors.start_date" />
            </div>
            <div class="grid gap-2">
                <Label for="end_date">To (UTC)</Label>
                <Input
                    id="end_date"
                    v-model="form.end_date"
                    type="date"
                    required
                />
                <InputError :message="errors.end_date" />
            </div>
            <Button type="submit" :disabled="form.processing">Show</Button>
        </form>

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">Totals</h2>
            <dl class="grid gap-4 sm:grid-cols-4">
                <div class="rounded-lg border p-4">
                    <dt class="text-xs text-muted-foreground">Generations</dt>
                    <dd class="text-lg font-semibold tabular-nums">
                        {{ count(total.generations) }}
                    </dd>
                </div>
                <div
                    v-for="column in moneyColumns"
                    :key="column.key"
                    class="rounded-lg border p-4"
                >
                    <dt class="text-xs text-muted-foreground">
                        {{ column.label }}
                    </dt>
                    <dd class="text-lg font-semibold tabular-nums">
                        {{ total[column.key].formatted }}
                    </dd>
                </div>
            </dl>
        </section>

        <section class="space-y-3">
            <div>
                <h2 class="text-lg font-semibold">Reconciliation</h2>
                <p class="text-sm text-muted-foreground">
                    <template v-if="usageSyncedAt">
                        Pixelforge data as of
                        <time :datetime="usageSyncedAt">{{ syncedAt }}</time>.
                    </template>
                    <template v-else>
                        Pixelforge usage has not been synced yet.
                    </template>
                    Days with no activity on either side are left out.
                </p>
            </div>

            <p
                v-if="reconciliation.length === 0"
                class="rounded-lg border p-6 text-center text-sm text-muted-foreground"
            >
                No activity in this range.
            </p>
            <div v-else class="overflow-x-auto rounded-lg border">
                <table class="w-full text-sm">
                    <thead class="bg-muted/50 text-left">
                        <tr>
                            <th class="px-3 py-2 font-medium">Date</th>
                            <th class="px-3 py-2 text-right font-medium">
                                Our cost
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                Pixelforge cost
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                Generations (ours / theirs)
                            </th>
                            <th class="px-3 py-2 text-right font-medium">
                                Tokens (ours / theirs)
                            </th>
                            <th class="px-3 py-2 font-medium">Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="day in reconciliation"
                            :key="day.date"
                            class="border-t"
                        >
                            <td class="px-3 py-2 whitespace-nowrap">
                                {{ day.date }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ day.ours.formatted }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ day.pixelforge?.formatted ?? '—' }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ count(day.oursGenerations) }} /
                                {{ count(day.pixelforgeGenerations) }}
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ count(day.oursTokens) }} /
                                {{ count(day.pixelforgeTokens) }}
                            </td>
                            <td class="px-3 py-2">
                                <Badge :variant="statusVariants[day.status]">
                                    {{ statusLabels[day.status] }}
                                </Badge>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </section>

        <section class="space-y-3">
            <h2 class="text-lg font-semibold">By day and user</h2>

            <p
                v-if="days.length === 0"
                class="rounded-lg border p-6 text-center text-sm text-muted-foreground"
            >
                No succeeded generations in this range.
            </p>

            <div
                v-for="day in days"
                :key="day.date"
                class="overflow-x-auto rounded-lg border"
            >
                <table class="w-full text-sm">
                    <caption
                        class="bg-muted/50 px-3 py-2 text-left font-semibold"
                    >
                        {{ day.date }}
                    </caption>
                    <thead class="text-left">
                        <tr class="border-t">
                            <th class="px-3 py-2 font-medium">User</th>
                            <th class="px-3 py-2 text-right font-medium">
                                Generations
                            </th>
                            <th
                                v-for="column in moneyColumns"
                                :key="column.key"
                                class="px-3 py-2 text-right font-medium"
                            >
                                {{ column.label }}
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr
                            v-for="row in day.rows"
                            :key="row.user.id"
                            class="border-t"
                        >
                            <td class="px-3 py-2">
                                {{ row.user.name }}
                                <span
                                    class="block text-xs text-muted-foreground"
                                >
                                    {{ row.user.email }}
                                </span>
                            </td>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ count(row.generations) }}
                            </td>
                            <td
                                v-for="column in moneyColumns"
                                :key="column.key"
                                class="px-3 py-2 text-right tabular-nums"
                            >
                                {{ row[column.key].formatted }}
                            </td>
                        </tr>
                    </tbody>
                    <tfoot>
                        <tr class="border-t bg-muted/30 font-medium">
                            <th scope="row" class="px-3 py-2 text-left">
                                Total
                            </th>
                            <td class="px-3 py-2 text-right tabular-nums">
                                {{ count(day.total.generations) }}
                            </td>
                            <td
                                v-for="column in moneyColumns"
                                :key="column.key"
                                class="px-3 py-2 text-right tabular-nums"
                            >
                                {{ day.total[column.key].formatted }}
                            </td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        </section>
    </div>
</template>
