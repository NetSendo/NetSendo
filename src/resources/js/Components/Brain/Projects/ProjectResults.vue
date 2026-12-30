<script setup>
import { computed } from "vue";
import { Link } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import GoldNotice from "@/Components/License/GoldNotice.vue";
import Panel from "@/Components/Ui/Panel.vue";
import StatTiles from "@/Components/Ui/StatTiles.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import { useLicense } from "@/Composables/useLicense";
import ProjectAutonomy from "./ProjectAutonomy.vue";
import { revenueText } from "./results";

/** The tab "Work and results": what the project sold and sent, and what Brain has in hand for it. */
const props = defineProps({
    project: { type: Object, required: true },
    // [{ id, title, progress }], the active ones
    goals: { type: Array, required: true },
    // [{ id, title, status, created_at }], the newest first
    plans: { type: Array, required: true },
});

const emit = defineEmits(["changed", "notify"]);

const { t, locale } = useI18n();
const { can } = useLicense();

const figures = computed(() => {
    const { revenue_30d: revenue, sales_30d, sends_this_week, sends_limit } = props.project.stats;

    return [
        {
            key: "revenue",
            label: t("brain.projects.results.revenue"),
            value: revenueText(revenue, locale.value, { exact: true }) || "—",
            caption: revenue.length ? t("brain.projects.results.refunds_taken_off") : t("brain.projects.stats.no_sales"),
        },
        { key: "sales", label: t("brain.projects.results.sales"), value: sales_30d },
        { key: "sends", label: t("brain.projects.results.sends"), value: sends_this_week },
        {
            key: "limit",
            label: t("brain.projects.results.limit"),
            value: sends_limit ?? "—",
            caption: sends_limit === null ? t("brain.projects.results.no_limit") : t("brain.projects.results.limit_hint"),
        },
    ];
});

// The Monitor narrows itself to active projects only
const monitor = computed(() => (props.project.archived ? null : route("brain.monitor", { project: props.project.id })));

const TONES = { completed: "success", failed: "danger", pending_approval: "warning", approved: "info", executing: "info" };

const date = (value) => (value ? new Date(value).toLocaleDateString(locale.value, { dateStyle: "medium" }) : "");

const LINK =
    "inline-flex min-h-8 items-center rounded-lg text-sm font-medium text-indigo-700 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-500 dark:text-indigo-300";
</script>

<template>
    <div class="grid min-w-0 grid-cols-1 gap-4">
        <Panel v-if="!project.archived" :title="t('brain.projects.autonomous.title')">
            <ProjectAutonomy
                :project="project"
                @changed="emit('changed')"
                @notify="(...note) => emit('notify', ...note)"
            />
            <p class="mt-2 max-w-2xl text-sm text-slate-600 dark:text-slate-400">{{ t("brain.projects.autonomous.hint") }}</p>
            <GoldNotice
                v-if="!can('brain_autonomy')"
                class="mt-4"
                feature="brain_autonomy"
                :message="t('brain.projects.autonomous.locked')"
            />
        </Panel>

        <StatTiles v-if="project.stats" long :items="figures" :label="t('brain.projects.results.figures')" />
        <p v-else class="text-sm text-slate-600 dark:text-slate-400">{{ t("brain.projects.results.archived") }}</p>

        <Panel :title="t('brain.projects.results.goals')">
            <ul v-if="goals.length" class="divide-y divide-slate-200 dark:divide-slate-700/60">
                <li v-for="goal in goals" :key="goal.id" class="flex items-center justify-between gap-4 py-3 first:pt-0">
                    <span class="min-w-0 wrap-anywhere text-sm text-slate-900 dark:text-white">{{ goal.title }}</span>
                    <span class="shrink-0 text-sm tabular-nums text-slate-600 dark:text-slate-400">
                        {{ t("brain.projects.results.progress", { percent: goal.progress }) }}
                    </span>
                </li>
            </ul>
            <p v-else class="text-sm text-slate-600 dark:text-slate-400">{{ t("brain.projects.results.no_goals") }}</p>
            <Link v-if="monitor" :href="monitor" :class="LINK" class="mt-3">{{ t("brain.projects.results.goals_in_monitor") }}</Link>
        </Panel>

        <Panel :title="t('brain.projects.results.plans')">
            <ul v-if="plans.length" class="divide-y divide-slate-200 dark:divide-slate-700/60">
                <li v-for="plan in plans" :key="plan.id" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1.5 py-3 first:pt-0">
                    <span class="min-w-0 flex-1 basis-56 wrap-anywhere text-sm text-slate-900 dark:text-white">{{ plan.title }}</span>
                    <span class="flex shrink-0 items-center gap-3">
                        <span class="text-sm tabular-nums text-slate-600 dark:text-slate-400">{{ date(plan.created_at) }}</span>
                        <StatusPill :tone="TONES[plan.status] ?? 'neutral'">{{ t(`brain.projects.results.plan_status.${plan.status}`) }}</StatusPill>
                    </span>
                </li>
            </ul>
            <p v-else class="text-sm text-slate-600 dark:text-slate-400">{{ t("brain.projects.results.no_plans") }}</p>
            <Link v-if="monitor" :href="monitor" :class="LINK" class="mt-3">{{ t("brain.projects.results.plans_in_monitor") }}</Link>
        </Panel>
    </div>
</template>
