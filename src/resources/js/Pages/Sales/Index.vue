<script setup>
import { computed, onBeforeUnmount, ref, watch } from "vue";
import { Head, Link, router } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import debounce from "lodash/debounce";
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import EmptyState from "@/Components/Ui/EmptyState.vue";
import PageHeader from "@/Components/Ui/PageHeader.vue";
import Pagination from "@/Components/Ui/Pagination.vue";
import Panel from "@/Components/Ui/Panel.vue";
import SearchField from "@/Components/Ui/SearchField.vue";
import SelectField from "@/Components/Ui/SelectField.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";
import { formatMoney } from "@/Components/Sales/money";
import { useDateTime } from "@/Composables/useDateTime";

/**
 * The ledger as a list: every payment, refund and declared value of the account, filtered the
 * way the dashboard counted its figures, with the sum of what is listed and an export.
 */
const props = defineProps({
    // A Laravel paginator of ledger rows
    entries: { type: Object, required: true },
    // { period, kind, source, attribution, currency, search }
    filters: { type: Object, required: true },
    // [{ currency, amount, count }] of everything that matches, not of the page shown
    totals: { type: Array, required: true },
    // What the account has entries for: { sources, currencies }
    options: { type: Object, required: true },
    // The time zone the periods are counted in
    timezone: { type: String, required: true },
});

const { t, te, locale } = useI18n();
const { formatDate } = useDateTime();

const DEFAULTS = { period: "30", kind: "", source: "", attribution: "", currency: "", search: "" };
const PERIODS = { 7: "d7", 30: "d30", 90: "d90", 365: "d365", all: "all" };
const KINDS = { "": "money", sale: "sale", refund: "refund", declared: "declared" };
const KIND_TONES = { refund: "warning", declared: "neutral" };

const form = ref({ ...props.filters });

// Only what differs from the default goes into the address
const query = () =>
    Object.fromEntries(Object.entries(form.value).filter(([key, value]) => value !== DEFAULTS[key]));

const reload = () => {
    reloadSoon.cancel();
    // No page number: a changed filter starts from the first page
    router.get(route("sales.index"), query(), { preserveState: true, preserveScroll: true, replace: true });
};

const reloadSoon = debounce(reload, 300);

watch(
    () => [form.value.period, form.value.kind, form.value.source, form.value.attribution, form.value.currency],
    reload,
);
watch(() => form.value.search, reloadSoon);

// Leaving the page within those 300 ms must not bring the user back
onBeforeUnmount(() => reloadSoon.cancel());

const narrowed = computed(() =>
    Object.keys(DEFAULTS).some((key) => key !== "period" && props.filters[key] !== DEFAULTS[key]),
);
// Nothing was ever booked for this account: there is nothing a filter could hide
const neverSold = computed(() => props.options.sources.length === 0);

const clear = () => {
    form.value = { ...DEFAULTS, period: form.value.period };
};

const money = (amount, currency) => formatMoney(amount, currency, locale.value);
const number = (value) => new Intl.NumberFormat(locale.value).format(value ?? 0);
const sourceLabel = (source) => (te(`sales.sources.${source}`) ? t(`sales.sources.${source}`) : source);
const paymentLabel = (kind) => (kind && te(`sales.payment.${kind}`) ? t(`sales.payment.${kind}`) : "");

// In the zone the periods are counted in: an entry of "today" must carry today's date
const when = (date) =>
    formatDate(date, null, {
        day: "2-digit",
        month: "2-digit",
        year: "numeric",
        hour: "2-digit",
        minute: "2-digit",
        timeZone: props.timezone,
    });

// A message or funnel that is gone keeps the sale attributed, but has no page to open
const thanksLabel = (thanks) => thanks.label || t(thanks.type === "funnel" ? "sales.funnel" : "sales.campaign");
const thanksHref = (thanks) => {
    if (!thanks.label) return null;
    return thanks.type === "funnel" ? route("funnels.edit", thanks.id) : route("messages.stats", thanks.id);
};

const cell = "px-3 py-3 align-top";
const muted = "text-xs text-slate-600 dark:text-slate-400";
</script>

<template>
    <Head :title="t('sales.title')" />

    <AuthenticatedLayout>
        <template #header>
            <PageHeader :title="t('sales.title')" :subtitle="t('sales.subtitle')">
                <a
                    v-if="entries.total > 0"
                    :href="route('sales.export', query())"
                    class="inline-flex min-h-10 items-center rounded-xl border border-slate-300 bg-white px-4 text-sm font-semibold text-slate-900 transition-colors hover:bg-slate-50 dark:border-slate-600 dark:bg-slate-800 dark:text-white dark:hover:bg-slate-700"
                >
                    {{ t("sales.export") }}
                </a>
            </PageHeader>
        </template>

        <div class="mx-auto flex max-w-screen-2xl flex-col gap-5">
            <Panel flush>
                <div
                    role="group"
                    :aria-label="t('sales.filters.label')"
                    class="flex flex-wrap items-center gap-3 px-5 pb-4 pt-2"
                >
                    <SelectField v-model="form.period" :label="t('sales.filters.period')">
                        <option v-for="(key, value) in PERIODS" :key="value" :value="String(value)">
                            {{ t(`sales.periods.${key}`) }}
                        </option>
                    </SelectField>
                    <SelectField v-model="form.kind" :label="t('sales.filters.kind')">
                        <option v-for="(key, value) in KINDS" :key="key" :value="value">
                            {{ t(`sales.kinds.${key}`) }}
                        </option>
                    </SelectField>
                    <SelectField
                        v-if="options.sources.length > 1"
                        v-model="form.source"
                        :label="t('sales.filters.source')"
                    >
                        <option value="">{{ t("sales.filters.all_sources") }}</option>
                        <option v-for="source in options.sources" :key="source" :value="source">
                            {{ sourceLabel(source) }}
                        </option>
                    </SelectField>
                    <SelectField v-model="form.attribution" :label="t('sales.filters.attribution')">
                        <option value="">{{ t("sales.filters.any_attribution") }}</option>
                        <option value="attributed">{{ t("sales.attribution.attributed") }}</option>
                        <option value="none">{{ t("sales.attribution.none") }}</option>
                    </SelectField>
                    <SelectField
                        v-if="options.currencies.length > 1"
                        v-model="form.currency"
                        :label="t('sales.filters.currency')"
                    >
                        <option value="">{{ t("sales.filters.all_currencies") }}</option>
                        <option v-for="currency in options.currencies" :key="currency" :value="currency">
                            {{ currency }}
                        </option>
                    </SelectField>
                    <SearchField v-model="form.search" :placeholder="t('sales.search')" />
                </div>

                <!-- The sum of everything that matches, each currency on its own -->
                <dl
                    v-if="totals.length"
                    class="flex flex-wrap items-baseline gap-x-6 gap-y-1 border-t border-slate-200 px-5 py-3 text-sm dark:border-slate-700/60"
                >
                    <dt class="font-medium text-slate-600 dark:text-slate-400">{{ t("sales.sum") }}</dt>
                    <dd
                        v-for="total in totals"
                        :key="total.currency"
                        class="font-semibold tabular-nums text-slate-900 dark:text-white"
                    >
                        {{
                            t("sales.sum_line", {
                                amount: money(total.amount, total.currency),
                                count: number(total.count),
                            })
                        }}
                    </dd>
                </dl>

                <template v-if="entries.data.length === 0">
                    <EmptyState
                        v-if="neverSold"
                        :title="t('sales.empty.none_title')"
                        :description="t('sales.empty.none_description')"
                    />
                    <EmptyState v-else :title="t('sales.empty.title')" :description="t('sales.empty.description')">
                        <button
                            v-if="narrowed"
                            type="button"
                            class="text-sm font-semibold text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                            @click="clear"
                        >
                            {{ t("sales.empty.clear") }}
                        </button>
                    </EmptyState>
                </template>

                <div v-else class="relative overflow-x-auto border-t border-slate-200 dark:border-slate-700/60">
                    <table class="w-full text-sm">
                        <thead>
                            <tr
                                class="border-b border-slate-200 text-left text-xs text-slate-600 dark:border-slate-700/60 dark:text-slate-400"
                            >
                                <th scope="col" class="py-2.5 pl-5 pr-3 font-medium max-sm:hidden">
                                    {{ t("sales.columns.date") }}
                                </th>
                                <th scope="col" class="px-3 py-2.5 font-medium max-sm:pl-5">
                                    {{ t("sales.columns.buyer") }}
                                </th>
                                <th scope="col" class="px-3 py-2.5 font-medium max-md:hidden">
                                    {{ t("sales.columns.product") }}
                                </th>
                                <th scope="col" class="px-3 py-2.5 font-medium max-lg:hidden">
                                    {{ t("sales.columns.source") }}
                                </th>
                                <th scope="col" class="px-3 py-2.5 font-medium max-lg:hidden">
                                    {{ t("sales.columns.thanks_to") }}
                                </th>
                                <th scope="col" class="py-2.5 pl-3 pr-5 text-right font-medium">
                                    {{ t("sales.columns.amount") }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="entry in entries.data"
                                :key="entry.id"
                                class="border-b border-slate-100 transition-colors last:border-0 hover:bg-slate-50 dark:border-slate-700/40 dark:hover:bg-slate-700/20"
                            >
                                <td
                                    :class="cell"
                                    class="whitespace-nowrap pl-5 tabular-nums text-slate-900 max-sm:hidden dark:text-slate-100"
                                >
                                    {{ when(entry.occurred_at) }}
                                </td>

                                <td :class="cell" class="max-w-0 max-sm:w-full max-sm:pl-5 sm:w-[26%]">
                                    <Link
                                        v-if="entry.subscriber_id"
                                        :href="route('subscribers.show', entry.subscriber_id)"
                                        class="block truncate font-medium text-slate-900 hover:text-indigo-600 dark:text-white dark:hover:text-indigo-300"
                                    >
                                        {{ entry.buyer }}
                                    </Link>
                                    <span v-else class="block truncate font-medium text-slate-900 dark:text-white">
                                        {{ entry.buyer || t("sales.unknown_buyer") }}
                                    </span>
                                    <p v-if="entry.email && entry.email !== entry.buyer" :class="muted" class="truncate">
                                        {{ entry.email }}
                                    </p>
                                    <!-- What the hidden columns hold, where they do not fit -->
                                    <p :class="muted" class="truncate md:hidden">
                                        {{ entry.product || sourceLabel(entry.source) }}
                                    </p>
                                    <p :class="muted" class="tabular-nums sm:hidden">{{ when(entry.occurred_at) }}</p>
                                </td>

                                <td :class="cell" class="max-w-0 max-md:hidden md:w-[22%]">
                                    <p class="truncate text-slate-900 dark:text-slate-100" :title="entry.product">
                                        {{ entry.product || "—" }}
                                    </p>
                                    <p v-if="paymentLabel(entry.payment_kind)" :class="muted" class="truncate">
                                        {{ paymentLabel(entry.payment_kind) }}
                                    </p>
                                </td>

                                <td :class="cell" class="whitespace-nowrap text-slate-900 max-lg:hidden dark:text-slate-100">
                                    <a
                                        v-if="entry.provider_url"
                                        :href="entry.provider_url"
                                        target="_blank"
                                        rel="noopener noreferrer"
                                        :title="t('sales.provider')"
                                        class="underline-offset-4 hover:text-indigo-600 hover:underline dark:hover:text-indigo-300"
                                    >
                                        {{ sourceLabel(entry.source) }}
                                    </a>
                                    <template v-else>{{ sourceLabel(entry.source) }}</template>
                                </td>

                                <td :class="cell" class="max-w-0 max-lg:hidden lg:w-[22%]">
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
                                        {{ t("sales.attribution.none") }}
                                    </span>
                                </td>

                                <td :class="cell" class="whitespace-nowrap pr-5 text-right">
                                    <StatusPill
                                        v-if="KIND_TONES[entry.kind]"
                                        :tone="KIND_TONES[entry.kind]"
                                        class="mr-2"
                                    >
                                        {{ t(`sales.kind.${entry.kind}`) }}
                                    </StatusPill>
                                    <span
                                        class="font-semibold tabular-nums"
                                        :class="
                                            entry.amount < 0
                                                ? 'text-rose-700 dark:text-rose-400'
                                                : 'text-slate-900 dark:text-white'
                                        "
                                    >
                                        {{ money(entry.amount, entry.currency) }}
                                    </span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <Pagination v-if="entries.total > entries.per_page" :paginator="entries" />
            </Panel>
        </div>
    </AuthenticatedLayout>
</template>
