<script setup lang="ts">
import { Check, CheckCircle2, ChevronDown, Circle, CircleDot, History, ListPlus, Loader2, OctagonAlert, Play, RotateCcw, Trash2 } from 'lucide-vue-next';

import type { AppSelectOption } from '@/components/ui/AppSelect.vue';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatBusinessDate, formatTimeOfDay } from '@/lib/time';
import { type BreadcrumbItem } from '@/types';

type Status = 'planned' | 'in_progress' | 'done';

type Item = {
    public_id: string;
    title: string;
    project: string | null;
    is_task: boolean;
    status: Status;
    started_at: string | null;
    completed_at: string | null;
    tracked_seconds: number | null;
};

type Plan = { date: string; blockers: string | null; items: Item[] };

const props = defineProps<{
    plan: Plan;
    history: Plan[];
    carryOver: number;
    taskOptions: (AppSelectOption<string> & { group: string })[];
    maxItems: number;
    timezone: string;
    timezoneLabel: string;
}>();

const { workspaceRoute } = useCurrentWorkspace();
const breadcrumbs: BreadcrumbItem[] = [{ title: 'My Day', href: workspaceRoute('workspace.time.plan') }];

const mode = ref<'task' | 'custom'>('task');
const modeOptions = [
    { value: 'task', label: 'SprintSync task' },
    { value: 'custom', label: 'Custom' },
];
const addForm = useForm({ task: '' as string | undefined, title: '' });
const busy = ref<string | null>(null);

const full = computed(() => props.plan.items.length >= props.maxItems);
const canAdd = computed(() => !full.value && (mode.value === 'task' ? !!addForm.task : addForm.title.trim().length >= 2));

function addItem() {
    if (!canAdd.value) return;
    addForm
        .transform((data) => (mode.value === 'task' ? { task: data.task } : { title: data.title.trim() }))
        .post(workspaceRoute('workspace.time.plan.items.store'), {
            preserveScroll: true,
            onSuccess: () => addForm.reset(),
        });
}

function act(item: Item, action: 'start' | 'complete' | 'reopen' | 'destroy') {
    busy.value = item.public_id;
    const url = workspaceRoute(`workspace.time.plan.items.${action}`, { item: item.public_id });
    const options = { preserveScroll: true, onFinish: () => (busy.value = null) };
    if (action === 'destroy') {
        router.delete(url, options);
    } else {
        router.post(url, {}, options);
    }
}

const carrying = ref(false);
function carryOverItems() {
    router.post(workspaceRoute('workspace.time.plan.carry-over'), {}, { preserveScroll: true, onStart: () => (carrying.value = true), onFinish: () => (carrying.value = false) });
}

const blockersForm = useForm({ blockers: props.plan.blockers ?? '' });
watch(
    () => props.plan.blockers,
    (value) => {
        if (!blockersForm.isDirty) blockersForm.defaults({ blockers: value ?? '' }).reset();
    },
);
function saveBlockers() {
    blockersForm.put(workspaceRoute('workspace.time.plan.blockers'), {
        preserveScroll: true,
        onSuccess: () => blockersForm.defaults({ blockers: blockersForm.blockers }),
    });
}

const done = computed(() => props.plan.items.filter((item) => item.status === 'done').length);
const percent = computed(() => (props.plan.items.length ? Math.round((done.value / props.plan.items.length) * 100) : 0));

const time = (iso: string) => formatTimeOfDay(iso, props.timezone);

function duration(seconds: number): string {
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    return hours > 0 ? `${hours}h ${String(minutes).padStart(2, '0')}m` : `${minutes}m`;
}

function span(item: Item): string | null {
    if (!item.started_at || !item.completed_at) return null;
    return duration(Math.max(0, (new Date(item.completed_at).getTime() - new Date(item.started_at).getTime()) / 1000));
}

const STATUS: Record<Status, { label: string; icon: typeof Circle; class: string }> = {
    planned: { label: 'Planned', icon: Circle, class: 'text-muted-foreground' },
    in_progress: { label: 'In progress', icon: CircleDot, class: 'text-emerald-600 dark:text-emerald-400' },
    done: { label: 'Done', icon: CheckCircle2, class: 'text-emerald-600 dark:text-emerald-400' },
};

const dayLabel = computed(() => {
    const [year, month, day] = props.plan.date.split('-').map(Number);
    return new Date(year, month - 1, day).toLocaleDateString(undefined, { weekday: 'long', month: 'long', day: 'numeric' });
});

const openHistory = ref<string | null>(null);

useTimerHeartbeat(
    () => workspaceRoute('workspace.time.timer.heartbeat'),
    () => true,
);
</script>

<template>
    <Head title="My Day" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="mx-auto flex h-full w-full max-w-3xl flex-1 flex-col gap-5 p-4 md:p-6 lg:p-8">
            <AppPageHeader title="My Day" description="Plan what you're working on today and mark progress as you go. Your team lead sees this in Team Pulse.">
                <template #meta>
                    <span class="text-muted-foreground text-xs">{{ dayLabel }} · {{ timezoneLabel }}</span>
                </template>
            </AppPageHeader>

            <div
                v-if="carryOver > 0"
                class="bg-muted/50 flex flex-col gap-2 rounded-xl px-4 py-3 text-sm sm:flex-row sm:items-center sm:justify-between"
                data-testid="plan-carry-over"
            >
                <p class="flex items-center gap-2">
                    <History class="text-muted-foreground size-4 shrink-0" aria-hidden="true" />
                    {{ carryOver }} unfinished {{ carryOver === 1 ? 'item' : 'items' }} from your last plan.
                </p>
                <Button variant="outline" size="sm" :disabled="carrying" @click="carryOverItems">
                    <Loader2 v-if="carrying" class="size-3.5 animate-spin" aria-hidden="true" />
                    Carry over
                </Button>
            </div>

            <section class="bg-card rounded-xl border" aria-labelledby="plan-add-heading">
                <form class="flex flex-col gap-3 p-4" @submit.prevent="addItem">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 id="plan-add-heading" class="text-sm font-semibold">Add to today</h2>
                        <AppSegmentedControl v-model="mode" :options="modeOptions" :show-counts="false" />
                    </div>
                    <div class="flex flex-col gap-2 sm:flex-row">
                        <div v-if="mode === 'task'" class="min-w-0 flex-1">
                            <label for="plan-task" class="sr-only">SprintSync task</label>
                            <AppSelect
                                id="plan-task"
                                v-model="addForm.task"
                                :options="taskOptions"
                                searchable
                                placeholder="Pick a task…"
                                search-placeholder="Search tasks or projects…"
                                empty-text="No open tasks in your projects."
                                class="h-9 w-full"
                                :invalid="!!addForm.errors.task"
                            />
                        </div>
                        <div v-else class="min-w-0 flex-1">
                            <label for="plan-title" class="sr-only">What will you work on?</label>
                            <Input
                                id="plan-title"
                                v-model="addForm.title"
                                maxlength="200"
                                placeholder="e.g. Client call about the carrier rollout"
                                class="h-9 text-base sm:text-sm"
                                :aria-invalid="!!addForm.errors.title"
                            />
                        </div>
                        <Button type="submit" class="h-9 gap-1.5" :disabled="!canAdd || addForm.processing">
                            <Loader2 v-if="addForm.processing" class="size-4 animate-spin" aria-hidden="true" />
                            <ListPlus v-else class="size-4" aria-hidden="true" />
                            Add
                        </Button>
                    </div>
                    <InputError :message="addForm.errors.task ?? addForm.errors.title" />
                    <p v-if="full" class="text-muted-foreground text-xs">Your day is full ({{ maxItems }} items). Finish or remove some first.</p>
                </form>
            </section>

            <section class="bg-card overflow-hidden rounded-xl border" aria-labelledby="plan-list-heading">
                <header class="flex items-center justify-between gap-3 border-b px-4 py-3">
                    <h2 id="plan-list-heading" class="text-sm font-semibold">Today</h2>
                    <div v-if="plan.items.length" class="flex items-center gap-2 text-xs">
                        <span class="text-muted-foreground tabular-nums">{{ done }} of {{ plan.items.length }} done</span>
                        <div
                            class="bg-muted h-1.5 w-24 overflow-hidden rounded-full"
                            role="progressbar"
                            aria-label="Plan progress"
                            :aria-valuenow="percent"
                            aria-valuemin="0"
                            aria-valuemax="100"
                        >
                            <div class="h-full rounded-full bg-emerald-500 transition-[width] motion-reduce:transition-none" :style="{ width: `${percent}%` }" />
                        </div>
                    </div>
                </header>

                <AppEmptyState
                    v-if="!plan.items.length"
                    compact
                    title="Nothing planned yet"
                    description="Pick a SprintSync task or write your own item to start your day."
                >
                    <template #icon><ListPlus class="size-5" /></template>
                </AppEmptyState>

                <ul v-else class="divide-border/70 divide-y" role="list" data-testid="plan-items">
                    <li v-for="item in plan.items" :key="item.public_id" class="grid grid-cols-[auto_minmax(0,1fr)] items-start gap-x-3 gap-y-2 px-4 py-3 sm:grid-cols-[auto_minmax(0,1fr)_auto]">
                        <component :is="STATUS[item.status].icon" class="mt-0.5 size-4 shrink-0" :class="STATUS[item.status].class" aria-hidden="true" />
                        <div class="min-w-0 flex-1">
                            <p class="text-sm font-medium" :class="item.status === 'done' && 'text-muted-foreground line-through decoration-1'">
                                {{ item.title }}
                            </p>
                            <p class="text-muted-foreground mt-0.5 flex flex-wrap items-center gap-x-2 gap-y-0.5 text-xs">
                                <span class="sr-only">{{ STATUS[item.status].label }}.</span>
                                <span>{{ item.is_task ? item.project : 'Custom' }}</span>
                                <span v-if="item.started_at" class="tabular-nums">Started {{ time(item.started_at) }}</span>
                                <span v-if="item.completed_at" class="tabular-nums">Done {{ time(item.completed_at) }}<template v-if="span(item)"> · {{ span(item) }}</template></span>
                                <span v-if="item.tracked_seconds" class="tabular-nums">{{ duration(item.tracked_seconds) }} tracked</span>
                            </p>
                        </div>
                        <div class="col-start-2 flex shrink-0 items-center gap-1 sm:col-start-auto sm:justify-end">
                            <Button
                                v-if="item.status === 'planned'"
                                variant="outline"
                                size="sm"
                                class="h-8 gap-1"
                                :disabled="busy === item.public_id"
                                @click="act(item, 'start')"
                            >
                                <Play class="size-3.5" aria-hidden="true" /> Start
                            </Button>
                            <Button
                                v-if="item.status !== 'done'"
                                :variant="item.status === 'in_progress' ? 'default' : 'ghost'"
                                size="sm"
                                class="h-8 gap-1"
                                :disabled="busy === item.public_id"
                                @click="act(item, 'complete')"
                            >
                                <Check class="size-3.5" aria-hidden="true" /> Done
                            </Button>
                            <Button v-else variant="ghost" size="sm" class="h-8 gap-1" :disabled="busy === item.public_id" @click="act(item, 'reopen')">
                                <RotateCcw class="size-3.5" aria-hidden="true" /> Reopen
                            </Button>
                            <Button
                                v-if="item.status === 'planned'"
                                variant="ghost"
                                size="icon"
                                class="text-muted-foreground hover:text-destructive size-8"
                                :aria-label="`Remove ${item.title}`"
                                :disabled="busy === item.public_id"
                                @click="act(item, 'destroy')"
                            >
                                <Trash2 class="size-3.5" aria-hidden="true" />
                            </Button>
                        </div>
                    </li>
                </ul>
            </section>

            <section class="bg-card rounded-xl border p-4" aria-labelledby="plan-blockers-heading">
                <form class="flex flex-col gap-2" @submit.prevent="saveBlockers">
                    <h2 id="plan-blockers-heading" class="flex items-center gap-1.5 text-sm font-semibold">
                        <OctagonAlert class="size-4 text-amber-600 dark:text-amber-400" aria-hidden="true" />
                        Blockers
                    </h2>
                    <label for="plan-blockers" class="text-muted-foreground text-xs">Anything slowing you down? Leave it empty if nothing is.</label>
                    <Textarea
                        id="plan-blockers"
                        v-model="blockersForm.blockers"
                        rows="2"
                        maxlength="1000"
                        placeholder="e.g. Waiting on API keys from the carrier"
                        class="text-base sm:text-sm"
                    />
                    <InputError :message="blockersForm.errors.blockers" />
                    <div class="flex justify-end">
                        <Button type="submit" variant="outline" size="sm" :disabled="!blockersForm.isDirty || blockersForm.processing">Save blockers</Button>
                    </div>
                </form>
            </section>

            <section v-if="history.length" class="space-y-2" aria-labelledby="plan-history-heading">
                <h2 id="plan-history-heading" class="text-muted-foreground text-[11px] font-medium tracking-[0.08em] uppercase">Previous days</h2>
                <div class="bg-card divide-border/70 divide-y overflow-hidden rounded-xl border">
                    <div v-for="day in history" :key="day.date">
                        <button
                            type="button"
                            class="hover:bg-muted/40 focus-visible:ring-ring/50 flex w-full items-center justify-between gap-3 px-4 py-2.5 text-left text-sm outline-none focus-visible:ring-2 focus-visible:ring-inset"
                            :aria-expanded="openHistory === day.date"
                            @click="openHistory = openHistory === day.date ? null : day.date"
                        >
                            <span class="font-medium">{{ formatBusinessDate(day.date) }}</span>
                            <span class="text-muted-foreground flex items-center gap-2 text-xs tabular-nums">
                                {{ day.items.filter((item) => item.status === 'done').length }} of {{ day.items.length }} done
                                <OctagonAlert v-if="day.blockers" class="size-3.5 text-amber-600 dark:text-amber-400" aria-label="Had blockers" />
                                <ChevronDown class="size-4 transition-transform motion-reduce:transition-none" :class="openHistory === day.date && 'rotate-180'" aria-hidden="true" />
                            </span>
                        </button>
                        <div v-if="openHistory === day.date" class="space-y-1.5 px-4 pb-3">
                            <p v-if="day.blockers" class="rounded-md bg-amber-500/10 px-2.5 py-1.5 text-xs text-amber-800 dark:text-amber-200">{{ day.blockers }}</p>
                            <p v-for="item in day.items" :key="item.public_id" class="flex items-center gap-2 text-sm">
                                <component :is="STATUS[item.status].icon" class="size-3.5 shrink-0" :class="STATUS[item.status].class" aria-hidden="true" />
                                <span class="truncate" :class="item.status === 'done' && 'text-muted-foreground'">{{ item.title }}</span>
                                <span v-if="item.completed_at" class="text-muted-foreground ml-auto shrink-0 text-xs tabular-nums">{{ time(item.completed_at) }}</span>
                            </p>
                        </div>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
