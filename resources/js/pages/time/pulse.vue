<script setup lang="ts">
import { usePoll } from '@inertiajs/vue3';
import { useEcho } from '@laravel/echo-vue';
import { AlertTriangle, CheckCircle2, ChevronRight, Circle, CircleDot, Flag, ListChecks, Lock, OctagonAlert, SearchX, Users2 } from 'lucide-vue-next';

import type { AppSelectOption } from '@/components/ui/AppSelect.vue';
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatDuration, formatTimeOfDay } from '@/lib/time';
import { type BreadcrumbItem } from '@/types';

type Status = 'working' | 'idle' | 'lunch' | 'paused' | 'offline';
type Filter = Status | 'all' | 'review' | 'blocked';

type PlanStatus = 'planned' | 'in_progress' | 'done';

type PlanItem = {
    public_id: string;
    title: string | null;
    project: string | null;
    is_task: boolean;
    status: PlanStatus;
    started_at: string | null;
    completed_at: string | null;
    tracked_seconds: number | null;
};

type Current = {
    state: 'running' | 'paused' | 'lunch';
    project: string;
    task: string | null;
    started_at: string;
    state_changed_at: string;
    elapsed_seconds: number;
    stale: boolean;
};

type Department = { public_id: string; name: string };

type PlanWork = { title: string | null; project: string | null; is_task: boolean; started_at: string | null; estimate_seconds: number | null };

type Group = {
    key: string;
    name: string;
    people: number;
    counts: Record<Status, number>;
    blocked: number;
    needs_review: number;
    tracked_seconds: number;
    live: number;
    members: string[];
};

type Estimate = { estimate_seconds: number | null; actual_seconds: number };

type Row = {
    public_id: string;
    name: string;
    title: string | null;
    status: Status;
    current: Current | null;
    live: boolean;
    tracked_today_seconds: number;
    tasks_today: number;
    estimate: Estimate | null;
    open_reviews: number;
    attention: boolean;
    department: Department | null;
    plan_item: PlanWork | null;
    finish: { estimate_seconds: number | null; remaining_seconds: number | null; ends_at: string | null; progressing: boolean } | null;
    plan: { total: number; done: number; in_progress: number; blocked: boolean } | null;
};

type TimelineItem = { kind: 'work' | 'idle' | 'lunch'; started_at: string; ended_at: string | null; label: string | null };

type Selected = {
    public_id: string;
    name: string;
    title: string | null;
    department: Department | null;
    attention: boolean;
    status: Status;
    current: Current | null;
    estimate: Estimate | null;
    today: {
        tracked_seconds: number;
        expected_seconds: number | null;
        idle_seconds: number;
        lunch_seconds: number;
        tasks_worked: number;
        tasks_completed: number;
    };
    worked_on: {
        project: string;
        task: string | null;
        seconds_today: number;
        estimate_seconds: number | null;
        total_seconds: number | null;
        completed: boolean;
    }[];
    timeline: TimelineItem[];
    plan: { blockers: string | null; items: PlanItem[] } | null;
};

const props = defineProps<{
    summary: { working: number; idle: number; lunch: number; paused: number; offline: number; tracked_seconds: number; completed_today: number; needs_review: number; checked_in: number; blocked: number };
    people: Row[];
    filters: { status: Filter; search: string | null; department: string | null; view: 'list' | 'departments' };
    groups: Group[];
    departments: (Department & { people: number })[];
    canOrganize: boolean;
    selected: Selected | null;
    channel: string;
    serverTime: string;
    timezone: string;
    timezoneLabel: string;
}>();

const { workspaceRoute } = useCurrentWorkspace();
const breadcrumbs: BreadcrumbItem[] = [{ title: 'Team Pulse', href: workspaceRoute('workspace.team-pulse.index') }];

const LIVE_PROPS = ['people', 'summary', 'groups', 'selected', 'serverTime'];
const LIST_PROPS = ['people', 'summary', 'groups', 'filters', 'serverTime'];
const RESTRICTED = 'Restricted project';

const state = reactive({
    status: props.filters.status as string,
    search: props.filters.search ?? '',
    department: props.filters.department ?? 'all',
    view: props.filters.view as string,
});
const openPerson = ref<string | null>(props.selected?.public_id ?? null);
const listLoading = ref(false);

function query(person: string | null = openPerson.value): Record<string, string> {
    const params: Record<string, string> = {};
    if (state.status !== 'all') params.status = state.status;
    if (state.search.trim()) params.search = state.search.trim();
    if (state.department !== 'all') params.department = state.department;
    if (state.view !== 'list') params.view = state.view;
    if (person) params.person = person;
    return params;
}

function load(only: string[], person: string | null = openPerson.value) {
    const tracksList = only.includes('people');
    router.get(workspaceRoute('workspace.team-pulse.index'), query(person), {
        only,
        preserveState: true,
        preserveScroll: true,
        replace: true,
        onStart: () => tracksList && (listLoading.value = true),
        onFinish: () => tracksList && (listLoading.value = false),
    });
}

watch(
    () => [state.status, state.department, state.view],
    () => load(LIST_PROPS),
);

const departmentOptions = computed<AppSelectOption<string>[]>(() => [
    { value: 'all', label: 'All departments' },
    ...props.departments.map((department) => ({ value: department.public_id, label: department.name, meta: String(department.people) })),
    { value: 'none', label: 'No department' },
]);
const viewOptions = [
    { value: 'list', label: 'List' },
    { value: 'departments', label: 'By department' },
];

const sections = computed(() =>
    state.view === 'departments'
        ? props.groups.map((group) => ({ group, rows: sortedPeople.value.filter((row) => group.members.includes(row.public_id)) }))
        : [{ group: null as Group | null, rows: sortedPeople.value }],
);

const selecting = ref(false);
const picked = ref<string[]>([]);
function togglePick(id: string) {
    picked.value = picked.value.includes(id) ? picked.value.filter((value) => value !== id) : [...picked.value, id];
}
const placeOptions = computed<AppSelectOption<string>[]>(() => [
    { value: '', label: 'No department' },
    ...props.departments.map((department) => ({ value: department.public_id, label: department.name })),
    { value: '__new__', label: 'New department…' },
]);
const placeForm = useForm({ department: '', new_department: '', title: '', set_title: false });
function submitPlacement(people: string[], onDone?: () => void) {
    placeForm
        .transform((data) => ({
            people,
            set_department: true,
            department: data.department === '__new__' ? null : data.department || null,
            new_department: data.department === '__new__' ? data.new_department : null,
            set_title: data.set_title,
            title: data.title || null,
        }))
        .post(workspaceRoute('workspace.people.placement'), {
            preserveScroll: true,
            onSuccess: () => {
                placeForm.reset();
                onDone?.();
                router.reload({ only: [...LIVE_PROPS, 'departments'] });
            },
        });
}
function assignPicked() {
    submitPlacement(picked.value, () => {
        picked.value = [];
        selecting.value = false;
    });
}
const editingPlacement = ref(false);
function startPlacementEdit() {
    placeForm.department = props.selected?.department?.public_id ?? '';
    placeForm.title = props.selected?.title ?? '';
    placeForm.set_title = true;
    editingPlacement.value = true;
}
let searchTimer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => state.search,
    () => {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => load(LIST_PROPS), 250);
    },
);

let returnFocusTo: HTMLElement | null = null;
const drawerBody = ref<HTMLElement | null>(null);

function open(person: Row, event: Event) {
    returnFocusTo = event.currentTarget as HTMLElement;
    openPerson.value = person.public_id;
    load(['selected', 'serverTime'], person.public_id);
}

const drawerOpen = computed({
    get: () => openPerson.value !== null,
    set: (value: boolean) => {
        if (!value) {
            openPerson.value = null;
            load(['selected'], null);
        }
    },
});

function focusDrawer(event: Event) {
    event.preventDefault();
    drawerBody.value?.focus();
}

function restoreFocus(event: Event) {
    if (!returnFocusTo) return;
    event.preventDefault();
    returnFocusTo.focus();
}

const drawerReady = computed(() => props.selected !== null && props.selected.public_id === openPerson.value);

usePoll(60_000, { only: LIVE_PROPS });

let liveTimer: ReturnType<typeof setTimeout> | undefined;
function refreshSoon() {
    clearTimeout(liveTimer);
    liveTimer = setTimeout(() => router.reload({ only: LIVE_PROPS }), 800);
}
function listen() {
    if (!import.meta.env.VITE_REVERB_APP_KEY) return;
    try {
        useEcho(props.channel, '.timer.changed', refreshSoon);
    } catch {
        return;
    }
}
listen();

const now = ref(Date.now());
const receivedAt = ref(Date.now());
watch(
    () => props.serverTime,
    () => (receivedAt.value = Date.now()),
);
const tick = setInterval(() => (now.value = Date.now()), 1000);
onBeforeUnmount(() => {
    clearInterval(tick);
    clearTimeout(searchTimer);
    clearTimeout(liveTimer);
});

const sinceLoad = computed(() => Math.max(0, Math.floor((now.value - receivedAt.value) / 1000)));

function elapsed(current: Current): number {
    return current.elapsed_seconds + (current.state === 'running' && !current.stale ? sinceLoad.value : 0);
}

function since(iso: string): number {
    return Math.max(0, Math.floor((now.value - new Date(iso).getTime()) / 1000));
}

function tracked(row: { tracked_today_seconds: number; live: boolean }): number {
    return row.tracked_today_seconds + (row.live ? sinceLoad.value : 0);
}

function liveActual(estimate: Estimate, current: Current | null): number {
    return estimate.actual_seconds + (current?.state === 'running' ? sinceLoad.value : 0);
}

function shortDuration(seconds: number): string {
    const hours = Math.floor(seconds / 3600);
    const minutes = Math.floor((seconds % 3600) / 60);
    return hours > 0 ? `${hours}h ${String(minutes).padStart(2, '0')}m` : `${minutes}m`;
}

function headline(current: Current | null): string {
    if (!current) return 'Not tracking time';
    if (current.project === RESTRICTED) return RESTRICTED;
    return current.task ?? current.project;
}

function context(status: Status, current: Current | null): string | null {
    if (!current) return null;
    const project = current.task && current.project !== RESTRICTED ? current.project : null;
    const parts: string[] = [];
    if (current.stale) parts.push(`Timer active since ${new Date(current.started_at).toLocaleDateString(undefined, { month: 'short', day: 'numeric' })}, needs attention`);
    if (status === 'idle') parts.push(`Idle ${shortDuration(since(current.state_changed_at))}`);
    if (status === 'lunch') parts.push(`Lunch ${shortDuration(since(current.state_changed_at))}`);
    if (status === 'paused') parts.push(`Paused ${shortDuration(since(current.state_changed_at))}`);
    if (project) parts.push(project);
    if (!current.task && current.project !== RESTRICTED) parts.push('No task selected');
    return parts.join(' · ') || null;
}

function variance(estimate: Estimate, actual: number): string | null {
    if (estimate.estimate_seconds === null) return null;
    const difference = estimate.estimate_seconds - actual;
    return difference >= 0 ? `${shortDuration(difference)} left` : `${shortDuration(-difference)} over`;
}

function progress(estimate: Estimate, actual: number): string {
    return `${Math.min(100, (actual / Math.max(1, estimate.estimate_seconds ?? 1)) * 100)}%`;
}

const time = (iso: string) => formatTimeOfDay(iso, props.timezone);

function workLabel(row: Row): { text: string; plan: boolean } {
    if (!row.current?.task && row.plan_item) return { text: row.plan_item.title ?? RESTRICTED, plan: true };
    return { text: headline(row.current), plan: false };
}

function finish(row: Row): { primary: string; secondary: string | null; tone: 'normal' | 'over' | 'muted' } {
    if (row.finish) {
        if (row.finish.estimate_seconds === null || row.finish.remaining_seconds === null)
            return { primary: 'No estimate', secondary: 'Set one on the task', tone: 'muted' };
        const left = row.finish.remaining_seconds - (row.finish.progressing ? sinceLoad.value : 0);
        if (left < 0) return { primary: `Overdue by ${shortDuration(-left)}`, secondary: `${shortDuration(row.finish.estimate_seconds)} estimate`, tone: 'over' };
        if (!row.finish.progressing) return { primary: `${shortDuration(left)} left`, secondary: `${STATUS[row.status].label}, not progressing`, tone: 'muted' };
        return { primary: `Ends ~${time(row.finish.ends_at ?? new Date(now.value + left * 1000).toISOString())}`, secondary: `${shortDuration(left)} left`, tone: 'normal' };
    }
    if (!row.current?.task && row.plan_item) {
        return row.plan_item.estimate_seconds
            ? { primary: `Plan · ${shortDuration(row.plan_item.estimate_seconds)} est.`, secondary: 'No timer on it', tone: 'muted' }
            : { primary: 'Planned', secondary: 'No estimate', tone: 'muted' };
    }
    if (row.current) return { primary: 'No task', secondary: null, tone: 'muted' };
    return { primary: '—', secondary: null, tone: 'muted' };
}

function range(item: TimelineItem): string {
    const start = time(item.started_at);
    if (!item.ended_at) return `${start} – now`;
    const end = time(item.ended_at);
    const suffix = / ?[AP]M$/i;
    const sameHalf = start.match(suffix)?.[0] === end.match(suffix)?.[0];
    return `${sameHalf ? start.replace(suffix, '') : start} – ${end}`;
}

const STATUS: Record<Status, { label: string; dot: string; text: string }> = {
    working: { label: 'Working', dot: 'bg-emerald-500', text: 'text-emerald-700 dark:text-emerald-400' },
    idle: { label: 'Idle', dot: 'bg-amber-400', text: 'text-amber-700 dark:text-amber-300' },
    lunch: { label: 'Lunch', dot: 'bg-sky-500', text: 'text-sky-700 dark:text-sky-300' },
    paused: { label: 'Paused', dot: 'bg-violet-400', text: 'text-violet-700 dark:text-violet-300' },
    offline: { label: 'Offline', dot: 'bg-muted-foreground/40', text: 'text-muted-foreground' },
};
const BAR: Record<TimelineItem['kind'], string> = {
    work: 'bg-emerald-500/80 dark:bg-emerald-400/70',
    idle: 'bg-amber-400/80 dark:bg-amber-300/60',
    lunch: 'bg-sky-400/70 dark:bg-sky-400/60',
};
const ORDER: Record<Status, number> = { working: 0, idle: 1, lunch: 2, paused: 3, offline: 4 };

const teamSize = computed(() => props.summary.working + props.summary.idle + props.summary.lunch + props.summary.paused + props.summary.offline);

const statusOptions = computed<AppSelectOption<string>[]>(() => [
    { value: 'all', label: 'Everyone', meta: String(teamSize.value) },
    { value: 'working', label: 'Working now', meta: String(props.summary.working) },
    { value: 'idle', label: 'Idle', meta: String(props.summary.idle) },
    { value: 'lunch', label: 'Lunch', meta: String(props.summary.lunch) },
    { value: 'paused', label: 'Paused', meta: String(props.summary.paused) },
    { value: 'offline', label: 'Offline', meta: String(props.summary.offline) },
    { value: 'review', label: 'Needs review', meta: String(props.summary.needs_review) },
    { value: 'blocked', label: 'Blocked', meta: String(props.summary.blocked) },
]);

const chips = computed(() => [
    { filter: 'working', label: 'Working', value: props.summary.working, dot: STATUS.working.dot, icon: null },
    { filter: 'idle', label: 'Idle', value: props.summary.idle, dot: STATUS.idle.dot, icon: null },
    { filter: 'lunch', label: 'Lunch', value: props.summary.lunch, dot: STATUS.lunch.dot, icon: null },
    { filter: 'paused', label: 'Paused', value: props.summary.paused, dot: STATUS.paused.dot, icon: null },
    { filter: 'offline', label: 'Offline', value: props.summary.offline, dot: STATUS.offline.dot, icon: null },
    { filter: 'review', label: 'Needs review', value: props.summary.needs_review, dot: null, icon: Flag },
    { filter: 'blocked', label: 'Blocked', value: props.summary.blocked, dot: null, icon: OctagonAlert },
]);

function toggleFilter(filter: string) {
    state.status = state.status === filter ? 'all' : filter;
}

const liveCount = computed(() => props.people.filter((row) => row.live).length);
const trackedToday = computed(() =>
    props.summary.tracked_seconds + (props.filters.status === 'all' && !props.filters.search ? liveCount.value * sinceLoad.value : 0),
);

const sortedPeople = computed(() =>
    [...props.people].sort(
        (a, b) => ORDER[a.status] - ORDER[b.status] || Number(!!b.current) - Number(!!a.current) || a.name.localeCompare(b.name),
    ),
);

const emptyState = computed(() => {
    if (props.filters.search) return { title: `No one matches “${props.filters.search}”`, description: 'Try a name, a task or a project.', clear: true };
    if (teamSize.value === 0) return { title: 'No team members yet', description: 'Add people on the Team page to see their day here.', clear: false };
    const messages: Record<string, string> = {
        working: 'No one is tracking time right now.',
        idle: 'No one is idle right now.',
        lunch: 'No one is on lunch right now.',
        paused: 'No one has paused their timer.',
        offline: 'Everyone has a timer going right now.',
        review: 'Nothing is waiting for review.',
        blocked: 'No one has reported a blocker today.',
    };
    return { title: 'No one here', description: messages[props.filters.status] ?? 'No one matches this filter.', clear: false };
});

function clearFilters() {
    state.search = '';
    state.status = 'all';
}

const timeline = computed(() => {
    const items = props.selected?.timeline ?? [];
    if (!items.length) return { items: [], start: 0, span: 1 };
    const start = new Date(items[0].started_at).getTime();
    const end = Math.max(now.value, ...items.map((item) => (item.ended_at ? new Date(item.ended_at).getTime() : now.value)));
    return { items, start, span: Math.max(1, end - start) };
});

function bar(item: TimelineItem) {
    const from = new Date(item.started_at).getTime();
    const to = item.ended_at ? new Date(item.ended_at).getTime() : now.value;
    return {
        left: `${((from - timeline.value.start) / timeline.value.span) * 100}%`,
        width: `${Math.max(0.6, ((to - from) / timeline.value.span) * 100)}%`,
    };
}

function timelineLabel(item: TimelineItem): string {
    if (item.kind === 'idle') return 'Idle';
    if (item.kind === 'lunch') return 'Lunch';
    return item.label ?? 'Work';
}

const PLAN_ICON: Record<PlanStatus, typeof Circle> = { planned: Circle, in_progress: CircleDot, done: CheckCircle2 };
const PLAN_LABEL: Record<PlanStatus, string> = { planned: 'Planned', in_progress: 'In progress', done: 'Done' };

const selectedTracked = computed(() =>
    props.selected ? props.selected.today.tracked_seconds + (props.selected.status === 'working' ? sinceLoad.value : 0) : 0,
);
</script>

<template>
    <Head title="Team Pulse" />

    <AppLayout :breadcrumbs="breadcrumbs">
        <div class="flex h-full flex-1 flex-col gap-4 p-4 md:p-6 lg:p-8">
            <AppPageHeader title="Team Pulse" description="See what your team is working on today." />

            <div class="flex flex-col gap-3">
                <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                    <label class="block w-full sm:max-w-sm">
                        <span class="sr-only">Search people, tasks or projects</span>
                        <AppSearchInput v-model="state.search" placeholder="Search people, tasks or projects…" shortcut="" />
                    </label>
                    <div class="w-full sm:w-44" data-testid="pulse-status">
                        <label for="pulse-status-filter" class="sr-only">Filter by status</label>
                        <AppSelect id="pulse-status-filter" v-model="state.status" :options="statusOptions" :searchable="false" class="h-9 w-full" />
                    </div>
                    <div class="w-full sm:w-52" data-testid="pulse-department">
                        <label for="pulse-department-filter" class="sr-only">Filter by department</label>
                        <AppSelect id="pulse-department-filter" v-model="state.department" :options="departmentOptions" class="h-9 w-full" />
                    </div>
                    <AppSegmentedControl v-model="state.view" :options="viewOptions" :show-counts="false" class="self-start sm:self-auto" />
                    <Button
                        v-if="canOrganize"
                        variant="ghost"
                        size="sm"
                        class="sm:ml-auto"
                        :aria-pressed="selecting"
                        @click="
                            selecting = !selecting;
                            picked = [];
                        "
                    >
                        {{ selecting ? 'Done selecting' : 'Select people' }}
                    </Button>
                </div>

                <div class="flex flex-wrap items-center gap-1.5" data-testid="pulse-summary">
                    <button
                        v-for="chip in chips"
                        :key="chip.filter"
                        type="button"
                        class="focus-visible:ring-ring/50 inline-flex h-7 items-center gap-1.5 rounded-full px-2.5 text-xs transition-colors outline-none focus-visible:ring-2 motion-reduce:transition-none"
                        :class="state.status === chip.filter ? 'bg-foreground text-background' : 'bg-muted/70 text-foreground hover:bg-muted'"
                        :aria-pressed="state.status === chip.filter"
                        @click="toggleFilter(chip.filter)"
                    >
                        <span v-if="chip.dot" class="size-1.5 rounded-full" :class="chip.dot" aria-hidden="true" />
                        <component :is="chip.icon" v-else-if="chip.icon" class="size-3" aria-hidden="true" />
                        {{ chip.label }}
                        <span class="font-semibold tabular-nums">{{ chip.value }}</span>
                    </button>
                    <p class="text-muted-foreground flex w-full flex-wrap items-center gap-x-3 gap-y-1 pt-1 text-xs lg:ml-auto lg:w-auto lg:pt-0">
                        <span><span class="text-foreground font-semibold tabular-nums">{{ formatDuration(trackedToday) }}</span> tracked today</span>
                        <span><span class="text-foreground font-semibold tabular-nums">{{ summary.completed_today }}</span> completed</span>
                        <span class="hidden sm:inline">{{ timezoneLabel }}</span>
                    </p>
                </div>
            </div>

            <div
                v-if="selecting && picked.length"
                class="bg-card flex flex-col gap-2 rounded-xl border px-4 py-3 text-sm sm:flex-row sm:items-center"
                data-testid="pulse-bulk"
            >
                <span class="font-medium">{{ picked.length }} selected</span>
                <div class="w-full sm:w-56">
                    <label for="bulk-department" class="sr-only">Department</label>
                    <AppSelect id="bulk-department" v-model="placeForm.department" :options="placeOptions" class="h-9 w-full" placeholder="Department" />
                </div>
                <Input
                    v-if="placeForm.department === '__new__'"
                    v-model="placeForm.new_department"
                    class="h-9 text-base sm:w-48 sm:text-sm"
                    placeholder="New department name"
                    aria-label="New department name"
                />
                <Button size="sm" :disabled="placeForm.processing" @click="assignPicked">Assign department</Button>
                <InputError :message="placeForm.errors.new_department ?? placeForm.errors.department" />
            </div>

            <section
                class="bg-card overflow-hidden rounded-xl border transition-opacity motion-reduce:transition-none"
                :class="listLoading && 'opacity-60'"
                :aria-busy="listLoading"
                aria-label="Team"
            >
                <AppEmptyState v-if="!people.length" compact :title="emptyState.title" :description="emptyState.description">
                    <template #icon>
                        <SearchX v-if="filters.search" class="size-5" />
                        <Users2 v-else class="size-5" />
                    </template>
                    <template v-if="emptyState.clear || filters.status !== 'all'" #actions>
                        <Button variant="outline" size="sm" @click="clearFilters">Clear filters</Button>
                    </template>
                    <template v-else-if="teamSize === 0" #actions>
                        <Button variant="outline" size="sm" as-child>
                            <Link :href="workspaceRoute('workspace.people.index')">Go to Team</Link>
                        </Button>
                    </template>
                </AppEmptyState>

                <template v-else>
                    <div
                        class="text-muted-foreground hidden grid-cols-[minmax(11rem,14rem)_minmax(0,1fr)_7rem_7rem_9rem_1rem] gap-4 border-b px-4 py-2 text-xs font-medium lg:grid"
                        aria-hidden="true"
                    >
                        <span>Person</span>
                        <span>Working on</span>
                        <span class="text-right">Current</span>
                        <span class="text-right">Today</span>
                        <span class="text-right">Finish</span>
                        <span />
                    </div>
                    <template v-for="section in sections" :key="section.group?.key ?? 'all'">
                    <div
                        v-if="section.group"
                        class="bg-muted/40 flex flex-wrap items-center gap-x-4 gap-y-1 border-b px-4 py-2 text-xs"
                        :data-testid="`pulse-group-${section.group.key}`"
                    >
                        <span class="text-foreground text-sm font-semibold">{{ section.group.name }}</span>
                        <span class="text-muted-foreground tabular-nums">{{ section.group.people }} {{ section.group.people === 1 ? 'person' : 'people' }}</span>
                        <span v-for="status in (['working', 'idle', 'lunch', 'paused', 'offline'] as Status[])" :key="status" class="inline-flex items-center gap-1 tabular-nums">
                            <span class="size-1.5 rounded-full" :class="STATUS[status].dot" aria-hidden="true" />
                            {{ STATUS[status].label }} {{ section.group.counts[status] }}
                        </span>
                        <span v-if="section.group.blocked" class="text-amber-700 dark:text-amber-300">Blocked {{ section.group.blocked }}</span>
                        <span v-if="section.group.needs_review" class="text-amber-700 dark:text-amber-300">Needs review {{ section.group.needs_review }}</span>
                        <span class="text-muted-foreground ml-auto tabular-nums">
                            <span class="text-foreground font-semibold">{{ shortDuration(section.group.tracked_seconds + section.group.live * sinceLoad) }}</span> today
                        </span>
                    </div>
                    <ul class="divide-border/70 divide-y" role="list">
                        <li v-for="row in section.rows" :key="row.public_id" class="flex items-stretch">
                            <label v-if="selecting" class="flex items-center pl-4" :for="`pick-${row.public_id}`">
                                <span class="sr-only">Select {{ row.name }}</span>
                                <input
                                    :id="`pick-${row.public_id}`"
                                    type="checkbox"
                                    class="accent-foreground size-4"
                                    :checked="picked.includes(row.public_id)"
                                    @change="togglePick(row.public_id)"
                                />
                            </label>
                            <button
                                type="button"
                                class="group focus-visible:ring-ring/50 relative grid w-full grid-cols-[auto_minmax(0,1fr)_auto] items-center gap-x-3 gap-y-0.5 px-4 py-2.5 text-left transition-colors outline-none focus-visible:ring-2 focus-visible:ring-inset motion-reduce:transition-none lg:grid-cols-[minmax(11rem,14rem)_minmax(0,1fr)_7rem_7rem_9rem_1rem] lg:gap-4"
                                :class="openPerson === row.public_id ? 'bg-muted/60' : 'hover:bg-muted/40'"
                                aria-haspopup="dialog"
                                :data-testid="`pulse-row-${row.public_id}`"
                                @click="open(row, $event)"
                            >
                                <span
                                    v-if="openPerson === row.public_id"
                                    class="bg-foreground absolute inset-y-1.5 left-0 w-0.5 rounded-full"
                                    aria-hidden="true"
                                />

                                <span class="flex min-w-0 items-center gap-2.5 max-lg:row-span-2 lg:col-span-1">
                                    <span class="relative shrink-0">
                                        <AppAvatar :name="row.name" size="sm" />
                                        <span
                                            class="ring-card absolute -right-0.5 -bottom-0.5 size-2.5 rounded-full ring-2 lg:hidden"
                                            :class="STATUS[row.status].dot"
                                            aria-hidden="true"
                                        />
                                    </span>
                                    <span class="hidden min-w-0 lg:block">
                                        <span class="block truncate text-sm font-medium">{{ row.name }}</span>
                                        <span class="flex items-center gap-1.5 text-xs" :class="STATUS[row.status].text">
                                            <span class="relative flex size-1.5" aria-hidden="true">
                                                <span
                                                    v-if="row.status === 'working'"
                                                    class="absolute inset-0 rounded-full bg-emerald-500/60 motion-safe:animate-ping"
                                                />
                                                <span class="relative size-1.5 rounded-full" :class="STATUS[row.status].dot" />
                                            </span>
                                            {{ STATUS[row.status].label }}
                                            <span v-if="row.department" class="text-muted-foreground truncate">· {{ row.department.name }}</span>
                                            <AlertTriangle v-if="row.attention" class="size-3 text-amber-600 dark:text-amber-400" aria-label="Needs attention" />
                                            <span
                                                v-if="row.open_reviews"
                                                class="text-muted-foreground inline-flex items-center gap-0.5"
                                                :title="`${row.open_reviews} to review`"
                                            >
                                                · <Flag class="size-3 text-amber-600 dark:text-amber-400" aria-hidden="true" />{{ row.open_reviews }}
                                                <span class="sr-only">to review</span>
                                            </span>
                                            <span
                                                v-if="row.plan?.total"
                                                class="text-muted-foreground inline-flex items-center gap-0.5 tabular-nums"
                                                :title="`Plan: ${row.plan.done} of ${row.plan.total} done`"
                                            >
                                                · <ListChecks class="size-3" aria-hidden="true" />{{ row.plan.done }}/{{ row.plan.total }}
                                                <span class="sr-only">plan items done</span>
                                            </span>
                                            <OctagonAlert v-if="row.plan?.blocked" class="size-3 text-amber-600 dark:text-amber-400" aria-label="Blocked" />
                                        </span>
                                    </span>
                                </span>

                                <span class="flex min-w-0 items-center gap-2 lg:hidden">
                                    <span class="truncate text-sm font-medium">{{ row.name }}</span>
                                    <span class="shrink-0 text-xs" :class="STATUS[row.status].text">{{ STATUS[row.status].label }}</span>
                                    <Flag v-if="row.open_reviews" class="size-3 shrink-0 text-amber-600 dark:text-amber-400" aria-label="Needs review" />
                                    <OctagonAlert v-if="row.plan?.blocked" class="size-3 shrink-0 text-amber-600 dark:text-amber-400" aria-label="Blocked" />
                                </span>
                                <span class="text-right text-sm font-medium tabular-nums lg:hidden">{{ shortDuration(tracked(row)) }}</span>

                                <span class="min-w-0 max-lg:col-start-2">
                                    <span class="flex min-w-0 items-center gap-1.5 text-sm" :class="row.current ? 'lg:font-medium' : 'text-muted-foreground'">
                                        <Lock v-if="row.current?.project === RESTRICTED" class="text-muted-foreground size-3.5 shrink-0" aria-hidden="true" />
                                        <span class="truncate" :class="row.current?.project === RESTRICTED && 'text-muted-foreground'">{{ workLabel(row).text }}</span>
                                        <span v-if="workLabel(row).plan" class="bg-muted text-muted-foreground shrink-0 rounded px-1.5 py-px text-[11px] font-normal">Plan</span>
                                    </span>
                                    <span v-if="workLabel(row).plan" class="text-muted-foreground block truncate text-xs">
                                        From My Day<template v-if="row.plan_item?.project"> · {{ row.plan_item.project }}</template
                                        ><template v-if="row.plan_item?.started_at"> · started {{ time(row.plan_item.started_at) }}</template>
                                    </span>
                                    <span
                                        v-else-if="context(row.status, row.current)"
                                        class="block truncate text-xs"
                                        :class="row.current?.stale ? 'text-amber-700 dark:text-amber-300' : 'text-muted-foreground'"
                                    >
                                        {{ context(row.status, row.current) }}
                                    </span>
                                </span>
                                <span class="text-muted-foreground text-right text-xs tabular-nums lg:hidden">
                                    <template v-if="row.current">{{ shortDuration(elapsed(row.current)) }} now</template>
                                </span>

                                <span class="hidden text-right lg:block">
                                    <template v-if="row.current">
                                        <span class="block text-sm tabular-nums">{{ shortDuration(elapsed(row.current)) }}</span>
                                        <span class="text-muted-foreground block text-xs tabular-nums">since {{ time(row.current.started_at) }}</span>
                                    </template>
                                    <span v-else class="text-muted-foreground/60 text-sm">—</span>
                                </span>

                                <span class="hidden text-right lg:block">
                                    <span class="block text-sm font-semibold tabular-nums">{{ shortDuration(tracked(row)) }}</span>
                                    <span class="text-muted-foreground block text-xs tabular-nums">
                                        {{ row.tasks_today }} {{ row.tasks_today === 1 ? 'task' : 'tasks' }}
                                    </span>
                                </span>

                                <span class="hidden text-right lg:block" :data-testid="`pulse-finish-${row.public_id}`">
                                    <span
                                        class="block text-sm tabular-nums"
                                        :class="{ 'text-amber-700 dark:text-amber-300': finish(row).tone === 'over', 'text-muted-foreground': finish(row).tone === 'muted' }"
                                    >
                                        {{ finish(row).primary }}
                                    </span>
                                    <span v-if="finish(row).secondary" class="text-muted-foreground block text-xs tabular-nums">{{ finish(row).secondary }}</span>
                                </span>

                                <ChevronRight
                                    class="text-muted-foreground/50 group-hover:text-foreground hidden size-4 transition-colors motion-reduce:transition-none lg:block"
                                    aria-hidden="true"
                                />
                            </button>
                        </li>
                    </ul>
                    </template>
                </template>
            </section>
        </div>

        <Sheet v-model:open="drawerOpen">
            <SheetContent side="right" class="w-full gap-0 p-0 sm:max-w-md" @open-auto-focus="focusDrawer" @close-auto-focus="restoreFocus">
                <div ref="drawerBody" tabindex="-1" class="flex h-full flex-col overflow-y-auto outline-none">
                    <div v-if="!drawerReady" class="space-y-4 p-5" aria-busy="true">
                        <div class="flex items-center gap-3">
                            <div class="bg-muted size-10 animate-pulse rounded-full motion-reduce:animate-none" />
                            <div class="space-y-2">
                                <div class="bg-muted h-4 w-40 animate-pulse rounded motion-reduce:animate-none" />
                                <div class="bg-muted h-3 w-24 animate-pulse rounded motion-reduce:animate-none" />
                            </div>
                        </div>
                        <div class="bg-muted h-16 animate-pulse rounded-lg motion-reduce:animate-none" />
                        <div class="bg-muted h-24 animate-pulse rounded-lg motion-reduce:animate-none" />
                        <SheetTitle class="sr-only">Loading</SheetTitle>
                        <SheetDescription class="sr-only">Loading this person's day</SheetDescription>
                    </div>

                    <template v-else-if="selected">
                        <SheetHeader class="flex-row items-center gap-3 space-y-0 px-5 pt-5 pr-12 pb-4">
                            <AppAvatar :name="selected.name" size="lg" />
                            <div class="min-w-0">
                                <SheetTitle class="truncate text-base">{{ selected.name }}</SheetTitle>
                                <SheetDescription class="flex items-center gap-1.5 text-xs">
                                    <span class="size-1.5 rounded-full" :class="STATUS[selected.status].dot" aria-hidden="true" />
                                    <span :class="STATUS[selected.status].text">{{ STATUS[selected.status].label }}</span>
                                    <template v-if="selected.title"><span aria-hidden="true">·</span> {{ selected.title }}</template>
                                </SheetDescription>
                            </div>
                        </SheetHeader>

                        <section class="px-5 pb-4" data-testid="pulse-placement" aria-label="Department">
                            <div v-if="!editingPlacement" class="flex items-center justify-between gap-3 text-sm">
                                <p>
                                    <span class="text-muted-foreground">Department </span>
                                    <span :class="!selected.department && 'text-muted-foreground'">{{ selected.department?.name ?? 'No department' }}</span>
                                </p>
                                <Button v-if="canOrganize" variant="ghost" size="sm" class="h-7" @click="startPlacementEdit">Edit</Button>
                            </div>
                            <form
                                v-else
                                class="grid gap-2"
                                @submit.prevent="
                                    submitPlacement([selected.public_id], () => {
                                        editingPlacement = false;
                                    })
                                "
                            >
                                <label for="drawer-department" class="text-muted-foreground text-xs">Department</label>
                                <AppSelect id="drawer-department" v-model="placeForm.department" :options="placeOptions" class="h-9 w-full" />
                                <Input
                                    v-if="placeForm.department === '__new__'"
                                    v-model="placeForm.new_department"
                                    class="h-9 text-base sm:text-sm"
                                    placeholder="New department name"
                                    aria-label="New department name"
                                />
                                <label for="drawer-title" class="text-muted-foreground text-xs">Title</label>
                                <Input id="drawer-title" v-model="placeForm.title" class="h-9 text-base sm:text-sm" maxlength="120" />
                                <InputError :message="placeForm.errors.new_department ?? placeForm.errors.department ?? placeForm.errors.title" />
                                <div class="flex justify-end gap-2">
                                    <Button type="button" variant="ghost" size="sm" @click="editingPlacement = false">Cancel</Button>
                                    <Button type="submit" size="sm" :disabled="placeForm.processing">Save</Button>
                                </div>
                            </form>
                        </section>

                        <section class="space-y-3 px-5 pb-5" data-testid="pulse-now" aria-labelledby="pulse-now-heading">
                            <h3 id="pulse-now-heading" class="text-muted-foreground text-[11px] font-medium tracking-[0.08em] uppercase">Now</h3>
                            <p
                                v-if="selected.attention"
                                class="flex items-start gap-2 rounded-lg bg-amber-500/10 px-3 py-2 text-sm text-amber-900 dark:text-amber-100"
                                data-testid="pulse-attention"
                            >
                                <AlertTriangle class="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400" aria-hidden="true" />
                                Time here was capped at the timer limit and is waiting for review. Totals never count more than the limit.
                            </p>
                            <div v-if="selected.current">
                                <p class="flex items-start gap-1.5 text-[15px] leading-snug font-semibold">
                                    <Lock v-if="selected.current.project === RESTRICTED" class="text-muted-foreground mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                    {{ headline(selected.current) }}
                                </p>
                                <p v-if="context(selected.status, selected.current)" class="text-muted-foreground mt-0.5 text-sm">
                                    {{ context(selected.status, selected.current) }}
                                </p>
                                <dl class="mt-3 flex flex-wrap gap-x-5 gap-y-1 text-sm">
                                    <div class="flex gap-1.5">
                                        <dt class="text-muted-foreground">Running</dt>
                                        <dd class="font-medium tabular-nums">{{ shortDuration(elapsed(selected.current)) }}</dd>
                                    </div>
                                    <div class="flex gap-1.5">
                                        <dt class="text-muted-foreground">Started</dt>
                                        <dd class="tabular-nums">{{ time(selected.current.started_at) }}</dd>
                                    </div>
                                </dl>
                            </div>
                            <p v-else class="text-muted-foreground text-sm">Not tracking time right now.</p>

                            <div v-if="selected.estimate?.estimate_seconds" class="bg-muted/50 space-y-2 rounded-lg p-3">
                                <div class="flex items-baseline justify-between gap-3 text-sm">
                                    <span>
                                        <span class="font-medium tabular-nums">{{ shortDuration(liveActual(selected.estimate, selected.current)) }}</span>
                                        <span class="text-muted-foreground"> of {{ shortDuration(selected.estimate.estimate_seconds) }} estimate</span>
                                    </span>
                                    <span class="text-muted-foreground text-xs tabular-nums">
                                        {{ variance(selected.estimate, liveActual(selected.estimate, selected.current)) }}
                                    </span>
                                </div>
                                <div
                                    class="bg-border h-1 overflow-hidden rounded-full"
                                    role="progressbar"
                                    aria-label="Actual time against estimate"
                                    :aria-valuenow="Math.round(liveActual(selected.estimate, selected.current) / 60)"
                                    :aria-valuemax="Math.round(selected.estimate.estimate_seconds / 60)"
                                    aria-valuemin="0"
                                >
                                    <div class="bg-foreground/50 h-full rounded-full" :style="{ width: progress(selected.estimate, liveActual(selected.estimate, selected.current)) }" />
                                </div>
                            </div>
                            <p v-else-if="selected.current?.task" class="text-muted-foreground text-xs">
                                No estimate on this task · {{ shortDuration(selected.estimate?.actual_seconds ?? 0) }} tracked in total
                            </p>
                        </section>

                        <section class="space-y-3 border-t px-5 py-5" data-testid="pulse-plan" aria-labelledby="pulse-plan-heading">
                            <div class="flex items-baseline justify-between gap-3">
                                <h3 id="pulse-plan-heading" class="text-muted-foreground text-[11px] font-medium tracking-[0.08em] uppercase">Today's plan</h3>
                                <span v-if="selected.plan?.items.length" class="text-muted-foreground text-xs tabular-nums">
                                    {{ selected.plan.items.filter((item) => item.status === 'done').length }} of {{ selected.plan.items.length }} done
                                </span>
                            </div>
                            <p v-if="!selected.plan" class="text-muted-foreground text-sm">No plan shared for today.</p>
                            <template v-else>
                                <p
                                    v-if="selected.plan.blockers"
                                    class="flex items-start gap-2 rounded-lg bg-amber-500/10 px-3 py-2 text-sm text-amber-900 dark:text-amber-100"
                                >
                                    <OctagonAlert class="mt-0.5 size-4 shrink-0 text-amber-600 dark:text-amber-400" aria-hidden="true" />
                                    <span><span class="font-medium">Blocked:</span> {{ selected.plan.blockers }}</span>
                                </p>
                                <ul class="space-y-2">
                                    <li v-for="item in selected.plan.items" :key="item.public_id" class="flex items-start gap-2.5 text-sm">
                                        <component :is="PLAN_ICON[item.status]" class="mt-0.5 size-4 shrink-0" :class="item.status === 'planned' ? 'text-muted-foreground' : 'text-emerald-600 dark:text-emerald-400'" aria-hidden="true" />
                                        <div class="min-w-0 flex-1">
                                            <p class="flex items-center gap-1.5">
                                                <Lock v-if="item.title === null" class="text-muted-foreground size-3.5 shrink-0" aria-hidden="true" />
                                                <span class="truncate" :class="[item.title === null && 'text-muted-foreground', item.status === 'done' && 'text-muted-foreground']">
                                                    {{ item.title ?? RESTRICTED }}
                                                </span>
                                            </p>
                                            <p class="text-muted-foreground flex flex-wrap gap-x-2 text-xs tabular-nums">
                                                <span class="sr-only">{{ PLAN_LABEL[item.status] }}.</span>
                                                <span>{{ item.is_task ? (item.title === null ? 'Task' : item.project) : 'Custom' }}</span>
                                                <span v-if="item.started_at">Started {{ time(item.started_at) }}</span>
                                                <span v-if="item.completed_at">Done {{ time(item.completed_at) }}</span>
                                                <span v-if="item.tracked_seconds">{{ shortDuration(item.tracked_seconds) }} tracked</span>
                                            </p>
                                        </div>
                                    </li>
                                </ul>
                            </template>
                        </section>

                        <section class="space-y-3 border-t px-5 py-5" data-testid="pulse-today" aria-labelledby="pulse-today-heading">
                            <h3 id="pulse-today-heading" class="text-muted-foreground text-[11px] font-medium tracking-[0.08em] uppercase">Today</h3>
                            <p class="text-sm">
                                <span class="text-2xl font-semibold tracking-tight tabular-nums">{{ shortDuration(selectedTracked) }}</span>
                                <span class="text-muted-foreground"> tracked</span>
                                <span v-if="selected.today.expected_seconds" class="text-muted-foreground"> of {{ shortDuration(selected.today.expected_seconds) }} expected</span>
                            </p>
                            <dl class="grid grid-cols-4 gap-2 text-sm">
                                <div>
                                    <dt class="text-muted-foreground text-xs">Lunch</dt>
                                    <dd class="tabular-nums">{{ shortDuration(selected.today.lunch_seconds) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-muted-foreground text-xs">Idle</dt>
                                    <dd class="tabular-nums">{{ shortDuration(selected.today.idle_seconds) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-muted-foreground text-xs">Tasks</dt>
                                    <dd class="tabular-nums">{{ selected.today.tasks_worked }}</dd>
                                </div>
                                <div>
                                    <dt class="text-muted-foreground text-xs">Completed</dt>
                                    <dd class="tabular-nums">{{ selected.today.tasks_completed }}</dd>
                                </div>
                            </dl>
                        </section>

                        <section class="space-y-3 border-t px-5 py-5" data-testid="pulse-timeline" aria-labelledby="pulse-timeline-heading">
                            <h3 id="pulse-timeline-heading" class="text-muted-foreground text-[11px] font-medium tracking-[0.08em] uppercase">Timeline</h3>
                            <p v-if="!timeline.items.length" class="text-muted-foreground text-sm">No tracked time today yet.</p>
                            <template v-else>
                                <div class="bg-muted relative h-1.5 overflow-hidden rounded-full" aria-hidden="true">
                                    <span
                                        v-for="(item, index) in timeline.items"
                                        :key="index"
                                        class="absolute inset-y-0 rounded-full"
                                        :class="BAR[item.kind]"
                                        :style="bar(item)"
                                    />
                                </div>
                                <ol class="space-y-0.5">
                                    <li
                                        v-for="(item, index) in timeline.items"
                                        :key="index"
                                        class="grid grid-cols-[7.5rem_minmax(0,1fr)] items-center gap-3 rounded-md py-1 text-sm"
                                    >
                                        <span class="text-muted-foreground text-xs tabular-nums">{{ range(item) }}</span>
                                        <span class="flex min-w-0 items-center gap-2">
                                            <span
                                                class="h-3.5 w-1 shrink-0 rounded-full"
                                                :class="item.kind === 'work' ? BAR.work : item.kind === 'idle' ? 'border border-amber-500/70 bg-transparent' : 'border border-sky-500/70 bg-transparent'"
                                                aria-hidden="true"
                                            />
                                            <span class="truncate" :class="item.kind !== 'work' && 'text-muted-foreground'">{{ timelineLabel(item) }}</span>
                                        </span>
                                    </li>
                                </ol>
                            </template>
                        </section>

                        <section class="space-y-2 border-t px-5 py-5" data-testid="pulse-worked-on" aria-labelledby="pulse-worked-heading">
                            <h3 id="pulse-worked-heading" class="text-muted-foreground text-[11px] font-medium tracking-[0.08em] uppercase">Worked on today</h3>
                            <p v-if="!selected.worked_on.length" class="text-muted-foreground text-sm">Nothing tracked today yet.</p>
                            <ul v-else class="divide-border/70 -my-1 divide-y">
                                <li v-for="(item, index) in selected.worked_on" :key="index" class="flex items-start justify-between gap-3 py-2 text-sm">
                                    <div class="min-w-0">
                                        <p class="flex items-center gap-1.5">
                                            <Lock v-if="item.project === RESTRICTED" class="text-muted-foreground size-3.5 shrink-0" aria-hidden="true" />
                                            <span class="truncate" :class="item.task ? 'font-medium' : 'text-muted-foreground'">
                                                {{ item.task ?? (item.project === RESTRICTED ? RESTRICTED : 'No task selected') }}
                                            </span>
                                        </p>
                                        <p class="text-muted-foreground flex items-center gap-1.5 text-xs">
                                            <span v-if="item.project !== RESTRICTED || item.task" class="truncate">{{ item.project }}</span>
                                            <span
                                                v-if="item.task"
                                                class="inline-flex shrink-0 items-center rounded px-1.5 py-px text-[11px]"
                                                :class="item.completed ? 'bg-emerald-500/10 text-emerald-700 dark:text-emerald-400' : 'bg-muted'"
                                            >
                                                {{ item.completed ? 'Done' : 'In progress' }}
                                            </span>
                                        </p>
                                    </div>
                                    <div class="shrink-0 text-right tabular-nums">
                                        <p class="font-medium">{{ shortDuration(item.seconds_today) }}</p>
                                        <p v-if="item.estimate_seconds" class="text-muted-foreground text-xs">
                                            {{ shortDuration(item.total_seconds ?? 0) }} / {{ shortDuration(item.estimate_seconds) }} est.
                                        </p>
                                        <p v-else-if="item.total_seconds !== null && item.total_seconds !== item.seconds_today" class="text-muted-foreground text-xs">
                                            {{ shortDuration(item.total_seconds) }} total
                                        </p>
                                    </div>
                                </li>
                            </ul>
                        </section>

                        <div class="mt-auto border-t px-5 py-3">
                            <Button variant="outline" size="sm" class="w-full" as-child>
                                <Link :href="workspaceRoute('workspace.time.index', { person: selected.public_id })">Open in Time</Link>
                            </Button>
                        </div>
                    </template>
                </div>
            </SheetContent>
        </Sheet>
    </AppLayout>
</template>
