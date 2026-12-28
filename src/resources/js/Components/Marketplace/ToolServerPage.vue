<script setup>
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import CopyField from "@/Components/Ui/CopyField.vue";
import Notice from "@/Components/Ui/Notice.vue";
import { Head, Link, usePage } from "@inertiajs/vue3";
import { computed } from "vue";
import { useI18n } from "vue-i18n";

/**
 * A Marketplace page of a service that has its own tool server for AI agents: what the server
 * offers and how to connect it under Brain → Tools. Nothing is stored or sent from here: the
 * connection is made on the tools page, which this page opens with the server's address
 * filled in. The service's own texts come from the page; the steps are the same for all.
 */
const props = defineProps({
    name: { type: String, required: true },
    icon: { type: String, required: true },
    tone: { type: String, default: "sky", validator: (value) => ["sky", "teal", "violet"].includes(value) },
    serverUrl: { type: String, required: true },
    // The key the tools page knows this server by (its `?add=` link)
    addKey: { type: String, required: true },
    siteUrl: { type: String, required: true },
    subtitle: { type: String, required: true },
    description: { type: String, required: true },
    // [{ icon, title, description }]
    features: { type: Array, required: true },
    featuresNote: { type: String, default: "" },
    // What the account needs before it is worth connecting
    accountStep: { type: String, required: true },
    // { title, text }: a rule of the service the reader has to know first
    warning: { type: Object, default: null },
    // [{ label, href }]: the service's own pages, listed after its website
    links: { type: Array, default: () => [] },
});

const { t } = useI18n();
const page = usePage();

const GUIDE_URL = "https://github.com/NetSendo/NetSendo/blob/main/docs/BRAIN_TOOL_CONNECTIONS.md";

// The tools page exists only behind BRAIN_TOOLS_ENABLED, and only for the account owner
const toolsOpen = computed(() => page.props.brainTools?.enabled === true);

const steps = computed(() => [
    { title: t("marketplace.tool_server.steps.account.title", { name: props.name }), description: props.accountStep },
    {
        title: t("marketplace.tool_server.steps.add.title"),
        description: t("marketplace.tool_server.steps.add.description"),
    },
    {
        title: t("marketplace.tool_server.steps.sign_in.title", { name: props.name }),
        description: t("marketplace.tool_server.steps.sign_in.description", { name: props.name }),
    },
    {
        title: t("marketplace.tool_server.steps.levels.title"),
        description: t("marketplace.tool_server.steps.levels.description"),
    },
]);

const requirements = computed(() => [
    t("marketplace.tool_server.requirements.account", { name: props.name }),
    t("marketplace.tool_server.requirements.gold"),
    t("marketplace.tool_server.requirements.enabled"),
]);

const resources = computed(() => [
    { label: t("marketplace.tool_server.site_link", { name: props.name }), href: props.siteUrl },
    ...props.links,
    { label: t("marketplace.tool_server.guide_link"), href: GUIDE_URL },
]);

// Whole class names, so the stylesheet build finds them
const TONES = {
    sky: {
        band: "from-sky-600/10 to-indigo-600/10 dark:from-sky-600/20 dark:to-indigo-600/20",
        badge: "from-sky-500 to-indigo-600 ring-sky-500/20",
        link: "text-sky-600 hover:text-sky-500 dark:text-sky-400 dark:hover:text-sky-300",
        step: "bg-sky-100 dark:bg-sky-500/10 text-sky-600 dark:text-sky-400 ring-sky-500/20",
        button: "bg-sky-600 hover:bg-sky-500",
    },
    teal: {
        band: "from-teal-600/10 to-cyan-600/10 dark:from-teal-600/20 dark:to-cyan-600/20",
        badge: "from-teal-500 to-cyan-600 ring-teal-500/20",
        link: "text-teal-600 hover:text-teal-500 dark:text-teal-400 dark:hover:text-teal-300",
        step: "bg-teal-100 dark:bg-teal-500/10 text-teal-600 dark:text-teal-400 ring-teal-500/20",
        button: "bg-teal-600 hover:bg-teal-500",
    },
    violet: {
        band: "from-violet-600/10 to-indigo-600/10 dark:from-violet-600/20 dark:to-indigo-600/20",
        badge: "from-violet-500 to-indigo-600 ring-violet-500/20",
        link: "text-violet-600 hover:text-violet-500 dark:text-violet-400 dark:hover:text-violet-300",
        step: "bg-violet-100 dark:bg-violet-500/10 text-violet-600 dark:text-violet-400 ring-violet-500/20",
        button: "bg-violet-600 hover:bg-violet-500",
    },
};
const look = computed(() => TONES[props.tone]);

const cardClass =
    "rounded-2xl bg-white dark:bg-slate-800 border border-gray-200 dark:border-transparent dark:ring-1 dark:ring-white/10 shadow-sm";
const resourceClass =
    "flex items-center justify-between gap-3 rounded-xl bg-gray-50 dark:bg-white/5 px-4 py-3 text-sm text-gray-700 dark:text-slate-300 transition-colors hover:bg-gray-100 dark:hover:bg-white/10 hover:text-gray-900 dark:hover:text-white";
const buttonClass =
    "inline-flex w-full items-center justify-center rounded-xl px-4 py-2.5 text-sm font-semibold text-white transition-colors";
</script>

<template>
    <Head :title="`${name} - NetSendo Marketplace`" />

    <AuthenticatedLayout>
        <div class="py-8">
            <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
                <!-- Breadcrumb -->
                <div class="mb-8 flex items-center gap-2 text-sm text-gray-500 dark:text-slate-400">
                    <Link
                        :href="route('marketplace.index')"
                        class="hover:text-gray-900 dark:hover:text-white transition-colors"
                    >
                        Marketplace
                    </Link>
                    <span>/</span>
                    <span class="text-gray-900 dark:text-white">{{ name }}</span>
                </div>

                <div class="grid gap-8 lg:grid-cols-3">
                    <!-- Main Content -->
                    <div class="lg:col-span-2 space-y-8">
                        <!-- Hero -->
                        <div :class="[cardClass, 'overflow-hidden']">
                            <div class="bg-gradient-to-r px-6 py-10 sm:px-8 sm:py-12" :class="look.band">
                                <div class="flex items-start gap-5 sm:gap-6">
                                    <div
                                        class="flex h-16 w-16 sm:h-24 sm:w-24 shrink-0 items-center justify-center rounded-2xl bg-gradient-to-br text-3xl sm:text-4xl shadow-lg ring-4"
                                        :class="look.badge"
                                        aria-hidden="true"
                                    >
                                        {{ icon }}
                                    </div>
                                    <div class="pt-1 sm:pt-2">
                                        <h1 class="text-2xl sm:text-3xl font-bold text-gray-900 dark:text-white mb-2">
                                            {{ name }}
                                        </h1>
                                        <p class="text-base sm:text-lg text-gray-600 dark:text-slate-300">
                                            {{ subtitle }}
                                        </p>
                                    </div>
                                </div>
                            </div>
                            <div class="p-6 sm:p-8">
                                <p class="text-gray-600 dark:text-slate-400 leading-relaxed sm:text-lg">
                                    {{ description }}
                                </p>
                                <a
                                    :href="siteUrl"
                                    target="_blank"
                                    rel="noopener"
                                    class="mt-6 inline-flex items-center gap-2 text-sm font-semibold"
                                    :class="look.link"
                                >
                                    {{ t("marketplace.tool_server.open_site", { name }) }}
                                    <span aria-hidden="true">→</span>
                                </a>
                            </div>
                        </div>

                        <!-- What the tool server offers -->
                        <div :class="[cardClass, 'p-6 sm:p-8']">
                            <h2 class="text-xl font-bold text-gray-900 dark:text-white mb-6">
                                {{ t("marketplace.tool_server.features_title") }}
                            </h2>
                            <div class="grid gap-6 sm:grid-cols-2">
                                <div v-for="feature in features" :key="feature.title" class="flex gap-4">
                                    <div
                                        class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-gray-50 dark:bg-white/5 text-xl"
                                        aria-hidden="true"
                                    >
                                        {{ feature.icon }}
                                    </div>
                                    <div>
                                        <h3 class="font-semibold text-gray-900 dark:text-white">{{ feature.title }}</h3>
                                        <p class="text-sm text-gray-600 dark:text-slate-400 mt-1">
                                            {{ feature.description }}
                                        </p>
                                    </div>
                                </div>
                            </div>
                            <p v-if="featuresNote" class="mt-6 text-sm text-gray-500 dark:text-slate-400">
                                {{ featuresNote }}
                            </p>
                            <Notice v-if="warning" tone="warning" :title="warning.title" class="mt-6">
                                {{ warning.text }}
                            </Notice>
                        </div>

                        <!-- How to connect -->
                        <div :class="[cardClass, 'p-6 sm:p-8']">
                            <h2 class="text-xl font-bold text-gray-900 dark:text-white mb-6">
                                {{ t("marketplace.tool_server.setup_title") }}
                            </h2>

                            <ol class="space-y-4 mb-8">
                                <li v-for="(step, index) in steps" :key="step.title" class="flex gap-4">
                                    <div
                                        class="flex h-8 w-8 shrink-0 items-center justify-center rounded-full text-sm font-bold ring-1"
                                        :class="look.step"
                                        aria-hidden="true"
                                    >
                                        {{ index + 1 }}
                                    </div>
                                    <div>
                                        <h3 class="font-semibold text-gray-900 dark:text-white">{{ step.title }}</h3>
                                        <p class="text-sm text-gray-600 dark:text-slate-400 mt-1">
                                            {{ step.description }}
                                        </p>
                                    </div>
                                </li>
                            </ol>

                            <CopyField :label="t('marketplace.tool_server.server_url_label', { name })" :value="serverUrl" />

                            <Notice tone="info" :title="t('marketplace.tool_server.today_title')" class="mt-6">
                                {{ t("marketplace.tool_server.today_text") }}
                            </Notice>
                        </div>
                    </div>

                    <!-- Sidebar -->
                    <div class="space-y-6">
                        <!-- Connect -->
                        <div :class="[cardClass, 'p-6']">
                            <template v-if="toolsOpen">
                                <Link
                                    :href="route('brain.tools.index', { add: addKey })"
                                    :class="[buttonClass, look.button]"
                                >
                                    {{ t("marketplace.tool_server.connect_button", { name }) }}
                                </Link>
                                <p class="mt-3 text-sm text-gray-500 dark:text-slate-400">
                                    {{ t("marketplace.tool_server.connect_hint") }}
                                </p>
                            </template>
                            <template v-else>
                                <h3 class="font-semibold text-gray-900 dark:text-white mb-2">
                                    {{ t("marketplace.tool_server.off_title") }}
                                </h3>
                                <p class="text-sm text-gray-600 dark:text-slate-400">
                                    {{ t("marketplace.tool_server.off_text") }}
                                </p>
                            </template>
                        </div>

                        <!-- Requirements -->
                        <div :class="[cardClass, 'p-6']">
                            <h3 class="font-semibold text-gray-900 dark:text-white mb-4">
                                {{ t("marketplace.tool_server.requirements_title") }}
                            </h3>
                            <ul class="space-y-3">
                                <li
                                    v-for="item in requirements"
                                    :key="item"
                                    class="flex items-start gap-3 text-sm text-gray-600 dark:text-slate-400"
                                >
                                    <svg
                                        class="mt-0.5 h-4 w-4 shrink-0 text-emerald-500"
                                        fill="none"
                                        stroke="currentColor"
                                        viewBox="0 0 24 24"
                                        aria-hidden="true"
                                    >
                                        <path
                                            stroke-linecap="round"
                                            stroke-linejoin="round"
                                            stroke-width="2"
                                            d="M5 13l4 4L19 7"
                                        />
                                    </svg>
                                    {{ item }}
                                </li>
                            </ul>
                        </div>

                        <!-- Links -->
                        <div :class="[cardClass, 'p-6']">
                            <h3 class="font-semibold text-gray-900 dark:text-white mb-4">
                                {{ t("marketplace.tool_server.resources_title") }}
                            </h3>
                            <div class="space-y-3">
                                <a
                                    v-for="resource in resources"
                                    :key="resource.href"
                                    :href="resource.href"
                                    target="_blank"
                                    rel="noopener"
                                    :class="resourceClass"
                                >
                                    {{ resource.label }}
                                    <span aria-hidden="true">↗</span>
                                </a>
                            </div>
                        </div>

                        <slot name="aside" :button-class="[buttonClass, look.button]" />
                    </div>
                </div>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
