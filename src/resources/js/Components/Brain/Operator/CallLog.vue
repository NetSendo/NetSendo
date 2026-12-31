<script setup>
import { computed, onMounted, reactive, ref } from "vue";
import { usePage } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import Notice from "@/Components/Ui/Notice.vue";
import EmptyState from "@/Components/Ui/EmptyState.vue";
import Panel from "@/Components/Ui/Panel.vue";
import SelectField from "@/Components/Ui/SelectField.vue";
import CallCard from "./CallCard.vue";
import CallRow from "./CallRow.vue";
import { askOperator } from "./requests";
import { useCallTexts } from "./useCallTexts";

/** The journal of what Brain did with the tools, newest first, under the calls that still wait. */
const props = defineProps({
    // { project } narrows the journal to one project of Brain, or to "none". The page mounts it anew for another
    project: { type: Object, default: () => ({}) },
    // The calls that wait for the owner, of the operator's state
    pending: { type: Array, required: true },
    // The owner has stopped all tools
    stopped: { type: Boolean, default: false },
});

const emit = defineEmits([
    // A call was decided, so the operator's state has to be read again
    "changed",
]);

const page = usePage();
const { t, locale } = useI18n();
const { outcomes } = useCallTexts();

// The laravel page of calls last read, or null
const journal = ref(null);
const failure = ref("");
const loading = ref(false);
const filters = reactive({ connection_id: "", outcome: "" });
const connections = ref([]);

const isFiltered = computed(() => Object.values(filters).some(Boolean));

let last = 0;
// The page asked for last, also while its answer is on the way
let wanted = 1;

const load = async (number = wanted) => {
    wanted = number;
    const mine = ++last;
    loading.value = true;

    const { answer, failure: refused } = await askOperator(t, "get", "calls", {
        params: { page: number, ...props.project, ...Object.fromEntries(Object.entries(filters).filter(([, value]) => value)) },
    });

    if (mine !== last) return;

    loading.value = false;
    failure.value = refused?.message ?? "";
    if (!answer) return;

    // There are fewer pages now than when this one was opened
    if (answer.current_page > answer.last_page) return load(answer.last_page);
    journal.value = answer;
};

/** For the page's own refresh: it never gets in the way of what the reader has asked for. */
const refresh = () => {
    if (!loading.value) load();
};

const filter = (name, value) => {
    filters[name] = value;
    load(1);
};

const clear = () => {
    Object.assign(filters, { connection_id: "", outcome: "" });
    load(1);
};

/**
 * The names for the filter. No JSON route lists the connections, so the props of the tools page
 * are asked for, as Inertia itself does it. Without an answer the filter is left out.
 */
const loadConnections = async () => {
    try {
        const { data } = await window.axios.get("/brain/tools", {
            headers: {
                "X-Inertia": "true",
                "X-Inertia-Version": page.version ?? "",
                "X-Inertia-Partial-Component": "Brain/Tools/Index",
                "X-Inertia-Partial-Data": "connections",
            },
        });
        connections.value = data.props?.connections ?? [];
    } catch {
        connections.value = [];
    }
};

const onDecided = () => {
    emit("changed");
    load();
};

const number = (value) => new Intl.NumberFormat(locale.value).format(value ?? 0);

onMounted(() => {
    load();
    loadConnections();
});

defineExpose({ refresh });
</script>

<template>
    <div class="space-y-4">
        <Notice v-if="stopped" tone="danger" :title="t('brain.operator.stopped.title')">
            {{ t("brain.operator.stopped.text") }}
        </Notice>

        <section v-if="pending.length" class="space-y-3">
            <h2 class="text-base font-semibold text-slate-900 dark:text-white">
                {{ t("brain.operator.chat.waiting", { count: pending.length }) }}
            </h2>
            <CallCard
                v-for="call in pending"
                :key="call.id"
                :call="call"
                :stopped="stopped"
                @decided="onDecided"
                @outdated="onDecided"
            />
        </section>

        <Panel :title="t('brain.operator.log.title')" flush>
            <div class="flex flex-wrap items-center gap-3 px-5 pb-4">
                <p class="basis-full text-sm text-slate-600 dark:text-slate-400">{{ t("brain.operator.log.intro") }}</p>
                <SelectField
                    v-if="connections.length"
                    :model-value="filters.connection_id"
                    :label="t('brain.operator.log.connection')"
                    @update:model-value="filter('connection_id', $event)"
                >
                    <option value="">{{ t("brain.operator.log.all_connections") }}</option>
                    <option v-for="connection in connections" :key="connection.id" :value="connection.id">{{ connection.name }}</option>
                </SelectField>
                <SelectField
                    :model-value="filters.outcome"
                    :label="t('brain.operator.log.outcome')"
                    @update:model-value="filter('outcome', $event)"
                >
                    <option value="">{{ t("brain.operator.log.all_outcomes") }}</option>
                    <option v-for="(outcome, value) in outcomes" :key="value" :value="value">{{ outcome.label }}</option>
                </SelectField>
            </div>

            <div v-if="failure" class="flex flex-wrap items-center gap-3 border-t border-slate-200 px-5 py-4 dark:border-slate-700/60">
                <p role="alert" class="text-sm text-slate-900 dark:text-white">{{ failure }}</p>
                <SecondaryButton @click="load()">{{ t("common.refresh") }}</SecondaryButton>
            </div>

            <p
                v-if="!journal && loading"
                role="status"
                class="border-t border-slate-200 px-5 py-6 text-sm text-slate-600 dark:border-slate-700/60 dark:text-slate-400"
            >
                {{ t("common.loading") }}
            </p>

            <template v-if="journal">
                <EmptyState
                    v-if="journal.data.length === 0"
                    :title="isFiltered ? t('brain.operator.log.none_found') : t('brain.operator.log.empty')"
                    :description="isFiltered ? '' : t('brain.operator.log.empty_text')"
                >
                    <SecondaryButton v-if="isFiltered" @click="clear">{{ t("common.clear") }}</SecondaryButton>
                </EmptyState>

                <ul
                    v-else
                    class="divide-y divide-slate-200 border-t border-slate-200 dark:divide-slate-700/60 dark:border-slate-700/60"
                >
                    <li v-for="call in journal.data" :key="call.id" class="sm:px-1"><CallRow :call="call" dated /></li>
                </ul>

                <div
                    v-if="journal.last_page > 1"
                    class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-200 px-5 py-3 text-sm text-slate-600 dark:border-slate-700/60 dark:text-slate-400"
                >
                    <span class="tabular-nums">
                        {{ t("common.pagination.range", { from: number(journal.from), to: number(journal.to), total: number(journal.total) }) }}
                    </span>
                    <div class="flex gap-2">
                        <SecondaryButton :disabled="loading || journal.current_page <= 1" @click="load(journal.current_page - 1)">
                            {{ t("common.previous") }}
                        </SecondaryButton>
                        <SecondaryButton
                            :disabled="loading || journal.current_page >= journal.last_page"
                            @click="load(journal.current_page + 1)"
                        >
                            {{ t("common.next") }}
                        </SecondaryButton>
                    </div>
                </div>
            </template>
        </Panel>
    </div>
</template>
