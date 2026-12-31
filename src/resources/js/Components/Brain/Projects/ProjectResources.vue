<script setup>
import { computed, onMounted, watch } from "vue";
import { Link, usePage } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import PrimaryButton from "@/Components/PrimaryButton.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import EmptyState from "@/Components/Ui/EmptyState.vue";
import Notice from "@/Components/Ui/Notice.vue";
import Panel from "@/Components/Ui/Panel.vue";
import ProjectResourcesPicker from "./ProjectResourcesPicker.vue";
import { useProjectResources } from "./useProjectResources";

/**
 * The tabs "Lists and mailboxes", "Offer" and "Tools" of a project: what belongs to it. Loads when
 * it is first shown and saves with one button.
 */
const props = defineProps({
    project: { type: Object, required: true },
    // "resources", "offer" or "tools", as in the address
    part: { type: String, required: true },
    title: { type: String, required: true },
    // A project that was just made: tick what its name points to
    suggest: { type: Boolean, default: false },
});

const emit = defineEmits(["changed", "notify"]);

const { t } = useI18n();
const page = usePage();

const GATEWAYS = { stripe_product: "Stripe", polar_product: "Polar", tpay_product: "Tpay" };

/** The pickers of each part. `links` lead to where such things are made. */
const PARTS = {
    resources: () => [
        {
            key: "lists",
            types: ["list"],
            title: t("brain.projects.resources.lists.title"),
            hint: t("brain.projects.resources.lists.hint"),
            empty: t("brain.projects.resources.lists.empty"),
            links: [{ label: t("brain.projects.resources.lists.link"), href: route("mailing-lists.index") }],
        },
        {
            key: "mailboxes",
            types: ["mailbox"],
            title: t("brain.projects.resources.mailboxes.title"),
            hint: t("brain.projects.resources.mailboxes.hint"),
            empty: t("brain.projects.resources.mailboxes.empty"),
            links: [{ label: t("brain.projects.resources.mailboxes.link"), href: route("settings.mailboxes.index") }],
        },
    ],
    offer: () => [
        {
            key: "offers",
            types: Object.keys(GATEWAYS),
            title: t("brain.projects.resources.offers.title"),
            hint: t("brain.projects.resources.offers.hint"),
            empty: t("brain.projects.resources.offers.empty"),
            links: [
                { label: t("brain.projects.resources.offers.link", { name: "Stripe" }), href: route("settings.stripe-products.index") },
                { label: t("brain.projects.resources.offers.link", { name: "Polar" }), href: route("settings.polar-products.index") },
                { label: t("brain.projects.resources.offers.link", { name: "Tpay" }), href: route("settings.tpay-products.index") },
            ],
        },
    ],
    tools: () => [
        {
            key: "tools",
            types: ["connection"],
            title: t("brain.projects.resources.tools.title"),
            hint: t("brain.projects.resources.tools.hint"),
            empty: t("brain.projects.resources.tools.empty"),
            // Only the account owner may open that page, and only while the tools are switched on
            links: page.props.brainTools?.enabled
                ? [{ label: t("brain.projects.resources.tools.link"), href: route("brain.tools.index") }]
                : [],
        },
    ],
};

const pickers = computed(() => PARTS[props.part]());

const { state, load, save } = useProjectResources(
    () => props.project,
    pickers.value.flatMap(({ types }) => types),
    t,
);

onMounted(() => load({ suggest: props.suggest }));

// A default mailbox saved on the first tab may have become the project's own meanwhile; saving
// the older picture from here would take it away again
watch(
    () => props.project.default_mailbox_id,
    () => {
        if (props.part === "resources") load();
    },
);

// Kept apart from the ticks: a new array tells a picker that its options are new
const options = computed(() =>
    Object.fromEntries(
        pickers.value.map(({ key, types }) => [
            key,
            types
                .flatMap((type) => (state.options?.[type] ?? []).map((option) => ({ ...option, group: GATEWAYS[type] })))
                .sort((a, b) => a.name.localeCompare(b.name)),
        ]),
    ),
);

const hasOptions = computed(() => Object.values(options.value).some((list) => list.length > 0));

const productsWait = computed(
    () => props.part === "resources" && state.suggestedTypes.some((type) => type in GATEWAYS),
);

const submit = async () => {
    if (!(await save())) return;

    emit("changed");
    emit("notify", t("brain.projects.resources.saved"));
};
</script>

<template>
    <Panel :title="title">
        <form v-if="state.options && !state.failure" @submit.prevent="submit">
            <Notice v-if="state.suggested.length" class="mb-5">
                <p>{{ t("brain.projects.resources.suggested_note") }}</p>
                <p v-if="productsWait">{{ t("brain.projects.resources.suggested_offer") }}</p>
            </Notice>

            <!-- Closed while a save runs: its answer replaces the ticks -->
            <fieldset
                :disabled="state.saving"
                :aria-label="title"
                class="grid min-w-0 grid-cols-1 gap-x-6 gap-y-8 transition-opacity disabled:opacity-60"
                :class="{ 'lg:grid-cols-2': pickers.length > 1 }"
            >
                <template v-for="picker in pickers" :key="picker.key">
                    <ProjectResourcesPicker
                        v-if="options[picker.key].length"
                        v-model="state.picked"
                        :title="picker.title"
                        :hint="picker.hint"
                        :options="options[picker.key]"
                        :suggested="state.suggested"
                        :shared="part === 'tools'"
                    />
                    <EmptyState v-else :title="picker.empty" :description="picker.hint">
                        <Link
                            v-for="link in picker.links"
                            :key="link.href"
                            :href="link.href"
                            class="inline-flex min-h-10 items-center rounded-xl border border-slate-300 px-3.5 text-sm font-medium text-slate-700 transition-colors hover:bg-slate-50 dark:border-slate-600 dark:text-slate-200 dark:hover:bg-slate-700/60"
                        >
                            {{ link.label }}
                        </Link>
                    </EmptyState>
                </template>
            </fieldset>

            <template v-if="hasOptions">
                <Notice v-if="state.refusal" tone="danger" class="mt-5">{{ state.refusal }}</Notice>
                <div class="mt-5 flex justify-end">
                    <PrimaryButton type="submit" :disabled="state.saving || state.loading">
                        {{ state.saving ? t("common.saving") : t("common.save") }}
                    </PrimaryButton>
                </div>
            </template>
        </form>
        <Notice v-else-if="state.failure" tone="danger">
            <p>{{ state.failure }}</p>
            <SecondaryButton class="mt-3" @click="load({ suggest })">{{ t("brain.projects.knowledge.retry") }}</SecondaryButton>
        </Notice>
        <p v-else role="status" class="text-sm text-slate-600 dark:text-slate-400">{{ t("common.loading") }}</p>
    </Panel>
</template>
