<script setup>
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { Head, Link, router, useForm, usePage } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import axios from "axios";
import debounce from "lodash/debounce";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import CreateLink from "@/Components/Ui/CreateLink.vue";
import EmptyState from "@/Components/Ui/EmptyState.vue";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import Notice from "@/Components/Ui/Notice.vue";
import PageHeader from "@/Components/Ui/PageHeader.vue";
import Pagination from "@/Components/Ui/Pagination.vue";
import Panel from "@/Components/Ui/Panel.vue";
import SearchField from "@/Components/Ui/SearchField.vue";
import SegmentedControl from "@/Components/Ui/SegmentedControl.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import Toast from "@/Components/Ui/Toast.vue";
import { errorClass, fieldClass, labelClass } from "@/Components/Ui/fieldClass";
import { useDateTime } from "@/Composables/useDateTime";
import { useToast } from "@/Composables/useToast";

/**
 * The account's register of GDPR erasure requests: what waits and until when, what was done
 * about the finished ones, and the dialogs that add, dismiss and carry out a request.
 */
const props = defineProps({
    // A Laravel paginator
    requests: { type: Object, required: true },
    // { tab, search }
    filters: { type: Object, required: true },
    // How many requests each tab holds: { open, done, all }
    counts: { type: Object, required: true },
    // The time zone the server counts `days_left` in
    timezone: { type: String, required: true },
});

const { t, locale } = useI18n();
const { formatDate: formatDateBase } = useDateTime();
const page = usePage();
const { toast, showToast, dismiss: dismissToast } = useToast({ flash: true });

// "Nothing to do" answers (the request already waits, or is already finished). Deep, as in
// useToast: Inertia keeps the flash object when the next one is equal, and the same answer
// twice in a row has to show twice.
watch(
    () => page.props.flash,
    (flash) => showToast(flash?.info),
    { immediate: true, deep: true },
);

/* The list: tab and search ---------------------------------------------------------------- */

const TABS = {
    open: "erasure_requests.tabs.open",
    done: "erasure_requests.tabs.done",
    all: "erasure_requests.tabs.all",
};

const tab = ref(props.filters.tab);
const search = ref(props.filters.search);

const tabOptions = computed(() =>
    Object.entries(TABS).map(([value, key]) => ({ value, label: t(key), count: props.counts[value] })),
);

const reload = () => {
    reloadSoon.cancel();
    // No page number: a changed tab or search starts from the first page
    router.get(
        route("erasure-requests.index"),
        { tab: tab.value, ...(search.value ? { search: search.value } : {}) },
        { preserveState: true, preserveScroll: true, replace: true },
    );
};

const reloadSoon = debounce(reload, 300);

watch(tab, reload);
watch(search, reloadSoon);

// Leaving the page within those 300 ms must not bring the user back
onBeforeUnmount(() => reloadSoon.cancel());

/* One request ------------------------------------------------------------------------------ */

const SOURCES = {
    preferences_page: "erasure_requests.source.preferences_page",
    panel: "erasure_requests.source.panel",
    manual: "erasure_requests.source.manual",
    earlier: "erasure_requests.source.earlier",
};

const STATUSES = {
    awaiting_confirmation: { tone: "info", key: "erasure_requests.status.awaiting" },
    open: { tone: "warning", key: "erasure_requests.status.open" },
    completed: { tone: "success", key: "erasure_requests.status.completed" },
    dismissed: { tone: "neutral", key: "erasure_requests.status.dismissed" },
};

const UNCONFIRMED = { tone: "warning", key: "erasure_requests.status.unconfirmed" };

const statusOf = (request) => (request.link_expired ? UNCONFIRMED : STATUSES[request.status]);

const isFinished = (request) => ["completed", "dismissed"].includes(request.status);

const number = (value) => new Intl.NumberFormat(locale.value).format(value ?? 0);

// In the zone the days are counted in: "due today" must stand beside today's date
const formatDate = (date) =>
    formatDateBase(date, null, {
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        timeZone: props.timezone,
    });

// What an erasure counts, in the order it is listed; keys of the server not named here are left out
const AREAS = {
    subscribers: "erasure_requests.areas.subscribers",
    crm: "erasure_requests.areas.crm",
    messages: "erasure_requests.areas.messages",
    forms: "erasure_requests.areas.forms",
    webinars: "erasure_requests.areas.webinars",
    calendly: "erasure_requests.areas.calendly",
    tracking: "erasure_requests.areas.tracking",
    automations: "erasure_requests.areas.automations",
    cards: "erasure_requests.areas.cards",
    logs: "erasure_requests.areas.logs",
    files: "erasure_requests.areas.files",
};

const areaLines = (counts) =>
    Object.entries(AREAS)
        .filter(([area]) => counts?.[area] > 0)
        .map(([area, key]) => ({ area, text: t(key, { count: number(counts[area]) }) }));

// Empty when nobody knows: entries from before the register do not say who erased
const completedBy = (request) => {
    if (request.completed_by) return t("erasure_requests.completed_by", { name: request.completed_by });
    if (request.confirmed_by_person) return t("erasure_requests.completed_by_person");
    return request.source === "earlier" ? "" : t("erasure_requests.completed_by_removed_user");
};

/* The dialogs: one open at a time ---------------------------------------------------------- */

const dialog = ref(null); // "add", "erase", "dismiss"
// Stays set while the dialog fades out, so its content does not vanish first
const target = ref(null);

const addForm = useForm({ email: "", note: "" });
const eraseForm = useForm({});
const dismissForm = useForm({ reason: "" });

const processing = computed(() => addForm.processing || eraseForm.processing || dismissForm.processing);

const openDialog = (name) => {
    // What the previous action said would stand beside this dialog's buttons
    dismissToast();
    dialog.value = name;
};

const closeDialog = () => {
    if (!processing.value) dialog.value = null;
};

const submit = (form, url) => {
    if (form.processing) return;

    form.post(url, {
        preserveScroll: true,
        // A failed erasure also ends in "success" for Inertia, with the reason in the
        // session: the dialog then stays open and shows it
        onSuccess: () => {
            if (!page.props.flash?.error) dialog.value = null;
        },
        // The server may have done it before the connection broke, hence "check the list"
        onNetworkError: () => {
            showToast(t("erasure_requests.connection_lost"), false);
            return false;
        },
    });
};

// The fields are emptied by hand: after a successful post, reset() brings back what was sent
const openAdd = () => {
    addForm.clearErrors();
    addForm.email = "";
    addForm.note = "";
    openDialog("add");
};

const add = () => submit(addForm, route("erasure-requests.store"));

const openDismiss = (request) => {
    dismissForm.clearErrors();
    dismissForm.reason = "";
    target.value = request;
    openDialog("dismiss");
};

const dismissRequest = () => submit(dismissForm, route("erasure-requests.dismiss", target.value.id));

// What the erasure would remove: { counts, brain_conversations }; null until the server has said so
const preview = ref(null);
const previewFailed = ref(false);
let lastPreview = 0;

const previewLines = computed(() => areaLines(preview.value?.counts));

const loadPreview = async () => {
    const asked = ++lastPreview;
    preview.value = null;
    previewFailed.value = false;

    let answer = null;
    try {
        ({ data: answer } = await axios.get(route("erasure-requests.preview", target.value.id)));
    } catch {
        // Told apart below, together with an answer that is not a count
    }

    // The dialog was opened again, or the count asked for again, while the server was answering
    if (asked !== lastPreview) return;

    if (Number.isInteger(answer?.counts?.subscribers)) preview.value = answer;
    else previewFailed.value = true;
};

const openErase = (request) => {
    target.value = request;
    openDialog("erase");
    loadPreview();
};

const erase = () => {
    if (preview.value === null) return;
    submit(eraseForm, route("erasure-requests.erase", target.value.id));
};

const rowButton =
    "inline-flex min-h-9 items-center whitespace-nowrap rounded-lg border border-slate-300 px-2.5 text-sm font-medium transition-colors focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-500 dark:border-slate-600";
const cell = "px-3 py-3 max-xl:block max-xl:px-0 max-xl:py-1";
const detail = "mt-1 whitespace-pre-line text-xs text-slate-600 [overflow-wrap:anywhere] dark:text-slate-400";
const sectionTitle = "font-medium text-slate-900 dark:text-white";
const address =
    "rounded-lg bg-slate-100 px-3 py-2 text-sm font-medium text-slate-900 [overflow-wrap:anywhere] dark:bg-slate-700/60 dark:text-white";
</script>

<template>
    <Head :title="t('erasure_requests.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :title="t('erasure_requests.title')" :subtitle="t('erasure_requests.subtitle')">
                <CreateLink @click="openAdd">{{ t("erasure_requests.add") }}</CreateLink>
            </PageHeader>
        </template>

        <div class="mx-auto flex max-w-screen-2xl flex-col gap-4">
            <SegmentedControl
                v-model="tab"
                :options="tabOptions"
                :label="t('erasure_requests.title')"
                class="self-start"
            />

            <Panel flush>
                <div class="flex flex-wrap items-center gap-3 px-5 pb-4 pt-2">
                    <SearchField v-model="search" :placeholder="t('erasure_requests.search')" />
                </div>

                <template v-if="requests.data.length === 0">
                    <EmptyState v-if="filters.search" :title="t('erasure_requests.empty.search.title')">
                        <button
                            type="button"
                            class="text-sm font-semibold text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                            @click="search = ''"
                        >
                            {{ t("erasure_requests.empty.search.clear") }}
                        </button>
                    </EmptyState>
                    <EmptyState
                        v-else-if="filters.tab === 'open'"
                        :title="t('erasure_requests.empty.open.title')"
                        :description="t('erasure_requests.empty.open.description')"
                    />
                    <EmptyState
                        v-else-if="filters.tab === 'done'"
                        :title="t('erasure_requests.empty.done.title')"
                    />
                    <EmptyState v-else :title="t('erasure_requests.empty.all.title')" />
                </template>

                <!-- Where six columns do not fit, the rows and cells become blocks: each request is a
                     stack, with the column names it needs beside the values -->
                <div v-else class="relative overflow-x-auto border-t border-slate-200 dark:border-slate-700/60">
                    <table class="w-full text-sm max-xl:block">
                        <thead class="max-xl:hidden">
                            <tr
                                class="border-b border-slate-200 text-left text-xs text-slate-600 dark:border-slate-700/60 dark:text-slate-400"
                            >
                                <th scope="col" class="py-2.5 pl-5 pr-3 font-medium">{{ t("erasure_requests.columns.email") }}</th>
                                <th scope="col" class="px-3 py-2.5 font-medium">{{ t("erasure_requests.columns.source") }}</th>
                                <th scope="col" class="px-3 py-2.5 font-medium">{{ t("erasure_requests.columns.status") }}</th>
                                <th scope="col" class="px-3 py-2.5 font-medium">{{ t("erasure_requests.columns.requested") }}</th>
                                <th scope="col" class="px-3 py-2.5 font-medium">{{ t("erasure_requests.columns.deadline") }}</th>
                                <th scope="col" class="py-2.5 pl-3 pr-5 font-medium">
                                    <span class="sr-only">{{ t("common.actions") }}</span>
                                </th>
                            </tr>
                        </thead>
                        <tbody class="max-xl:block">
                            <tr
                                v-for="request in requests.data"
                                :key="request.id"
                                class="border-b border-slate-100 align-top transition-colors last:border-0 hover:bg-slate-50 max-xl:block max-xl:px-5 max-xl:py-3 dark:border-slate-700/40 dark:hover:bg-slate-700/20"
                            >
                                <td :class="cell" class="xl:min-w-36 xl:pl-5">
                                    <p class="font-medium text-slate-900 [overflow-wrap:anywhere] dark:text-white">
                                        {{ request.email }}
                                    </p>
                                    <p v-if="request.note" :class="detail">
                                        {{ t("erasure_requests.note_line", { note: request.note }) }}
                                    </p>
                                </td>

                                <td :class="cell" class="text-slate-900 dark:text-slate-100">
                                    <span class="text-slate-600 xl:hidden dark:text-slate-400">
                                        {{ t("erasure_requests.columns.source") }}:
                                    </span>
                                    {{ t(SOURCES[request.source]) }}
                                </td>

                                <td :class="cell" class="xl:max-w-72">
                                    <StatusPill :tone="statusOf(request).tone">{{ t(statusOf(request).key) }}</StatusPill>
                                    <p v-if="request.link_expired" :class="detail">
                                        {{ t("erasure_requests.unconfirmed_hint") }}
                                    </p>

                                    <p v-if="!isFinished(request) && request.cutoff_at" :class="detail">
                                        {{ t("erasure_requests.earlier_open", { date: formatDate(request.cutoff_at) }) }}
                                    </p>

                                    <template v-if="isFinished(request)">
                                        <p :class="detail">{{ formatDate(request.completed_at || request.dismissed_at) }}</p>
                                        <p v-if="request.status === 'completed' && completedBy(request)" :class="detail">
                                            {{ completedBy(request) }}
                                        </p>
                                        <p v-if="request.dismiss_reason" :class="detail">
                                            {{ t("erasure_requests.reason_line", { reason: request.dismiss_reason }) }}
                                        </p>
                                        <p v-if="request.logs_pending" :class="detail">
                                            {{ t("erasure_requests.logs_pending") }}
                                        </p>
                                        <!-- Not said while the clean-up that adds to it still runs -->
                                        <p v-else-if="request.status === 'completed' && request.cutoff_at" :class="detail">
                                            {{ t("erasure_requests.earlier_done") }}
                                        </p>
                                        <!-- Counted by the clean-up: null until then -->
                                        <p v-if="request.status === 'completed' && request.brain_mentions > 0" :class="detail">
                                            {{
                                                t("erasure_requests.brain_mentions", {
                                                    count: number(request.brain_mentions),
                                                })
                                            }}
                                        </p>
                                        <Notice v-if="request.external_failed > 0" tone="warning" class="mt-1">
                                            {{
                                                t("erasure_requests.external_failed", {
                                                    count: number(request.external_failed),
                                                })
                                            }}
                                        </Notice>
                                        <details v-if="areaLines(request.removed_counts).length" class="mt-1 text-xs">
                                            <summary
                                                class="cursor-pointer font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                                            >
                                                {{ t("erasure_requests.removed.title") }}
                                            </summary>
                                            <ul class="list-disc pl-4">
                                                <li v-for="line in areaLines(request.removed_counts)" :key="line.area" :class="detail">
                                                    {{ line.text }}
                                                </li>
                                            </ul>
                                        </details>
                                    </template>
                                </td>

                                <td :class="cell" class="whitespace-nowrap tabular-nums text-slate-900 dark:text-slate-100">
                                    <span class="text-slate-600 xl:hidden dark:text-slate-400">
                                        {{ t("erasure_requests.columns.requested") }}:
                                    </span>
                                    {{ formatDate(request.requested_at) }}
                                </td>

                                <td :class="[cell, { 'max-xl:hidden': isFinished(request) }]">
                                    <template v-if="!isFinished(request)">
                                        <p class="whitespace-nowrap tabular-nums text-slate-900 dark:text-slate-100">
                                            <span class="text-slate-600 xl:hidden dark:text-slate-400">
                                                {{ t("erasure_requests.columns.deadline") }}:
                                            </span>
                                            {{ formatDate(request.due_at) }}
                                        </p>
                                        <!-- The hour may have passed on the last day: "overdue" goes first -->
                                        <StatusPill v-if="request.overdue" tone="danger" class="mt-1">
                                            {{ t("erasure_requests.deadline.overdue") }}
                                        </StatusPill>
                                        <p v-else :class="detail" class="xl:whitespace-nowrap">
                                            {{
                                                request.days_left === 0
                                                    ? t("erasure_requests.deadline.today")
                                                    : t("erasure_requests.deadline.days_left", {
                                                          count: number(request.days_left),
                                                      })
                                            }}
                                        </p>
                                    </template>
                                </td>

                                <td :class="[cell, { 'max-xl:hidden': isFinished(request) }]" class="xl:pr-5">
                                    <div
                                        v-if="!isFinished(request)"
                                        class="flex gap-2 max-xl:flex-wrap max-xl:pt-1 xl:justify-end"
                                    >
                                        <button
                                            type="button"
                                            :aria-label="`${t('erasure_requests.erase')}: ${request.email}`"
                                            :class="rowButton"
                                            class="text-rose-700 hover:bg-rose-50 dark:text-rose-300 dark:hover:bg-rose-500/10"
                                            @click="openErase(request)"
                                        >
                                            {{ t("erasure_requests.erase") }}
                                        </button>
                                        <button
                                            type="button"
                                            :aria-label="`${t('erasure_requests.dismiss')}: ${request.email}`"
                                            :class="rowButton"
                                            class="text-slate-700 hover:bg-slate-100 dark:text-slate-200 dark:hover:bg-slate-700/60"
                                            @click="openDismiss(request)"
                                        >
                                            {{ t("erasure_requests.dismiss") }}
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <Pagination v-if="requests.total > 0" :paginator="requests" />
            </Panel>
        </div>

        <!-- A request that came by mail or phone -->
        <FormDialog
            :show="dialog === 'add'"
            :title="t('erasure_requests.add_dialog.title')"
            :processing="addForm.processing"
            :submit-label="t('erasure_requests.add_dialog.confirm')"
            :toast="toast"
            @close="closeDialog"
            @submit="add"
        >
            <div class="space-y-4">
                <div>
                    <label for="erasure-email" :class="labelClass">{{ t("erasure_requests.add_dialog.email") }}</label>
                    <input
                        id="erasure-email"
                        v-model="addForm.email"
                        type="email"
                        aria-required="true"
                        autocomplete="off"
                        class="mt-1"
                        :class="[fieldClass, { '!border-rose-500': addForm.errors.email }]"
                    />
                    <p v-if="addForm.errors.email" :class="errorClass">{{ addForm.errors.email }}</p>
                </div>
                <div>
                    <label for="erasure-note" :class="labelClass">{{ t("erasure_requests.add_dialog.note") }}</label>
                    <textarea
                        id="erasure-note"
                        v-model="addForm.note"
                        rows="3"
                        class="mt-1"
                        :class="[fieldClass, { '!border-rose-500': addForm.errors.note }]"
                    ></textarea>
                    <p v-if="addForm.errors.note" :class="errorClass">{{ addForm.errors.note }}</p>
                </div>
            </div>
        </FormDialog>

        <!-- Closing a request without erasing anything -->
        <FormDialog
            :show="dialog === 'dismiss'"
            :title="t('erasure_requests.dismiss_dialog.title')"
            :processing="dismissForm.processing"
            :submit-label="t('erasure_requests.dismiss_dialog.confirm')"
            :toast="toast"
            @close="closeDialog"
            @submit="dismissRequest"
        >
            <div class="space-y-4">
                <p :class="address">{{ target?.email }}</p>
                <div>
                    <label for="erasure-reason" :class="labelClass">{{ t("erasure_requests.dismiss_dialog.reason") }}</label>
                    <textarea
                        id="erasure-reason"
                        v-model="dismissForm.reason"
                        rows="3"
                        aria-required="true"
                        class="mt-1"
                        :class="[fieldClass, { '!border-rose-500': dismissForm.errors.reason }]"
                    ></textarea>
                    <p v-if="dismissForm.errors.reason" :class="errorClass">{{ dismissForm.errors.reason }}</p>
                </div>
            </div>
        </FormDialog>

        <!-- Erasing the person. Without a count from the server the confirm button stays off -->
        <FormDialog
            :show="dialog === 'erase'"
            :title="t('erasure_requests.erase_dialog.title')"
            :processing="eraseForm.processing"
            :submit-disabled="preview === null"
            danger
            :submit-label="t('erasure_requests.erase_dialog.confirm')"
            :toast="toast"
            @close="closeDialog"
            @submit="erase"
        >
            <div class="space-y-4 text-sm text-slate-700 dark:text-slate-300">
                <p :class="address">{{ target?.email }}</p>

                <Notice v-if="preview?.own_address" tone="warning">
                    <p>{{ t("erasure_requests.erase_dialog.own_address") }}</p>
                </Notice>

                <Notice v-if="previewFailed" tone="danger">
                    <p>{{ t("erasure_requests.erase_dialog.preview_failed") }}</p>
                    <button type="button" class="mt-1 min-h-9 font-semibold underline" @click="loadPreview">
                        {{ t("erasure_requests.erase_dialog.retry") }}
                    </button>
                </Notice>
                <p v-else-if="preview === null" role="status">{{ t("erasure_requests.erase_dialog.loading") }}</p>
                <div v-else-if="previewLines.length">
                    <h3 :class="sectionTitle">{{ t("erasure_requests.erase_dialog.removed_title") }}</h3>
                    <ul class="mt-1 list-disc space-y-0.5 pl-5">
                        <li v-for="line in previewLines" :key="line.area">{{ line.text }}</li>
                    </ul>
                </div>
                <p v-else :class="sectionTitle">{{ t("erasure_requests.erase_dialog.not_found") }}</p>

                <p>{{ t("erasure_requests.erase_dialog.background") }}</p>
                <div>
                    <h3 :class="sectionTitle">{{ t("erasure_requests.erase_dialog.kept_title") }}</h3>
                    <p class="mt-1">{{ t("erasure_requests.erase_dialog.kept") }}</p>
                </div>
                <div>
                    <h3 :class="sectionTitle">{{ t("erasure_requests.erase_dialog.not_searched_title") }}</h3>
                    <p class="mt-1">{{ t("erasure_requests.erase_dialog.not_searched") }}</p>
                </div>
                <div v-if="preview?.brain_conversations > 0">
                    <p>
                        {{
                            t("erasure_requests.erase_dialog.brain", {
                                count: number(preview.brain_conversations),
                            })
                        }}
                    </p>
                    <Link
                        :href="route('brain.index')"
                        class="inline-flex min-h-9 items-center font-semibold text-indigo-600 underline hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                    >
                        {{ t("erasure_requests.erase_dialog.brain_link") }}
                    </Link>
                </div>
                <p>{{ t("erasure_requests.erase_dialog.external") }}</p>
            </div>
        </FormDialog>

        <!-- A dialog is in the top layer: while one is open the page's toast would sit under it -->
        <Toast :toast="dialog ? null : toast" @close="dismissToast" />
    </AuthenticatedLayout>
</template>
