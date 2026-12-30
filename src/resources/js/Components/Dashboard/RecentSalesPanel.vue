<script setup>
import { Link } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import Panel from "@/Components/Ui/Panel.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import { formatMoney } from "@/Components/Sales/money";
import { useDateTime } from "@/Composables/useDateTime";

/** The latest payments of the period: who paid, for what, and what brought the sale. */
const props = defineProps({
    // Rows of the ledger as the server presents them
    entries: { type: Array, required: true },
    period: { type: Number, required: true },
    // The time zone the period is counted in: a payment of "today" must carry today's date
    timezone: { type: String, required: true },
    loading: { type: Boolean, default: false },
});

const { t, locale } = useI18n();
const { formatDate } = useDateTime();

const money = (entry) => formatMoney(entry.amount, entry.currency, locale.value);

const when = (date) =>
    formatDate(date, null, {
        year: undefined,
        month: "short",
        hour: "2-digit",
        minute: "2-digit",
        timeZone: props.timezone,
    });

// A message or funnel that is gone keeps the sale attributed, but has no page to open
const thanksLabel = (thanks) =>
    thanks.label || t(`dashboard.sales.recent.${thanks.type === "funnel" ? "funnel" : "campaign"}`);
const thanksHref = (thanks) => {
    if (!thanks.label) return null;
    return thanks.type === "funnel" ? route("funnels.edit", thanks.id) : route("messages.stats", thanks.id);
};
</script>

<template>
    <Panel :title="$t('dashboard.sales.recent.title')" flush>
        <template #actions>
            <Link
                :href="route('sales.index', { period: props.period })"
                class="font-semibold text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
            >
                {{ $t("dashboard.sales.see_all") }}
            </Link>
        </template>

        <p
            v-if="!entries.length"
            class="flex flex-1 items-center justify-center px-5 py-12 text-center text-sm text-slate-600 dark:text-slate-400"
        >
            {{ $t("dashboard.sales.recent.empty") }}
        </p>

        <div v-else class="relative overflow-x-auto" :class="{ 'opacity-60 transition-opacity': loading }">
            <table class="w-full text-sm">
                <thead>
                    <tr
                        class="border-b border-slate-200 text-left text-xs text-slate-600 dark:border-slate-700/60 dark:text-slate-400"
                    >
                        <th scope="col" class="px-5 py-2 font-medium">
                            {{ $t("dashboard.sales.recent.columns.buyer") }}
                        </th>
                        <th scope="col" class="px-3 py-2 font-medium max-md:hidden">
                            {{ $t("dashboard.sales.recent.columns.thanks_to") }}
                        </th>
                        <th scope="col" class="px-3 py-2 font-medium max-sm:hidden">
                            {{ $t("dashboard.sales.recent.columns.when") }}
                        </th>
                        <th scope="col" class="py-2 pl-3 pr-5 text-right font-medium">
                            {{ $t("dashboard.sales.recent.columns.amount") }}
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="entry in entries"
                        :key="entry.id"
                        class="border-b border-slate-100 last:border-0 dark:border-slate-700/40"
                    >
                        <td class="max-w-0 px-5 py-3 max-sm:w-full sm:w-[38%]">
                            <Link
                                v-if="entry.subscriber_id"
                                :href="route('subscribers.show', entry.subscriber_id)"
                                class="block truncate font-medium text-slate-900 hover:text-indigo-600 dark:text-white dark:hover:text-indigo-300"
                                :title="entry.email || entry.buyer"
                            >
                                {{ entry.buyer }}
                            </Link>
                            <span
                                v-else
                                class="block truncate font-medium text-slate-900 dark:text-white"
                                :title="entry.email || entry.buyer"
                            >
                                {{ entry.buyer || $t("dashboard.sales.recent.unknown_buyer") }}
                            </span>
                            <div class="truncate text-xs text-slate-600 dark:text-slate-400">
                                {{ entry.product || $t(`sales.sources.${entry.source}`) }}
                                <span class="sm:hidden"> · {{ when(entry.occurred_at) }}</span>
                            </div>
                        </td>
                        <td class="max-w-0 px-3 py-3 max-md:hidden md:w-[30%]">
                            <template v-if="entry.thanks_to">
                                <Link
                                    v-if="thanksHref(entry.thanks_to)"
                                    :href="thanksHref(entry.thanks_to)"
                                    class="block truncate text-slate-900 hover:text-indigo-600 dark:text-slate-100 dark:hover:text-indigo-300"
                                    :title="thanksLabel(entry.thanks_to)"
                                >
                                    {{ thanksLabel(entry.thanks_to) }}
                                </Link>
                                <span v-else class="block truncate text-slate-900 dark:text-slate-100">
                                    {{ thanksLabel(entry.thanks_to) }}
                                </span>
                            </template>
                            <span v-else class="text-slate-500 dark:text-slate-400">
                                {{ $t("dashboard.sales.sources.unattributed") }}
                            </span>
                        </td>
                        <td class="whitespace-nowrap px-3 py-3 tabular-nums text-slate-600 max-sm:hidden dark:text-slate-400">
                            {{ when(entry.occurred_at) }}
                        </td>
                        <td class="whitespace-nowrap py-3 pl-3 pr-5 text-right">
                            <StatusPill v-if="entry.kind === 'refund'" tone="warning" class="mr-2">
                                {{ $t("dashboard.sales.recent.refund") }}
                            </StatusPill>
                            <span
                                class="font-semibold tabular-nums"
                                :class="
                                    entry.amount < 0
                                        ? 'text-rose-700 dark:text-rose-400'
                                        : 'text-slate-900 dark:text-white'
                                "
                            >
                                {{ money(entry) }}
                            </span>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </Panel>
</template>
