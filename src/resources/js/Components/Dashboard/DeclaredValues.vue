<script setup>
import { computed } from "vue";
import { Link } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import { formatMoney } from "@/Components/Sales/money";

/**
 * Values nobody paid here: deals marked as won in the CRM and purchase goals reached in
 * funnels. Always stated beside revenue, never inside it.
 */
const props = defineProps({
    // { deals: [{ currency, amount, count }], goals: [...] }
    declared: { type: Object, default: null },
    period: { type: Number, required: true },
});

const { locale } = useI18n();

const number = (value) => new Intl.NumberFormat(locale.value).format(value ?? 0);
const text = (rows) =>
    rows
        .map((row) => `${formatMoney(row.amount, row.currency, locale.value)} (${number(row.count)})`)
        .join(" + ");

const deals = computed(() => props.declared?.deals ?? []);
const goals = computed(() => props.declared?.goals ?? []);
</script>

<template>
    <div
        v-if="deals.length || goals.length"
        class="flex flex-col gap-1 text-sm text-slate-600 dark:text-slate-400"
    >
        <p class="text-xs font-medium">{{ $t("dashboard.sales.sources.declared") }}</p>
        <Link
            v-if="deals.length"
            :href="route('crm.deals.index')"
            class="tabular-nums text-slate-900 underline-offset-4 hover:underline dark:text-slate-100"
        >
            {{ $t("dashboard.sales.sources.deals", { amount: text(deals) }) }}
        </Link>
        <Link
            v-if="goals.length"
            :href="route('sales.index', { period, kind: 'declared' })"
            class="tabular-nums text-slate-900 underline-offset-4 hover:underline dark:text-slate-100"
        >
            {{ $t("dashboard.sales.sources.goals", { amount: text(goals) }) }}
        </Link>
    </div>
</template>
