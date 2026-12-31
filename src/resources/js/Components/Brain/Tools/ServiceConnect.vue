<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from "vue";
import { Link, router } from "@inertiajs/vue3";
import { useI18n } from "vue-i18n";
import { ask, openLoginPage } from "@/Components/Brain/Tools/requests";
import PrimaryButton from "@/Components/PrimaryButton.vue";
import SecondaryButton from "@/Components/SecondaryButton.vue";
import Notice from "@/Components/Ui/Notice.vue";
import StatusPill from "@/Components/Ui/StatusPill.vue";

/**
 * One button that connects a service the panel knows (Brain → Tools and the service's
 * Marketplace page). The page sends the key of the service and nothing else: the address of
 * its tool server is the server's to know. The owner signs in on the service's own page and
 * comes back to the list of its tools.
 */
const props = defineProps({
    // { key, name, connection: { id, status } | null }: what the owner has of the service
    service: { type: Object, required: true },
    // The look of the page's own main button; without it the panel's standard buttons are used
    buttonClass: { type: [String, Array], default: "" },
    // On Brain → Tools itself: the state and the button stand in one line, without the explanation
    // that the list of connections gives, and the tools open in place (`review` is emitted)
    onToolsPage: { type: Boolean, default: false },
    // Lets the page ask before it is left: gets the action, calls it when it may go on
    through: { type: Function, default: (next) => next() },
});

const emit = defineEmits(["review"]);

const { t } = useI18n();

const linkClass =
    "self-start text-sm font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400 dark:hover:text-indigo-300";

const processing = ref(false);
const failure = ref("");

const name = computed(() => props.service.name);
const status = computed(() => props.service.connection?.status ?? null);

// A connection that was signed in once: its tools are on the tools page, working or not
const signedIn = computed(() => status.value === "connected" || status.value === "error");

const state = computed(
    () =>
        ({
            connected: {
                tone: "success",
                label: t("brain.tools.status.connected"),
                hint: t("brain.tools.services.connected_hint", { name: name.value }),
            },
            error: {
                tone: "danger",
                label: t("brain.tools.status.error"),
                hint: t("brain.tools.services.error_hint", { name: name.value }),
            },
            pending: {
                tone: "neutral",
                label: t("brain.tools.status.pending"),
                hint: t("brain.tools.services.pending_hint", { name: name.value }),
                action: t("brain.tools.actions.finish_login"),
            },
            needs_reauth: {
                tone: "warning",
                label: t("brain.tools.status.needs_reauth"),
                hint: t("brain.tools.services.needs_reauth_hint", { name: name.value }),
                action: t("brain.tools.actions.connect_again"),
            },
        })[status.value] ?? { action: t("marketplace.tool_server.connect_button", { name: name.value }) },
);

// In the list the state and the button share a line; a refusal takes the whole row, so that
// its text has room
const layout = computed(() => {
    if (!props.onToolsPage) return "flex-col";

    return ["flex-wrap items-center sm:justify-end", failure.value ? "basis-full" : ""];
});

const showTools = (id) => {
    if (props.onToolsPage) emit("review", id);
    else router.visit(route("brain.tools.index", { review: id }));
};

const start = async () => {
    if (processing.value) return;

    processing.value = true;
    failure.value = "";

    const { answer, failure: refused } = await ask(
        window.axios.post(`/brain/tools/services/${props.service.key}/connect`),
        t,
    );

    // Stays busy while the browser is leaving for the service's sign-in page
    if (answer?.authorize_url && openLoginPage(answer.authorize_url)) return;

    processing.value = false;

    if (answer?.authorize_url) failure.value = t("brain.tools.failures.login_address");
    // Connected in the meantime (another tab), so there is nothing left to sign
    else if (answer?.connection) showTools(answer.connection.id);
    // Without GOLD the message is empty: the upgrade dialog has just opened
    else failure.value = refused.message;
};

const connect = () => props.through(start);

// The browser's Back button from the sign-in page may bring the page back as it was left
const wakeUp = (event) => {
    if (event.persisted) processing.value = false;
};

onMounted(() => window.addEventListener("pageshow", wakeUp));
onBeforeUnmount(() => window.removeEventListener("pageshow", wakeUp));
</script>

<template>
    <div class="flex gap-3" :class="layout">
        <div v-if="state.label" class="flex flex-col items-start gap-2">
            <StatusPill :tone="state.tone">{{ state.label }}</StatusPill>
            <p v-if="!onToolsPage" class="text-sm text-slate-600 dark:text-slate-400">{{ state.hint }}</p>
        </div>

        <template v-if="signedIn">
            <SecondaryButton v-if="onToolsPage" @click="showTools(service.connection.id)">
                {{ t("brain.tools.actions.tools") }}
            </SecondaryButton>
            <Link v-else :href="route('brain.tools.index', { review: service.connection.id })" :class="buttonClass || linkClass">
                {{ t("brain.tools.services.open_tools", { name }) }}
            </Link>
        </template>
        <component
            :is="buttonClass ? 'button' : PrimaryButton"
            v-else
            type="button"
            :class="buttonClass || 'self-start'"
            :disabled="processing"
            :aria-busy="processing"
            @click="connect"
        >
            {{ processing ? t("brain.tools.actions.connecting") : state.action }}
        </component>

        <Notice v-if="failure" tone="danger" class="basis-full">{{ failure }}</Notice>
    </div>
</template>
