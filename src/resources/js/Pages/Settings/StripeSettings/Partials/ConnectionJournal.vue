<script setup>
import { computed, ref } from "vue";
import { useI18n } from "vue-i18n";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import Notice from "@/Components/Ui/Notice.vue";
import SegmentedControl from "@/Components/Ui/SegmentedControl.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";

/**
 * What came from Stripe for one connection and what became of it, the newest first.
 * Read when the section is opened, filtered or paged; it never asks by itself.
 */
const props = defineProps({
    connectionId: { type: Number, required: true },
});

const { t, locale } = useI18n();

const TONES = { accepted: "success", skipped: "neutral", error: "danger", received: "warning" };

const open = ref(false);
const filter = ref("all");
const events = ref([]);
const pagination = ref(null);
const loading = ref(false);
const failed = ref(false);

const filters = computed(() => [
    { value: "all", label: t("stripe.journal_all") },
    { value: "accepted", label: t("stripe.event_state_accepted") },
    { value: "skipped", label: t("stripe.event_state_skipped") },
    { value: "error", label: t("stripe.event_state_error") },
    { value: "received", label: t("stripe.event_state_received") },
]);

const stateLabel = (state) => t(`stripe.event_state_${state}`);

const when = (iso) =>
    new Date(iso).toLocaleString(locale.value, { dateStyle: "medium", timeStyle: "short" });

// An answer that arrives after a newer question was asked is dropped
let asked = 0;

const load = async (page = 1) => {
    const question = ++asked;
    loading.value = true;
    failed.value = false;

    try {
        const { data } = await window.axios.get(route("settings.stripe.connections.events", props.connectionId), {
            params: { page, state: filter.value === "all" ? undefined : filter.value },
        });
        if (question !== asked) return;
        events.value = data.events;
        pagination.value = data.pagination;
    } catch (error) {
        if (question !== asked) return;
        // Never shown as "no events": they could not be read
        events.value = [];
        pagination.value = null;
        failed.value = true;
    } finally {
        if (question === asked) loading.value = false;
    }
};

const toggle = () => {
    open.value = !open.value;
    if (open.value) load();
};

const show = (state) => {
    filter.value = state;
    load();
};
</script>

<template>
    <div>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <h3 class="text-sm font-semibold text-slate-900 dark:text-white">{{ t("stripe.journal_title") }}</h3>
            <SecondaryButton
                type="button"
                :aria-expanded="open"
                :aria-controls="`stripe-journal-${connectionId}`"
                @click="toggle"
            >
                {{ open ? t("stripe.journal_hide") : t("stripe.journal_show") }}
            </SecondaryButton>
        </div>

        <div v-if="open" :id="`stripe-journal-${connectionId}`" class="mt-3 min-w-0 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <SegmentedControl
                    :model-value="filter"
                    :options="filters"
                    :label="t('stripe.journal_filter')"
                    @update:model-value="show"
                />
                <button
                    type="button"
                    class="text-sm font-medium text-indigo-600 hover:text-indigo-500 disabled:opacity-50 dark:text-indigo-400 dark:hover:text-indigo-300"
                    :disabled="loading"
                    @click="load(pagination?.current_page ?? 1)"
                >
                    {{ t("stripe.journal_refresh") }}
                </button>
            </div>

            <Notice v-if="failed" tone="danger">{{ t("stripe.journal_failed") }}</Notice>
            <p v-else-if="loading && !events.length" role="status" class="text-sm text-slate-600 dark:text-slate-400">
                {{ t("common.loading") }}
            </p>
            <p v-else-if="!events.length" class="text-sm text-slate-600 dark:text-slate-400">
                {{ filter === "all" ? t("stripe.journal_empty") : t("stripe.journal_empty_filtered") }}
            </p>

            <ul
                v-else
                class="divide-y divide-slate-200 border-y border-slate-200 dark:divide-slate-700/60 dark:border-slate-700/60"
                :class="{ 'opacity-60': loading }"
            >
                <li v-for="event in events" :key="event.id" class="min-w-0 py-3 text-sm">
                    <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-1">
                        <span class="min-w-0 break-words font-medium text-slate-900 dark:text-white">
                            {{ event.type_label }}
                        </span>
                        <StatusPill :tone="TONES[event.state] ?? 'neutral'">{{ stateLabel(event.state) }}</StatusPill>
                    </div>
                    <p v-if="event.reason_label" class="mt-0.5 break-words text-slate-700 dark:text-slate-300">
                        {{ event.reason_label }}
                    </p>
                    <p class="mt-1 flex flex-wrap items-center gap-x-3 gap-y-1 text-xs text-slate-600 dark:text-slate-400">
                        <span class="tabular-nums">{{ when(event.occurred_at) }}</span>
                        <span v-if="event.attempts > 1">{{ t("stripe.journal_attempts", { count: event.attempts }) }}</span>
                        <a
                            v-if="event.object_url"
                            :href="event.object_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                            >{{ t("stripe.journal_open") }}</a
                        >
                        <span v-if="event.object_id" class="min-w-0 break-all font-mono">{{ event.object_id }}</span>
                    </p>
                </li>
            </ul>

            <p v-if="events.some((event) => event.state === 'error')" class="text-xs text-slate-600 dark:text-slate-400">
                {{ t("stripe.journal_retry_note") }}
            </p>

            <div
                v-if="pagination && pagination.last_page > 1"
                class="flex flex-wrap items-center justify-between gap-3 text-sm text-slate-600 dark:text-slate-400"
            >
                <SecondaryButton
                    type="button"
                    :disabled="loading || pagination.current_page <= 1"
                    @click="load(pagination.current_page - 1)"
                >
                    {{ t("common.previous") }}
                </SecondaryButton>
                <span class="tabular-nums">
                    {{ t("stripe.journal_page", { page: pagination.current_page, last: pagination.last_page }) }}
                </span>
                <SecondaryButton
                    type="button"
                    :disabled="loading || pagination.current_page >= pagination.last_page"
                    @click="load(pagination.current_page + 1)"
                >
                    {{ t("common.next") }}
                </SecondaryButton>
            </div>
        </div>
    </div>
</template>
