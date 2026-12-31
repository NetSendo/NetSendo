<script setup>
import { computed, ref, watch } from "vue";
import { router } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import FormDialog from "@/Components/Ui/FormDialog.vue";
import Notice from "@/Components/Ui/Notice.vue";
import SearchField from "@/Components/Ui/SearchField.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";

/**
 * The products of a Stripe account, to choose which ones come into NetSendo. Asked from
 * Stripe every time the dialog opens: nothing of the list is kept.
 */
const props = defineProps({
    show: { type: Boolean, required: true },
    connectionId: { type: Number, default: null },
    connectionName: { type: String, default: "" },
});

const emit = defineEmits(["close"]);

const { t, locale } = useI18n();

// With fewer products the whole list is in view anyway
const SEARCH_FROM = 8;

const loading = ref(false);
const error = ref("");
const products = ref([]);
const withoutPrice = ref(0);
const chosen = ref(new Set());
const search = ref("");
const sending = ref(false);

const shown = computed(() => {
    const words = search.value.trim().toLowerCase();

    return words ? products.value.filter((product) => product.name.toLowerCase().includes(words)) : products.value;
});
const allShownChosen = computed(
    () => shown.value.length > 0 && shown.value.every((product) => chosen.value.has(product.stripe_product_id))
);

function price(product) {
    return new Intl.NumberFormat(locale.value, { style: "currency", currency: product.currency }).format(
        product.price / 100
    );
}

async function load() {
    loading.value = true;
    error.value = "";
    products.value = [];
    withoutPrice.value = 0;
    search.value = "";

    try {
        const response = await fetch(
            route("settings.stripe-products.catalogue", { stripe_connection_id: props.connectionId }),
            { headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" } }
        );
        const answer = await response.json();

        if (!response.ok) {
            error.value = answer.error || answer.message || t("stripe.from_stripe.failed");

            return;
        }

        products.value = answer.products;
        withoutPrice.value = answer.without_price;
        // What NetSendo has already is brought up to date only when asked for
        chosen.value = new Set(
            answer.products.filter((product) => !product.in_netsendo).map((product) => product.stripe_product_id)
        );
    } catch {
        error.value = t("stripe.from_stripe.failed");
    } finally {
        loading.value = false;
    }
}

function toggle(product) {
    const next = new Set(chosen.value);
    if (!next.delete(product.stripe_product_id)) {
        next.add(product.stripe_product_id);
    }
    chosen.value = next;
}

function toggleShown() {
    const next = new Set(chosen.value);
    const add = !allShownChosen.value;
    for (const product of shown.value) {
        if (add) {
            next.add(product.stripe_product_id);
        } else {
            next.delete(product.stripe_product_id);
        }
    }
    chosen.value = next;
}

function bringIn() {
    sending.value = true;
    router.post(
        route("settings.stripe-products.sync"),
        { stripe_connection_id: props.connectionId, products: [...chosen.value] },
        {
            preserveScroll: true,
            onSuccess: () => emit("close"),
            onFinish: () => {
                sending.value = false;
            },
        }
    );
}

watch(
    () => props.show,
    (show) => {
        if (show) {
            load();
        }
    }
);
</script>

<template>
    <FormDialog
        :show="show"
        :title="t('stripe.from_stripe.title')"
        max-width="2xl"
        :processing="sending"
        :processing-label="t('stripe.from_stripe.bringing_in')"
        :submit-label="t('stripe.from_stripe.bring_in', { count: chosen.size })"
        :submit-disabled="loading || chosen.size === 0"
        :note="connectionName ? t('stripe.from_stripe.account', { name: connectionName }) : ''"
        @close="emit('close')"
        @submit="bringIn"
    >
        <p class="text-sm text-slate-700 dark:text-slate-300">{{ t("stripe.from_stripe.lead") }}</p>

        <p v-if="loading" role="status" class="mt-6 text-sm text-slate-600 dark:text-slate-400">
            {{ t("stripe.from_stripe.loading") }}
        </p>

        <Notice v-else-if="error" tone="danger" class="mt-4">
            {{ error }}
            <button type="button" class="ml-2 font-semibold underline" @click="load">
                {{ t("stripe.from_stripe.try_again") }}
            </button>
        </Notice>

        <p v-else-if="products.length === 0" class="mt-6 text-sm text-slate-600 dark:text-slate-400">
            {{ t("stripe.from_stripe.empty") }}
        </p>

        <template v-else>
            <div class="mt-4 flex flex-wrap items-center gap-3">
                <SearchField
                    v-if="products.length >= SEARCH_FROM"
                    v-model="search"
                    :placeholder="t('stripe.from_stripe.search')"
                />
                <button
                    type="button"
                    class="min-h-10 rounded-lg px-3 text-sm font-semibold text-indigo-700 hover:bg-indigo-50 focus-visible:outline focus-visible:outline-2 focus-visible:outline-indigo-500 dark:text-indigo-300 dark:hover:bg-indigo-500/10"
                    @click="toggleShown"
                >
                    {{ allShownChosen ? t("common.deselect_all") : t("common.select_all") }}
                </button>
                <p class="ml-auto text-sm text-slate-600 dark:text-slate-400" aria-live="polite">
                    {{ t("stripe.from_stripe.chosen", { chosen: chosen.size, all: products.length }) }}
                </p>
            </div>

            <ul
                class="mt-3 divide-y divide-slate-200 rounded-xl border border-slate-200 dark:divide-slate-700/60 dark:border-slate-700/60"
            >
                <li v-for="product in shown" :key="product.stripe_product_id">
                    <label
                        class="flex cursor-pointer items-start gap-3 px-4 py-3 hover:bg-slate-50 dark:hover:bg-slate-700/30"
                    >
                        <input
                            type="checkbox"
                            class="mt-1 h-4 w-4 rounded border-slate-400 text-indigo-600 focus:ring-indigo-500"
                            :checked="chosen.has(product.stripe_product_id)"
                            @change="toggle(product)"
                        />
                        <span class="min-w-0 flex-1">
                            <span class="flex flex-wrap items-center gap-2">
                                <span class="font-medium text-slate-900 dark:text-white">{{ product.name }}</span>
                                <StatusPill v-if="product.in_netsendo" tone="info">
                                    {{ t("stripe.from_stripe.in_netsendo") }}
                                </StatusPill>
                            </span>
                            <span class="mt-0.5 block text-sm text-slate-600 dark:text-slate-400">
                                {{
                                    product.type === "subscription"
                                        ? t("stripe.subscription")
                                        : t("stripe.one_time")
                                }}
                                <template v-if="product.prices_count > 1">
                                    · {{ t("stripe.from_stripe.more_prices", { count: product.prices_count }) }}
                                </template>
                            </span>
                        </span>
                        <span class="shrink-0 font-medium tabular-nums text-slate-900 dark:text-white">
                            {{ price(product) }}
                        </span>
                    </label>
                </li>
                <li v-if="shown.length === 0" class="px-4 py-6 text-center text-sm text-slate-600 dark:text-slate-400">
                    {{ t("stripe.from_stripe.none_found") }}
                </li>
            </ul>

            <Notice v-if="withoutPrice > 0" tone="warning" class="mt-4">
                {{ t("stripe.from_stripe.without_price", { count: withoutPrice }) }}
            </Notice>
        </template>
    </FormDialog>
</template>
