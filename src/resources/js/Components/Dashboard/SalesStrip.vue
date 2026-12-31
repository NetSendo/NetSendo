<script setup>
import { computed } from "vue";
import { Link } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import Sparkline from "@/Components/Ui/Sparkline.vue";
import { formatMoney } from "@/Components/Sales/money";

/**
 * Money first: what the account earned in the period, in its main currency, with the other
 * currencies in a line each below. Every figure opens the ledger entries it was counted from.
 */
const props = defineProps({
    // The `sales` part of the dashboard figures; null while they load
    sales: { type: Object, default: null },
    period: { type: Number, required: true },
    loading: { type: Boolean, default: false },
});

const { t, locale } = useI18n();

const money = (amount, currency) => formatMoney(amount, currency, locale.value);
const number = (value) => new Intl.NumberFormat(locale.value).format(value ?? 0);
const decimal = (value) =>
    new Intl.NumberFormat(locale.value, { maximumFractionDigits: 1 }).format(Math.abs(value ?? 0));

const main = computed(() => props.sales?.currencies?.[0] ?? null);
const others = computed(() => (props.sales?.currencies ?? []).slice(1));

const entries = (query = {}) => route("sales.index", { period: props.period, ...query });

// Stated only against something: "+100%" beside a previous value of zero says nothing
const change = (percent) =>
    percent ? { up: percent > 0, text: `${decimal(percent)}%` } : null;
const countChange = (now, before) =>
    before > 0 ? change(Math.round(((now - before) / before) * 1000) / 10) : null;

const tiles = computed(() => {
    const row = main.value;
    if (!row) return [];

    const currency = row.currency;

    return [
        {
            key: "revenue",
            label: t("dashboard.sales.tiles.revenue"),
            value: money(row.revenue, currency),
            href: entries({ currency }),
            series: props.sales.daily,
            change: change(row.trend),
            caption: t("dashboard.sales.tiles.previously", { value: money(row.previous, currency) }),
        },
        {
            key: "count",
            label: t("dashboard.sales.tiles.count"),
            value: number(row.sales),
            href: entries({ currency, kind: "sale" }),
            change: countChange(row.sales, row.sales_previous),
            caption: t("dashboard.sales.tiles.previously", { value: number(row.sales_previous) }),
        },
        {
            key: "average",
            label: t("dashboard.sales.tiles.average"),
            value: money(row.average, currency),
            caption: t("dashboard.sales.tiles.average_hint"),
        },
        {
            key: "refunds",
            label: t("dashboard.sales.tiles.refunds"),
            value: money(row.refunds, currency),
            href: entries({ currency, kind: "refund" }),
            caption: row.refunds_count
                ? t("dashboard.sales.tiles.refunds_count", { count: number(row.refunds_count) })
                : t("dashboard.sales.tiles.no_refunds"),
        },
    ];
});
</script>

<template>
    <section
        :aria-label="$t('dashboard.sales.tiles.label')"
        class="overflow-hidden rounded-2xl border border-slate-200 bg-white dark:border-slate-700/60 dark:bg-slate-800/50"
    >
        <div
            class="-m-px grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4"
            :class="{ 'opacity-60 transition-opacity': loading && sales }"
        >
            <template v-if="main">
                <div
                    v-for="tile in tiles"
                    :key="tile.key"
                    class="flex min-w-0 flex-col gap-2 border-l border-t border-slate-200 p-5 dark:border-slate-700/60"
                >
                    <div class="text-sm font-medium text-slate-600 dark:text-slate-400">
                        {{ tile.label }}
                    </div>
                    <!-- The amount never breaks inside the number: when the tile is too narrow the line of revenue moves below it -->
                    <div class="flex flex-wrap items-end justify-between gap-x-4 gap-y-2">
                        <component
                            :is="tile.href ? Link : 'div'"
                            :href="tile.href"
                            :title="tile.href ? $t('dashboard.sales.tiles.open') : null"
                            class="whitespace-nowrap text-3xl font-semibold leading-none tracking-tight tabular-nums text-slate-900 dark:text-white"
                            :class="{
                                'rounded underline-offset-4 hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-indigo-500':
                                    tile.href,
                            }"
                        >
                            {{ tile.value }}
                        </component>
                        <Sparkline
                            v-if="tile.series"
                            :values="tile.series"
                            class="h-8 w-24 shrink-0 text-emerald-600 dark:text-emerald-400"
                        />
                    </div>
                    <div
                        class="flex min-h-5 flex-wrap items-center gap-x-2 text-xs text-slate-600 dark:text-slate-400"
                    >
                        <span
                            v-if="tile.change"
                            class="inline-flex items-center gap-0.5 font-semibold tabular-nums"
                            :class="
                                tile.change.up
                                    ? 'text-emerald-700 dark:text-emerald-400'
                                    : 'text-rose-700 dark:text-rose-400'
                            "
                        >
                            <svg
                                aria-hidden="true"
                                class="h-3.5 w-3.5"
                                :class="{ 'rotate-180': !tile.change.up }"
                                viewBox="0 0 24 24"
                                fill="none"
                                stroke="currentColor"
                                stroke-width="2.5"
                                stroke-linecap="round"
                                stroke-linejoin="round"
                            >
                                <path d="M12 19V5M5 12l7-7 7 7" />
                            </svg>
                            <span class="sr-only">{{
                                tile.change.up ? $t("dashboard.kpi.up") : $t("dashboard.kpi.down")
                            }}</span>
                            {{ tile.change.text }}
                        </span>
                        <span class="tabular-nums">{{ tile.caption }}</span>
                    </div>
                </div>
            </template>

            <template v-else>
                <div
                    v-for="n in 4"
                    :key="n"
                    class="flex flex-col gap-3 border-l border-t border-slate-200 p-5 dark:border-slate-700/60"
                >
                    <div class="h-4 w-28 animate-pulse rounded bg-slate-200 dark:bg-slate-700"></div>
                    <div class="h-8 w-24 animate-pulse rounded bg-slate-200 dark:bg-slate-700"></div>
                    <div class="h-3 w-32 animate-pulse rounded bg-slate-200 dark:bg-slate-700"></div>
                </div>
            </template>
        </div>

        <!-- Never added to the main currency: a line of its own for each -->
        <ul
            v-if="others.length"
            class="flex flex-col gap-1 border-t border-slate-200 px-5 py-3 text-sm text-slate-600 dark:border-slate-700/60 dark:text-slate-400"
        >
            <li v-for="row in others" :key="row.currency" class="tabular-nums">
                <Link
                    :href="entries({ currency: row.currency })"
                    class="font-semibold text-slate-900 underline-offset-4 hover:underline dark:text-white"
                    >{{ row.currency }}</Link
                >:
                {{
                    $t("dashboard.sales.tiles.other", {
                        revenue: money(row.revenue, row.currency),
                        count: number(row.sales),
                        refunds: money(row.refunds, row.currency),
                    })
                }}
            </li>
        </ul>
    </section>
</template>
