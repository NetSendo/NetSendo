<script setup>
import { Link } from "@inertiajs/vue3";
import Panel from "@/Components/Ui/Panel.vue";
import DeclaredValues from "@/Components/Dashboard/DeclaredValues.vue";

/**
 * Shown in place of the sales figures to an account that has not sold anything yet: what to
 * connect, or that the connection is ready and waits for the first payment. A row of zeros
 * would say neither.
 */
defineProps({
    // Whether a payment gateway or a shop is set up already
    connected: { type: Boolean, default: false },
    // Won deals and funnel goals of the period, shown even when nothing was paid here
    declared: { type: Object, default: null },
    period: { type: Number, required: true },
});

defineEmits(["hide"]);

const OTHER = [
    { name: "Polar", route: "settings.polar.index" },
    { name: "Tpay", route: "settings.tpay.index" },
    { name: "WooCommerce", route: "settings.woocommerce.index" },
    { name: "Shopify", route: "marketplace.shopify" },
];
</script>

<template>
    <Panel>
        <div class="flex flex-wrap items-start justify-between gap-x-8 gap-y-4">
            <div class="flex min-w-0 max-w-3xl flex-col gap-1.5">
                <h2 class="text-base font-semibold text-slate-900 dark:text-white">
                    {{ connected ? $t("dashboard.sales.invite.connected_title") : $t("dashboard.sales.invite.title") }}
                </h2>
                <p class="text-sm text-slate-600 dark:text-slate-400">
                    {{
                        connected
                            ? $t("dashboard.sales.invite.connected_description")
                            : $t("dashboard.sales.invite.description")
                    }}
                </p>
                <p v-if="!connected" class="flex flex-wrap items-center gap-x-3 gap-y-1 pt-1 text-sm text-slate-600 dark:text-slate-400">
                    <span>{{ $t("dashboard.sales.invite.other") }}</span>
                    <Link
                        v-for="source in OTHER"
                        :key="source.route"
                        :href="route(source.route)"
                        class="font-semibold text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300"
                    >
                        {{ source.name }}
                    </Link>
                </p>
                <DeclaredValues :declared="declared" :period="period" class="pt-2" />
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-3">
                <Link
                    v-if="!connected"
                    :href="route('settings.stripe.index')"
                    class="inline-flex min-h-10 items-center rounded-xl bg-indigo-600 px-4 text-sm font-semibold text-white transition-colors hover:bg-indigo-500"
                >
                    {{ $t("dashboard.sales.invite.connect_stripe") }}
                </Link>
                <button
                    type="button"
                    class="inline-flex min-h-10 items-center rounded-xl px-3 text-sm font-semibold text-slate-600 transition-colors hover:text-slate-900 dark:text-slate-400 dark:hover:text-white"
                    @click="$emit('hide')"
                >
                    {{ $t("dashboard.sales.invite.hide") }}
                </button>
            </div>
        </div>
    </Panel>
</template>
