<script setup>
import { computed } from "vue";
import { Link } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import Panel from "@/Components/Ui/Panel.vue";
import DeclaredValues from "@/Components/Dashboard/DeclaredValues.vue";
import { formatMoney } from "@/Components/Sales/money";

/**
 * What brought the revenue of the period: sales that followed a click in an e-mail or
 * happened in a funnel, and the rest. Values that were only declared stand below, outside
 * revenue.
 */
const props = defineProps({
    sales: { type: Object, required: true },
    period: { type: Number, required: true },
});

const { t, locale } = useI18n();

const money = (amount, currency) => formatMoney(amount, currency, locale.value);

const currencies = computed(() => props.sales.currencies ?? []);

const rows = computed(() =>
    ["attributed", "unattributed"].map((side) => {
        const main = currencies.value[0];
        // The bar speaks of the main currency; a loss has no share to draw
        const share =
            main && main.revenue > 0
                ? Math.min(100, Math.max(0, (main[side] / main.revenue) * 100))
                : 0;

        return {
            side,
            label: t(`dashboard.sales.sources.${side}`),
            hint: t(`dashboard.sales.sources.${side}_hint`),
            // The main currency always, another only when it has something on this side
            amount: currencies.value
                .filter((row, index) => index === 0 || row[side] !== 0)
                .map((row) => money(row[side], row.currency))
                .join(" + "),
            share,
            shareText: t("dashboard.sales.sources.share", {
                percent: `${new Intl.NumberFormat(locale.value, { maximumFractionDigits: 0 }).format(share)}%`,
            }),
            href: route("sales.index", {
                period: props.period,
                attribution: side === "attributed" ? "attributed" : "none",
            }),
        };
    }),
);
</script>

<template>
    <Panel :title="$t('dashboard.sales.sources.title')">
        <ul class="flex flex-col gap-5">
            <li v-for="row in rows" :key="row.side" class="flex flex-col gap-1.5">
                <div class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5">
                    <Link
                        :href="row.href"
                        :title="$t('dashboard.sales.tiles.open')"
                        class="text-sm font-medium text-slate-900 underline-offset-4 hover:underline dark:text-white"
                    >
                        {{ row.label }}
                    </Link>
                    <span class="text-sm font-semibold tabular-nums text-slate-900 dark:text-white">
                        {{ row.amount }}
                    </span>
                </div>
                <div
                    class="h-2 overflow-hidden rounded-full bg-slate-100 dark:bg-slate-700/60"
                    role="presentation"
                >
                    <div
                        class="h-full rounded-full"
                        :class="row.side === 'attributed' ? 'bg-emerald-600 dark:bg-emerald-500' : 'bg-slate-400 dark:bg-slate-500'"
                        :style="{ width: `${row.share}%` }"
                    ></div>
                </div>
                <p class="text-xs text-slate-600 dark:text-slate-400">
                    <span class="tabular-nums">{{ row.shareText }}</span> · {{ row.hint }}
                </p>
            </li>
        </ul>

        <DeclaredValues
            :declared="sales.declared"
            :period="period"
            class="mt-5 border-t border-slate-200 pt-4 dark:border-slate-700/60"
        />
    </Panel>
</template>
